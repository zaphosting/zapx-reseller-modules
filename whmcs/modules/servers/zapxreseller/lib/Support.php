<?php

declare(strict_types=1);

namespace ZapXResellerWhmcs;

use WHMCS\Database\Capsule;
use ZapX\Reseller\Client;
use ZapX\Reseller\Provisioner;
use ZapX\Reseller\Reactivator;

/**
 * Shared helpers of the WHMCS module, hooks, webhook receiver and CLI tools.
 *
 * Server record (Setup > Products/Services > Servers, module "ZapX Reseller"):
 * - Hostname:    API host or base URL. Empty = https://zap-hosting.com/api/v1. Staging: full base URL.
 * - Password:    ZapX API token (stored encrypted by WHMCS).
 * - Access Hash: webhook signing secret (`zapx_whsec_...`), optional.
 * - Username:    optional ID prefix for externalId / externalServiceId (e.g. `whmcs1:`) when several
 *                billing systems share one ZapX reseller account. Must stay stable once services exist.
 */
final class Support
{
    public const MODULE = 'zapxreseller';

    /** Custom field names (created per product on first use, admin only). */
    public const FIELD_ORDER_ID = 'ZapX Order ID';
    public const FIELD_SERVICE = 'ZapX Service';
    public const FIELD_CUSTOMER_ID = 'ZapX Customer ID';
    public const FIELD_GENERATION = 'ZapX Order Generation';
    public const FIELD_RESUME_CONFIRMATION = 'ZapX Resume Confirmation';

    /** Seconds in which the second click on "Resume ZapX Service" confirms the price shown by the first one. */
    public const RESUME_CONFIRMATION_TTL = 600;

    /** A second click before that is a double click, not a confirmation of a price somebody has read. */
    public const RESUME_CONFIRMATION_MIN_AGE = 4;

    /** Indexes of the product module settings (configoptionN). Keep in sync with zapxreseller_ConfigOptions(). */
    public const OPT_PRODUCT_TYPE = 1;
    public const OPT_PRODUCT_SLUG = 2;
    public const OPT_PLAN_SLUG = 3;
    public const OPT_BILLING_CYCLE = 4;
    public const OPT_REGION_SLUG = 5;
    public const OPT_GAME_SLUG = 6;
    public const OPT_CONFIGURATION_JSON = 7;
    public const OPT_RESOURCE_CONFIG_JSON = 8;
    public const OPT_IMMEDIATE_START = 9;
    public const OPT_STOP_ON_SUSPEND = 10;
    public const OPT_WAIT_SECONDS = 11;
    public const OPT_GAME_VARIANT = 12;
    public const OPT_RESUME_ON_UNSUSPEND = 13;

    /** @var callable|null Replaces the HTTP transport of the SDK in the offline tests. */
    public static $transport = null;

    private static ?string $currentToken = null;

    /** Reason of the last {@see ensureLinkedService()} call that found an unpaid order (null otherwise). */
    private static ?string $lastPaymentMessage = null;

    public static function bootSdk(): void
    {
        require_once __DIR__ . '/zapx-sdk/autoload.php';
    }

    /** @param array<string, mixed> $params WHMCS module params (or a server row mapped by serverParamsFromRow) */
    public static function client(array $params): Client
    {
        self::bootSdk();
        $token = trim((string) ($params['serverpassword'] ?? ''));
        if ($token === '') {
            throw new \RuntimeException('No ZapX API token: put it into the Password field of the server record.');
        }
        self::$currentToken = $token;
        $host = (string) ($params['serverhostname'] ?? '');
        if ($host === '' && !empty($params['serverip'])) {
            $host = (string) $params['serverip'];
        }

        return new Client($token, Client::normalizeBaseUrl($host, true), [
            'transport' => self::$transport,
            'userAgent' => 'zapx-reseller-whmcs/' . Client::VERSION . (defined('WHMCS_VERSION') ? ' WHMCS/' . WHMCS_VERSION : ''),
            'logger' => static function (array $entry) use ($token): void {
                self::logApiCall($entry, $token);
            },
        ]);
    }

    /** @param array<string, mixed> $params */
    public static function provisioner(array $params): Provisioner
    {
        return new Provisioner(self::client($params));
    }

    /** @param array<string, mixed> $params */
    public static function reactivator(array $params): Reactivator
    {
        return new Reactivator(self::client($params));
    }

    /**
     * The ZapX service "Resume ZapX Service" works on: the linked one, else the one this WHMCS service had before it was
     * terminated. Null while an order is open and when there is none.
     *
     * @return array{type: string, id: string, linked: bool}|null
     */
    public static function resumeTarget(array $params): ?array
    {
        $linked = self::linkedService($params);
        if ($linked !== null) {
            return ['type' => $linked[0], 'id' => $linked[1], 'linked' => true];
        }
        if (self::getProperty($params, self::FIELD_ORDER_ID) !== '') {
            return null;
        }
        $customerId = self::getProperty($params, self::FIELD_CUSTOMER_ID);
        $found = self::reactivator($params)->findTerminatedService(self::externalServiceId($params), $customerId !== '' ? $customerId : null);

        return $found !== null ? ['type' => $found[0], 'id' => $found[1], 'linked' => false] : null;
    }

    /** What the admin confirms with the second click; changes with the service, its state and the price. */
    public static function resumeFingerprint(array $target, array $status): string
    {
        return $target['type'] . ':' . $target['id'] . '|' . $status['state'] . '|' . ($status['priceCents'] ?? '-') . '|' . ($status['currency'] ?? '-');
    }

    /** @return string `none`, `early` (double click) or `confirmed` */
    public static function resumeConfirmation(array $params, string $fingerprint): string
    {
        $stored = self::getProperty($params, self::FIELD_RESUME_CONFIRMATION);
        $split = strrpos($stored, '|');
        if ($split === false) {
            return 'none';
        }
        $age = time() - (int) substr($stored, $split + 1);
        if (substr($stored, 0, $split) !== $fingerprint || $age < 0 || $age > self::RESUME_CONFIRMATION_TTL) {
            return 'none';
        }

        return $age < self::RESUME_CONFIRMATION_MIN_AGE ? 'early' : 'confirmed';
    }

    /** @param array<string, mixed> $entry */
    private static function logApiCall(array $entry, string $token): void
    {
        if (!function_exists('logModuleCall')) {
            return;
        }
        $action = $entry['method'] . ' ' . $entry['path'];
        $request = (string) ($entry['requestBody'] ?? '');
        $body = (string) ($entry['responseBody'] ?? '');
        if (substr((string) $entry['path'], -10) === '/login-url') {
            // A one-time panel login link is a credential for 5 minutes: never write it to the module log.
            $body = (string) preg_replace('/token=[^&"\\\\]+/', 'token=***', $body);
        }
        $response = 'HTTP ' . $entry['status'] . ' (' . $entry['durationMs'] . ' ms, attempt ' . $entry['attempt'] . ')'
            . ($entry['error'] ? ' ' . $entry['error'] : '') . "\n" . $body;
        logModuleCall(self::MODULE, $action, $request, $response, '', [$token]);
    }

    /** Values to mask in logModuleCall for calls made outside the SDK logger. @return string[] */
    public static function secretsToMask(array $params): array
    {
        return array_values(array_filter([
            (string) ($params['serverpassword'] ?? ''),
            (string) ($params['serveraccesshash'] ?? ''),
            (string) self::$currentToken,
        ]));
    }

    public static function idPrefix(array $params): string
    {
        return trim((string) ($params['serverusername'] ?? ''));
    }

    public static function externalCustomerId(array $params): string
    {
        return self::idPrefix($params) . (string) $params['userid'];
    }

    public static function externalServiceId(array $params): string
    {
        return self::idPrefix($params) . (string) $params['serviceid'];
    }

    public static function option(array $params, int $index, string $default = ''): string
    {
        $value = $params['configoption' . $index] ?? '';
        $value = is_string($value) ? trim($value) : (string) $value;

        return $value !== '' ? $value : $default;
    }

    public static function optionEnabled(array $params, int $index, bool $default): bool
    {
        $value = $params['configoption' . $index] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }

        return in_array(strtolower((string) $value), ['on', 'yes', '1', 'true'], true);
    }

    // ------------------------------------------------------------------
    // Service properties (custom fields)
    // ------------------------------------------------------------------

    public static function getProperty(array $params, string $name): string
    {
        if (isset($params['model']) && is_object($params['model'])) {
            try {
                return trim((string) $params['model']->serviceProperties->get($name));
            } catch (\Throwable $e) {
                // fall through to customfields
            }
        }

        return trim((string) ($params['customfields'][$name] ?? ''));
    }

    /** @param array<string, string> $values */
    public static function setProperties(array $params, array $values): void
    {
        if (!isset($params['model']) || !is_object($params['model'])) {
            throw new \RuntimeException('WHMCS service model missing in module params (WHMCS 7.0+ required)');
        }
        $params['model']->serviceProperties->save($values);
    }

    /** @return array{0: string, 1: string}|null [serviceType, serviceId] */
    public static function linkedService(array $params): ?array
    {
        $value = self::getProperty($params, self::FIELD_SERVICE);

        return self::parseServiceRef($value);
    }

    /** @return array{0: string, 1: string}|null */
    public static function parseServiceRef(string $value): ?array
    {
        $parts = explode(':', $value, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        return [$parts[0], $parts[1]];
    }

    public static function generation(array $params): int
    {
        $value = (int) self::getProperty($params, self::FIELD_GENERATION);

        return $value > 0 ? $value : 1;
    }

    public static function idempotencyKey(array $params): string
    {
        return 'whmcs:' . self::idPrefix($params) . $params['serviceid'] . ':' . self::generation($params);
    }

    /** ZapX end customer id of the service (stored on Create; looked up by the client id for older services). */
    public static function endCustomerId(array $params): string
    {
        $stored = self::getProperty($params, self::FIELD_CUSTOMER_ID);
        if ($stored !== '') {
            return $stored;
        }
        $customer = self::client($params)->ensureCustomer(
            self::externalCustomerId($params),
            self::customerName($params),
            $params['clientsdetails']['email'] ?? null,
            self::locale($params)
        );
        self::setProperties($params, [self::FIELD_CUSTOMER_ID => (string) $customer['id']]);

        return (string) $customer['id'];
    }

    public static function lastPaymentMessage(): ?string
    {
        return self::$lastPaymentMessage;
    }

    /**
     * Linked service, resolving a pending order first. Returns null while the order is still provisioning
     * (with `$checkPayment`, {@see lastPaymentMessage()} then says whether its payment is still open).
     *
     * @return array{0: string, 1: string}|null
     */
    public static function ensureLinkedService(array $params, bool $checkPayment = false): ?array
    {
        self::$lastPaymentMessage = null;
        $linked = self::linkedService($params);
        if ($linked !== null) {
            return $linked;
        }
        $orderId = self::getProperty($params, self::FIELD_ORDER_ID);
        if ($orderId === '') {
            return null;
        }
        $customerId = self::getProperty($params, self::FIELD_CUSTOMER_ID);
        $resolution = self::provisioner($params)->resolve($orderId, $customerId !== '' ? $customerId : null, self::externalServiceId($params), $checkPayment);
        if ($resolution['state'] === Provisioner::STATE_PAYMENT_REQUIRED) {
            self::$lastPaymentMessage = (string) $resolution['failureReason'];

            return null;
        }
        if ($resolution['state'] === Provisioner::STATE_RESOLVED) {
            self::setProperties($params, [self::FIELD_SERVICE => $resolution['serviceType'] . ':' . $resolution['serviceId']]);

            return [(string) $resolution['serviceType'], (string) $resolution['serviceId']];
        }
        if ($resolution['state'] === Provisioner::STATE_FAILED) {
            // Unlink the failed order and move to a new idempotency key, so "Create" can order again.
            self::setProperties($params, [
                self::FIELD_ORDER_ID => '',
                self::FIELD_GENERATION => (string) (self::generation($params) + 1),
            ]);
            throw new \RuntimeException(
                'ZapX order ' . $orderId . ' failed: ' . ($resolution['failureReason'] ?? 'unknown reason')
                . '. The order was unlinked; run Create again to place a new one.'
            );
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Order body
    // ------------------------------------------------------------------

    /**
     * Builds the `POST /orders` body from the product module settings, overridable per service by
     * configurable options or custom fields named `region`, `game`, `game variant`, `plan`, `server name`, or
     * `configuration.<key>` (merged into `configuration`), e.g. a configurable option
     * `configuration.templateId|Operating System`.
     *
     * @return array<string, mixed>
     */
    public static function buildOrder(array $params): array
    {
        self::bootSdk();
        $type = self::option($params, self::OPT_PRODUCT_TYPE, 'gameserver');
        $overrides = self::overrides($params);

        $productSlug = self::option($params, self::OPT_PRODUCT_SLUG);
        if ($productSlug === '') {
            throw new \RuntimeException('Product module setting "Product Slug" is empty (Setup > Products > Module Settings).');
        }
        $planSlug = $overrides['plan'] ?? self::option($params, self::OPT_PLAN_SLUG);
        $billingCycle = self::billingCycle($params);

        $order = [
            'productSlug' => $productSlug,
            'billingCycleSlug' => $billingCycle,
            'purchaseMode' => 'subscription',
        ];
        if ($planSlug !== '') {
            $order['planSlug'] = $planSlug;
        }
        $region = $overrides['region'] ?? self::option($params, self::OPT_REGION_SLUG);
        if ($region !== '') {
            $order['regionSlug'] = $region;
        }
        $productGame = self::option($params, self::OPT_GAME_SLUG);
        $game = $overrides['game'] ?? $productGame;
        if ($game !== '' && $type === 'gameserver') {
            $order['gameSlug'] = $game;
        }

        $configuration = self::decodeJsonOption($params, self::OPT_CONFIGURATION_JSON, 'Configuration JSON');
        foreach ($overrides['configuration'] as $key => $value) {
            $configuration[$key] = $value;
        }
        $nameKey = in_array($type, ['vserver', 'dedicated'], true) ? 'name' : 'serverName';
        if (!isset($configuration[$nameKey])) {
            $configuration[$nameKey] = self::serverName($params, $overrides['serverName'] ?? null, $type === 'teamspeak' ? 64 : 80);
        }
        $order['configuration'] = $configuration;
        if ($type === 'gameserver') {
            // The variant of the product settings belongs to the game of the product settings.
            $productVariant = $game === $productGame ? self::option($params, self::OPT_GAME_VARIANT) : '';
            $order = Provisioner::withGameVariant($order, $overrides['gameVariant'] ?? '', $productVariant);
        }

        $resourceConfig = self::decodeJsonOption($params, self::OPT_RESOURCE_CONFIG_JSON, 'Resource Config JSON');
        if ($resourceConfig !== []) {
            $order['resourceConfig'] = $resourceConfig;
        }
        if (self::optionEnabled($params, self::OPT_IMMEDIATE_START, true)) {
            // Express early-start request (withdrawal law): required for paid withdrawable orders via the API.
            $order['requestImmediateStart'] = true;
        }

        return $order;
    }

    public static function billingCycle(array $params): string
    {
        $configured = self::option($params, self::OPT_BILLING_CYCLE, 'match');
        if ($configured !== 'match' && stripos($configured, 'match') !== 0) {
            return $configured;
        }
        self::bootSdk();
        $slug = Provisioner::billingCycleSlug((string) ($params['model']->billingcycle ?? ($params['billingcycle'] ?? 'Monthly')));
        if ($slug === null) {
            throw new \RuntimeException(
                'The WHMCS billing cycle of this service has no ZapX equivalent (ZapX: monthly, quarterly, '
                . 'semi-annual, annual). Set a fixed "ZapX Billing Cycle" in the product module settings.'
            );
        }

        return $slug;
    }

    /** @return array{plan?: string, region?: string, game?: string, gameVariant?: string, serverName?: string, configuration: array<string, mixed>} */
    private static function overrides(array $params): array
    {
        $result = ['configuration' => []];
        $sources = [];
        foreach (['configoptions', 'customfields'] as $source) {
            if (!empty($params[$source]) && is_array($params[$source])) {
                $sources[] = $params[$source];
            }
        }
        foreach ($sources as $values) {
            foreach ($values as $name => $value) {
                if (is_array($value) || $value === null || trim((string) $value) === '') {
                    continue;
                }
                $value = trim((string) $value);
                $key = strtolower(trim((string) $name));
                if (strpos($key, 'configuration.') === 0) {
                    $result['configuration'][substr((string) $name, strlen('configuration.'))] = $value;
                    continue;
                }
                switch ($key) {
                    case 'plan':
                    case 'planslug':
                    case 'zapx plan':
                        $result['plan'] = $value;
                        break;
                    case 'region':
                    case 'regionslug':
                    case 'location':
                        $result['region'] = $value;
                        break;
                    case 'game':
                    case 'gameslug':
                        $result['game'] = $value;
                        break;
                    case 'game variant':
                    case 'gamevariant':
                    case 'gamevariantslug':
                        $result['gameVariant'] = $value;
                        break;
                    case 'server name':
                    case 'servername':
                    case 'hostname':
                        $result['serverName'] = $value;
                        break;
                }
            }
        }

        return $result;
    }

    private static function serverName(array $params, ?string $override, int $maxLength): string
    {
        $candidates = [$override, (string) ($params['domain'] ?? ''), 'Service ' . $params['serviceid']];
        foreach ($candidates as $candidate) {
            if ($candidate === null) {
                continue;
            }
            // ZapX accepts letters, digits, spaces and . _ - ' " ! ? # @ + ( ) [ ], 2-80 characters.
            $clean = trim((string) preg_replace('/[^\p{L}\p{N} ._\-\'"!?#@+()\[\]]/u', '', $candidate));
            if (strlen($clean) >= 2) {
                return function_exists('mb_substr') ? mb_substr($clean, 0, $maxLength) : substr($clean, 0, $maxLength);
            }
        }

        return 'Service ' . $params['serviceid'];
    }

    /** @return array<string, mixed> */
    private static function decodeJsonOption(array $params, int $index, string $label): array
    {
        $raw = self::option($params, $index);
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Product module setting "' . $label . '" is not a JSON object.');
        }

        return $decoded;
    }

    public static function locale(array $params): ?string
    {
        $language = strtolower((string) ($params['clientsdetails']['language'] ?? ''));
        $map = [
            'german' => 'de', 'english' => 'en', 'french' => 'fr', 'spanish' => 'es', 'italian' => 'it',
            'dutch' => 'nl', 'polish' => 'pl', 'portuguese-pt' => 'pt', 'portuguese-br' => 'pt', 'czech' => 'cs',
            'danish' => 'da', 'swedish' => 'sv', 'norwegian' => 'no', 'turkish' => 'tr', 'russian' => 'ru',
            'ukranian' => 'uk', 'hungarian' => 'hu', 'romanian' => 'ro', 'arabic' => 'ar',
        ];

        return $map[$language] ?? null;
    }

    public static function customerName(array $params): string
    {
        $details = $params['clientsdetails'] ?? [];
        $name = trim((string) ($details['companyname'] ?? ''));
        $person = trim(((string) ($details['firstname'] ?? '')) . ' ' . ((string) ($details['lastname'] ?? '')));
        if ($name !== '' && $person !== '') {
            return $name . ' (' . $person . ')';
        }

        return $name !== '' ? $name : ($person !== '' ? $person : ('Client ' . $params['userid']));
    }

    // ------------------------------------------------------------------
    // Database helpers for hooks / webhook / CLI (outside a module call)
    // ------------------------------------------------------------------

    /** @return array<int, object> zapxreseller server rows */
    public static function servers(): array
    {
        return Capsule::table('tblservers')->where('type', self::MODULE)->get()->all();
    }

    /** Maps a tblservers row to the `server*` keys of module params. @return array<string, mixed> */
    public static function serverParamsFromRow(object $row): array
    {
        $password = (string) $row->password;
        if ($password !== '' && function_exists('decrypt')) {
            $password = (string) decrypt($password);
        }

        return [
            'serverid' => (int) $row->id,
            'serverhostname' => (string) $row->hostname,
            'serverip' => (string) $row->ipaddress,
            'serverusername' => (string) $row->username,
            'serverpassword' => $password,
            'serveraccesshash' => trim((string) $row->accesshash),
            'serversecure' => (string) $row->secure,
        ];
    }

    /**
     * WHMCS service ids of this module with an open order but no linked ZapX service yet.
     *
     * @return int[]
     */
    public static function pendingServiceIds(int $limit = 50): array
    {
        $rows = Capsule::table('tblhosting as h')
            ->join('tblproducts as p', 'p.id', '=', 'h.packageid')
            ->join('tblcustomfields as fo', static function ($join): void {
                $join->on('fo.relid', '=', 'p.id')->where('fo.type', '=', 'product')->where('fo.fieldname', 'like', self::FIELD_ORDER_ID . '%');
            })
            ->join('tblcustomfieldsvalues as vo', static function ($join): void {
                $join->on('vo.fieldid', '=', 'fo.id')->on('vo.relid', '=', 'h.id');
            })
            ->leftJoin('tblcustomfields as fs', static function ($join): void {
                $join->on('fs.relid', '=', 'p.id')->where('fs.type', '=', 'product')->where('fs.fieldname', 'like', self::FIELD_SERVICE . '%');
            })
            ->leftJoin('tblcustomfieldsvalues as vs', static function ($join): void {
                $join->on('vs.fieldid', '=', 'fs.id')->on('vs.relid', '=', 'h.id');
            })
            ->where('p.servertype', self::MODULE)
            ->whereIn('h.domainstatus', ['Active', 'Pending', 'Suspended'])
            ->where('vo.value', '!=', '')
            ->where(static function ($q): void {
                $q->whereNull('vs.value')->orWhere('vs.value', '=', '');
            })
            ->orderBy('h.id')
            ->limit($limit)
            ->pluck('h.id');

        return array_map('intval', is_array($rows) ? $rows : $rows->all());
    }

    /** WHMCS service id whose "ZapX Order ID" equals the given order id. */
    public static function serviceIdByOrderId(string $orderId): ?int
    {
        $id = Capsule::table('tblcustomfieldsvalues as v')
            ->join('tblcustomfields as f', 'f.id', '=', 'v.fieldid')
            ->join('tblproducts as p', 'p.id', '=', 'f.relid')
            ->where('f.type', 'product')
            ->where('f.fieldname', 'like', self::FIELD_ORDER_ID . '%')
            ->where('p.servertype', self::MODULE)
            ->where('v.value', $orderId)
            ->value('v.relid');

        return $id !== null ? (int) $id : null;
    }

    /** Runs a module function of a service through WHMCS (`ModuleCustom`), so WHMCS builds the params. */
    public static function runModuleFunction(int $serviceId, string $function): string
    {
        $result = localAPI('ModuleCustom', ['serviceid' => $serviceId, 'func_name' => $function]);

        return ($result['result'] ?? '') === 'success' ? 'success' : (string) ($result['message'] ?? 'unknown error');
    }

    public static function escape(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}
