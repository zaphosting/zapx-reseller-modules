<?php

declare(strict_types=1);

/*
 * Offline tests for the SDK (no network, no PHPUnit): `php sdk/php/tests/run.php`.
 * A fake transport answers from a queue and records every request.
 */

require __DIR__ . '/../autoload.php';

use ZapX\Reseller\ApiException;
use ZapX\Reseller\Client;
use ZapX\Reseller\Provisioner;
use ZapX\Reseller\ProvisioningException;
use ZapX\Reseller\Reactivator;
use ZapX\Reseller\WebhookSignatureException;
use ZapX\Reseller\WebhookVerifier;

final class FakeTransport
{
    /** @var array<int, array{0: string, 1: string, 2: array{status:int, headers:array<string,string>, body:string}}> */
    public array $routes = [];

    /** @var array<int, array{method: string, url: string, headers: array<string,string>, body: ?string}> */
    public array $requests = [];

    /** @param array<string, mixed>|null $data */
    public function on(string $method, string $pathRegex, int $status, ?array $data, array $headers = [], ?string $code = null): self
    {
        $body = $status < 300
            ? json_encode(['success' => true, 'data' => $data])
            : json_encode(['success' => false, 'error' => 'error ' . $status, 'code' => $code]);
        $this->routes[] = [$method, $pathRegex, ['status' => $status, 'headers' => $headers, 'body' => (string) $body]];

        return $this;
    }

    public function __invoke(string $method, string $url, array $headers, ?string $body): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $path = (string) parse_url($url, PHP_URL_PATH);
        foreach ($this->routes as $i => [$m, $regex, $response]) {
            if ($m === $method && preg_match($regex, $path)) {
                unset($this->routes[$i]); // each queued answer is used once
                return $response;
            }
        }

        return ['status' => 599, 'headers' => [], 'body' => json_encode(['success' => false, 'error' => 'no fake route for ' . $method . ' ' . $path])];
    }
}

$failures = 0;
$count = 0;
function check(bool $condition, string $label): void
{
    global $failures, $count;
    $count++;
    if ($condition) {
        echo "ok   $label\n";
    } else {
        $failures++;
        echo "FAIL $label\n";
    }
}

function client(FakeTransport $t): Client
{
    return new Client('zapx_test_token', 'https://example.test/api/v1', [
        'transport' => $t,
        'sleeper' => static function (int $s): void {
        },
    ]);
}

// --- base URL -----------------------------------------------------------------
check(Client::normalizeBaseUrl('zap-hosting.com') === 'https://zap-hosting.com/api/v1', 'normalizeBaseUrl host');
check(Client::normalizeBaseUrl('https://staging.example.com/api/v1/') === 'https://staging.example.com/api/v1', 'normalizeBaseUrl full');
check(Client::normalizeBaseUrl('') === Client::DEFAULT_BASE_URL, 'normalizeBaseUrl default');
check(Client::sanitizeIdempotencyKey('whmcs 12/3') === 'whmcs-12-3', 'sanitizeIdempotencyKey');

// --- envelope, auth header, 429 retry ------------------------------------------
$t = new FakeTransport();
$t->on('GET', '#/reseller$#', 429, null, ['Retry-After' => '1'], 'api_rate_limited')
  ->on('GET', '#/reseller$#', 200, ['active' => true]);
$overview = client($t)->getResellerOverview();
check(($overview['active'] ?? null) === true, '429 retried, data unwrapped');
check(count($t->requests) === 2, 'exactly one retry');
check(($t->requests[0]['headers']['Authorization'] ?? '') === 'Bearer zapx_test_token', 'bearer header');

// --- business 429 (ramp limit) is not retried ----------------------------------
$t = new FakeTransport();
$t->on('POST', '#/orders$#', 429, null, ['Retry-After' => '7200'], 'reseller_ramp_daily_services');
try {
    client($t)->createOrder(['productSlug' => 'x'], 'k:1');
    check(false, 'ramp 429 thrown');
} catch (ApiException $e) {
    check($e->getErrorCode() === 'reseller_ramp_daily_services' && count($t->requests) === 1 && $e->getRetryAfter() === 7200, 'ramp 429 not retried, Retry-After exposed');
}

// --- error mapping --------------------------------------------------------------
$t = new FakeTransport();
$t->on('GET', '#/reseller/customers/c1$#', 404, null, [], 'reseller_customer_not_found');
try {
    client($t)->getCustomer('c1');
    check(false, 'error thrown');
} catch (ApiException $e) {
    check($e->getStatus() === 404 && $e->getErrorCode() === 'reseller_customer_not_found', 'ApiException status + code');
}

// --- POST is not retried on 503 without idempotency key -------------------------
$t = new FakeTransport();
$t->on('POST', '#/reseller/customers$#', 503, null);
try {
    client($t)->createCustomer(['name' => 'x']);
} catch (ApiException $e) {
}
check(count($t->requests) === 1, 'POST without Idempotency-Key not retried on 503');

// --- ensureCustomer: create, then 409 race --------------------------------------
$t = new FakeTransport();
$t->on('GET', '#/reseller/customers$#', 200, ['customers' => [], 'nextCursor' => null])
  ->on('POST', '#/reseller/customers$#', 409, null, [], 'reseller_external_id_taken')
  ->on('GET', '#/reseller/customers$#', 200, ['customers' => [['id' => 'cust_1', 'name' => 'Jane Doe', 'email' => 'jane@example.com']], 'nextCursor' => null]);
$customer = client($t)->ensureCustomer('42', 'Jane Doe', 'Jane@Example.com');
check($customer['id'] === 'cust_1', 'ensureCustomer resolves 409 race');
check(strpos($t->requests[0]['url'], 'externalId=42') !== false, 'lookup by externalId');

// --- provision happy path ------------------------------------------------------
$t = new FakeTransport();
$t->on('GET', '#/reseller/assignments$#', 200, ['assignments' => []])
  ->on('GET', '#/reseller/customers$#', 200, ['customers' => [['id' => 'cust_1', 'name' => 'Jane Doe', 'email' => null]], 'nextCursor' => null])
  ->on('POST', '#/orders$#', 200, ['order' => ['orderId' => 'ord_1', 'status' => 'active', 'flow' => 'direct']])
  ->on('GET', '#/reseller/orders/ord_1$#', 200, ['orderId' => 'ord_1', 'status' => 'pending', 'service' => null])
  ->on('GET', '#/reseller/orders/ord_1$#', 200, ['orderId' => 'ord_1', 'status' => 'resolved', 'service' => ['type' => 'gameserver', 'id' => 'gs_9']])
  ->on('PUT', '#/reseller/assignments/gameserver/gs_9$#', 200, ['serviceType' => 'gameserver', 'serviceId' => 'gs_9']);
$p = new Provisioner(client($t), ['sleeper' => static function (int $s): void {
}, 'pollIntervalSeconds' => 1]);
$result = $p->provision([
    'externalCustomerId' => '42',
    'customerName' => 'Jane Doe',
    'externalServiceId' => '1001',
    'idempotencyKey' => 'whmcs:1001:1',
    'order' => ['productSlug' => 'minecraft', 'planSlug' => 'm-4gb', 'billingCycleSlug' => 'monthly'],
    'waitSeconds' => 10,
]);
check($result['state'] === 'resolved' && $result['serviceId'] === 'gs_9', 'provision resolves after polling');
$orderRequest = null;
foreach ($t->requests as $r) {
    if ($r['method'] === 'POST' && substr((string) parse_url($r['url'], PHP_URL_PATH), -7) === '/orders') {
        $orderRequest = $r;
    }
}
$orderBody = json_decode((string) ($orderRequest['body'] ?? '{}'), true);
check(($orderRequest['headers']['Idempotency-Key'] ?? null) === 'whmcs:1001:1', 'Idempotency-Key sent');
check(($orderBody['reseller']['customerId'] ?? null) === 'cust_1' && ($orderBody['reseller']['externalServiceId'] ?? null) === '1001', 'reseller block sent');

// --- provision adopts existing assignment ---------------------------------------
$t = new FakeTransport();
$t->on('GET', '#/reseller/assignments$#', 200, ['assignments' => [['serviceType' => 'vserver', 'serviceId' => 'vs_1', 'customerId' => 'cust_1', 'externalServiceId' => '1002']]])
  ->on('GET', '#/reseller/customers$#', 200, ['customers' => [['id' => 'cust_1', 'name' => 'Jane Doe', 'email' => null]], 'nextCursor' => null]);
$result = (new Provisioner(client($t)))->provision([
    'externalCustomerId' => '42', 'customerName' => 'Jane Doe', 'externalServiceId' => '1002',
    'idempotencyKey' => 'whmcs:1002:1', 'order' => [],
]);
check($result['adopted'] === true && $result['serviceId'] === 'vs_1', 'provision adopts existing assignment');

// --- provision: requires_action -> payment_required, order kept ------------------
$t = new FakeTransport();
$t->on('GET', '#/reseller/assignments$#', 200, ['assignments' => []])
  ->on('GET', '#/reseller/customers$#', 200, ['customers' => [['id' => 'cust_1', 'name' => 'Jane Doe', 'email' => null]], 'nextCursor' => null])
  ->on('POST', '#/orders$#', 200, ['order' => ['orderId' => 'ord_2', 'status' => 'requires_action']]);
$result = (new Provisioner(client($t)))->provision([
    'externalCustomerId' => '42', 'customerName' => 'Jane Doe', 'externalServiceId' => '1003',
    'idempotencyKey' => 'whmcs:1003:1', 'order' => [],
]);
check($result['state'] === 'payment_required' && $result['orderId'] === 'ord_2' && strpos((string) $result['message'], '3-D Secure') !== false, 'requires_action -> payment_required, order id kept');

// --- resolve: pending + unpaid order -> payment_required (only with checkPayment) ---
$t = new FakeTransport();
$t->on('GET', '#/reseller/orders/ord_4$#', 200, ['orderId' => 'ord_4', 'status' => 'pending', 'service' => null])
  ->on('GET', '#/orders/ord_4$#', 200, ['order' => ['id' => 'ord_4', 'status' => 'incomplete', 'items' => []]]);
$res = (new Provisioner(client($t)))->resolve('ord_4', 'cust_1', '1005', true);
check($res['state'] === 'payment_required' && count($t->requests) === 2, 'resolve reports unpaid order');

// --- resolve: failed with reason ---------------------------------------------------
$t = new FakeTransport();
$t->on('GET', '#/reseller/orders/ord_5$#', 200, ['orderId' => 'ord_5', 'status' => 'failed', 'service' => null, 'failureReason' => 'order_expired']);
$res = (new Provisioner(client($t)))->resolve('ord_5', 'cust_1', '1006');
check($res['state'] === 'failed' && strpos((string) $res['failureReason'], 'order_expired') !== false, 'resolve failed with readable reason');
$t = new FakeTransport();
$t->on('GET', '#/reseller/orders/ord_6$#', 200, ['orderId' => 'ord_6', 'status' => 'failed', 'service' => ['type' => 'gameserver', 'id' => 'gs_7'], 'failureReason' => 'reseller_external_service_id_taken']);
$res = (new Provisioner(client($t)))->resolve('ord_6', 'cust_1', '1007');
check($res['state'] === 'failed' && strpos((string) $res['failureReason'], 'gameserver gs_7') !== false, 'failed order names the unlinked service');

// --- resolve: resolved -> assignment confirmed ---------------------------------------
$t = new FakeTransport();
$t->on('GET', '#/reseller/orders/ord_3$#', 200, ['orderId' => 'ord_3', 'status' => 'resolved', 'service' => ['type' => 'teamspeak', 'id' => 'ts_1']])
  ->on('PUT', '#/reseller/assignments/teamspeak/ts_1$#', 200, []);
$res = (new Provisioner(client($t)))->resolve('ord_3', 'cust_1', '1004');
check($res['state'] === 'resolved' && $res['serviceId'] === 'ts_1' && count($t->requests) === 2, 'resolve links resolved order');

// --- suspend = flag + stop (409 on stop ignored) ----------------------------------
$t = new FakeTransport();
$t->on('PUT', '#/suspension$#', 200, [])
  ->on('POST', '#/gameservers/gs_9/stop$#', 409, null, [], 'power_conflict');
(new Provisioner(client($t)))->suspend('gameserver', 'gs_9', 'unpaid');
$suspendBody = json_decode((string) $t->requests[0]['body'], true);
check($suspendBody === ['suspended' => true, 'reason' => 'unpaid'], 'suspension body');
check(count($t->requests) === 2, 'suspend stops server, 409 ignored');

// --- plan change: plan slug accepted by the preview -------------------------------
$t = new FakeTransport();
$t->on('POST', '#/vservers/vs_1/plan-change-preview$#', 200, ['allowed' => true, 'blockingReasons' => []])
  ->on('POST', '#/vservers/vs_1/plan-changes$#', 200, ['planChange' => ['changeId' => 'pc_1', 'status' => 'applied']]);
$pc = (new Provisioner(client($t)))->changePlan('vserver', 'vs_1', 'vps-8gb', 'quarterly');
$pcBody = json_decode((string) $t->requests[1]['body'], true);
check(count($t->requests) === 2, 'accepted plan slug needs no options lookup');
check(($pcBody['target']['targetPackageKey'] ?? null) === 'vps-8gb' && ($pcBody['target']['targetBillingIntervalCount'] ?? null) === 90, 'plan change body');
check($pc['changeId'] === 'pc_1', 'plan change result unwrapped');

// --- plan change: slug refused, name based key accepted ------------------------------
$t = new FakeTransport();
$t->on('POST', '#/plan-change-preview$#', 400, null, [], 'operation_failed')
  ->on('GET', '#/teamspeak-servers/ts_1/plan-change-options$#', 200, ['options' => ['packageTargets' => [['key' => 'middle', 'label' => 'Middle']]]])
  ->on('GET', '#/products/teamspeak/plans$#', 200, ['catalog' => ['plans' => [['planSlug' => 'ts-30', 'name' => 'Middle']]]])
  ->on('POST', '#/plan-change-preview$#', 200, ['allowed' => true])
  ->on('POST', '#/teamspeak-servers/ts_1/plan-changes$#', 200, ['planChange' => ['changeId' => 'pc_2']]);
(new Provisioner(client($t)))->changePlan('teamspeak', 'ts_1', 'ts-30', null, false, 'teamspeak');
$pcBody = json_decode((string) end($t->requests)['body'], true);
check(($pcBody['target']['targetPackageKey'] ?? null) === 'middle' && !isset($pcBody['requestImmediateStart']), 'plan change falls back to the option key');

// --- cancel without rating, login url ----------------------------------------------
$t = new FakeTransport();
$t->on('POST', '#/gameservers/gs_9/billing/cancel$#', 200, ['billing' => ['cancellation' => ['pending' => true, 'effectiveAt' => '2027-01-14T00:00:00.000Z']]])
  ->on('POST', '#/gameservers/gs_9/stop$#', 200, [])
  ->on('PUT', '#/suspension$#', 200, [])
  ->on('PUT', '#/reseller/assignments/gameserver/gs_9$#', 200, [])
  ->on('POST', '#/reseller/customers/cust_1/login-url$#', 201, ['url' => 'https://acme.lanepanel.com/api/reseller-tenant/login-link?token=x', 'expiresAt' => '2026-12-14T12:05:00Z']);
$term = (new Provisioner(client($t)))->terminate('gameserver', 'gs_9', '1001');
check($term['endsAt'] === '2027-01-14T00:00:00.000Z' && json_decode((string) $t->requests[0]['body'], true) === ['confirm' => true], 'cancel sends confirm only, end date read');
$link = client($t)->createCustomerLoginUrl('cust_1', ZapX\Reseller\ServiceTypes::panelPath('gameserver', 'gs_9'), 'de');
check(strpos($link['url'], 'login-link') !== false && json_decode((string) end($t->requests)['body'], true) === ['redirectPath' => '/gameservers/gs_9', 'locale' => 'de'], 'login url with deep link');
check(ZapX\Reseller\ServiceTypes::panelPath('dedicated', 'd1') === null && ZapX\Reseller\ServiceTypes::panelPath('teamspeak', 't1') === '/teamspeak/t1', 'panel paths');

// --- webhook verifier -----------------------------------------------------------
$secret = 'zapx_whsec_test';
$body = '{"id":"evt_1","type":"service.ready","service":{"type":"gameserver","id":"gs_9"},"data":{}}';
$header = WebhookVerifier::sign($secret, $body, 1700000000);
$v = new WebhookVerifier($secret);
check($v->isValid($body, $header, 1700000100), 'webhook valid signature');
check(!$v->isValid($body . ' ', $header, 1700000100), 'webhook body tampered');
check(!$v->isValid($body, $header, 1700001000), 'webhook replay outside tolerance');
check(!$v->isValid($body, null, 1700000100), 'webhook missing header');
try {
    $v->parse($body, 't=1700000000,v1=deadbeef', 1700000000);
    check(false, 'parse throws on mismatch');
} catch (WebhookSignatureException $e) {
    check(true, 'parse throws on mismatch');
}
check(Provisioner::billingCycleSlug('Semi-Annually') === 'semi-annual' && Provisioner::billingCycleSlug('Biennially') === null, 'billing cycle mapping');

// --- service summary (white-label address filter) -------------------------------------
$sum = ZapX\Reseller\ServiceSummary::fromDetail('gameserver', ['name' => 'MC', 'status' => 'running', 'game' => 'minecraft', 'slots' => 20, 'regionDisplayName' => 'Frankfurt', 'primaryEndpoint' => ['address' => '1.2.3.4', 'port' => 25565]]);
check($sum['address'] === '1.2.3.4:25565' && $sum['tone'] === 'ok' && $sum['details']['Game'] === 'Minecraft' && $sum['details']['Location'] === 'Frankfurt', 'summary gameserver');
$sum = ZapX\Reseller\ServiceSummary::fromDetail('discord_bot', ['name' => 'Bot', 'status' => 'stopped', 'primaryEndpoint' => ['address' => 'chill-indigo-1.zap.cloud', 'port' => 1], 'ramMb' => 1024, 'diskMb' => 10240]);
check($sum['address'] === null && $sum['tone'] === 'off' && $sum['details']['Resources'] === '1 GB RAM, 10 GB storage', 'summary hides provider host names');
$sum = ZapX\Reseller\ServiceSummary::fromDetail('teamspeak', ['name' => 'TS', 'status' => 'installing', 'port' => 9987, 'defaultDomain' => 'x.zap.cloud', 'customDomain' => 'ts.acme.example']);
check($sum['address'] === 'ts.acme.example:9987' && $sum['tone'] === 'busy', 'summary teamspeak custom domain');
$dnsCalls = [];
$dns = function (string $host, int $type) use (&$dnsCalls) {
    $dnsCalls[] = $host;
    $zone = [
        '_ts3._udp.clan.zap-ts3.com' => [['target' => 'node.zap-ts3.com', 'port' => 11202]],
        'node.zap-ts3.com' => [['ip' => '8.8.4.4']],
        '603.zap-ts3.com' => [['ip' => '8.8.8.8']],
        'clan.zap-ts3.com' => [['ip' => '127.0.0.1']],
        'wildcard.zap.cloud' => [['ip' => '127.0.0.1']],
    ];
    if ($host === '_ts3._udp.broken.zap-ts3.com') {
        throw new RuntimeException('dns_get_record(): A temporary server error occurred.');
    }

    return $zone[$host] ?? false;
};
$tsAddress = fn (string $host, ?int $port = 11202): ?string => ZapX\Reseller\ServiceSummary::fromDetail('teamspeak', ['status' => 'running', 'port' => $port, 'customDomain' => $host], $dns)['address'];
check($tsAddress('clan.zap-ts3.com') === '8.8.4.4:11202', 'summary teamspeak: provider host becomes ip:port through the SRV record');
check($tsAddress('clan.zap-ts3.com', null) === '8.8.4.4:11202', 'summary teamspeak: port of the SRV record when the API has none');
check($tsAddress('603.zap-ts3.com') === '8.8.8.8:11202', 'summary teamspeak: A record without SRV record');
check($tsAddress('603.zap-ts3.com', null) === null, 'summary teamspeak: no address without a port');
check($tsAddress('wildcard.zap.cloud') === null, 'summary teamspeak: loopback wildcard is not an address');
check($tsAddress('broken.zap-ts3.com') === null && $tsAddress('gone.zap-ts3.com') === null, 'summary teamspeak: failed lookup hides the host name');
$dnsCalls = [];
check($tsAddress('ts.acme.example') === 'ts.acme.example:11202' && $dnsCalls === [], 'summary teamspeak: own domain stays, no lookup');

// --- resume after the end of the term --------------------------------------------------
/** @param array<string, mixed> $extra */
function offer(array $extra = []): array
{
    return ['resume' => $extra + [
        'serviceType' => 'gameserver', 'serviceId' => 'gs_9', 'available' => true, 'code' => null, 'reason' => null,
        'priceCents' => 999, 'currency' => 'eur', 'billingInterval' => 'day', 'billingIntervalCount' => 30,
        'dataDeletesAt' => '2027-01-06T10:00:00.000Z', 'daysLeft' => 5,
        'payment' => ['creditAppliedCents' => 500, 'chargeCents' => 499, 'paymentMethodType' => 'card', 'payable' => true],
        'freeResume' => null, 'awaitingPayment' => null,
    ]];
}
$notEnded = ['resume' => ['serviceType' => 'gameserver', 'serviceId' => 'gs_9', 'available' => false, 'code' => 'service_not_ended', 'reason' => 'The service has not ended']];
function reactivator(FakeTransport $t): Reactivator
{
    return new Reactivator(client($t), ['sleeper' => static function (int $s): void {
    }]);
}
/** @return string[] */
function calls(FakeTransport $t): array
{
    return array_map(static fn (array $r): string => $r['method'] . ' ' . preg_replace('#^/api/v1#', '', (string) parse_url($r['url'], PHP_URL_PATH)), $t->requests);
}

$t = new FakeTransport();
$t->on('GET', '#/reseller/assignments$#', 200, ['assignments' => [
    ['serviceType' => 'gameserver', 'serviceId' => 'gs_other', 'externalServiceId' => '10010:terminated:1799999999'],
    ['serviceType' => 'gameserver', 'serviceId' => 'gs_old', 'externalServiceId' => '1001:terminated:1700000000'],
    ['serviceType' => 'gameserver', 'serviceId' => 'gs_9', 'externalServiceId' => '1001:terminated:1700000500'],
    ['serviceType' => 'gameserver', 'serviceId' => 'gs_live', 'externalServiceId' => null],
]]);
check(reactivator($t)->findTerminatedService('1001', 'cust_1') === ['gameserver', 'gs_9'], 'latest terminated service found, other ids ignored');
check(strpos($t->requests[0]['url'], 'customerId=cust_1') !== false, 'terminated lookup limited to the end customer');

$t = new FakeTransport();
$t->on('GET', '#/gameservers/gs_9/billing/resume$#', 200, offer());
$st = reactivator($t)->status('gameserver', 'gs_9');
check($st['state'] === 'resumable' && $st['priceCents'] === 999 && $st['termDays'] === 30 && $st['payable'] === true, 'status resumable');
check(strpos($st['message'], '9.99 EUR') !== false && strpos($st['message'], '5.00 EUR') !== false && strpos($st['message'], '2027-01-06') !== false, 'status names price, balance part and deadline');

$t = new FakeTransport();
$t->on('GET', '#/billing/resume$#', 200, offer(['priceCents' => 0, 'freeResume' => ['availableUntil' => '2026-12-31T09:00:00.000Z', 'paidUntil' => '2027-01-20T00:00:00.000Z', 'endsAt' => null, 'renewalPriceCents' => 999]]));
$st = reactivator($t)->status('gameserver', 'gs_9');
check($st['priceCents'] === 0 && $st['renewalPriceCents'] === 999 && strpos($st['message'], 'free of charge') !== false && strpos($st['message'], 'renews for 9.99 EUR') !== false, 'free resume names the renewal price');

$t = new FakeTransport();
$t->on('GET', '#/billing/resume$#', 200, ['resume' => ['available' => false, 'code' => 'service_data_deleted', 'reason' => 'The data was deleted']]);
$st = reactivator($t)->status('vserver', 'vs_1');
check($st['state'] === 'unavailable' && $st['code'] === 'service_data_deleted', 'status unavailable');
$t = new FakeTransport();
$t->on('GET', '#/dedicated-servers/d1/billing$#', 200, ['billing' => ['subscription' => ['status' => 'canceled'], 'cancellation' => ['pending' => false]]])
  ->on('GET', '#/dedicated-servers/d1/billing$#', 200, ['billing' => ['subscription' => ['status' => 'active'], 'cancellation' => ['pending' => true, 'effectiveAt' => '2027-01-14T00:00:00.000Z']]]);
check(reactivator($t)->status('dedicated', 'd1')['state'] === 'unavailable', 'ended dedicated servers are never resumed');
check(reactivator($t)->status('dedicated', 'd1')['state'] === 'cancellation_pending' && count($t->requests) === 2, 'pending cancellation of a dedicated server can be taken back');
$ended = static fn (string $state, ?string $code): bool => Reactivator::hasEnded(['state' => $state, 'code' => $code]);
check($ended('resumable', null) && $ended('unavailable', 'resume_unpaid_invoice') && $ended('unavailable', 'service_data_deleted')
    && !$ended('active', 'service_not_ended') && !$ended('unavailable', 'billing_lifetime_service') && !$ended('unavailable', 'some_new_code'), 'ended terms are told apart from running ones');
try {
    client(new FakeTransport())->resumeService('dedicated', 'd1', 100);
    check(false, 'dedicated resume refused');
} catch (InvalidArgumentException $e) {
    check(true, 'dedicated resume refused');
}

// paid resume: charge, link, unsuspend, start once ZapX lifted its suspension
$t = new FakeTransport();
$t->on('GET', '#/billing/resume$#', 200, offer())
  ->on('GET', '#/reseller/assignments$#', 200, ['assignments' => []])
  ->on('POST', '#/gameservers/gs_9/billing/resume$#', 200, ['resume' => ['status' => 'activated', 'priceCents' => 999, 'currency' => 'eur', 'declined' => false, 'requiresAction' => false, 'paymentUrl' => null]])
  ->on('PUT', '#/reseller/assignments/gameserver/gs_9$#', 200, [])
  ->on('PUT', '#/suspension$#', 200, [])
  ->on('POST', '#/gameservers/gs_9/start$#', 409, null, [], 'service_suspended')
  ->on('POST', '#/gameservers/gs_9/start$#', 202, []);
$res = reactivator($t)->reactivate('gameserver', 'gs_9', '1001', 999, ['customerId' => 'cust_1']);
check($res['result'] === 'activated' && $res['priceCents'] === 999 && $res['started'] === true, 'resume activated and started');
check(json_decode((string) $t->requests[2]['body'], true) === ['confirm' => true, 'expectedPriceCents' => 999], 'resume sends confirm + expected price');
check(json_decode((string) $t->requests[3]['body'], true) === ['externalServiceId' => '1001', 'customerId' => 'cust_1'], 'service linked to the billing service again');

// price not confirmed / changed: no POST at all
foreach ([null, 899, 0] as $confirmed) {
    $t = new FakeTransport();
    $t->on('GET', '#/billing/resume$#', 200, offer())->on('GET', '#/reseller/assignments$#', 200, ['assignments' => []]);
    try {
        reactivator($t)->reactivate('gameserver', 'gs_9', '1001', $confirmed);
        check(false, 'unconfirmed price refused');
    } catch (ProvisioningException $e) {
        check(strpos($e->getMessage(), 'Nothing was charged') === 0 && !in_array('POST /gameservers/gs_9/billing/resume', calls($t), true), 'price ' . json_encode($confirmed) . ' not charged');
    }
}

// another service already uses the id: refused before the charge
$t = new FakeTransport();
$t->on('GET', '#/billing/resume$#', 200, offer())
  ->on('GET', '#/reseller/assignments$#', 200, ['assignments' => [['serviceType' => 'gameserver', 'serviceId' => 'gs_new', 'externalServiceId' => '1001']]]);
try {
    reactivator($t)->reactivate('gameserver', 'gs_9', '1001', 999);
    check(false, 'taken id refused');
} catch (ProvisioningException $e) {
    check(strpos($e->getMessage(), 'gs_new') !== false && count($t->requests) === 2, 'taken id refused before the charge');
}

// payment open: nothing linked, link returned separately
$t = new FakeTransport();
$t->on('GET', '#/billing/resume$#', 200, offer())
  ->on('GET', '#/reseller/assignments$#', 200, ['assignments' => []])
  ->on('POST', '#/billing/resume$#', 200, ['resume' => ['status' => 'payment_required', 'priceCents' => 999, 'currency' => 'eur', 'declined' => false, 'requiresAction' => true, 'paymentUrl' => 'https://pay.example/i/1']]);
$res = reactivator($t)->reactivate('gameserver', 'gs_9', '1001', 999);
check($res['result'] === 'payment_required' && $res['paymentUrl'] === 'https://pay.example/i/1' && strpos($res['message'], 'pay.example') === false && count($t->requests) === 3, 'open payment: not linked, payment link kept out of the message');

// lost answer of the charge: state is read again, no second POST
$t = new FakeTransport();
$t->on('GET', '#/billing/resume$#', 200, offer())
  ->on('GET', '#/reseller/assignments$#', 200, ['assignments' => []])
  ->on('POST', '#/billing/resume$#', 504, null)
  ->on('GET', '#/billing/resume$#', 200, $notEnded)
  ->on('GET', '#/gameservers/gs_9/billing$#', 200, ['billing' => ['subscription' => ['status' => 'active'], 'cancellation' => ['pending' => false]]])
  ->on('PUT', '#/reseller/assignments/gameserver/gs_9$#', 200, [])
  ->on('PUT', '#/suspension$#', 200, []);
$res = reactivator($t)->reactivate('gameserver', 'gs_9', '1001', 999, ['start' => false]);
check($res['result'] === 'activated' && count(array_keys(calls($t), 'POST /gameservers/gs_9/billing/resume', true)) === 1, 'lost answer cleared up without a second charge');

// missing permission is explained
$t = new FakeTransport();
$t->on('GET', '#/billing/resume$#', 200, offer())
  ->on('GET', '#/reseller/assignments$#', 200, ['assignments' => []])
  ->on('POST', '#/billing/resume$#', 403, null, [], 'api_permission_denied');
try {
    reactivator($t)->reactivate('gameserver', 'gs_9', '1001', 999);
    check(false, 'permission hint');
} catch (ProvisioningException $e) {
    check(strpos($e->getMessage(), 'gameserver.billing.renew and orders.create') !== false, 'permission hint');
}

// cancellation still pending: revoke instead of a new term; suspended billing service stays off
$t = new FakeTransport();
$t->on('GET', '#/billing/resume$#', 200, $notEnded)
  ->on('GET', '#/gameservers/gs_9/billing$#', 200, ['billing' => ['subscription' => ['status' => 'active'], 'cancellation' => ['pending' => true, 'effectiveAt' => '2027-01-14T00:00:00.000Z']]])
  ->on('GET', '#/reseller/assignments$#', 200, ['assignments' => [['serviceType' => 'gameserver', 'serviceId' => 'gs_9', 'externalServiceId' => '1001']]])
  ->on('POST', '#/billing/revoke-cancellation$#', 200, ['billing' => []])
  ->on('PUT', '#/reseller/assignments/gameserver/gs_9$#', 200, []);
$res = reactivator($t)->reactivate('gameserver', 'gs_9', '1001', null, ['unsuspend' => false]);
check($res['result'] === 'cancellation_revoked' && $res['priceCents'] === 0 && count($t->requests) === 5, 'pending cancellation taken back, suspension untouched');
$t = new FakeTransport();
$t->on('GET', '#/billing/resume$#', 200, $notEnded)
  ->on('GET', '#/gameservers/gs_9/billing$#', 200, ['billing' => ['subscription' => ['status' => 'active'], 'cancellation' => ['pending' => true, 'effectiveAt' => '2027-01-14T00:00:00.000Z']]])
  ->on('GET', '#/reseller/assignments$#', 200, ['assignments' => []])
  ->on('POST', '#/billing/revoke-cancellation$#', 409, null, [], 'payment_method_required');
try {
    reactivator($t)->reactivate('gameserver', 'gs_9', '1001');
    check(false, 'revoke without funds explained');
} catch (ProvisioningException $e) {
    check(strpos($e->getMessage(), 'top up its balance') !== false, 'revoke without funds explained');
}

// automation: only for ended services, same term length, payable
$t = new FakeTransport();
$t->on('GET', '#/billing/resume$#', 200, $notEnded)
  ->on('GET', '#/gameservers/gs_9/billing$#', 200, ['billing' => ['subscription' => ['status' => 'active'], 'cancellation' => ['pending' => true, 'effectiveAt' => null]]]);
check(reactivator($t)->resumeIfEnded('gameserver', 'gs_9', '1001', 30) === null, 'automation leaves a running service alone');
foreach ([['365 days', offer(['billingIntervalCount' => 365])], ['not payable', offer(['payment' => ['creditAppliedCents' => 0, 'chargeCents' => 999, 'payable' => false]])]] as [$label, $answer]) {
    $t = new FakeTransport();
    $t->on('GET', '#/billing/resume$#', 200, $answer);
    try {
        reactivator($t)->resumeIfEnded('gameserver', 'gs_9', '1001', 30);
        check(false, 'automation refuses: ' . $label);
    } catch (ProvisioningException $e) {
        check(strpos($e->getMessage(), 'not resumed automatically') !== false && count($t->requests) === 1, 'automation refuses: ' . $label);
    }
}

// --- game variants -------------------------------------------------------------------------
$games = ['games' => [
    ['gameSlug' => 'rust', 'name' => 'Rust', 'productSlug' => 'gameserver', 'variants' => [['gameVariantSlug' => 'rust-vanilla', 'name' => 'Vanilla', 'minRamMb' => null, 'minDiskMb' => null], ['gameVariantSlug' => 'rust-oxide', 'name' => 'Oxide Mod', 'minRamMb' => 3072, 'minDiskMb' => null]]],
    ['gameSlug' => 'terraria', 'name' => 'Terraria', 'productSlug' => 'gameserver', 'variants' => []],
]];
$t = new FakeTransport();
$t->on('GET', '#/games$#', 200, $games)->on('GET', '#/games$#', 200, $games);
check(count(client($t)->listGameVariants('rust')) === 2 && client($t)->listGameVariants('terraria') === [], 'variants of a game');
check(Provisioner::gameVariantLabel($games['games'][0]['variants'][1]) === 'Oxide Mod (from 3 GB RAM)', 'variant label with minimum');
$base = ['gameSlug' => 'rust', 'configuration' => ['serverName' => 'x']];
check(Provisioner::withGameVariant($base, '', '') === $base, 'no variant: order unchanged');
check((Provisioner::withGameVariant($base, '', 'rust-oxide')['gameVariantSlug'] ?? null) === 'rust-oxide', 'product variant sent on the top level');
$legacy = ['gameSlug' => 'rust', 'configuration' => ['gameVariantSlug' => 'rust-carbon']];
check(Provisioner::withGameVariant($legacy, '', 'rust-oxide') === $legacy, 'configuration.gameVariantSlug (1.0.0) stays as it is');
$picked = Provisioner::withGameVariant($legacy, 'rust-vanilla', 'rust-oxide');
check($picked['gameVariantSlug'] === 'rust-vanilla' && $picked['configuration'] === [], 'choice of the service replaces both');

echo "\n$count checks, $failures failed\n";
exit($failures > 0 ? 1 : 0);
