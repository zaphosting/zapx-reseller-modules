<?php

/**
 * ZapX Reseller - WHMCS provisioning module.
 *
 * Sells ZapX services (gameservers, vServers, TeamSpeak servers, Discord bots) under your own brand. Your ZapX
 * account (reseller mode) stays owner and payer of every service; each WHMCS client becomes a ZapX end customer
 * and each WHMCS service is linked to its ZapX service.
 *
 * @license MIT
 * @see https://github.com/zaphosting/zapx-reseller-modules
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/Support.php';

use ZapX\Reseller\ApiException;
use ZapX\Reseller\Provisioner;
use ZapX\Reseller\ProvisioningException;
use ZapX\Reseller\ServiceSummary;
use ZapX\Reseller\ServiceTypes;
use ZapXResellerWhmcs\Support;

ZapXResellerWhmcs\Support::bootSdk();

function zapxreseller_MetaData()
{
    return [
        'DisplayName' => 'ZapX Reseller',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultNonSSLPort' => '80',
        'DefaultSSLPort' => '443',
        // Single sign-on into the white-label panel (one-time link, POST /reseller/customers/{id}/login-url).
        'ServiceSingleSignOnLabel' => 'Open Control Panel',
        'AdminSingleSignOnLabel' => 'Open Panel as Client',
    ];
}

/**
 * Product module settings (configoption1..11). Order matters: see Support::OPT_*.
 */
function zapxreseller_ConfigOptions()
{
    return [
        'Product Type' => [
            'Type' => 'dropdown',
            'Options' => [
                'gameserver' => 'Gameserver',
                'vserver' => 'vServer (VPS)',
                'teamspeak' => 'TeamSpeak server',
                'discord_bot' => 'Discord bot hosting',
            ],
            'Default' => 'gameserver',
            'Description' => 'ZapX service type of this product',
            'SimpleMode' => true,
        ],
        'Product Slug' => [
            'Type' => 'text',
            'Size' => '40',
            'Loader' => 'zapxreseller_LoadProducts',
            'Description' => 'productSlug from GET /api/v1/products',
            'SimpleMode' => true,
        ],
        'Plan Slug' => [
            'Type' => 'text',
            'Size' => '40',
            'Loader' => 'zapxreseller_LoadPlans',
            'Description' => 'planSlug from GET /api/v1/products/{productSlug}/plans (a configurable option "plan" overrides it)',
            'SimpleMode' => true,
        ],
        'ZapX Billing Cycle' => [
            'Type' => 'dropdown',
            'Options' => [
                'match' => 'Match the WHMCS billing cycle',
                'monthly' => 'monthly',
                'quarterly' => 'quarterly',
                'semi-annual' => 'semi-annual',
                'annual' => 'annual',
            ],
            'Default' => 'match',
            'Description' => 'Term of the ZapX subscription (your cost side)',
            'SimpleMode' => true,
        ],
        'Region Slug' => [
            'Type' => 'text',
            'Size' => '30',
            'Loader' => 'zapxreseller_LoadRegions',
            'Description' => 'regionSlug (empty = ZapX default; a configurable option "region" overrides it)',
            'SimpleMode' => true,
        ],
        'Game Slug' => [
            'Type' => 'text',
            'Size' => '30',
            'Loader' => 'zapxreseller_LoadGames',
            'Description' => 'gameSlug for gameservers (a configurable option "game" overrides it)',
            'SimpleMode' => true,
        ],
        'Configuration JSON' => [
            'Type' => 'textarea',
            'Rows' => '3',
            'Cols' => '50',
            'Description' => 'Optional JSON object sent as "configuration", e.g. {"templateId":"..."} for vServers. '
                . 'Configurable options named "configuration.<key>" add keys per service.',
        ],
        'Resource Config JSON' => [
            'Type' => 'textarea',
            'Rows' => '2',
            'Cols' => '50',
            'Description' => 'Optional JSON object sent as "resourceConfig" (custom configuration products)',
        ],
        'Request Immediate Start' => [
            'Type' => 'yesno',
            'Default' => 'on',
            'Description' => 'Send requestImmediateStart: true (needed for paid orders via the API, express early-start '
                . 'request of the reseller account under withdrawal law)',
        ],
        'Stop On Suspend' => [
            'Type' => 'yesno',
            'Default' => 'on',
            'Description' => 'Stop the server when WHMCS suspends the service (start it again on unsuspend)',
        ],
        'Wait Seconds' => [
            'Type' => 'text',
            'Size' => '5',
            'Default' => '20',
            'Description' => 'How long CreateAccount waits for the service before finishing asynchronously (cron/webhook)',
        ],
    ];
}

// ----------------------------------------------------------------------------
// Dynamic dropdown loaders (product module settings)
// ----------------------------------------------------------------------------

function zapxreseller_LoadProducts(array $params)
{
    $options = [];
    foreach (Support::client($params)->listProducts() as $product) {
        $kind = (string) ($product['productKind'] ?? '');
        if (!in_array($kind, ServiceTypes::ORDERABLE_WITH_PLAN, true)) {
            continue;
        }
        $options[(string) $product['productSlug']] = $product['name'] . ' (' . $kind . ')';
    }
    asort($options);

    return $options;
}

function zapxreseller_LoadPlans(array $params)
{
    $client = Support::client($params);
    // WHMCS may or may not pass the other module settings to a loader: with a product slug only its plans,
    // otherwise the plans of every orderable product.
    $productSlug = Support::option($params, Support::OPT_PRODUCT_SLUG);
    $products = [];
    foreach ($client->listProducts() as $product) {
        $matches = $productSlug !== ''
            ? ($product['productSlug'] ?? null) === $productSlug
            : in_array((string) ($product['productKind'] ?? ''), ServiceTypes::ORDERABLE_WITH_PLAN, true);
        if ($matches) {
            $products[] = $product;
        }
    }
    $options = [];
    foreach ($products as $product) {
        try {
            $plans = $client->listPlans((string) $product['productSlug']);
        } catch (ApiException $e) {
            continue;
        }
        foreach ($plans as $plan) {
            $price = isset($plan['amountCents']) ? sprintf(' - %.2f %s', $plan['amountCents'] / 100, $plan['currency'] ?? '') : '';
            $options[(string) $plan['planSlug']] = $product['name'] . ': ' . $plan['name'] . $price;
        }
    }

    return $options;
}

function zapxreseller_LoadRegions(array $params)
{
    $client = Support::client($params);
    $productSlug = Support::option($params, Support::OPT_PRODUCT_SLUG);
    $regions = $productSlug !== '' ? $client->listProductRegions($productSlug) : $client->listRegions();
    $options = ['' => '(ZapX default)'];
    foreach ($regions as $region) {
        $options[(string) $region['regionSlug']] = ($region['displayName'] ?? $region['name']) . ' (' . ($region['country'] ?? '') . ')';
    }

    return $options;
}

function zapxreseller_LoadGames(array $params)
{
    $options = ['' => '(none)'];
    foreach (Support::client($params)->listGames() as $game) {
        $options[(string) $game['gameSlug']] = (string) ($game['name'] ?? $game['gameSlug']);
    }
    asort($options);

    return $options;
}

// ----------------------------------------------------------------------------
// Connection test
// ----------------------------------------------------------------------------

function zapxreseller_TestConnection(array $params)
{
    try {
        $overview = Support::client($params)->getResellerOverview();
        if (empty($overview['active'])) {
            $missing = isset($overview['requirements']) ? json_encode($overview['requirements']) : '';

            return [
                'success' => false,
                'error' => 'API token works, but reseller mode is not active on this ZapX account. Switch it on in the '
                    . 'ZapX dashboard (Settings > Reseller). ' . $missing,
            ];
        }
        $status = (string) ($overview['profile']['status'] ?? 'active');
        if ($status !== 'active') {
            return ['success' => false, 'error' => 'Reseller account status is "' . $status . '" (new orders are blocked).'];
        }

        return ['success' => true, 'error' => ''];
    } catch (ApiException $e) {
        $hint = $e->getStatus() === 403
            ? ' Check the token permissions: reseller.view, reseller.manage, orders.view, orders.create and the service permissions.'
            : '';

        return ['success' => false, 'error' => $e->describe() . $hint];
    } catch (\Throwable $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

// ----------------------------------------------------------------------------
// Lifecycle
// ----------------------------------------------------------------------------

function zapxreseller_CreateAccount(array $params)
{
    try {
        $linked = Support::linkedService($params);
        if ($linked !== null) {
            // Already provisioned (e.g. "Create" clicked twice): nothing to order.
            return 'success';
        }

        if (Support::getProperty($params, Support::FIELD_ORDER_ID) !== '') {
            // An order is already on its way: never order twice, just try to link it. An unpaid order (3-D Secure,
            // failed payment) keeps the service pending with the reason.
            $linked = Support::ensureLinkedService($params, true);
            if ($linked === null && ($reason = Support::lastPaymentMessage()) !== null) {
                return $reason;
            }

            return 'success';
        }

        $order = Support::buildOrder($params);
        $result = Support::provisioner($params)->provision([
            'externalCustomerId' => Support::externalCustomerId($params),
            'customerName' => Support::customerName($params),
            'customerEmail' => $params['clientsdetails']['email'] ?? null,
            'customerLocale' => Support::locale($params),
            'externalServiceId' => Support::externalServiceId($params),
            'idempotencyKey' => Support::idempotencyKey($params),
            'order' => $order,
            'waitSeconds' => max(0, min(60, (int) Support::option($params, Support::OPT_WAIT_SECONDS, '20'))),
        ]);

        $values = [
            Support::FIELD_CUSTOMER_ID => (string) $result['customerId'],
            Support::FIELD_GENERATION => (string) Support::generation($params),
        ];
        if ($result['orderId'] !== null) {
            $values[Support::FIELD_ORDER_ID] = (string) $result['orderId'];
        }
        if ($result['state'] === Provisioner::STATE_RESOLVED) {
            $values[Support::FIELD_SERVICE] = $result['serviceType'] . ':' . $result['serviceId'];
        }
        Support::setProperties($params, $values);

        if ($result['state'] === Provisioner::STATE_PAYMENT_REQUIRED) {
            // Order kept (its pending assignment holds the service id); the cron hook links it once paid.
            return (string) $result['message'];
        }

        // Pending = paid and provisioning; the cron hook / webhook links the service when it is ready.
        return 'success';
    } catch (ProvisioningException $e) {
        if ($e->requiresNewIdempotencyKey()) {
            try {
                Support::setProperties($params, [Support::FIELD_GENERATION => (string) (Support::generation($params) + 1)]);
            } catch (\Throwable $ignored) {
            }
        }
        logModuleCall(Support::MODULE, __FUNCTION__, $params['serviceid'], $e->getMessage(), '', Support::secretsToMask($params));

        return $e->getMessage();
    } catch (ApiException $e) {
        return $e->describe();
    } catch (\Throwable $e) {
        logModuleCall(Support::MODULE, __FUNCTION__, $params['serviceid'], $e->getMessage(), $e->getTraceAsString(), Support::secretsToMask($params));

        return $e->getMessage();
    }
}

function zapxreseller_SuspendAccount(array $params)
{
    return zapxreseller_withService($params, static function (string $type, string $id) use ($params): string {
        $reason = trim((string) ($params['suspendreason'] ?? '')) ?: 'Suspended in WHMCS';
        Support::provisioner($params)->suspend($type, $id, $reason, Support::optionEnabled($params, Support::OPT_STOP_ON_SUSPEND, true));

        return 'success';
    });
}

function zapxreseller_UnsuspendAccount(array $params)
{
    return zapxreseller_withService($params, static function (string $type, string $id) use ($params): string {
        Support::provisioner($params)->unsuspend($type, $id, Support::optionEnabled($params, Support::OPT_STOP_ON_SUSPEND, true));

        return 'success';
    });
}

/**
 * Terminate = cancel the ZapX subscription at the end of its term (no immediate deletion via the API), stop the
 * server now, flag it suspended and unlink it, so the WHMCS service can be provisioned again later.
 */
function zapxreseller_TerminateAccount(array $params)
{
    return zapxreseller_withService($params, static function (string $type, string $id) use ($params): string {
        $result = Support::provisioner($params)->terminate($type, $id, Support::externalServiceId($params));
        Support::setProperties($params, [
            Support::FIELD_SERVICE => '',
            Support::FIELD_ORDER_ID => '',
            Support::FIELD_GENERATION => (string) (Support::generation($params) + 1),
        ]);
        logModuleCall(Support::MODULE, __FUNCTION__, $type . ':' . $id, 'ZapX term ends ' . ($result['endsAt'] ?? 'n/a'), '', Support::secretsToMask($params));

        return 'success';
    });
}

/** Upgrade/downgrade: plan change to the plan of the new product (or the "plan" configurable option). */
function zapxreseller_ChangePackage(array $params)
{
    return zapxreseller_withService($params, static function (string $type, string $id) use ($params): string {
        $order = Support::buildOrder($params);
        if (empty($order['planSlug'])) {
            return 'The new product has no "Plan Slug"; custom resource changes are not supported by this module yet.';
        }
        $configuredCycle = Support::option($params, Support::OPT_BILLING_CYCLE, 'match');
        $planChange = Support::provisioner($params)->changePlan(
            $type,
            $id,
            (string) $order['planSlug'],
            $configuredCycle === 'match' ? $order['billingCycleSlug'] : $configuredCycle,
            Support::optionEnabled($params, Support::OPT_IMMEDIATE_START, true),
            (string) $order['productSlug']
        );
        logModuleCall(Support::MODULE, __FUNCTION__, $type . ':' . $id, json_encode($planChange), '', Support::secretsToMask($params));

        return 'success';
    });
}

/**
 * Runs $callback with the linked ZapX service; resolves a pending order first.
 *
 * @param callable(string, string): string $callback
 */
function zapxreseller_withService(array $params, callable $callback)
{
    try {
        $linked = Support::ensureLinkedService($params);
        if ($linked === null) {
            return Support::getProperty($params, Support::FIELD_ORDER_ID) !== ''
                ? 'The ZapX service is still being provisioned. Try again in a few minutes.'
                : 'This service is not linked to a ZapX service (run Create first).';
        }

        return $callback($linked[0], $linked[1]);
    } catch (ApiException $e) {
        return $e->describe();
    } catch (\Throwable $e) {
        logModuleCall(Support::MODULE, 'withService', $params['serviceid'], $e->getMessage(), $e->getTraceAsString(), Support::secretsToMask($params));

        return $e->getMessage();
    }
}

// ----------------------------------------------------------------------------
// Single sign-on into the white-label panel
// ----------------------------------------------------------------------------

/**
 * Client area "Open Control Panel": one-time sign-in link of the end customer into your white-label panel
 * (`<slug>.lanepanel.com` or your own panel domain), opening this service's page. Valid 5 minutes, single use.
 */
function zapxreseller_ServiceSingleSignOn(array $params)
{
    return zapxreseller_singleSignOn($params);
}

/** Admin "Open Panel as Client": same link, so you see the panel exactly as your client does. */
function zapxreseller_AdminSingleSignOn(array $params)
{
    return zapxreseller_singleSignOn($params);
}

function zapxreseller_singleSignOn(array $params)
{
    if (($params['status'] ?? 'Active') !== 'Active') {
        return ['success' => false, 'errorMsg' => 'The control panel is only available for active services.'];
    }
    try {
        $linked = Support::ensureLinkedService($params);
        if ($linked === null) {
            return ['success' => false, 'errorMsg' => 'The server is still being set up. Please try again in a few minutes.'];
        }
        [$type, $id] = $linked;
        $path = ServiceTypes::panelPath($type, $id);
        if ($path === null) {
            return ['success' => false, 'errorMsg' => 'This service type has no page in the control panel.'];
        }
        $link = Support::client($params)->createCustomerLoginUrl(Support::endCustomerId($params), $path, Support::locale($params));

        return ['success' => true, 'redirectTo' => (string) $link['url']];
    } catch (ApiException $e) {
        logModuleCall(Support::MODULE, 'SingleSignOn', $params['serviceid'], $e->describe(), '', Support::secretsToMask($params));
        $message = 'The control panel is temporarily unavailable.';
        if ($e->getErrorCode() === 'reseller_customer_login_disabled') {
            $message = 'The control panel login is disabled for this account.';
        } elseif ($e->getErrorCode() === 'reseller_no_panel_domain') {
            $message = 'The control panel is not set up yet (no active panel domain in ZapX, Settings > Reseller).';
        }

        return ['success' => false, 'errorMsg' => $message];
    } catch (\Throwable $e) {
        logModuleCall(Support::MODULE, 'SingleSignOn', $params['serviceid'], $e->getMessage(), '', Support::secretsToMask($params));

        return ['success' => false, 'errorMsg' => 'The control panel is temporarily unavailable.'];
    }
}

// ----------------------------------------------------------------------------
// Custom functions (buttons)
// ----------------------------------------------------------------------------

function zapxreseller_AdminCustomButtonArray()
{
    return [
        'Start' => 'start',
        'Stop' => 'stop',
        'Restart' => 'restart',
        'Resolve ZapX Order' => 'resolveOrder',
    ];
}

function zapxreseller_ClientAreaCustomButtonArray()
{
    return [
        'Start' => 'start',
        'Stop' => 'stop',
        'Restart' => 'restart',
    ];
}

function zapxreseller_start(array $params)
{
    return zapxreseller_power($params, 'start');
}

function zapxreseller_stop(array $params)
{
    return zapxreseller_power($params, 'stop');
}

function zapxreseller_restart(array $params)
{
    return zapxreseller_power($params, 'restart');
}

function zapxreseller_power(array $params, string $action)
{
    if (($params['status'] ?? 'Active') !== 'Active') {
        return 'Power actions are only available for active services.';
    }

    return zapxreseller_withService($params, static function (string $type, string $id) use ($params, $action): string {
        if (!ServiceTypes::supportsPower($type)) {
            return 'This service type has no power actions.';
        }
        Support::client($params)->power($type, $id, $action);

        return 'success';
    });
}

/** Links a pending order to its ZapX service (admin button; also called by the cron hook and the webhook). */
function zapxreseller_resolveOrder(array $params)
{
    try {
        if (Support::linkedService($params) !== null) {
            return 'success';
        }
        if (Support::getProperty($params, Support::FIELD_ORDER_ID) === '') {
            return 'No ZapX order stored for this service.';
        }

        if (Support::ensureLinkedService($params, true) !== null) {
            return 'success';
        }

        return Support::lastPaymentMessage() ?? 'The ZapX order is still provisioning.';
    } catch (ApiException $e) {
        return $e->describe();
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
}

// ----------------------------------------------------------------------------
// Client area and admin area
// ----------------------------------------------------------------------------

function zapxreseller_ClientArea(array $params)
{
    $vars = [
        'zapxState' => 'unlinked',
        'zapxType' => '',
        'zapxName' => '',
        'zapxStatus' => '',
        'zapxAddress' => '',
        'zapxTone' => '',
        'zapxDetails' => [],
        'zapxPower' => false,
        'zapxPanel' => false,
        'zapxError' => '',
    ];
    try {
        $linked = Support::ensureLinkedService($params);
        if ($linked === null) {
            $vars['zapxState'] = Support::getProperty($params, Support::FIELD_ORDER_ID) !== '' ? 'pending' : 'unlinked';
        } else {
            [$type, $id] = $linked;
            $summary = ServiceSummary::fromDetail($type, Support::client($params)->getService($type, $id));
            $vars['zapxState'] = 'linked';
            $vars['zapxType'] = $type;
            $vars['zapxName'] = $summary['name'];
            $vars['zapxStatus'] = $summary['statusLabel'];
            $vars['zapxTone'] = $summary['tone'];
            $vars['zapxAddress'] = (string) $summary['address'];
            $vars['zapxDetails'] = $summary['details'];
            $vars['zapxPower'] = ServiceTypes::supportsPower($type) && ($params['status'] ?? '') === 'Active';
            $vars['zapxPanel'] = ServiceTypes::panelPath($type, $id) !== null && ($params['status'] ?? '') === 'Active';
        }
    } catch (\Throwable $e) {
        $vars['zapxError'] = 'Service details are temporarily unavailable.';
        logModuleCall(Support::MODULE, __FUNCTION__, $params['serviceid'], $e->getMessage(), '', Support::secretsToMask($params));
    }

    return [
        'tabOverviewModuleOutputTemplate' => 'templates/overview.tpl',
        'templateVariables' => $vars,
    ];
}

function zapxreseller_AdminServicesTabFields(array $params)
{
    $orderId = Support::getProperty($params, Support::FIELD_ORDER_ID);
    $fields = [
        'ZapX Order' => $orderId !== '' ? Support::escape($orderId) : '-',
    ];
    try {
        $linked = Support::ensureLinkedService($params);
        if ($linked === null) {
            $fields['ZapX Service'] = $orderId !== '' ? 'provisioning (pending)' : 'not linked';
            if ($orderId !== '' && Support::ensureLinkedService($params, true) === null && ($reason = Support::lastPaymentMessage()) !== null) {
                $fields['ZapX Service'] = '<strong>payment open</strong>: ' . Support::escape($reason);
            }

            return $fields;
        }
        [$type, $id] = $linked;
        $client = Support::client($params);
        $fields['ZapX Service'] = Support::escape($type . ' ' . $id);
        $service = $client->getService($type, $id);
        $fields['ZapX Status'] = Support::escape((string) ($service['status'] ?? '?')) . ' - ' . Support::escape((string) ($service['name'] ?? ''));
        $assignment = $client->getAssignment($type, $id);
        $fields['ZapX Assignment'] = 'end customer ' . Support::escape((string) ($assignment['customerId'] ?? '-'))
            . ', externalServiceId ' . Support::escape((string) ($assignment['externalServiceId'] ?? '-'))
            . (!empty($assignment['suspended']) ? ', <strong>suspended by reseller</strong> (' . Support::escape((string) ($assignment['suspendedReason'] ?? '')) . ')' : '');
        if (ServiceTypes::supportsBilling($type)) {
            $billing = $client->getBilling($type, $id);
            $billing = $billing['billing'] ?? $billing;
            $periodEnd = $billing['subscription']['currentPeriodEnd'] ?? null;
            $cancel = $billing['cancellation']['effectiveAt'] ?? null;
            $fields['ZapX Term'] = ($periodEnd ? 'current term ends ' . Support::escape((string) $periodEnd) : 'n/a')
                . ($cancel ? ', <strong>cancelled, ends ' . Support::escape((string) $cancel) . '</strong>' : '');
        }
    } catch (\Throwable $e) {
        $fields['ZapX Error'] = Support::escape($e instanceof ApiException ? $e->describe() : $e->getMessage());
    }

    return $fields;
}
