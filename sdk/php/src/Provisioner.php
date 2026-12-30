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
    /** The order exists, but its payment waits for a confirmation (3-D Secure) or failed and can be retried in ZapX. */
    public const STATE_PAYMENT_REQUIRED = 'payment_required';

    /** `externalServiceId` suffix of a terminated service, followed by the unix time (see {@see Reactivator}). */
    public const TERMINATED_MARK = ':terminated:';

    /**
     * `status` values of `GET /orders/{id}` that mean "payment not confirmed yet" (`processing` = the checkout waits
     * for the payment, e.g. a 3-D Secure challenge; a paid order moves on to `provisioning` / `active`).
     */
    private const UNPAID_ORDER_STATUSES = ['processing', 'awaiting_payment', 'incomplete', 'requires_action', 'requires_payment_method', 'payment_failed', 'unpaid', 'open'];

    /** `configuration` keys that already decide what runs on a gameserver. */
    private const VARIANT_CONFIGURATION_KEYS = ['gameVariantSlug', 'gameVariantId', 'serverTypeId', 'modpackId', 'modpackVersionId'];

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
     * @return array{state: string, orderId: ?string, customerId: string, serviceType: ?string, serviceId: ?string, adopted: bool, message: ?string}
     *
     * `state` is `resolved` (service exists and is assigned), `pending` (paid, still provisioning: resolve later via
     * {@see resolve()}) or `payment_required` (order placed, payment needs a confirmation in the ZapX dashboard:
     * keep the order id, never order again with a new key, resolve later; `message` says what to do).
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
                'message' => null,
            ];
        }

        // 3. Order with the reseller block. ZapX checks reseller status, end customer and externalServiceId before
        //    anything is charged, stores a pending assignment and links the service to the end customer before it
        //    sends `service.ready`.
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
        if ($status === 'requires_action' || $status === 'incomplete') {
            // The pending assignment of this order already holds the externalServiceId: a new order would be refused
            // with `reseller_external_service_id_taken`. Keep this order; it resolves once it is paid in ZapX, or
            // fails (expired / 24 h) and frees the id for a new order.
            return [
                'state' => self::STATE_PAYMENT_REQUIRED,
                'orderId' => $orderId,
                'customerId' => $customerId,
                'serviceType' => null,
                'serviceId' => null,
                'adopted' => false,
                'message' => self::paymentMessage($orderId, $status),
            ];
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
                    'message' => null,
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
            'message' => null,
        ];
    }

    /**
     * Checks whether the service of an order exists yet and makes sure it is assigned.
     *
     * `state`: `resolved`, `pending`, `failed` (order is final, place a new one with a new idempotency key) or, with
     * `$checkPayment`, `payment_required` (still pending and not paid; `failureReason` says what to do).
     *
     * @return array{state: string, serviceType: ?string, serviceId: ?string, failureReason: ?string}
     */
    public function resolve(string $orderId, ?string $customerId, string $externalServiceId, bool $checkPayment = false): array
    {
        $result = $this->readOrderState($orderId);

        if ($result['state'] === self::STATE_PENDING && $checkPayment) {
            try {
                $order = $this->client->getOrder($orderId);
                $status = strtolower((string) ($order['status'] ?? ''));
                if (in_array($status, self::UNPAID_ORDER_STATUSES, true)) {
                    $result['state'] = self::STATE_PAYMENT_REQUIRED;
                    $result['failureReason'] = self::paymentMessage($orderId, $status);
                }
            } catch (ApiException $e) {
                // Payment state is informational; the order stays pending.
            }
        }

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
     * `GET /reseller/orders/{orderId}`. `service` may be set while `status` is `failed` (e.g. the service exists but
     * its externalServiceId is taken); a module then keeps the order failed and shows the reason.
     *
     * @return array{state: string, serviceType: ?string, serviceId: ?string, failureReason: ?string}
     */
    private function readOrderState(string $orderId): array
    {
        $order = $this->client->getResellerOrder($orderId);
        $status = (string) ($order['status'] ?? self::STATE_PENDING);
        $service = is_array($order['service'] ?? null) ? $order['service'] : null;
        $reason = isset($order['failureReason']) && $order['failureReason'] !== null ? (string) $order['failureReason'] : null;

        if ($status === self::STATE_FAILED) {
            $failure = self::describeFailure($reason);
            if ($service !== null && isset($service['type'], $service['id'])) {
                // The service exists (and is billed) but could not be linked: name it, so it is not forgotten.
                $failure .= '; ZapX service ' . $service['type'] . ' ' . $service['id'] . ' exists and is not linked to this '
                    . 'billing service, assign or cancel it in the ZapX dashboard';
            }

            return ['state' => self::STATE_FAILED, 'serviceType' => null, 'serviceId' => null, 'failureReason' => $failure];
        }
        if ($service !== null && isset($service['type'], $service['id'])) {
            return [
                'state' => self::STATE_RESOLVED,
                'serviceType' => (string) $service['type'],
                'serviceId' => (string) $service['id'],
                'failureReason' => null,
            ];
        }

        return ['state' => self::STATE_PENDING, 'serviceType' => null, 'serviceId' => null, 'failureReason' => null];
    }

    private static function describeFailure(?string $reason): string
    {
        switch ($reason) {
            case null:
            case '':
                return 'unknown reason';
            case 'service_not_ready_within_24h':
                return 'no service was created within 24 hours (service_not_ready_within_24h); check the order in the ZapX dashboard';
            case 'reseller_external_service_id_taken':
                return 'the externalServiceId is already linked to another ZapX service (reseller_external_service_id_taken)';
            case 'order_not_found':
                return 'the order no longer exists (order_not_found)';
        }
        if (strpos($reason, 'order_') === 0) {
            return 'the order was ' . substr($reason, 6) . ' (' . $reason . ')';
        }

        return $reason;
    }

    private static function paymentMessage(string $orderId, string $status): string
    {
        return $status === 'requires_action'
            ? 'The payment of ZapX order ' . $orderId . ' needs an additional confirmation (3-D Secure). Confirm it in the '
                . 'ZapX dashboard (Billing), or cancel the order there. Once paid, the service is linked automatically. '
                . 'Tip: use a payment method without challenges or account balance for API orders.'
            : 'The payment of ZapX order ' . $orderId . ' did not go through (status ' . $status . '). Pay the open invoice '
                . 'in the ZapX dashboard (Billing) or fix the payment method; the service is linked automatically once paid. '
                . 'An unpaid order fails after 24 hours, then "Create" places a new one.';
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
     * @param array{rating?: ?int, feedback?: ?string, stop?: bool} $options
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
                    isset($options['rating']) ? (int) $options['rating'] : null,
                    $options['feedback'] ?? null
                );
                $endsAt = $billing['billing']['cancellation']['effectiveAt'] ?? null;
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
                'externalServiceId' => substr($externalServiceId . self::TERMINATED_MARK . time(), 0, 191),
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
     * Switches the package and optionally the term. Upgrades are charged to the reseller account immediately.
     *
     * The package key is not the same for every product: some accept the catalog `planSlug` (e.g. `dbot-2gb`), others
     * the name based key of `GET /<type>/{id}/plan-change-options` (e.g. `middle` for `ts-30`). Every candidate is
     * checked with `plan-change-preview` (no side effects) and the first accepted one is used.
     *
     * @return array<string, mixed> `planChange` of the answer (`changeId`, `status`, `hostedInvoiceUrl`, ...)
     */
    public function changePlan(
        string $serviceType,
        string $serviceId,
        string $planSlug,
        ?string $billingCycleSlug = null,
        bool $requestImmediateStart = true,
        ?string $productSlug = null
    ): array {
        $interval = $billingCycleSlug !== null && isset(ServiceTypes::BILLING_CYCLE_DAYS[$billingCycleSlug])
            ? ServiceTypes::BILLING_CYCLE_DAYS[$billingCycleSlug]
            : null;
        $lastError = null;
        $candidates = [$planSlug];
        for ($i = 0; $i < count($candidates); $i++) {
            $key = $candidates[$i];
            $target = ['pricingMode' => 'package', 'targetPackageKey' => $key];
            if ($interval !== null) {
                $target['targetBillingIntervalCount'] = $interval;
            }
            try {
                $preview = $this->client->previewPlanChange($serviceType, $serviceId, ['target' => $target]);
            } catch (ApiException $e) {
                if ($e->getStatus() !== 400 && $e->getStatus() !== 422) {
                    throw $e;
                }
                $lastError = $e;
                if ($i === 0) {
                    // The plan slug was refused: add the name based keys of the plan-change options.
                    try {
                        $candidates = $this->packageKeyCandidates($serviceType, $serviceId, $planSlug, $productSlug);
                    } catch (ApiException $optionsError) {
                        // Keep the original refusal as the reason.
                    }
                }
                continue;
            }
            $preview = $preview['preview'] ?? $preview;
            if (isset($preview['allowed']) && $preview['allowed'] === false) {
                $reasons = [];
                foreach ((array) ($preview['blockingReasons'] ?? []) as $reason) {
                    $reasons[] = is_array($reason) ? trim(($reason['code'] ?? '') . ' ' . ($reason['message'] ?? '')) : (string) $reason;
                }
                throw new ProvisioningException('ZapX refuses the plan change to "' . $planSlug . '": ' . ($reasons !== [] ? implode('; ', $reasons) : 'not allowed'));
            }
            $body = ['target' => $target];
            if ($requestImmediateStart) {
                $body['requestImmediateStart'] = true;
            }
            $data = $this->client->createPlanChange($serviceType, $serviceId, $body);

            return $data['planChange'] ?? $data;
        }

        throw new ProvisioningException(
            'Plan "' . $planSlug . '" is not a plan change target of ' . $serviceType . ' ' . $serviceId
            . ($lastError !== null ? ' (' . $lastError->describe() . ')' : ''),
            false,
            null,
            $lastError
        );
    }

    /**
     * Package keys to try for a catalog plan: the plan slug itself, then the key of the plan-change option whose
     * label is the catalog name of the plan (needs `$productSlug`).
     *
     * @return string[]
     */
    public function packageKeyCandidates(string $serviceType, string $serviceId, string $planSlug, ?string $productSlug = null): array
    {
        $candidates = [$planSlug];
        $options = $this->client->getPlanChangeOptions($serviceType, $serviceId);
        $options = $options['options'] ?? $options;
        $targets = is_array($options['packageTargets'] ?? null) ? $options['packageTargets'] : [];
        if ($productSlug !== null && $productSlug !== '') {
            foreach ($this->client->listPlans($productSlug) as $plan) {
                if (($plan['planSlug'] ?? null) !== $planSlug) {
                    continue;
                }
                foreach ($targets as $target) {
                    if (isset($target['key'], $target['label']) && (string) $target['label'] === (string) ($plan['name'] ?? '')) {
                        $candidates[] = (string) $target['key'];
                    }
                }
            }
        }

        return array_values(array_unique($candidates));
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
     * Adds the game variant (`variants[].gameVariantSlug` of `GET /games`) to an order body.
     *
     * `$choice` is what was picked for this one service and always wins. `$default` is the product setting; it steps back
     * when `configuration` already picks a variant or modpack (the way 1.0.0 did it: `configuration.gameVariantSlug`).
     *
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    public static function withGameVariant(array $order, string $choice, string $default = ''): array
    {
        $configuration = is_array($order['configuration'] ?? null) ? $order['configuration'] : [];
        if ($choice !== '') {
            // ZapX refuses two variants in one order.
            unset($configuration['gameVariantSlug'], $configuration['gameVariantId'], $configuration['serverTypeId']);
            if (isset($order['configuration'])) {
                $order['configuration'] = $configuration;
            }
            $order['gameVariantSlug'] = $choice;
        } elseif ($default !== '' && array_intersect_key($configuration, array_flip(self::VARIANT_CONFIGURATION_KEYS)) === []) {
            $order['gameVariantSlug'] = $default;
        }

        return $order;
    }

    /** Label of a variant for a dropdown, e.g. `Valheim Plus (from 3 GB RAM)`. @param array<string, mixed> $variant */
    public static function gameVariantLabel(array $variant): string
    {
        $label = (string) ($variant['name'] ?? $variant['gameVariantSlug'] ?? '');
        $needs = [];
        if (!empty($variant['minRamMb'])) {
            $needs[] = round($variant['minRamMb'] / 1024, 1) . ' GB RAM';
        }
        if (!empty($variant['minDiskMb'])) {
            $needs[] = round($variant['minDiskMb'] / 1024, 1) . ' GB storage';
        }

        return $label . ($needs !== [] ? ' (from ' . implode(', ', $needs) . ')' : '');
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
