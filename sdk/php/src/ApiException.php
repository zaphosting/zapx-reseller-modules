<?php

declare(strict_types=1);

namespace ZapX\Reseller;

/**
 * Error answer of the ZapX API (`{ "success": false, "error": "...", "code": "...", "details": ... }`) or a
 * transport failure (status 0).
 */
class ApiException extends \RuntimeException
{
    /** @var int HTTP status, 0 for network/transport errors */
    private int $status;

    private ?string $errorCode;

    /** @var mixed */
    private $details;

    private ?int $retryAfter;

    private string $method;

    private string $path;

    /**
     * @param mixed $details
     */
    public function __construct(
        string $message,
        int $status,
        ?string $errorCode = null,
        $details = null,
        ?int $retryAfter = null,
        string $method = '',
        string $path = '',
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $status, $previous);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->details = $details;
        $this->retryAfter = $retryAfter;
        $this->method = $method;
        $this->path = $path;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    /** Stable machine-readable code of the API (e.g. `reseller_external_id_taken`, `api_rate_limited`). */
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    /** @return mixed */
    public function getDetails()
    {
        return $this->details;
    }

    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function isNetworkError(): bool
    {
        return $this->status === 0;
    }

    public function isNotFound(): bool
    {
        return $this->status === 404;
    }

    public function isConflict(): bool
    {
        return $this->status === 409;
    }

    public function isRateLimited(): bool
    {
        return $this->status === 429;
    }

    /** One line for logs and billing-system error messages: `ZapX API 409 reseller_external_id_taken: ...`. */
    public function describe(): string
    {
        $prefix = $this->status === 0 ? 'ZapX API network error' : 'ZapX API ' . $this->status;
        if ($this->errorCode !== null && $this->errorCode !== '') {
            $prefix .= ' ' . $this->errorCode;
        }

        return $prefix . ': ' . $this->getMessage();
    }
}
