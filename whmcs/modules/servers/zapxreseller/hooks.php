<?php

/**
 * ZapX Reseller - WHMCS hooks (loaded automatically for active provisioning modules).
 *
 * - AfterCronJob: links services whose ZapX order is still provisioning (backup for the webhook).
 * - ClientEdit:   keeps name / e-mail of the ZapX end customer in sync with the WHMCS client.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/Support.php';

use ZapXResellerWhmcs\Support;

add_hook('AfterCronJob', 1, function ($vars) {
    try {
        $ids = Support::pendingServiceIds(50);
    } catch (\Throwable $e) {
        logActivity('ZapX Reseller: pending order sweep failed to query services: ' . $e->getMessage());

        return;
    }
    foreach ($ids as $serviceId) {
        $result = Support::runModuleFunction($serviceId, 'resolveOrder');
        if ($result !== 'success' && stripos($result, 'still provisioning') === false) {
            logActivity('ZapX Reseller: service #' . $serviceId . ' could not be linked: ' . $result);
        }
    }
});

add_hook('ClientEdit', 1, function ($vars) {
    try {
        $userId = (int) ($vars['userid'] ?? 0);
        if ($userId <= 0) {
            return;
        }
        // Every ZapX server this client has services on.
        $serverIds = \WHMCS\Database\Capsule::table('tblhosting as h')
            ->join('tblproducts as p', 'p.id', '=', 'h.packageid')
            ->where('p.servertype', Support::MODULE)
            ->where('h.userid', $userId)
            ->where('h.server', '>', 0)
            ->distinct()
            ->pluck('h.server');
        $serverIds = is_array($serverIds) ? $serverIds : $serverIds->all();
        if ($serverIds === []) {
            return;
        }
        $name = trim(((string) ($vars['companyname'] ?? '')) !== ''
            ? $vars['companyname'] . ' (' . trim(($vars['firstname'] ?? '') . ' ' . ($vars['lastname'] ?? '')) . ')'
            : trim(($vars['firstname'] ?? '') . ' ' . ($vars['lastname'] ?? '')));
        foreach (Support::servers() as $row) {
            if (!in_array((int) $row->id, array_map('intval', $serverIds), true)) {
                continue;
            }
            $server = Support::serverParamsFromRow($row);
            $client = Support::client($server);
            $externalId = Support::idPrefix($server) . $userId;
            $customer = $client->findCustomerByExternalId($externalId);
            if ($customer !== null) {
                $client->ensureCustomer($externalId, $name !== '' ? $name : ('Client ' . $userId), $vars['email'] ?? null);
            }
        }
    } catch (\Throwable $e) {
        logActivity('ZapX Reseller: end customer sync for client #' . ($vars['userid'] ?? '?') . ' failed: ' . $e->getMessage());
    }
});
