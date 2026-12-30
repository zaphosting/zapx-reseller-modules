<?php

namespace Paymenter\Extensions\Servers\ZapX;

require_once __DIR__ . '/lib/zapx-sdk/autoload.php';

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Server;
use App\Helpers\ExtensionHelper;
use App\Models\Product;
use App\Models\Server as ServerModel;
use App\Models\Service;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use ZapX\Reseller\ApiException;
use ZapX\Reseller\Client;
use ZapX\Reseller\Provisioner;
use ZapX\Reseller\ProvisioningException;
use ZapX\Reseller\Reactivator;
use ZapX\Reseller\ServiceSummary;
use ZapX\Reseller\ServiceTypes;
use ZapX\Reseller\WebhookSignatureException;
use ZapX\Reseller\WebhookVerifier;

/**
 * ZapX Reseller - Paymenter server extension.
 *
 * Your ZapX account (reseller mode) stays owner and payer of every service; each Paymenter user becomes a ZapX
 * end customer (externalId = user id) and each Paymenter service is linked to its ZapX service
 * (externalServiceId = service id).
 *
 * @license MIT
 */
#[ExtensionMeta(
    name: 'ZapX Reseller',
    description: 'Resell ZapX gameservers, vServers, TeamSpeak servers and Discord bots under your brand.',
    version: '1.1.0',
    author: 'ZAP-Hosting GmbH',
    url: 'https://github.com/zaphosting/zapx-reseller-modules',
)]
class ZapX extends Server
{
    /** Service properties written by this extension. */
    public const PROP_ORDER_ID = 'zapx_order_id';
    public const PROP_SERVICE = 'zapx_service';
    public const PROP_CUSTOMER_ID = 'zapx_customer_id';
    public const PROP_GENERATION = 'zapx_order_generation';

    public function boot()
    {
        if (!Route::has('extensions.servers.zapx.webhook')) {
            require __DIR__ . '/routes.php';
        }

        // Backup for the webhook: link pending orders every 5 minutes (needs Paymenter's scheduler cron).
        if (app()->runningInConsole()) {
            app()->booted(static function (): void {
                try {
                    app(\Illuminate\Console\Scheduling\Schedule::class)
                        ->call(static function (): void {
                            self::sweepPendingOrders();
                        })
                        ->name('zapx-reseller-pending-orders')
                        ->everyFiveMinutes()
                        ->withoutOverlapping();
                } catch (\Throwable $e) {
                    // Scheduler not available in this context.
                }
            });
        }
    }

    // ------------------------------------------------------------------
    // Configuration
    // ------------------------------------------------------------------

    public function getConfig($values = []): array
    {
        return [
            [
                'name' => 'host',
                'type' => 'text',
                'label' => 'API base URL',
                'default' => Client::DEFAULT_BASE_URL,
                'description' => 'Production: https://zap-hosting.com/api/v1. A plain host name is completed to https://<host>/api/v1.',
                'required' => true,
            ],
            [
                'name' => 'api_token',
                'type' => 'text',
                'label' => 'API token',
                'description' => 'ZapX API token with reseller.view, reseller.manage, orders.view, orders.create and the service permissions.',
                'required' => true,
                'encrypted' => true,
            ],
            [
                'name' => 'webhook_secret',
                'type' => 'text',
                'label' => 'Webhook secret',
                'description' => 'zapx_whsec_... of the webhook pointing to ' . url('/extensions/zapx/webhook') . ' (optional, recommended).',
                'required' => false,
                'encrypted' => true,
            ],
            [
                'name' => 'id_prefix',
                'type' => 'text',
                'label' => 'ID prefix',
                'description' => 'Optional prefix for externalId / externalServiceId when several billing systems share one ZapX account. Do not change once services exist.',
                'required' => false,
            ],
        ];
    }

    public function getProductConfig($values = []): array
    {
        $client = $this->client();
        $type = (string) ($values['product_type'] ?? 'gameserver');

        $products = [];
        foreach ($client->listProducts() as $product) {
            if (($product['productKind'] ?? null) === $type) {
                $products[(string) $product['productSlug']] = (string) $product['name'];
            }
        }
        $productSlug = (string) ($values['product_slug'] ?? '');

        $plans = [];
        $regions = ['' => '(ZapX default)'];
        if ($productSlug !== '' && isset($products[$productSlug])) {
            foreach ($client->listPlans($productSlug) as $plan) {
                $plans[(string) $plan['planSlug']] = $plan['name'] . sprintf(' - %.2f %s', ($plan['amountCents'] ?? 0) / 100, $plan['currency'] ?? '');
            }
            foreach ($client->listProductRegions($productSlug) as $region) {
                $regions[(string) $region['regionSlug']] = (string) ($region['displayName'] ?? $region['name']);
            }
        }

        $fields = [
            [
                'name' => 'product_type',
                'type' => 'select',
                'label' => 'Product type',
                'options' => [
                    'gameserver' => 'Gameserver',
                    'vserver' => 'vServer (VPS)',
                    'teamspeak' => 'TeamSpeak server',
                    'discord_bot' => 'Discord bot hosting',
                ],
                'default' => 'gameserver',
                'required' => true,
                'live' => true,
            ],
            [
                'name' => 'product_slug',
                'type' => 'select',
                'label' => 'ZapX product',
                'options' => $products,
                'required' => true,
                'live' => true,
            ],
            [
                'name' => 'plan_slug',
                'type' => 'select',
                'label' => 'ZapX plan',
                'options' => $plans,
                'description' => 'A configurable option with environment variable "plan" overrides it per service.',
                'required' => true,
            ],
            [
                'name' => 'billing_cycle',
                'type' => 'select',
                'label' => 'ZapX billing cycle',
                'options' => [
                    'match' => 'Match the Paymenter plan',
                    'monthly' => 'monthly',
                    'quarterly' => 'quarterly',
                    'semi-annual' => 'semi-annual',
                    'annual' => 'annual',
                ],
                'default' => 'match',
            ],
            [
                'name' => 'region_slug',
                'type' => 'select',
                'label' => 'Region',
                'options' => $regions,
                'description' => 'A configurable option with environment variable "region" overrides it.',
            ],
        ];

        if ($type === 'gameserver') {
            $games = ['' => '(none)'];
            $variants = ['' => '(standard variant of the game)'];
            foreach ($client->listGames() as $game) {
                $games[(string) $game['gameSlug']] = (string) ($game['name'] ?? $game['gameSlug']);
                if (($values['game_slug'] ?? '') === $game['gameSlug']) {
                    $variants += self::variantOptions((array) ($game['variants'] ?? []));
                }
            }
            asort($games);
            $fields[] = [
                'name' => 'game_slug',
                'type' => 'select',
                'label' => 'Game',
                'options' => $games,
                'description' => 'A configurable option with environment variable "game" overrides it.',
                'live' => true,
            ];
            $fields[] = [
                'name' => 'game_variant_slug',
                'type' => 'select',
                'label' => 'Game variant',
                'options' => $variants,
                'description' => count($variants) > 1
                    ? 'What is installed, e.g. Paper or Fabric. A configurable option with environment variable "game_variant" overrides it.'
                    : 'Pick a game first; games without variants have nothing to choose here.',
            ];
            $fields[] = [
                'name' => 'game_variant_choice',
                'type' => 'checkbox',
                'label' => 'Client chooses the game variant',
                'description' => 'Show the variants of the game as a dropdown at checkout (preselected: the variant above).',
                'default' => false,
            ];
        }

        return array_merge($fields, [
            [
                'name' => 'configuration_json',
                'type' => 'textarea',
                'label' => 'Configuration JSON',
                'description' => 'Optional JSON object sent as "configuration" (e.g. {"templateId":"..."} for vServers). Configurable options with environment variable "configuration.<key>" add keys per service.',
            ],
            [
                'name' => 'request_immediate_start',
                'type' => 'checkbox',
                'label' => 'Request immediate start',
                'description' => 'Send requestImmediateStart: true (express early-start request of your reseller account, needed for paid API orders).',
                'default' => true,
            ],
            [
                'name' => 'stop_on_suspend',
                'type' => 'checkbox',
                'label' => 'Stop on suspend',
                'default' => true,
            ],
            [
                'name' => 'resume_on_unsuspend',
                'type' => 'checkbox',
                'label' => 'Resume ended ZapX term on unsuspend',
                'description' => 'Off by default. When Paymenter unsuspends a service (e.g. its overdue invoice was paid) whose ZapX term has ended, start a new ZapX term automatically. This charges your ZapX account at once.',
                'default' => false,
            ],
            [
                'name' => 'panel_button',
                'type' => 'checkbox',
                'label' => 'Control panel button',
                'description' => 'Show "Open control panel": one-time sign-in of the client into your white-label panel (needs an active panel domain in ZapX, Settings > Reseller).',
                'default' => true,
            ],
        ]);
    }

    /**
     * Checkout fields of the client: the game variant, when the product lets the client choose. Not combined with a
     * configurable option "game", because the variants belong to one game.
     */
    public function getCheckoutConfig(Product $product, $values = [], $settings = []): array
    {
        $gameSlug = (string) ($settings['game_slug'] ?? '');
        if (($settings['product_type'] ?? 'gameserver') !== 'gameserver' || $gameSlug === ''
            || !$this->flag($settings, 'game_variant_choice', false)
            || $product->configOptions->contains('env_variable', 'game')) {
            return [];
        }
        $options = self::variantOptions($this->cachedVariants($gameSlug));
        if ($options === []) {
            return [];
        }
        $default = (string) ($settings['game_variant_slug'] ?? '');

        return [[
            'name' => 'game_variant',
            'type' => 'select',
            'label' => 'Server type',
            'options' => $options,
            'default' => isset($options[$default]) ? $default : array_key_first($options),
            'required' => true,
        ]];
    }

    /**
     * Read with every checkout page: cached for 10 minutes, one short attempt when the cache is empty. While ZapX does
     * not answer, the last known list stays in use, so the shop never waits and a choice already made is not lost.
     *
     * @return array<int, array<string, mixed>>
     */
    private function cachedVariants(string $gameSlug): array
    {
        $key = 'zapx-reseller-variants:' . md5((string) $this->config('host') . '|' . $gameSlug);
        $variants = Cache::get($key);
        if (!is_array($variants)) {
            try {
                $variants = $this->client(['timeout' => 5, 'connectTimeout' => 3, 'maxRetries' => 0])->listGameVariants($gameSlug);
                Cache::put($key, $variants, 600);
                Cache::forever($key . ':last', $variants);
            } catch (ApiException $e) {
                $variants = Cache::get($key . ':last', []);
                Cache::put($key, $variants, 60);
            }
        }

        return $variants;
    }

    /** @param array<int, array<string, mixed>> $variants @return array<string, string> */
    private static function variantOptions(array $variants): array
    {
        $options = [];
        foreach ($variants as $variant) {
            $options[(string) $variant['gameVariantSlug']] = Provisioner::gameVariantLabel($variant);
        }

        return $options;
    }

    public function testConfig(): bool|string
    {
        try {
            $overview = $this->client()->getResellerOverview();
            if (empty($overview['active'])) {
                return 'The API token works, but reseller mode is not active on this ZapX account (ZapX dashboard: Settings > Reseller).';
            }
            $status = (string) ($overview['profile']['status'] ?? 'active');
            if ($status !== 'active') {
                return 'Reseller account status is "' . $status . '" (new orders are blocked).';
            }
        } catch (ApiException $e) {
            return $e->describe();
        } catch (\Throwable $e) {
            return $e->getMessage();
        }

        return true;
    }

    // ------------------------------------------------------------------
    // Lifecycle
    // ------------------------------------------------------------------

    public function createServer(Service $service, $settings, $properties)
    {
        if ($this->linkedService($service) !== null) {
            return $this->notificationData($service);
        }
        if ($this->property($service, self::PROP_ORDER_ID) !== '') {
            // Never order twice: link the existing order; an unpaid one keeps the service pending with the reason.
            if ($this->ensureLinkedService($service, true) === null && $this->lastPaymentMessage !== null) {
                throw new Exception($this->lastPaymentMessage);
            }

            return $this->notificationData($service);
        }

        $order = $this->buildOrder($service, $settings, $properties);
        $user = $service->user;
        try {
            $result = $this->provisioner()->provision([
                'externalCustomerId' => $this->prefix() . $user->id,
                'customerName' => trim((string) $user->name) !== '' ? (string) $user->name : ('User ' . $user->id),
                'customerEmail' => $user->email,
                'externalServiceId' => $this->externalServiceId($service),
                'idempotencyKey' => 'paymenter:' . $this->prefix() . $service->id . ':' . $this->generation($service),
                'order' => $order,
                'waitSeconds' => 20,
            ]);
        } catch (ProvisioningException $e) {
            if ($e->requiresNewIdempotencyKey()) {
                $this->setProperty($service, self::PROP_GENERATION, (string) ($this->generation($service) + 1), 'ZapX order generation');
            }
            throw new Exception($e->getMessage(), 0, $e);
        }

        $this->setProperty($service, self::PROP_CUSTOMER_ID, (string) $result['customerId'], 'ZapX end customer');
        $this->setProperty($service, self::PROP_GENERATION, (string) $this->generation($service), 'ZapX order generation');
        if ($result['orderId'] !== null) {
            $this->setProperty($service, self::PROP_ORDER_ID, (string) $result['orderId'], 'ZapX order');
        }
        if ($result['state'] === Provisioner::STATE_RESOLVED) {
            $this->setProperty($service, self::PROP_SERVICE, $result['serviceType'] . ':' . $result['serviceId'], 'ZapX service');
        }
        if ($result['state'] === Provisioner::STATE_PAYMENT_REQUIRED) {
            // Order kept (its pending assignment holds the service id); the sweep links it once it is paid.
            throw new Exception((string) $result['message']);
        }

        // Pending = paid and provisioning; the webhook or the scheduled sweep links the service later.
        return $this->notificationData($service);
    }

    public function suspendServer(Service $service, $settings, $properties)
    {
        [$type, $id] = $this->requireLinkedService($service);
        $this->provisioner()->suspend($type, $id, 'Suspended in Paymenter', $this->flag($settings, 'stop_on_suspend', true));

        return true;
    }

    public function unsuspendServer(Service $service, $settings, $properties)
    {
        [$type, $id] = $this->requireLinkedService($service);
        $ended = $this->endedStatus($type, $id);
        if ($ended !== null) {
            if ($ended['state'] !== Reactivator::STATE_RESUMABLE || !$this->flag($settings, 'resume_on_unsuspend', false)) {
                // Lifting the flag would not bring the server back; a new term costs money and is never started silently.
                throw new Exception('This service cannot be unsuspended. ' . $ended['message']
                    . ($ended['state'] === Reactivator::STATE_RESUMABLE ? ' Use the admin page "ZapX resume".' : ''));
            }
            $result = $this->reactivator()->resumeIfEnded(
                $type,
                $id,
                $this->externalServiceId($service),
                ServiceTypes::BILLING_CYCLE_DAYS[$this->billingCycle($service, (string) ($settings['billing_cycle'] ?? 'match'))] ?? 0,
                ['start' => $this->flag($settings, 'stop_on_suspend', true)]
            );
            if ($result !== null) {
                self::logResume($service, 'resumed on unsuspend. ' . $result['message']);

                return true;
            }
        }
        $this->provisioner()->unsuspend($type, $id, $this->flag($settings, 'stop_on_suspend', true));

        return true;
    }

    /**
     * Status of a service whose ZapX term is over, null when it still runs. Never blocks an unsuspend: when ZapX cannot
     * answer it, the service counts as running.
     *
     * @return array<string, mixed>|null
     */
    private function endedStatus(string $type, string $id): ?array
    {
        if (!ServiceTypes::supportsResume($type)) {
            return null;
        }
        try {
            $status = $this->reactivator()->status($type, $id);
        } catch (ApiException $e) {
            return null;
        }

        return Reactivator::hasEnded($status) ? $status : null;
    }

    /**
     * What resuming means for this service right now (admin page "ZapX resume"): the ZapX service (the linked one, else
     * the one from before "Terminate") and its {@see Reactivator::status()}. Null when there is nothing to resume.
     *
     * @return array{type: string, id: string, linked: bool, status: array<string, mixed>}|null
     */
    public function resumeStatus(Service $service): ?array
    {
        $found = $this->linkedService($service);
        $linked = $found !== null;
        if (!$linked) {
            if ($this->property($service, self::PROP_ORDER_ID) !== '') {
                return null; // an order is still open
            }
            $found = $this->reactivator()->findTerminatedService($this->externalServiceId($service), $this->property($service, self::PROP_CUSTOMER_ID));
        }
        if ($found === null) {
            return null;
        }
        $status = $this->reactivator()->status($found[0], $found[1]);
        if ($linked && $status['state'] === Reactivator::STATE_ACTIVE
            // Paid in the meantime (open invoice): the suspension flag may still be set. Lifting it is free.
            && ($service->status === Service::STATUS_SUSPENDED || empty($this->client()->getAssignment($found[0], $found[1])['suspended']))) {
            return null;
        }

        return ['type' => $found[0], 'id' => $found[1], 'linked' => $linked, 'status' => $status];
    }

    /**
     * Resumes the service for the price the admin confirmed. CHARGES THE ZAPX ACCOUNT AT ONCE. Admin page only: never
     * return it from getActions(), those buttons belong to the client.
     *
     * @return array<string, mixed> result of {@see Reactivator::reactivate()}
     */
    public function resumeZapXService(Service $service, ?int $confirmedPriceCents): array
    {
        $target = $this->resumeStatus($service);
        if ($target === null) {
            throw new Exception('There is no ended or cancelled ZapX service to resume.');
        }
        $result = $this->reactivator()->reactivate($target['type'], $target['id'], $this->externalServiceId($service), $confirmedPriceCents, [
            'customerId' => $this->property($service, self::PROP_CUSTOMER_ID),
            // A service that is suspended in Paymenter stays suspended until Paymenter unsuspends it.
            'unsuspend' => !$target['linked'] || $service->status !== Service::STATUS_SUSPENDED,
        ]);
        if ($result['result'] !== Reactivator::RESULT_PAYMENT_REQUIRED) {
            $this->setProperty($service, self::PROP_SERVICE, $target['type'] . ':' . $target['id'], 'ZapX service');
        }
        self::logResume($service, $result['message']);

        return $result;
    }

    /** Money has moved by now: a log that cannot be written must not make the resume look like a failure. */
    private static function logResume(Service $service, string $message): void
    {
        try {
            Log::info('ZapX Reseller: service #' . $service->id . ': ' . $message);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Cancels the ZapX subscription at the end of its term (no immediate deletion via the API), stops the
     * server now and unlinks it, so the Paymenter service could be provisioned again.
     */
    public function terminateServer(Service $service, $settings, $properties)
    {
        [$type, $id] = $this->requireLinkedService($service);
        $result = $this->provisioner()->terminate($type, $id, $this->externalServiceId($service));
        $this->setProperty($service, self::PROP_SERVICE, '', 'ZapX service');
        $this->setProperty($service, self::PROP_ORDER_ID, '', 'ZapX order');
        $this->setProperty($service, self::PROP_GENERATION, (string) ($this->generation($service) + 1), 'ZapX order generation');
        Log::info('ZapX Reseller: terminated ' . $type . ' ' . $id . ', ZapX term ends ' . ($result['endsAt'] ?? 'n/a'));

        return true;
    }

    public function upgradeServer(Service $service, $settings, $properties)
    {
        [$type, $id] = $this->requireLinkedService($service);
        $order = $this->buildOrder($service, $settings, $properties);
        if (empty($order['planSlug'])) {
            throw new Exception('The new product has no ZapX plan; custom resource changes are not supported yet.');
        }
        $this->provisioner()->changePlan(
            $type,
            $id,
            (string) $order['planSlug'],
            $order['billingCycleSlug'],
            $this->flag($settings, 'request_immediate_start', true),
            (string) $order['productSlug']
        );

        return true;
    }

    public function getActions(Service $service, $settings = [], $properties = []): array
    {
        try {
            $linked = $this->ensureLinkedService($service);
        } catch (\Throwable $e) {
            return [['type' => 'text', 'label' => 'Status', 'text' => 'temporarily unavailable']];
        }
        if ($linked === null) {
            return [['type' => 'text', 'label' => 'Status', 'text' => 'Your server is being set up, please check back in a few minutes.']];
        }
        [$type, $id] = $linked;

        // The server card (tab) shows status, address and details; the buttons stay in Paymenter's action area.
        $actions = [['type' => 'view', 'name' => 'server', 'label' => 'Server', 'function' => 'serverView']];
        if ($this->flag($settings, 'panel_button', true) && ServiceTypes::panelPath($type, $id) !== null) {
            // The link is created on click (valid 5 minutes, single use).
            $actions[] = ['type' => 'button', 'label' => 'Open control panel', 'function' => 'openPanel'];
        }
        if (ServiceTypes::supportsPower($type)) {
            $actions[] = ['type' => 'button', 'label' => 'Start', 'function' => 'powerStart'];
            $actions[] = ['type' => 'button', 'label' => 'Stop', 'function' => 'powerStop'];
            $actions[] = ['type' => 'button', 'label' => 'Restart', 'function' => 'powerRestart'];
        }

        return $actions;
    }

    /** Server card of the service page: name, status badge, address with copy button, details. */
    public function serverView(Service $service, $settings = [], $properties = [], $view = null): string
    {
        $linked = $this->requireLinkedService($service);
        try {
            $summary = ServiceSummary::fromDetail($linked[0], $this->client()->getService($linked[0], $linked[1]));
        } catch (\Throwable $e) {
            return self::cardShell('<p style="margin:0;opacity:.75">Server details are temporarily unavailable. Please try again in a moment.</p>');
        }

        return self::renderCard($summary);
    }

    /** @param array{name: string, statusLabel: string, tone: string, address: ?string, details: array<string, string>} $summary */
    public static function renderCard(array $summary): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $colors = [
            ServiceSummary::TONE_OK => '#16a34a',
            ServiceSummary::TONE_OFF => '#6b7280',
            ServiceSummary::TONE_BUSY => '#d97706',
            ServiceSummary::TONE_ERROR => '#dc2626',
        ];
        $color = $colors[$summary['tone']] ?? $colors[ServiceSummary::TONE_BUSY];
        $badge = '<span style="display:inline-flex;align-items:center;gap:6px;padding:3px 10px;border-radius:999px;font-size:13px;'
            . 'font-weight:600;color:' . $color . ';background:' . $color . '1f;border:1px solid ' . $color . '55">'
            . '<span style="width:8px;height:8px;border-radius:50%;background:' . $color . '"></span>' . $e($summary['statusLabel']) . '</span>';

        $html = '<div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin-bottom:16px">'
            . '<div style="font-size:20px;font-weight:700;line-height:1.3">' . $e($summary['name'] !== '' ? $summary['name'] : 'Server') . '</div>'
            . $badge . '</div>';

        if ($summary['address'] !== null) {
            $html .= '<div style="margin-bottom:16px">'
                . '<div style="font-size:12px;text-transform:uppercase;letter-spacing:.06em;opacity:.6;margin-bottom:6px">Address</div>'
                . '<div style="display:inline-flex;align-items:center;gap:8px;padding:8px 12px;border-radius:8px;border:1px solid rgba(127,127,127,.35);'
                . 'font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:15px">'
                . '<span>' . $e($summary['address']) . '</span>'
                . '<button type="button" title="Copy" style="cursor:pointer;border:0;background:transparent;color:inherit;opacity:.7;padding:0 2px;font-size:13px" '
                . 'onclick="navigator.clipboard&&navigator.clipboard.writeText(' . $e(json_encode($summary['address'])) . ');this.textContent=\'Copied\';'
                . 'setTimeout(()=>this.textContent=\'Copy\',1500)">Copy</button></div></div>';
        }

        if ($summary['details'] !== []) {
            $html .= '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px">';
            foreach ($summary['details'] as $label => $value) {
                $html .= '<div style="padding:10px 12px;border-radius:8px;border:1px solid rgba(127,127,127,.25)">'
                    . '<div style="font-size:12px;text-transform:uppercase;letter-spacing:.06em;opacity:.6;margin-bottom:4px">' . $e((string) $label) . '</div>'
                    . '<div style="font-weight:600">' . $e((string) $value) . '</div></div>';
            }
            $html .= '</div>';
        }

        return self::cardShell($html);
    }

    private static function cardShell(string $inner): string
    {
        return '<div style="padding:20px">' . $inner . '</div>';
    }

    /** One-time sign-in link of the service owner into the white-label panel, opening this service. */
    public function openPanel(Service $service, $settings = [], $properties = []): string
    {
        if ($service->status !== Service::STATUS_ACTIVE) {
            $this->notifyClient('The control panel is only available for active services.', 'error');

            return route('services.show', $service);
        }
        [$type, $id] = $this->requireLinkedService($service);
        $path = ServiceTypes::panelPath($type, $id);
        if ($path === null) {
            throw new Exception('This service type has no page in the control panel.');
        }
        try {
            $link = $this->client()->createCustomerLoginUrl($this->endCustomerId($service), $path, $this->locale($service));
        } catch (ApiException $e) {
            Log::warning('ZapX Reseller: panel link for service #' . $service->id . ' failed: ' . $e->describe());
            $this->notifyClient(match ($e->getErrorCode()) {
                'reseller_customer_login_disabled' => 'The control panel login is disabled for this account.',
                'reseller_no_panel_domain' => 'The control panel is not set up yet.',
                default => 'The control panel is temporarily unavailable.',
            }, 'error');

            return route('services.show', $service);
        }

        return (string) $link['url'];
    }

    public function powerStart(Service $service, $settings = [], $properties = []): string
    {
        return $this->power($service, 'start');
    }

    public function powerStop(Service $service, $settings = [], $properties = []): string
    {
        return $this->power($service, 'stop');
    }

    public function powerRestart(Service $service, $settings = [], $properties = []): string
    {
        return $this->power($service, 'restart');
    }

    private function power(Service $service, string $action): string
    {
        [$type, $id] = $this->requireLinkedService($service);
        try {
            $this->client()->power($type, $id, $action);
            $this->notifyClient(ucfirst($action) . ' requested. It can take a moment until the status changes.', 'success');
        } catch (ApiException $e) {
            // e.g. a Discord bot without bot token, or the server is already in that state.
            $this->notifyClient($e->getMessage(), 'error');
        }

        // Paymenter redirects to the returned URL.
        return route('services.show', $service);
    }

    /** Flash message shown on the next page (Paymenter's HasNotifications reads `notification` from the session). */
    private function notifyClient(string $message, string $type): void
    {
        session()->put('notification', ['message' => $message, 'type' => $type]);
    }

    // ------------------------------------------------------------------
    // Webhook (POST /extensions/zapx/webhook)
    // ------------------------------------------------------------------

    public function webhook(Request $request)
    {
        $raw = $request->getContent();
        $signature = $request->header(WebhookVerifier::SIGNATURE_HEADER);

        $payload = null;
        $server = null;
        foreach (ServerModel::where('extension', 'ZapX')->get() as $candidate) {
            $config = ExtensionHelper::settingsToArray($candidate->settings);
            $secret = trim((string) ($config['webhook_secret'] ?? ''));
            if ($secret === '') {
                continue;
            }
            try {
                $payload = (new WebhookVerifier($secret))->parse($raw, $signature);
                $server = $candidate;
                break;
            } catch (WebhookSignatureException $e) {
                continue;
            }
        }
        if ($payload === null || $server === null) {
            return response()->json(['error' => 'invalid signature'], 401);
        }

        $type = (string) ($payload['type'] ?? '');
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $extension = new self(ExtensionHelper::settingsToArray($server->settings));

        try {
            if ($type === 'service.ready') {
                // data: { orderId, reseller: { customerId, externalServiceId, status } }; ZapX assigned the service already.
                $service = null;
                $externalServiceId = (string) ($data['reseller']['externalServiceId'] ?? '');
                $prefix = $extension->prefix();
                if ($externalServiceId !== '' && ($prefix === '' || str_starts_with($externalServiceId, $prefix))) {
                    $candidateId = substr($externalServiceId, strlen($prefix));
                    $service = ctype_digit($candidateId) ? Service::find((int) $candidateId) : null;
                }
                if ($service === null && !empty($data['orderId'])) {
                    $service = Service::whereHas('properties', static function ($query) use ($data): void {
                        $query->where('key', self::PROP_ORDER_ID)->where('value', (string) $data['orderId']);
                    })->first();
                }
                if ($service !== null) {
                    $extension->ensureLinkedService($service);
                }
            } elseif (in_array($type, ['service.suspended', 'service.reactivated', 'service.cancelled', 'service.expiring', 'service.crashed', 'reseller.balance_low', 'reseller.tier_changed'], true)) {
                Log::warning('ZapX Reseller webhook ' . $type, ['service' => $payload['service'] ?? null, 'data' => $data]);
            }
        } catch (\Throwable $e) {
            Log::error('ZapX Reseller webhook ' . $type . ' failed: ' . $e->getMessage());

            return response()->json(['error' => 'handler failed'], 500);
        }

        return response()->json(['received' => true]);
    }

    /** Links services whose ZapX order is still provisioning (scheduler, every 5 minutes). */
    public static function sweepPendingOrders(int $limit = 50): void
    {
        $services = Service::query()
            ->whereIn('status', [Service::STATUS_ACTIVE, Service::STATUS_PENDING, Service::STATUS_SUSPENDED])
            ->whereHas('properties', static function ($query): void {
                $query->where('key', self::PROP_ORDER_ID)->where('value', '!=', '');
            })
            ->whereDoesntHave('properties', static function ($query): void {
                $query->where('key', self::PROP_SERVICE)->where('value', '!=', '');
            })
            ->limit($limit)
            ->get();

        foreach ($services as $service) {
            $server = $service->product->server ?? null;
            if ($server === null || $server->extension !== 'ZapX') {
                continue;
            }
            try {
                (new self(ExtensionHelper::settingsToArray($server->settings)))->ensureLinkedService($service);
            } catch (\Throwable $e) {
                Log::warning('ZapX Reseller: service #' . $service->id . ' could not be linked: ' . $e->getMessage());
            }
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $options options of the SDK client, e.g. a shorter timeout */
    private function client(array $options = []): Client
    {
        $token = (string) $this->config('api_token');
        $base = Client::normalizeBaseUrl((string) ($this->config('host') ?? ''));

        return new Client($token, $base, $options + [
            'userAgent' => 'zapx-reseller-paymenter/' . Client::VERSION,
            'logger' => static function (array $entry): void {
                if ($entry['status'] >= 400 || $entry['status'] === 0) {
                    // Never log headers (Authorization); bodies carry no token.
                    Log::warning('ZapX API ' . $entry['method'] . ' ' . $entry['path'] . ' -> ' . $entry['status'], [
                        'attempt' => $entry['attempt'],
                        'error' => $entry['error'],
                        'response' => is_string($entry['responseBody']) ? substr($entry['responseBody'], 0, 2000) : null,
                    ]);
                }
            },
        ]);
    }

    private function provisioner(): Provisioner
    {
        return new Provisioner($this->client());
    }

    private function reactivator(): Reactivator
    {
        return new Reactivator($this->client());
    }

    /** Reason of the last ensureLinkedService() call that found an unpaid order (null otherwise). */
    private ?string $lastPaymentMessage = null;

    /** ZapX end customer of the service (stored on create; looked up by the user id for older services). */
    private function endCustomerId(Service $service): string
    {
        $stored = $this->property($service, self::PROP_CUSTOMER_ID);
        if ($stored !== '') {
            return $stored;
        }
        $user = $service->user;
        $customer = $this->client()->ensureCustomer(
            $this->prefix() . $user->id,
            trim((string) $user->name) !== '' ? (string) $user->name : ('User ' . $user->id),
            $user->email
        );
        $this->setProperty($service, self::PROP_CUSTOMER_ID, (string) $customer['id'], 'ZapX end customer');

        return (string) $customer['id'];
    }

    private function locale(Service $service): ?string
    {
        $locale = str_replace('_', '-', (string) (($service->user->language ?? null) ?: app()->getLocale()));
        if (preg_match('/^([a-z]{2})(?:-([A-Za-z]{2}))?$/', strtolower($locale), $m)) {
            return isset($m[2]) ? $m[1] . '-' . strtoupper($m[2]) : $m[1];
        }

        return null;
    }

    private function prefix(): string
    {
        return trim((string) ($this->config('id_prefix') ?? ''));
    }

    private function externalServiceId(Service $service): string
    {
        return $this->prefix() . $service->id;
    }

    private function property(Service $service, string $key): string
    {
        $property = $service->properties()->where('key', $key)->first();

        return $property ? trim((string) $property->value) : '';
    }

    private function setProperty(Service $service, string $key, string $value, string $name): void
    {
        $service->properties()->updateOrCreate(['key' => $key], ['name' => $name, 'value' => $value]);
    }

    private function generation(Service $service): int
    {
        $value = (int) $this->property($service, self::PROP_GENERATION);

        return $value > 0 ? $value : 1;
    }

    /** @return array{0: string, 1: string}|null */
    private function linkedService(Service $service): ?array
    {
        $parts = explode(':', $this->property($service, self::PROP_SERVICE), 2);

        return count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '' ? [$parts[0], $parts[1]] : null;
    }

    /** @return array{0: string, 1: string}|null */
    public function ensureLinkedService(Service $service, bool $checkPayment = false): ?array
    {
        $this->lastPaymentMessage = null;
        $linked = $this->linkedService($service);
        if ($linked !== null) {
            return $linked;
        }
        $orderId = $this->property($service, self::PROP_ORDER_ID);
        if ($orderId === '') {
            return null;
        }
        $customerId = $this->property($service, self::PROP_CUSTOMER_ID);
        $resolution = $this->provisioner()->resolve($orderId, $customerId !== '' ? $customerId : null, $this->externalServiceId($service), $checkPayment);
        if ($resolution['state'] === Provisioner::STATE_PAYMENT_REQUIRED) {
            $this->lastPaymentMessage = (string) $resolution['failureReason'];

            return null;
        }
        if ($resolution['state'] === Provisioner::STATE_RESOLVED) {
            $this->setProperty($service, self::PROP_SERVICE, $resolution['serviceType'] . ':' . $resolution['serviceId'], 'ZapX service');

            return [(string) $resolution['serviceType'], (string) $resolution['serviceId']];
        }
        if ($resolution['state'] === Provisioner::STATE_FAILED) {
            $this->setProperty($service, self::PROP_ORDER_ID, '', 'ZapX order');
            $this->setProperty($service, self::PROP_GENERATION, (string) ($this->generation($service) + 1), 'ZapX order generation');
            throw new Exception('ZapX order ' . $orderId . ' failed: ' . ($resolution['failureReason'] ?? 'unknown reason') . '. Retry the creation to place a new order.');
        }

        return null;
    }

    /** @return array{0: string, 1: string} */
    private function requireLinkedService(Service $service): array
    {
        $linked = $this->ensureLinkedService($service);
        if ($linked === null) {
            throw new Exception($this->property($service, self::PROP_ORDER_ID) !== ''
                ? 'The ZapX service is still being provisioned. Try again in a few minutes.'
                : 'This service is not linked to a ZapX service.');
        }

        return $linked;
    }

    private function flag(array $settings, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $settings) || $settings[$key] === null || $settings[$key] === '') {
            return $default;
        }

        return filter_var($settings[$key], FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * `POST /orders` body from the product settings, overridable per service by configurable options with the
     * environment variables `plan`, `region`, `game`, `game_variant`, `server_name` or `configuration.<key>`.
     *
     * @return array<string, mixed>
     */
    private function buildOrder(Service $service, array $settings, array $properties): array
    {
        $type = (string) ($settings['product_type'] ?? 'gameserver');
        $productSlug = (string) ($settings['product_slug'] ?? '');
        if ($productSlug === '') {
            throw new Exception('The product has no ZapX product configured.');
        }

        $order = [
            'productSlug' => $productSlug,
            'billingCycleSlug' => $this->billingCycle($service, (string) ($settings['billing_cycle'] ?? 'match')),
            'purchaseMode' => 'subscription',
        ];
        $plan = (string) ($properties['plan'] ?? ($settings['plan_slug'] ?? ''));
        if ($plan !== '') {
            $order['planSlug'] = $plan;
        }
        $region = (string) ($properties['region'] ?? ($settings['region_slug'] ?? ''));
        if ($region !== '') {
            $order['regionSlug'] = $region;
        }
        $productGame = (string) ($settings['game_slug'] ?? '');
        $game = (string) ($properties['game'] ?? $productGame);
        if ($game !== '' && $type === 'gameserver') {
            $order['gameSlug'] = $game;
        }

        $configuration = [];
        $json = trim((string) ($settings['configuration_json'] ?? ''));
        if ($json !== '') {
            $configuration = json_decode($json, true);
            if (!is_array($configuration)) {
                throw new Exception('Product setting "Configuration JSON" is not a JSON object.');
            }
        }
        foreach ($properties as $key => $value) {
            if (is_string($key) && str_starts_with($key, 'configuration.') && $value !== null && $value !== '') {
                $configuration[substr($key, strlen('configuration.'))] = $value;
            }
        }
        $nameKey = in_array($type, ['vserver', 'dedicated'], true) ? 'name' : 'serverName';
        if (!isset($configuration[$nameKey])) {
            $name = trim((string) preg_replace('/[^\p{L}\p{N} ._\-\'"!?#@+()\[\]]/u', '', (string) ($properties['server_name'] ?? '')));
            if (strlen($name) < 2) {
                // Default: product name + service id, e.g. "Minecraft 2 GB #42" (what the client sees in the panel).
                $name = trim((string) preg_replace('/[^\p{L}\p{N} ._\-\'"!?#@+()\[\]]/u', '', (string) ($service->product->name ?? '')));
                $name = strlen($name) >= 2 ? mb_substr($name, 0, 60) . ' #' . $service->id : 'Service ' . $service->id;
            }
            $configuration[$nameKey] = mb_substr($name, 0, $type === 'teamspeak' ? 64 : 80);
        }
        $order['configuration'] = $configuration;
        if ($type === 'gameserver') {
            // The variant of the product belongs to the game of the product.
            $productVariant = $game === $productGame ? (string) ($settings['game_variant_slug'] ?? '') : '';
            $order = Provisioner::withGameVariant($order, (string) ($properties['game_variant'] ?? ''), $productVariant);
        }

        if ($this->flag($settings, 'request_immediate_start', true)) {
            $order['requestImmediateStart'] = true;
        }

        return $order;
    }

    private function billingCycle(Service $service, string $configured): string
    {
        if ($configured !== '' && $configured !== 'match') {
            return $configured;
        }
        $plan = $service->plan;
        $days = $plan ? match ((string) $plan->billing_unit) {
            'day' => 1,
            'week' => 7,
            'month' => 30,
            'year' => 365,
            default => 0,
        } * (int) $plan->billing_period : 30;
        // 12 months = 360 days in Paymenter's month arithmetic, ZapX bills 365.
        $map = [3 => '3-day', 30 => 'monthly', 90 => 'quarterly', 180 => 'semi-annual', 360 => 'annual', 365 => 'annual'];
        if (!isset($map[$days])) {
            throw new Exception('The Paymenter plan period has no ZapX equivalent (monthly, quarterly, semi-annual, annual). Set a fixed ZapX billing cycle in the product.');
        }

        return $map[$days];
    }

    /** Data for Paymenter's "server created" e-mail. @return array<string, string> */
    private function notificationData(Service $service): array
    {
        $linked = $this->linkedService($service);

        return [
            'zapx_service_type' => $linked[0] ?? '',
            'zapx_service_id' => $linked[1] ?? '',
            'zapx_status' => $linked !== null ? 'ready' : 'provisioning',
        ];
    }
}
