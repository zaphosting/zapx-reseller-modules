<?php

declare(strict_types=1);

namespace ZapX\Reseller;

/**
 * Brings a terminated service back into the billing system: takes back a cancellation while the term still runs, or
 * resumes the service with a new term while ZapX still keeps the data of the ended one (7 days).
 *
 * A resume CHARGES THE RESELLER ACCOUNT AT ONCE. {@see reactivate()} therefore needs the price somebody has seen and
 * confirmed; call it from a deliberate admin action, never as a side effect of another call.
 */
final class Reactivator
{
    /** The term has ended, the data is still there: a new term can be started for `priceCents`. */
    public const STATE_RESUMABLE = 'resumable';
    /** Cancelled, the paid term still runs until `endsAt`: the cancellation can be taken back without a charge now. */
    public const STATE_CANCELLATION_PENDING = 'cancellation_pending';
    /** The subscription runs normally (nothing to pay or to take back, at most the link is missing). */
    public const STATE_ACTIVE = 'active';
    /** Cannot be brought back, `message` says why. */
    public const STATE_UNAVAILABLE = 'unavailable';

    public const RESULT_ACTIVATED = 'activated';
    public const RESULT_CANCELLATION_REVOKED = 'cancellation_revoked';
    /** Nothing had to be paid or revoked, the service was only linked again. */
    public const RESULT_LINKED = 'linked';
    public const RESULT_PAYMENT_REQUIRED = 'payment_required';

    /** `code` values of an offer that is not available although the term is over (every other code: still running). */
    private const ENDED_CODES = [
        'service_data_deleted', 'resume_unpaid_invoice', 'resume_not_available', 'resume_started_as_pause',
        'resume_reinstalls_disk', 'resume_temporarily_unavailable', 'service_held',
    ];

    private Client $client;

    private int $startAttempts;

    private int $startIntervalSeconds;

    /** @var callable fn(int $seconds): void */
    private $sleeper;

    /**
     * @param array{startAttempts?: int, startIntervalSeconds?: int, sleeper?: callable} $options
     */
    public function __construct(Client $client, array $options = [])
    {
        $this->client = $client;
        $this->startAttempts = max(1, (int) ($options['startAttempts'] ?? 6));
        $this->startIntervalSeconds = max(1, (int) ($options['startIntervalSeconds'] ?? 4));
        $this->sleeper = $options['sleeper'] ?? static function (int $seconds): void {
            if ($seconds > 0) {
                sleep($seconds);
            }
        };
    }

    /**
     * The ZapX service a billing service had before "Terminate" ({@see Provisioner::terminate()} renames its
     * `externalServiceId` to `<id>:terminated:<time>`). The latest one wins; null when ZapX no longer knows any.
     *
     * @return array{0: string, 1: string}|null [serviceType, serviceId]
     */
    public function findTerminatedService(string $externalServiceId, ?string $customerId = null): ?array
    {
        $prefix = $externalServiceId . Provisioner::TERMINATED_MARK;
        $latest = -1;
        $found = null;
        foreach ($this->client->listAssignments($customerId !== null && $customerId !== '' ? ['customerId' => $customerId] : []) as $assignment) {
            $external = (string) ($assignment['externalServiceId'] ?? '');
            if (strpos($external, $prefix) !== 0 || !isset($assignment['serviceType'], $assignment['serviceId'])) {
                continue;
            }
            $time = (int) substr($external, strlen($prefix));
            if ($time > $latest) {
                $latest = $time;
                $found = [(string) $assignment['serviceType'], (string) $assignment['serviceId']];
            }
        }

        return $found;
    }

    /**
     * What bringing the service back means right now. Read only.
     *
     * - `priceCents`: charged at once by {@see reactivate()} (only `resumable`; 0 = free, see `renewalPriceCents`)
     * - `payable`: false = neither a usable payment method nor enough balance on the reseller account
     * - `termDays`: length of the new term
     * - `paymentUrl`: open invoice of a resume that was already started. For the owner of the ZapX account only, never
     *   show it to an end customer.
     * - `message`: one line for the admin
     *
     * @return array{state: string, code: ?string, message: string, priceCents: ?int, currency: ?string, payable: bool, termDays: ?int, renewalPriceCents: ?int, dataDeletesAt: ?string, endsAt: ?string, paymentUrl: ?string}
     */
    public function status(string $serviceType, string $serviceId): array
    {
        $status = [
            'state' => self::STATE_UNAVAILABLE, 'code' => null, 'message' => '', 'priceCents' => null, 'currency' => null,
            'payable' => false, 'termDays' => null, 'renewalPriceCents' => null, 'dataDeletesAt' => null, 'endsAt' => null,
            'paymentUrl' => null,
        ];
        if (ServiceTypes::supportsResume($serviceType)) {
            $offer = $this->client->getResumeOffer($serviceType, $serviceId);
            if (!empty($offer['available'])) {
                return $this->resumableStatus($status, $offer);
            }
            $status['code'] = isset($offer['code']) ? (string) $offer['code'] : null;
            $status['message'] = (string) ($offer['reason'] ?? 'The service cannot be resumed.');
            if ($status['code'] !== 'service_not_ended') {
                return $status;
            }
        } else {
            // Dedicated servers: a pending cancellation can be taken back, an ended one is final.
            $status['message'] = 'A service of type ' . $serviceType . ' cannot be brought back after its term has ended.';
            if (!ServiceTypes::supportsBilling($serviceType)) {
                return $status;
            }
        }

        $billing = $this->client->getBilling($serviceType, $serviceId);
        $billing = $billing['billing'] ?? $billing;
        if (!empty($billing['cancellation']['pending'])) {
            $status['state'] = self::STATE_CANCELLATION_PENDING;
            $status['endsAt'] = isset($billing['cancellation']['effectiveAt']) ? (string) $billing['cancellation']['effectiveAt'] : null;
            $status['message'] = 'Cancelled, the paid term runs until ' . self::day($status['endsAt'])
                . '. Taking the cancellation back costs nothing now; the service then renews at the end of the term.';
        } elseif (in_array($billing['subscription']['status'] ?? null, ['active', 'trialing', 'past_due'], true)) {
            $status['state'] = self::STATE_ACTIVE;
            $status['message'] = 'The ZapX subscription is running, nothing has to be paid.';
        }

        return $status;
    }

    /**
     * Whether the term behind a {@see status()} answer is over, resumable or not. Lifting the suspension flag of such a
     * service does not bring it back.
     *
     * @param array<string, mixed> $status
     */
    public static function hasEnded(array $status): bool
    {
        return $status['state'] === self::STATE_RESUMABLE || in_array($status['code'], self::ENDED_CODES, true);
    }

    /**
     * Brings the service back and links it to `$externalServiceId` again (end customer, suspension flag off, start).
     * What happens depends on the state at this moment, see {@see status()}; a new term is only started when
     * `$confirmedPriceCents` is the price it costs now. Safe to call again: ZapX never starts a second term.
     *
     * With `payment_required` the new term waits for its payment and nothing was linked: pay on `paymentUrl` (reseller
     * only) and call this method again.
     *
     * Options: `customerId` = end customer to assign, `unsuspend: false` = keep the suspension flag and leave the server
     * off (the billing service itself is still suspended), `start: false` = do not start it.
     *
     * @param array{customerId?: ?string, unsuspend?: bool, start?: bool} $options
     * @return array{result: string, priceCents: int, currency: ?string, paymentUrl: ?string, started: bool, message: string}
     *
     * @throws ProvisioningException|ApiException
     */
    public function reactivate(string $serviceType, string $serviceId, string $externalServiceId, ?int $confirmedPriceCents = null, array $options = []): array
    {
        $status = $this->status($serviceType, $serviceId);
        if ($status['state'] === self::STATE_UNAVAILABLE) {
            throw new ProvisioningException('The ZapX service cannot be brought back: ' . $status['message']);
        }
        // Before any money moves: the service must be linkable afterwards.
        $holder = $this->client->findAssignmentByExternalServiceId($externalServiceId);
        if ($holder !== null && ((string) $holder['serviceId'] !== $serviceId || (string) $holder['serviceType'] !== $serviceType)) {
            throw new ProvisioningException('This billing service already has another ZapX service (' . $holder['serviceType'] . ' ' . $holder['serviceId'] . '). Nothing was charged.');
        }

        $result = ['result' => self::RESULT_LINKED, 'priceCents' => 0, 'currency' => null, 'paymentUrl' => null, 'started' => false, 'message' => ''];
        if ($status['state'] === self::STATE_CANCELLATION_PENDING) {
            try {
                $this->client->revokeCancellation($serviceType, $serviceId);
            } catch (ApiException $e) {
                throw self::explain($e, $serviceType);
            }
            $result['result'] = self::RESULT_CANCELLATION_REVOKED;
            $result['message'] = 'The cancellation was taken back, the service renews at the end of its term.';
        } elseif ($status['state'] === self::STATE_RESUMABLE) {
            $price = (int) $status['priceCents'];
            if ($confirmedPriceCents !== $price) {
                throw new ProvisioningException(
                    'Nothing was charged: resuming costs ' . self::money($price, $status['currency']) . ' now'
                    . ($confirmedPriceCents !== null ? ', not the confirmed ' . self::money($confirmedPriceCents, $status['currency']) : ' and was not confirmed')
                    . '. Check the price and confirm again.'
                );
            }
            $paid = $this->payResume($serviceType, $serviceId, $price);
            $result['priceCents'] = $price;
            $result['currency'] = $status['currency'];
            if ($paid['status'] !== 'activated') {
                $result['result'] = self::RESULT_PAYMENT_REQUIRED;
                $result['paymentUrl'] = $paid['paymentUrl'];
                $result['message'] = 'The new term waits for its payment of ' . self::money($price, $status['currency'])
                    . ($paid['requiresAction'] ? ' (3-D Secure confirmation needed)' : ' (the payment did not go through)')
                    . '. Pay the open invoice in the ZapX dashboard (Billing), then resume again to link the service. '
                    . 'An unpaid new term expires after about a day.';

                return $result;
            }
            $result['result'] = self::RESULT_ACTIVATED;
            $result['message'] = 'The service was resumed, ' . self::money($price, $status['currency']) . ' charged to the ZapX account.';
        } else {
            $result['message'] = 'The service was linked again, nothing was charged.';
        }

        try {
            $assignment = ['externalServiceId' => $externalServiceId];
            if (!empty($options['customerId'])) {
                $assignment['customerId'] = (string) $options['customerId'];
            }
            $this->client->setAssignment($serviceType, $serviceId, $assignment);
            if ($options['unsuspend'] ?? true) {
                $this->client->setSuspension($serviceType, $serviceId, false);
            }
        } catch (ApiException $e) {
            throw new ProvisioningException($result['message'] . ' Linking it failed (' . $e->describe() . '); resume again to link it, that costs nothing.', false, null, $e);
        }
        if (($options['unsuspend'] ?? true) && ($options['start'] ?? true)) {
            $result['started'] = $this->startWhenReady($serviceType, $serviceId);
            if (!$result['started']) {
                $result['message'] .= ' It could not be started yet, start it in a few minutes.';
            }
        }

        return $result;
    }

    /**
     * Opt-in automation for "unsuspend after a paid invoice": resumes an ended service at the current price, but only
     * for a term as long as the one the billing system sells (`$termDays`).
     *
     * @param array{customerId?: ?string, start?: bool} $options
     * @return array<string, mixed>|null result of {@see reactivate()}, null when the service has not ended
     *
     * @throws ProvisioningException|ApiException when it has ended and was not resumed
     */
    public function resumeIfEnded(string $serviceType, string $serviceId, string $externalServiceId, int $termDays, array $options = []): ?array
    {
        if (!ServiceTypes::supportsResume($serviceType)) {
            return null;
        }
        $status = $this->status($serviceType, $serviceId);
        if ($status['state'] !== self::STATE_RESUMABLE) {
            return null;
        }
        if ($status['termDays'] !== $termDays) {
            throw new ProvisioningException(
                'The ZapX term of this service has ended and was not resumed automatically: a new term is '
                . ($status['termDays'] ?? '?') . ' days long, the billing cycle of this service is ' . $termDays . ' days. Resume it by hand.'
            );
        }
        if (!$status['payable']) {
            throw new ProvisioningException('The service was not resumed automatically. ' . $status['message']);
        }
        $result = $this->reactivate($serviceType, $serviceId, $externalServiceId, $status['priceCents'], $options);
        if ($result['result'] === self::RESULT_PAYMENT_REQUIRED) {
            throw new ProvisioningException($result['message']);
        }

        return $result;
    }

    public static function money(int $cents, ?string $currency): string
    {
        return number_format($cents / 100, 2, '.', '') . ($currency !== null && $currency !== '' ? ' ' . strtoupper($currency) : '');
    }

    /**
     * @param array<string, mixed> $status
     * @param array<string, mixed> $offer
     * @return array<string, mixed>
     */
    private function resumableStatus(array $status, array $offer): array
    {
        $price = (int) $offer['priceCents'];
        $currency = isset($offer['currency']) ? (string) $offer['currency'] : null;
        $payment = is_array($offer['payment'] ?? null) ? $offer['payment'] : [];
        $free = is_array($offer['freeResume'] ?? null) ? $offer['freeResume'] : null;
        $open = is_array($offer['awaitingPayment'] ?? null) ? $offer['awaitingPayment'] : null;

        $status['state'] = self::STATE_RESUMABLE;
        $status['priceCents'] = $price;
        $status['currency'] = $currency;
        $status['payable'] = !empty($payment['payable']);
        $status['termDays'] = self::termDays($offer['billingInterval'] ?? null, $offer['billingIntervalCount'] ?? null);
        $status['dataDeletesAt'] = isset($offer['dataDeletesAt']) ? (string) $offer['dataDeletesAt'] : null;

        if ($free !== null) {
            $status['renewalPriceCents'] = (int) ($free['renewalPriceCents'] ?? 0);
            $message = 'Ended by an immediate cancellation. Until ' . self::minute($free['availableUntil'] ?? null)
                . ' the paid term can be continued free of charge; it runs until ' . self::day($free['paidUntil'] ?? null)
                . (!empty($free['endsAt'])
                    ? ' and ends then.'
                    : ' and then renews for ' . self::money($status['renewalPriceCents'], $currency) . '.');
        } elseif ($open !== null) {
            $status['paymentUrl'] = isset($open['paymentUrl']) ? (string) $open['paymentUrl'] : null;
            $message = 'A new term was already started, its first invoice of ' . self::money((int) $open['amountDueCents'], $currency)
                . ' is open. Resuming again retries that payment.';
        } else {
            $credit = (int) ($payment['creditAppliedCents'] ?? 0);
            $message = 'The term has ended. A new term' . ($status['termDays'] !== null ? ' of ' . $status['termDays'] . ' days' : '')
                . ' costs ' . self::money($price, $currency)
                . ($credit > 0 ? ' (' . self::money($credit, $currency) . ' of it from the account balance)' : '')
                . ', charged to your ZapX account at once.';
        }
        if (!$status['payable']) {
            $message .= ' It cannot be paid right now: add a card to the ZapX account or top up its balance first.';
        }
        $status['message'] = $message . ($status['dataDeletesAt'] !== null ? ' The data is deleted on ' . self::minute($status['dataDeletesAt']) . '.' : '');

        return $status;
    }

    /**
     * The charge itself. A lost answer (timeout, gateway error) is cleared up by reading the state again.
     *
     * @return array{status: string, requiresAction: bool, paymentUrl: ?string}
     */
    private function payResume(string $serviceType, string $serviceId, int $priceCents): array
    {
        try {
            $answer = $this->client->resumeService($serviceType, $serviceId, $priceCents);
        } catch (ApiException $e) {
            if (!in_array($e->getStatus(), [0, 502, 504], true)) {
                throw self::explain($e, $serviceType);
            }
            try {
                $now = $this->status($serviceType, $serviceId);
            } catch (ApiException $ignored) {
                $now = null;
            }
            if ($now !== null && $now['state'] === self::STATE_ACTIVE) {
                return ['status' => 'activated', 'requiresAction' => false, 'paymentUrl' => null];
            }
            throw new ProvisioningException(
                'ZapX did not answer the resume in time (' . $e->describe() . '). Wait a minute, check the state and resume again; a second term is never started.',
                false,
                null,
                $e
            );
        }

        return [
            'status' => (string) ($answer['status'] ?? ''),
            'requiresAction' => !empty($answer['requiresAction']),
            'paymentUrl' => isset($answer['paymentUrl']) ? (string) $answer['paymentUrl'] : null,
        ];
    }

    /** ZapX lifts its own suspension a moment after the payment; until then "start" answers `409 service_suspended`. */
    private function startWhenReady(string $serviceType, string $serviceId): bool
    {
        for ($attempt = 1; $attempt <= $this->startAttempts; $attempt++) {
            try {
                $this->client->power($serviceType, $serviceId, 'start');

                return true;
            } catch (ApiException $e) {
                if ($e->getStatus() !== 409) {
                    return false;
                }
                if (!in_array($e->getErrorCode(), ['service_suspended', 'service_busy'], true)) {
                    return true; // already running
                }
            }
            if ($attempt < $this->startAttempts) {
                ($this->sleeper)($this->startIntervalSeconds);
            }
        }

        return false;
    }

    private static function explain(ApiException $e, string $serviceType): ProvisioningException
    {
        $hint = '';
        if (in_array($e->getErrorCode(), ['api_permission_denied', 'api_service_grant_denied'], true)) {
            $hint = ' The API token needs the permissions ' . $serviceType . '.billing.renew and orders.create.';
        } elseif (in_array($e->getErrorCode(), ['no_payment_method', 'payment_method_required', 'payment_method_type_not_offered'], true)) {
            $hint = ' Add a card to the ZapX account or top up its balance (Settings > Reseller > Balance).';
        }

        return new ProvisioningException($e->describe() . $hint, false, null, $e);
    }

    /**
     * @param mixed $interval
     * @param mixed $count
     */
    private static function termDays($interval, $count): ?int
    {
        $days = ['day' => 1, 'week' => 7, 'month' => 30, 'year' => 365][(string) $interval] ?? null;

        return $days !== null && (int) $count > 0 ? $days * (int) $count : null;
    }

    /** @param mixed $iso */
    private static function day($iso): string
    {
        return substr(self::minute($iso), 0, 10);
    }

    /** @param mixed $iso */
    private static function minute($iso): string
    {
        $time = is_string($iso) ? strtotime($iso) : false;

        return $time !== false ? gmdate('Y-m-d H:i', $time) . ' UTC' : 'unknown';
    }
}
