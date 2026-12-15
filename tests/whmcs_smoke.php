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
check(count($options) === Support::OPT_WAIT_SECONDS, 'ConfigOptions count matches OPT_WAIT_SECONDS');
check($options[Support::OPT_PLAN_SLUG - 1] === 'Plan Slug' && $options[Support::OPT_CONFIGURATION_JSON - 1] === 'Configuration JSON', 'OPT_* indexes');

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

echo $failures === 0 ? "\nall checks passed\n" : "\n$failures failed\n";
exit($failures > 0 ? 1 : 0);
