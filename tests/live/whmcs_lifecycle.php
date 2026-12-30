<?php

declare(strict_types=1);

/*
 * Live lifecycle test of the WHMCS module against a real ZapX API, without a WHMCS installation: the module
 * functions run with WHMCS-like params and a fake service model (custom fields in memory).
 *
 * PLACES A REAL ORDER on the reseller account of the token. Use a test account, the smallest plan, and let the
 * script terminate (cancel at term end) at the end.
 *
 *   ZAPX_API_TOKEN=... [ZAPX_BASE_URL=https://zap-hosting.com/api/v1] \
 *   ZAPX_E2E_ORDER='{"type":"teamspeak","productSlug":"...","planSlug":"...","regionSlug":"...","changePlanSlug":"..."}' \
 *   php tests/live/whmcs_lifecycle.php
 *
 * Optional: ZAPX_E2E_SKIP_TERMINATE=1 keeps the service, ZAPX_E2E_SERVICE_ID reuses a WHMCS service id.
 */

define('WHMCS', true);
define('WHMCS_VERSION', 'live-test');

function logModuleCall($module, $action, $request, $response, $processed = '', $replace = [])
{
    $line = is_string($response) ? $response : json_encode($response);
    foreach ((array) $replace as $secret) {
        if ($secret !== '') {
            $line = str_replace($secret, '***', $line);
        }
    }
    if (getenv('ZAPX_E2E_VERBOSE')) {
        fwrite(STDERR, "  [log] $action " . substr(preg_replace('/\s+/', ' ', (string) $line), 0, 300) . "\n");
    }
}

final class LiveProperties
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

final class LiveService
{
    public LiveProperties $serviceProperties;

    public string $billingcycle = 'Monthly';

    public function __construct()
    {
        $this->serviceProperties = new LiveProperties();
    }
}

require __DIR__ . '/../../whmcs/modules/servers/zapxreseller/zapxreseller.php';

use ZapXResellerWhmcs\Support;

$token = getenv('ZAPX_API_TOKEN') ?: '';
if ($token === '' && getenv('ZAPX_API_TOKEN_FILE')) {
    $token = trim((string) file_get_contents((string) getenv('ZAPX_API_TOKEN_FILE')));
}
$spec = json_decode((string) getenv('ZAPX_E2E_ORDER'), true);
if ($token === '' || !is_array($spec)) {
    fwrite(STDERR, "set ZAPX_API_TOKEN (or ZAPX_API_TOKEN_FILE) and ZAPX_E2E_ORDER\n");
    exit(2);
}

$failures = 0;
function step(string $label, $result, bool $ok): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . ($result !== null ? ' -> ' . (is_string($result) ? $result : json_encode($result, JSON_UNESCAPED_SLASHES)) : '') . "\n";
    if (!$ok) {
        $failures++;
    }
}

$serviceId = (int) (getenv('ZAPX_E2E_SERVICE_ID') ?: (time() % 100000000));
$model = new LiveService();
$params = [
    'serviceid' => $serviceId,
    'userid' => 7001,
    'domain' => 'e2e-' . $spec['type'] . '-' . $serviceId,
    'status' => 'Active',
    'serverhostname' => getenv('ZAPX_BASE_URL') ?: '',
    'serverusername' => getenv('ZAPX_E2E_PREFIX') ?: 'e2e-whmcs:',
    'serverpassword' => $token,
    'serveraccesshash' => '',
    'configoption1' => $spec['type'],
    'configoption2' => $spec['productSlug'],
    'configoption3' => $spec['planSlug'] ?? '',
    'configoption4' => 'match',
    'configoption5' => $spec['regionSlug'] ?? '',
    'configoption6' => $spec['gameSlug'] ?? '',
    'configoption7' => isset($spec['configuration']) ? json_encode($spec['configuration']) : '',
    'configoption9' => 'on',
    'configoption10' => 'on',
    'configoption11' => '20',
    'configoption12' => $spec['gameVariantSlug'] ?? '',
    'configoptions' => [],
    'customfields' => [],
    'clientsdetails' => ['firstname' => 'Erika', 'lastname' => 'Endkunde', 'companyname' => '', 'email' => 'zapx-e2e+whmcs-client@zap-hosting.com', 'language' => 'german'],
    'model' => $model,
];
$client = Support::client($params);
echo "WHMCS service #$serviceId, externalServiceId " . Support::externalServiceId($params) . "\n";

$test = zapxreseller_TestConnection($params);
step('TestConnection', $test, $test['success'] === true);

$started = microtime(true);
$create = zapxreseller_CreateAccount($params);
step('CreateAccount', $create, $create === 'success');
echo '     properties: ' . json_encode($model->serviceProperties->values) . ' (' . round(microtime(true) - $started, 1) . " s)\n";
$again = zapxreseller_CreateAccount($params);
step('CreateAccount again (no second order)', $again, $again === 'success');

$deadline = time() + (int) (getenv('ZAPX_E2E_WAIT') ?: 900);
while (Support::linkedService($params) === null && time() < $deadline) {
    sleep(15);
    $r = zapxreseller_resolveOrder($params);
    if ($r !== 'success' && stripos($r, 'still provisioning') === false) {
        step('resolveOrder', $r, false);
        break;
    }
}
$linked = Support::linkedService($params);
step('service linked', $linked, $linked !== null);
if ($linked === null) {
    exit(1);
}
[$type, $id] = $linked;
echo '     linked after ' . round(microtime(true) - $started) . " s\n";

$assignment = $client->getAssignment($type, $id);
step('assignment: end customer + externalServiceId', [$assignment['customerId'], $assignment['externalServiceId']],
    $assignment['customerId'] === $model->serviceProperties->get(Support::FIELD_CUSTOMER_ID) && $assignment['externalServiceId'] === Support::externalServiceId($params));

$tab = zapxreseller_AdminServicesTabFields($params);
step('AdminServicesTabFields', $tab, !isset($tab['ZapX Error']));
$area = zapxreseller_ClientArea($params);
step('ClientArea', $area['templateVariables'], $area['templateVariables']['zapxState'] === 'linked' && $area['templateVariables']['zapxPanel'] === true);

foreach (['restart', 'stop', 'start'] as $action) {
    $r = ('zapxreseller_' . $action)($params);
    step("power $action", $r, $r === 'success');
    sleep(20);
}

$sso = zapxreseller_ServiceSingleSignOn($params);
step('ServiceSingleSignOn', isset($sso['redirectTo']) ? preg_replace('/token=[^&]+/', 'token=***', $sso['redirectTo']) : $sso, ($sso['success'] ?? false) === true);
if (($sso['success'] ?? false) === true && getenv('ZAPX_E2E_SSO_FILE')) {
    file_put_contents((string) getenv('ZAPX_E2E_SSO_FILE'), $sso['redirectTo']);
}

$r = zapxreseller_SuspendAccount($params + ['suspendreason' => 'E2E overdue']);
$assignment = $client->getAssignment($type, $id);
step('SuspendAccount', [$r, $assignment['suspended'], $assignment['suspendedReason']], $r === 'success' && $assignment['suspended'] === true);
$blocked = zapxreseller_ServiceSingleSignOn($params);
echo '     sign-on while suspended: ' . preg_replace('/token=[^&"]+/', 'token=***', (string) json_encode($blocked)) . "\n";
$r = zapxreseller_UnsuspendAccount($params);
$assignment = $client->getAssignment($type, $id);
step('UnsuspendAccount', [$r, $assignment['suspended']], $r === 'success' && $assignment['suspended'] === false);

if (!empty($spec['changePlanSlug'])) {
    sleep(20);
    $changed = $params;
    $changed['configoption3'] = $spec['changePlanSlug'];
    $r = zapxreseller_ChangePackage($changed);
    step('ChangePackage -> ' . $spec['changePlanSlug'], $r, $r === 'success');
}

if (!getenv('ZAPX_E2E_SKIP_TERMINATE')) {
    sleep(10);
    $r = zapxreseller_TerminateAccount($params);
    step('TerminateAccount', $r, $r === 'success');
    $billing = $client->getBilling($type, $id);
    $billing = $billing['billing'] ?? $billing;
    $assignment = $client->getAssignment($type, $id);
    step('cancelled at term end, unlinked', [$billing['cancellation'] ?? null, $assignment['externalServiceId'], $model->serviceProperties->values],
        !empty($billing['cancellation']['pending']) && strpos((string) $assignment['externalServiceId'], ':terminated:') !== false && Support::linkedService($params) === null);

    // Bring it back while the paid term still runs (free: takes the cancellation back), then terminate it for good.
    $terminated = array_replace($params, ['status' => 'Terminated']);
    $r = zapxreseller_resumeService($terminated);
    step('Resume, first click', $r, strpos($r, 'Not done yet') === 0 && Support::linkedService($params) === null);
    sleep(Support::RESUME_CONFIRMATION_MIN_AGE + 1);
    $r = zapxreseller_resumeService($terminated);
    $billing = $client->getBilling($type, $id);
    $billing = $billing['billing'] ?? $billing;
    step('Resume, second click', [$r, Support::linkedService($params)], $r === 'success' && Support::linkedService($params) === [$type, $id] && empty($billing['cancellation']['pending']));
    $r = zapxreseller_TerminateAccount($params);
    step('TerminateAccount again', $r, $r === 'success');
}

echo "\nservice $type $id, " . ($failures === 0 ? 'all steps passed' : "$failures failed") . "\n";
exit($failures > 0 ? 1 : 0);
