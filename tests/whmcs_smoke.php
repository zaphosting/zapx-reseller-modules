<?php

declare(strict_types=1);

/*
 * Loads the WHMCS module outside WHMCS with minimal stubs and checks the parts that need no API:
 * metadata, config options vs. Support::OPT_* indexes, order body building, idempotency keys.
 * `php tests/whmcs_smoke.php`
 */

define('WHMCS', true);

$GLOBALS['zapx_logged'] = [];
function logModuleCall($module, $action, $request, $response, $processed = '', $replace = [])
{
    $GLOBALS['zapx_logged'][] = [$module, $action];
}

final class FakeProperties
{
    /** @var array<string, string> */
    public array $values = [];

    public function get(string $name): string
    {
        return $this->values[$name] ?? '';
    }

    /** @param array<string, string> $values */
    public function save(array $values): void
    {
        $this->values = array_merge($this->values, $values);
    }
}

final class FakeService
{
    public FakeProperties $serviceProperties;

    public string $billingcycle = 'Quarterly';

    public function __construct()
    {
        $this->serviceProperties = new FakeProperties();
    }
}

require __DIR__ . '/../whmcs/modules/servers/zapxreseller/zapxreseller.php';

use ZapXResellerWhmcs\Support;

$failures = 0;
function check(bool $condition, string $label): void
{
    global $failures;
    echo ($condition ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$condition) {
        $failures++;
    }
}

$meta = zapxreseller_MetaData();
check($meta['DisplayName'] === 'ZapX Reseller' && $meta['RequiresServer'] === true, 'MetaData');
check($meta['ServiceSingleSignOnLabel'] !== false && function_exists('zapxreseller_ServiceSingleSignOn') && function_exists('zapxreseller_AdminSingleSignOn'), 'single sign-on enabled');

$options = array_keys(zapxreseller_ConfigOptions());
check(count($options) === Support::OPT_RESUME_ON_UNSUSPEND, 'ConfigOptions count matches the last OPT_* index');
check($options[Support::OPT_PLAN_SLUG - 1] === 'Plan Slug' && $options[Support::OPT_CONFIGURATION_JSON - 1] === 'Configuration JSON'
    && $options[Support::OPT_WAIT_SECONDS - 1] === 'Wait Seconds' && $options[Support::OPT_GAME_VARIANT - 1] === 'Game Variant' && $options[Support::OPT_RESUME_ON_UNSUSPEND - 1] === 'Resume On Unsuspend', 'OPT_* indexes');

$model = new FakeService();
$params = [
    'serviceid' => 1001,
    'userid' => 42,
    'domain' => 'jane-smp.example',
    'serverhostname' => '',
    'serverusername' => 'w1:',
    'serverpassword' => 'zapx_dummy_token',
    'configoption1' => 'gameserver',
    'configoption2' => 'minecraft',
    'configoption3' => 'm-4gb',
    'configoption4' => 'match',
    'configoption5' => 'fra',
    'configoption6' => 'minecraft-java',
    'configoption7' => '{"startMap":"world"}',
    'configoption9' => 'on',
    'configoptions' => ['region' => 'ash', 'configuration.version' => '1.21'],
    'customfields' => ['Server Name' => 'Jane SMP!'],
    'clientsdetails' => ['firstname' => 'Jane', 'lastname' => 'Doe', 'companyname' => '', 'email' => 'jane@example.com', 'language' => 'german'],
    'model' => $model,
];

$order = Support::buildOrder($params);
check($order['productSlug'] === 'minecraft' && $order['planSlug'] === 'm-4gb', 'order product + plan');
check($order['billingCycleSlug'] === 'quarterly', 'billing cycle matched from WHMCS');
check($order['regionSlug'] === 'ash', 'configurable option overrides region');
check($order['gameSlug'] === 'minecraft-java', 'game slug');
check($order['configuration'] === ['startMap' => 'world', 'version' => '1.21', 'serverName' => 'Jane SMP!'], 'configuration merged + server name');
check($order['requestImmediateStart'] === true, 'requestImmediateStart');
check(Support::externalServiceId($params) === 'w1:1001' && Support::externalCustomerId($params) === 'w1:42', 'external ids with prefix');
check(Support::idempotencyKey($params) === 'whmcs:w1:1001:1', 'idempotency key generation 1');
$model->serviceProperties->save([Support::FIELD_GENERATION => '3']);
check(Support::idempotencyKey($params) === 'whmcs:w1:1001:3', 'idempotency key follows generation');
check(Support::locale($params) === 'de' && Support::customerName($params) === 'Jane Doe', 'locale + customer name');

// Game variants: nothing without a choice, product setting, client choice, 1.0.0 style.
check(!isset($order['gameVariantSlug']), 'no variant by default');
$variantOrder = static fn (array $changes): array => Support::buildOrder(array_replace($params, $changes));
$o = $variantOrder(['configoption12' => 'paper']);
check($o['gameVariantSlug'] === 'paper' && $o['configuration'] === $order['configuration'], 'variant of the product settings');
check($variantOrder(['configoption12' => 'paper', 'configoptions' => ['Game Variant' => 'fabric']])['gameVariantSlug'] === 'fabric', 'configurable option overrides the product variant');
$o = $variantOrder(['configoption12' => 'paper', 'configoptions' => ['configuration.gameVariantSlug' => 'forge']]);
check(!isset($o['gameVariantSlug']) && $o['configuration']['gameVariantSlug'] === 'forge', 'configuration.gameVariantSlug works as in 1.0.0');
check(!isset($variantOrder(['configoption12' => 'paper', 'configoptions' => ['game' => 'rust']])['gameVariantSlug']), 'product variant is not sent for another game');
check(!isset($variantOrder(['configoption1' => 'teamspeak', 'configoption12' => 'paper'])['gameVariantSlug']), 'no variant for other product types');

// Resume is an admin action and off by default as automation.
check(in_array('resumeService', zapxreseller_AdminCustomButtonArray(), true) && !in_array('resumeService', zapxreseller_ClientAreaCustomButtonArray(), true), 'resume button is admin only');
check(Support::optionEnabled($params, Support::OPT_RESUME_ON_UNSUSPEND, false) === false, 'automatic resume is off by default');
$fingerprint = Support::resumeFingerprint(['type' => 'gameserver', 'id' => 'gs_9'], ['state' => 'resumable', 'priceCents' => 999, 'currency' => 'eur']);
check(Support::resumeConfirmation($params, $fingerprint) === 'none', 'resume needs a confirmation');
$model->serviceProperties->save([Support::FIELD_RESUME_CONFIRMATION => $fingerprint . '|' . (time() - 60)]);
check(Support::resumeConfirmation($params, $fingerprint) === 'confirmed' && Support::resumeConfirmation($params, str_replace('999', '1099', $fingerprint)) === 'none', 'confirmation counts for the price that was shown');
$model->serviceProperties->save([Support::FIELD_RESUME_CONFIRMATION => $fingerprint . '|' . (time() - Support::RESUME_CONFIRMATION_TTL - 1)]);
check(Support::resumeConfirmation($params, $fingerprint) === 'none', 'confirmation expires');

$model->billingcycle = 'Biennially';
try {
    Support::buildOrder($params);
    check(false, 'unsupported billing cycle rejected');
} catch (RuntimeException $e) {
    check(true, 'unsupported billing cycle rejected');
}

$model->serviceProperties->save([Support::FIELD_SERVICE => 'gameserver:gs_9']);
check(Support::linkedService($params) === ['gameserver', 'gs_9'], 'linked service parsed');
check(zapxreseller_CreateAccount($params) === 'success', 'CreateAccount is a no-op for a linked service');

// --- "Resume ZapX Service" and unsuspend against a fake API ---------------------------------------------------
/** Minimal ZapX: one gameserver `gs_9`. `$api->mode`: active, cancelled (term still runs), ended, 3ds. */
$api = new class {
    public string $mode = 'ended';

    public int $price = 999;

    /** @var string[] */
    public array $calls = [];

    /** @var array<string, mixed> */
    public array $assignment = ['serviceType' => 'gameserver', 'serviceId' => 'gs_9', 'customerId' => 'cust_1', 'externalServiceId' => 'w1:1001:terminated:1700000000'];

    public function __invoke(string $method, string $url, array $headers, ?string $body): array
    {
        $path = (string) preg_replace('#^.*/api/v1#', '', (string) parse_url($url, PHP_URL_PATH));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $input = (array) json_decode((string) $body, true);
        $this->calls[] = $method . ' ' . $path;
        $ended = in_array($this->mode, ['ended', '3ds'], true);
        switch ($method . ' ' . $path) {
            case 'GET /reseller/assignments':
                $match = !isset($query['externalServiceId']) || $query['externalServiceId'] === $this->assignment['externalServiceId'];
                return $this->ok(['assignments' => $match ? [$this->assignment] : []]);
            case 'PUT /reseller/assignments/gameserver/gs_9':
                $this->assignment = $input + $this->assignment;
                return $this->ok($this->assignment);
            case 'GET /reseller/assignments/gameserver/gs_9':
                return $this->ok($this->assignment);
            case 'PUT /reseller/assignments/gameserver/gs_9/suspension':
                $this->assignment['suspended'] = $input['suspended'];
                return $this->ok($this->assignment);
            case 'GET /gameservers/gs_9/billing/resume':
                if ($this->mode === 'unpaid') {
                    return $this->ok(['resume' => ['available' => false, 'code' => 'resume_unpaid_invoice', 'reason' => 'The ended subscription still has an unpaid invoice.']]);
                }
                return $this->ok(['resume' => $ended
                    ? ['available' => true, 'priceCents' => $this->price, 'currency' => 'eur', 'billingInterval' => 'day', 'billingIntervalCount' => 90, 'dataDeletesAt' => '2027-01-06T10:00:00Z', 'payment' => ['creditAppliedCents' => 0, 'chargeCents' => $this->price, 'payable' => true]]
                    : ['available' => false, 'code' => 'service_not_ended', 'reason' => 'not ended']]);
            case 'POST /gameservers/gs_9/billing/resume':
                if ($this->mode === '3ds') {
                    return $this->ok(['resume' => ['status' => 'payment_required', 'requiresAction' => true, 'paymentUrl' => 'https://pay.example/i/1']]);
                }
                $this->mode = 'active';
                return $this->ok(['resume' => ['status' => 'activated']]);
            case 'POST /gameservers/gs_9/billing/revoke-cancellation':
                $this->mode = 'active';
                return $this->ok(['billing' => []]);
            case 'GET /gameservers/gs_9/billing':
                return $this->ok(['billing' => ['subscription' => $ended ? null : ['status' => 'active'], 'cancellation' => ['pending' => $this->mode === 'cancelled', 'effectiveAt' => '2027-01-14T00:00:00Z']]]);
        }

        return $this->ok([]);
    }

    private function ok(array $data): array
    {
        return ['status' => 200, 'headers' => [], 'body' => (string) json_encode(['success' => true, 'data' => $data])];
    }

    public function charges(): int
    {
        return count(array_keys($this->calls, 'POST /gameservers/gs_9/billing/resume', true));
    }
};
Support::$transport = $api;
$model->billingcycle = 'Quarterly';
$model->serviceProperties->values = [Support::FIELD_CUSTOMER_ID => 'cust_1'];
$terminated = array_replace($params, ['status' => 'Terminated']);

$tab = zapxreseller_AdminServicesTabFields($terminated);
check(strpos($tab['ZapX Resume'] ?? '', '9.99 EUR') !== false && $api->charges() === 0, 'admin tab shows the resume price of a terminated service');
// Moves the stored confirmation into the past, as if the admin had read the price first.
$read = static function () use ($model): void {
    $stored = explode('|', $model->serviceProperties->get(Support::FIELD_RESUME_CONFIRMATION));
    $stored[count($stored) - 1] = (string) (time() - 30);
    $model->serviceProperties->save([Support::FIELD_RESUME_CONFIRMATION => implode('|', $stored)]);
};
$first = zapxreseller_resumeService($terminated);
check(strpos($first, 'Not done yet') === 0 && strpos($first, '9.99 EUR') !== false && $api->charges() === 0, 'first click shows the price and charges nothing');
check(strpos(zapxreseller_resumeService($terminated), 'Not done yet') === 0 && $api->charges() === 0, 'a double click is no confirmation');
$read();
$api->price = 1099;
$changed = zapxreseller_resumeService($terminated);
check(strpos($changed, '10.99 EUR') !== false && $api->charges() === 0, 'changed price has to be confirmed again');
$api->mode = '3ds';
$read();
$open = zapxreseller_resumeService($terminated);
check(strpos($open, 'https://pay.example/i/1') !== false && Support::linkedService($params) === null && $api->charges() === 1, 'open payment: link for the admin, service not linked');
$api->mode = 'ended';
check(strpos(zapxreseller_resumeService($terminated), 'Not done yet') === 0 && $api->charges() === 1, 'every attempt needs its own confirmation');
$read();
check(zapxreseller_resumeService($terminated) === 'success' && $api->charges() === 2 && Support::linkedService($params) === ['gameserver', 'gs_9'] && $api->assignment['externalServiceId'] === 'w1:1001', 'second click resumes and links the service');
check(strpos(zapxreseller_resumeService($terminated), 'nothing to resume') !== false && $api->charges() === 2, 'running service is not charged');

$suspended = array_replace($params, ['status' => 'Suspended']);
$api->mode = 'ended';
$api->calls = [];
$message = zapxreseller_UnsuspendAccount($suspended);
check(strpos($message, 'has ended') !== false && strpos($message, 'Resume ZapX Service') !== false && $api->charges() === 0, 'unsuspend never starts a new term by default');
check(zapxreseller_UnsuspendAccount(['configoption13' => 'on'] + $suspended) === 'success' && $api->charges() === 1, 'unsuspend resumes with the option switched on');
check(zapxreseller_UnsuspendAccount(['configoption13' => 'on'] + $suspended) === 'success' && $api->charges() === 1, 'unsuspend of a running service charges nothing');
$api->mode = 'ended';
$model->billingcycle = 'Monthly';
check(strpos(zapxreseller_UnsuspendAccount(['configoption13' => 'on'] + $suspended), '90 days') !== false && $api->charges() === 1, 'automatic resume refuses another term length');

$api->mode = 'unpaid';
check(strpos(zapxreseller_UnsuspendAccount(['configoption13' => 'on'] + $suspended), 'unpaid invoice') !== false && $api->charges() === 1, 'unsuspend reports an ended term that cannot be resumed');
$api->mode = 'active';
$api->assignment['suspended'] = true;
check(zapxreseller_resumeService($params) === 'success' && $api->assignment['suspended'] === false && $api->charges() === 1, 'paid in the meantime: resume again only lifts the flag');
check(strpos(zapxreseller_resumeService($params), 'nothing to resume') !== false, 'nothing left to do');

$api->mode = 'cancelled';
$api->calls = [];
check(strpos(zapxreseller_resumeService($params), 'costs nothing now') !== false, 'pending cancellation is explained first');
$read();
check(zapxreseller_resumeService($params) === 'success' && in_array('POST /gameservers/gs_9/billing/revoke-cancellation', $api->calls, true) && $api->charges() === 0, 'pending cancellation is taken back');

$api->mode = 'ended';
$area = json_encode(zapxreseller_ClientArea($params)['templateVariables']);
check(stripos((string) $area, 'resume') === false && strpos((string) $area, '9.99') === false && strpos((string) $area, 'pay.example') === false, 'client area shows neither price nor payment link');

echo $failures === 0 ? "\nall checks passed\n" : "\n$failures failed\n";
exit($failures > 0 ? 1 : 0);
