<?php

/**
 * ZapX Reseller - webhook receiver for WHMCS.
 *
 * URL to register in the ZapX dashboard (API access > Webhooks):
 *   https://<your-whmcs>/modules/servers/zapxreseller/webhook.php
 * Put the webhook secret (zapx_whsec_...) into the "Access Hash" field of the ZapX server record in WHMCS.
 *
 * Handled events:
 * - service.ready                    -> link the WHMCS service to the new ZapX service (same as the cron sweep)
 * - service.suspended / .cancelled / .expiring / .crashed, reseller.balance_low, reseller.tier_changed
 *                                    -> WHMCS activity log entry for the admin
 * Every other event is acknowledged and ignored. Deliveries may repeat; handling is idempotent.
 */

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/lib/Support.php';

use ZapX\Reseller\WebhookSignatureException;
use ZapX\Reseller\WebhookVerifier;
use ZapXResellerWhmcs\Support;

Support::bootSdk();

function zapxreseller_webhook_respond(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    zapxreseller_webhook_respond(405, ['error' => 'POST only']);
}

$rawBody = (string) file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_ZAPX_WEBHOOK_SIGNATURE'] ?? null;

$payload = null;
$server = null;
foreach (Support::servers() as $row) {
    $params = Support::serverParamsFromRow($row);
    if ($params['serveraccesshash'] === '') {
        continue;
    }
    try {
        $payload = (new WebhookVerifier($params['serveraccesshash']))->parse($rawBody, $signature);
        $server = $params;
        break;
    } catch (WebhookSignatureException $e) {
        continue;
    }
}

if ($payload === null || $server === null) {
    zapxreseller_webhook_respond(401, ['error' => 'invalid signature']);
}

$type = (string) ($payload['type'] ?? '');
$data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
$serviceRef = is_array($payload['service'] ?? null) ? $payload['service'] : null;
$serviceLabel = $serviceRef ? (($serviceRef['type'] ?? '?') . ' ' . ($serviceRef['id'] ?? '?')) : 'account';

try {
    switch ($type) {
        case 'webhook.test':
            logActivity('ZapX Reseller: webhook test received (' . ($payload['id'] ?? '') . ')');
            break;

        case 'service.ready':
            // TODO(contract): `data.orderId` and `data.reseller.externalServiceId` arrive with reseller phase 2.
            $serviceId = null;
            $externalServiceId = (string) ($data['reseller']['externalServiceId'] ?? '');
            $prefix = Support::idPrefix($server);
            if ($externalServiceId !== '' && ($prefix === '' || strpos($externalServiceId, $prefix) === 0)) {
                $candidate = substr($externalServiceId, strlen($prefix));
                $serviceId = ctype_digit($candidate) ? (int) $candidate : null;
            }
            if ($serviceId === null && !empty($data['orderId'])) {
                $serviceId = Support::serviceIdByOrderId((string) $data['orderId']);
            }
            if ($serviceId !== null) {
                $result = Support::runModuleFunction($serviceId, 'resolveOrder');
                if ($result !== 'success') {
                    logActivity('ZapX Reseller: service.ready for WHMCS service #' . $serviceId . ' could not be linked yet: ' . $result);
                }
            }
            break;

        case 'service.suspended':
            logActivity('ZapX Reseller: ZAP suspended ' . $serviceLabel . ' (reason ' . ($data['reason'] ?? '?') . '). '
                . 'Check the payment method / balance of the reseller account.');
            break;

        case 'service.cancelled':
        case 'service.expiring':
            logActivity('ZapX Reseller: ' . $type . ' for ' . $serviceLabel . ', ends ' . ($data['endsAt'] ?? '?'));
            break;

        case 'service.crashed':
            logActivity('ZapX Reseller: ' . $serviceLabel . ' crashed (' . ($data['reason'] ?? '?') . ')');
            break;

        case 'reseller.balance_low':
        case 'reseller.tier_changed':
            // TODO(contract): payload of the reseller account events is not final; logged as received.
            logActivity('ZapX Reseller: ' . $type . ' ' . json_encode($data));
            break;
    }
} catch (\Throwable $e) {
    logActivity('ZapX Reseller: webhook ' . $type . ' handling failed: ' . $e->getMessage());
    zapxreseller_webhook_respond(500, ['error' => 'handler failed']);
}

zapxreseller_webhook_respond(200, ['received' => true]);
