<?php

declare(strict_types=1);

namespace ZapX\Reseller;

/**
 * Verifies ZapX webhook deliveries.
 *
 * Header `X-ZapX-Webhook-Signature: t=<unix seconds>,v1=<hex>`; `v1` is the hex HMAC-SHA256 of `<t>.<raw body>`
 * keyed with the whole webhook secret (`zapx_whsec_...`). Always verify against the raw request body, never
 * re-serialized JSON, and reject old timestamps against replays.
 */
final class WebhookVerifier
{
    public const SIGNATURE_HEADER = 'X-ZapX-Webhook-Signature';
    public const EVENT_HEADER = 'X-ZapX-Webhook-Event';
    public const ID_HEADER = 'X-ZapX-Webhook-Id';

    private string $secret;

    private int $toleranceSeconds;

    public function __construct(string $secret, int $toleranceSeconds = 300)
    {
        if ($secret === '') {
            throw new \InvalidArgumentException('Webhook secret must not be empty');
        }
        $this->secret = $secret;
        $this->toleranceSeconds = $toleranceSeconds;
    }

    /**
     * @throws WebhookSignatureException when the signature is missing, malformed, wrong or too old
     */
    public function verify(string $rawBody, ?string $signatureHeader, ?int $now = null): void
    {
        if ($signatureHeader === null || trim($signatureHeader) === '') {
            throw new WebhookSignatureException('Missing ' . self::SIGNATURE_HEADER . ' header');
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signatureHeader) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) !== 2) {
                continue;
            }
            if ($pair[0] === 't' && ctype_digit($pair[1])) {
                $timestamp = (int) $pair[1];
            } elseif ($pair[0] === 'v1') {
                $signatures[] = strtolower($pair[1]);
            }
        }

        if ($timestamp === null || $signatures === []) {
            throw new WebhookSignatureException('Malformed ' . self::SIGNATURE_HEADER . ' header');
        }

        $now = $now ?? time();
        if ($this->toleranceSeconds > 0 && abs($now - $timestamp) > $this->toleranceSeconds) {
            throw new WebhookSignatureException('Webhook timestamp outside the tolerance window');
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $this->secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return;
            }
        }

        throw new WebhookSignatureException('Webhook signature mismatch');
    }

    /** True/false variant of {@see verify()}. */
    public function isValid(string $rawBody, ?string $signatureHeader, ?int $now = null): bool
    {
        try {
            $this->verify($rawBody, $signatureHeader, $now);

            return true;
        } catch (WebhookSignatureException $e) {
            return false;
        }
    }

    /**
     * Verifies and decodes a delivery: `{ id, type, createdAt, service: {type,id}|null, data: {...} }`.
     *
     * @return array<string, mixed>
     */
    public function parse(string $rawBody, ?string $signatureHeader, ?int $now = null): array
    {
        $this->verify($rawBody, $signatureHeader, $now);
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new WebhookSignatureException('Webhook body is not a JSON object');
        }

        return $payload;
    }

    /** Builds a signature header (tests, local replays). */
    public static function sign(string $secret, string $rawBody, ?int $timestamp = null): string
    {
        $timestamp = $timestamp ?? time();

        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    }
}
