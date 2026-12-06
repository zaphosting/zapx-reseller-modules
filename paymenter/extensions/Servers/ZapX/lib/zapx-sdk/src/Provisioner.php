<?php

declare(strict_types=1);

namespace ZapX\Reseller;

/**
 * Billing-system-agnostic lifecycle used by the WHMCS module and the Paymenter extension.
 *
 * Model: the reseller (owner of the API token) stays owner and payer of every ZapX service. Each billing-system
 * client becomes a ZapX "end customer" (`externalId` = client id), each billing-system service is linked to its
 * ZapX service via `externalServiceId` (= billing-system service id).
 *
 * Create flow: assignment lookup by `externalServiceId` (adopt an existing service after a lost answer) ->
 * ensure end customer -> `POST /orders` with the `reseller` block and an `Idempotency-Key` -> poll the reseller
 * order until the service exists (short wait) -> otherwise report "pending" and resolve later (cron / webhook).
 */
final class Provisioner
{
    public const STATE_RESOLVED = 'resolved';
    public const STATE_PENDING = 'pending';
    public const STATE_FAILED = 'failed';

    private Client $client;

    private int $pollIntervalSeconds;

    /** @var callable fn(int $seconds): void */
    private $sleeper;

    /**
     * @param array{pollIntervalSeconds?: int, sleeper?: callable} $options
     */
    public function __construct(Client $client, array $options = [])
    {
        $this->client = $client;
        $this->pollIntervalSeconds = max(1, (int) ($options['pollIntervalSeconds'] ?? 3));
        $this->sleeper = $options['sleeper'] ?? static function (int $seconds): void {
            if ($seconds > 0) {
                sleep($seconds);
            }
        };
    }

    public function getClient(): Client
    {
        return $this->client;
    }

    /**
     * Orders a service for an end customer.
     *
     * @param array{
     *   externalCustomerId: string,
     *   customerName: string,
     *   customerEmail?: ?string,
     *   customerLocale?: ?string,
     *   externalServiceId: string,
     *   idempotencyKey: string,
     *   order: array<string, mixed>,
     *   waitSeconds?: int
     * } $request
     * @return array{state: string, orderId: ?string, customerId: string, serviceType: ?string, serviceId: ?string, adopted: bool}
     *
     * @throws ProvisioningException|ApiException
     */
    public function provision(array $request): array
    {
        $externalServiceId = (string) $request['externalServiceId'];

        // 1. A previous attempt may have succeeded without the billing system noticing (timeout, crash).
        $existing = $this->client->findAssignmentByExternalServiceId($externalServiceId);

        // 2. End customer.
        $customer = $this->client->ensureCustomer(
            (string) $request['externalCustomerId'],
            (string) $request['customerName'],
            $request['customerEmail'] ?? null,
            $request['customerLocale'] ?? null
        );
        $customerId = (string) $customer['id'];

        if ($existing !== null) {
            if (($existing['customerId'] ?? null) !== $customerId) {
                $this->client->setAssignment((string) $existing['serviceType'], (string) $existing['serviceId'], [
                    'customerId' => $customerId,
                ]);
            }

            return [
                'state' => self::STATE_RESOLVED,
                'orderId' => null,
                'customerId' => $customerId,
                'serviceType' => (string) $existing['serviceType'],
                'serviceId' => (string) $existing['serviceId'],
                'adopted' => true,
            ];
        }

        // 3. Order with the reseller block. ZapX stores a pending assignment and links the service to the end
        //    customer as soon as it exists (TODO(contract): `reseller` body member, reseller phase 2).
        $order = $request['order'];
        $order['reseller'] = [
            'customerId' => $customerId,
            'externalServiceId' => $externalServiceId,
        ];

        try {
            $created = $this->client->createOrder($order, (string) $request['idempotencyKey']);
        } catch (ApiException $e) {
            throw new ProvisioningException(
                self::describeOrderError($e),
                self::isFinalOrderError($e),
                null,
                $e
            );
        }

        $orderId = (string) ($created['orderId'] ?? '');
        $status = (string) ($created['status'] ?? '');
        if ($orderId === '') {
            throw new ProvisioningException('ZapX accepted the order but returned no order id');
        }
        if ($status === 'requires_action') {
            throw new ProvisioningException(
                'The payment of ZapX order ' . $orderId . ' needs an additional confirmation (3-D Secure). Use a payment '
                . 'method without challenges or account balance for API orders, confirm or cancel the order in the ZapX '
                . 'dashboard, then retry.',
                true,
                $orderId
            );
        }
        if ($status === 'incomplete') {
            throw new ProvisioningException(
                'The payment of ZapX order ' . $orderId . ' failed (status incomplete). Check the payment method of the '
                . 'reseller account, then retry.',
                true,
                $orderId
            );
        }

        // 4. Short wait for the service; long provisioning continues asynchronously.
        $deadline = time() + max(0, (int) ($request['waitSeconds'] ?? 20));
        do {
            $resolution = $this->resolve($orderId, $customerId, $externalServiceId);
            if ($resolution['state'] === self::STATE_RESOLVED) {
                return [
                    'state' => self::STATE_RESOLVED,
                    'orderId' => $orderId,
                    'customerId' => $customerId,
                    'serviceType' => $resolution['serviceType'],
                    'serviceId' => $resolution['serviceId'],
                    'adopted' => false,
                ];
            }
            if ($resolution['state'] === self::STATE_FAILED) {
                throw new ProvisioningException(
                    'ZapX order ' . $orderId . ' failed: ' . ($resolution['failureReason'] ?? 'unknown reason'),
                    true,
                    $orderId
                );
            }
            if (time() + $this->pollIntervalSeconds > $deadline) {
                break;
            }
            ($this->sleeper)($this->pollIntervalSeconds);
        } while (true);

        return [
            'state' => self::STATE_PENDING,
            'orderId' => $orderId,
            'customerId' => $customerId,
            'serviceType' => null,
            'serviceId' => null,
            'adopted' => false,
        ];
    }

    /**
     * Checks whether the service of an order exists yet and makes sure it is assigned.
     *
     * @return array{state: string, serviceType: ?string, serviceId: ?string, failureReason: ?string}
     */
    public function resolve(string $orderId, ?string $customerId, string $externalServiceId): array
    {
        $result = $this->readOrderState($orderId);

        if ($result['state'] === self::STATE_RESOLVED && $result['serviceType'] !== null && $result['serviceId'] !== null) {
            // Idempotent: also covers ZapX versions/edge cases where the pending assignment was not applied.
            $assignment = ['externalServiceId' => $externalServiceId];
            if ($customerId !== null) {
                $assignment['customerId'] = $customerId;
            }
            try {
                $this->client->setAssignment($result['serviceType'], $result['serviceId'], $assignment);
            } catch (ApiException $e) {
                // Another service already carries this externalServiceId: keep the order resolved, but say so.
                if ($e->getErrorCode() !== 'reseller_external_service_id_taken') {
                    throw $e;
                }
                $result['failureReason'] = 'externalServiceId ' . $externalServiceId . ' is assigned to another ZapX service';
            }
        }

        return $result;
    }

    /**
     * @return array{state: string, serviceType: ?string, serviceId: ?string, failureReason: ?string}
     */
    private function readOrderState(string $orderId): array
    {
        try {
            $order = $this->client->getResellerOrder($orderId);
            $status = (string) ($order['status'] ?? self::STATE_PENDING);
            $service = is_array($order['service'] ?? null) ? $order['service'] : null;
            if ($service !== null && isset($service['type'], $service['id'])) {
                return [
                    'state' => self::STATE_RESOLVED,
                    'serviceType' => (string) $service['type'],
                    'serviceId' => (string) $service['id'],
                    'failureReason' => null,
                ];
            }

            return [
                'state' => $status === self::STATE_FAILED ? self::STATE_FAILED : self::STATE_PENDING,
                'serviceType' => null,
                'serviceId' => null,
                'failureReason' => isset($order['failureReason']) ? (string) $order['failureReason'] : null,
            ];
        } catch (ApiException $e) {
            // Fallback: API without `GET /reseller/orders/{id}` (route missing = 404 without a code), or an order that
            // has no reseller row (`reseller_order_not_found`, e.g. placed by an older module version).
            if (!$e->isNotFound() || !in_array($e->getErrorCode(), [null, 'not_found', 'reseller_order_not_found'], true)) {
                throw $e;
            }
        }

        // TODO(contract): drop this fallback once `GET /reseller/orders/{id}` is live everywhere.
        $order = $this->client->getOrder($orderId);
        foreach (($order['items'] ?? []) as $item) {
            $type = $item['resourceType'] ?? null;
            $id = $item['resourceId'] ?? null;
            if (is_string($type) && ServiceTypes::isKnown($type) && is_string($id) && $id !== '') {
                return ['state' => self::STATE_RESOLVED, 'serviceType' => $type, 'serviceId' => $id, 'failureReason' => null];
            }
        }
        $status = (string) ($order['status'] ?? '');
        if (in_array($status, ['failed', 'canceled', 'cancelled', 'refunded'], true)) {
            return ['state' => self::STATE_FAILED, 'serviceType' => null, 'serviceId' => null, 'failureReason' => 'order status ' . $status];
        }

        return ['state' => self::STATE_PENDING, 'serviceType' => null, 'serviceId' => null, 'failureReason' => null];
    }

    /** Reseller-side suspension (flag) plus, by default, stopping the server. Billing with ZAP continues. */
    public function suspend(string $serviceType, string $serviceId, ?string $reason = null, bool $stop = true): void
    {
        $this->client->setSuspension($serviceType, $serviceId, true, $reason ?? 'Suspended by billing system');
        if ($stop && ServiceTypes::supportsPower($serviceType)) {
            $this->powerIgnoringState($serviceType, $serviceId, 'stop');
        }
    }

    public function unsuspend(string $serviceType, string $serviceId, bool $start = true): void
    {
        $this->client->setSuspension($serviceType, $serviceId, false);
        if ($start && ServiceTypes::supportsPower($serviceType)) {
            $this->powerIgnoringState($serviceType, $serviceId, 'start');
        }
    }

    /**
     * Terminate in the billing system = cancel at the end of the ZapX term (ZapX has no immediate deletion via
     * the API), stop the server now, flag it suspended and release the `externalServiceId` so the billing
     * system can provision the same service id again.
     *
     * @param array{rating?: int, feedback?: ?string, stop?: bool} $options
     * @return array{endsAt: ?string, alreadyCancelled: bool}
     */
    public function terminate(string $serviceType, string $serviceId, string $externalServiceId, array $options = []): array
    {
        $endsAt = null;
        $alreadyCancelled = false;

        if (ServiceTypes::supportsBilling($serviceType)) {
            try {
                $billing = $this->client->cancelAtTermEnd(
                    $serviceType,
                    $serviceId,
                    (int) ($options['rating'] ?? 3),
                    $options['feedback'] ?? null
                );
                $endsAt = $billing['billing']['cancellation']['effectiveAt'] ?? ($billing['cancellation']['effectiveAt'] ?? null);
            } catch (ApiException $e) {
                if (!in_array($e->getErrorCode(), ['cancellation_already_pending', 'billing_no_active_subscription'], true)) {
                    throw $e;
                }
                $alreadyCancelled = true;
            }
        }

        if (($options['stop'] ?? true) && ServiceTypes::supportsPower($serviceType)) {
            $this->powerIgnoringState($serviceType, $serviceId, 'stop');
        }

        try {
            $this->client->setSuspension($serviceType, $serviceId, true, 'Terminated in billing system');
            $this->client->setAssignment($serviceType, $serviceId, [
                'externalServiceId' => substr($externalServiceId . ':terminated:' . time(), 0, 191),
            ]);
        } catch (ApiException $e) {
            // The service may already be gone (term ended earlier): nothing left to flag.
            if (!$e->isNotFound()) {
                throw $e;
            }
        }

        return ['endsAt' => is_string($endsAt) ? $endsAt : null, 'alreadyCancelled' => $alreadyCancelled];
    }

    /**
     * Switches the package (`targetPackageKey` = the plan slug of the catalog) and optionally the term.
     * Upgrades are charged to the reseller account immediately.
     *
     * TODO(contract): plan slug and plan-change package key are built by the same helper in ZapX
     * (`buildPlanSlugFromPriceName`); confirm they stay identical.
     */
    public function changePlan(
        string $serviceType,
        string $serviceId,
        string $planSlug,
        ?string $billingCycleSlug = null,
        bool $requestImmediateStart = true
    ): array {
        $target = ['pricingMode' => 'package', 'targetPackageKey' => $planSlug];
        if ($billingCycleSlug !== null && isset(ServiceTypes::BILLING_CYCLE_DAYS[$billingCycleSlug])) {
            $target['targetBillingIntervalCount'] = ServiceTypes::BILLING_CYCLE_DAYS[$billingCycleSlug];
        }
        $body = ['target' => $target];
        if ($requestImmediateStart) {
            $body['requestImmediateStart'] = true;
        }
        $data = $this->client->createPlanChange($serviceType, $serviceId, $body);

        return $data['planChange'] ?? $data;
    }

    /** Power action that treats "already in that state" conflicts as success. */
    public function powerIgnoringState(string $serviceType, string $serviceId, string $action): void
    {
        try {
            $this->client->power($serviceType, $serviceId, $action);
        } catch (ApiException $e) {
            if ($e->getStatus() !== 409) {
                throw $e;
            }
        }
    }

    /**
     * Maps billing-system cycle names to ZapX billing cycle slugs (`null` = not offered by ZapX).
     */
    public static function billingCycleSlug(string $cycle): ?string
    {
        $key = strtolower(str_replace([' ', '_'], '-', trim($cycle)));
        $map = [
            'monthly' => 'monthly',
            'month' => 'monthly',
            '1-month' => 'monthly',
            'quarterly' => 'quarterly',
            '3-months' => 'quarterly',
            'semi-annually' => 'semi-annual',
            'semiannually' => 'semi-annual',
            'semi-annual' => 'semi-annual',
            '6-months' => 'semi-annual',
            'annually' => 'annual',
            'annual' => 'annual',
            'yearly' => 'annual',
            '1-year' => 'annual',
        ];

        return $map[$key] ?? (isset(ServiceTypes::BILLING_CYCLE_DAYS[$key]) ? $key : null);
    }

    private static function describeOrderError(ApiException $e): string
    {
        $message = $e->describe();
        $details = $e->getDetails();
        if (is_array($details) && isset($details['blockingReasons']) && is_array($details['blockingReasons'])) {
            $reasons = [];
            foreach ($details['blockingReasons'] as $reason) {
                if (is_array($reason)) {
                    $reasons[] = trim(($reason['code'] ?? '') . ' ' . ($reason['message'] ?? ''));
                }
            }
            if ($reasons !== []) {
                $message .= ' (' . implode('; ', $reasons) . ')';
            }
        }

        return $message;
    }

    /**
     * Whether a retry needs a new idempotency key. ZapX replays successful answers (incl. `incomplete` /
     * `requires_action`) for 24 h and re-runs known 4xx failures, so only a changed payload under the same key
     * (`422 idempotency_key_reused`, e.g. the product config was edited) needs a new one.
     * `409 order_outcome_unknown` is deliberately NOT final: the order may exist, check the ZapX dashboard first.
     */
    private static function isFinalOrderError(ApiException $e): bool
    {
        return $e->getErrorCode() === 'idempotency_key_reused';
    }
}
