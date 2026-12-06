<?php

declare(strict_types=1);

namespace ZapX\Reseller;

/**
 * Provisioning failed for a reason the billing module should show to the admin (payment needs action,
 * order blocked, order failed).
 *
 * `requiresNewIdempotencyKey()` is true when the order behind the current idempotency key is final
 * (failed payment, failed provisioning): a retry has to use a new key, otherwise ZapX replays the old answer.
 */
final class ProvisioningException extends \RuntimeException
{
    private bool $requiresNewKey;

    private ?string $orderId;

    public function __construct(string $message, bool $requiresNewKey = false, ?string $orderId = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->requiresNewKey = $requiresNewKey;
        $this->orderId = $orderId;
    }

    public function requiresNewIdempotencyKey(): bool
    {
        return $this->requiresNewKey;
    }

    public function getOrderId(): ?string
    {
        return $this->orderId;
    }
}
