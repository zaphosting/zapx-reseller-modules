<?php

declare(strict_types=1);

namespace ZapX\Reseller;

/**
 * Small, dependency-free client for the ZapX Public API (`/api/v1`), focused on what billing modules need:
 * reseller end customers and assignments, orders, catalog, power, plan changes and cancellation.
 *
 * - Auth: `Authorization: Bearer <API token>` (create the token in the ZapX dashboard, API access).
 * - Every success answer is `{ "success": true, "data": ... }`; methods return `data`.
 * - Errors throw {@see ApiException} with the HTTP status and the API `code`.
 * - `429` is retried after `Retry-After` (capped), network errors / 502-504 are retried for idempotent
 *   requests (GET/PUT/DELETE, or any request sent with an `Idempotency-Key`).
 */
final class Client
{
    public const VERSION = '1.1.0';

    public const DEFAULT_BASE_URL = 'https://zap-hosting.com/api/v1';

    private string $token;

    private string $baseUrl;

    private int $timeout;

    /** Read timeout of `POST /orders` and `billing/resume` (payment + checkout can take longer than other calls). */
    private int $orderTimeout;

    private int $connectTimeout;

    private int $maxRetries;

    private int $maxRetryAfter;

    private string $userAgent;

    /** @var callable|null fn(string $method, string $url, array $headers, ?string $body, int $timeout, int $connectTimeout): array{status:int, headers:array<string,string>, body:string} */
    private $transport;

    /** @var callable|null fn(array $entry): void, entry = method, path, status, durationMs, requestBody, responseBody, error */
    private $logger;

    /** @var callable fn(int $seconds): void */
    private $sleeper;

    /**
     * @param array{
     *   timeout?: int,
     *   orderTimeout?: int,
     *   connectTimeout?: int,
     *   maxRetries?: int,
     *   maxRetryAfter?: int,
     *   userAgent?: string,
     *   transport?: callable,
     *   logger?: callable,
     *   sleeper?: callable
     * } $options
     */
    public function __construct(string $token, string $baseUrl = self::DEFAULT_BASE_URL, array $options = [])
    {
        $token = trim($token);
        if ($token === '') {
            throw new \InvalidArgumentException('ZapX API token must not be empty');
        }
        $this->token = $token;
        $this->baseUrl = rtrim($baseUrl === '' ? self::DEFAULT_BASE_URL : $baseUrl, '/');
        $this->timeout = (int) ($options['timeout'] ?? 30);
        $this->orderTimeout = max($this->timeout, (int) ($options['orderTimeout'] ?? 120));
        $this->connectTimeout = (int) ($options['connectTimeout'] ?? 10);
        $this->maxRetries = max(0, (int) ($options['maxRetries'] ?? 3));
        $this->maxRetryAfter = max(1, (int) ($options['maxRetryAfter'] ?? 30));
        $this->userAgent = (string) ($options['userAgent'] ?? ('zapx-reseller-php/' . self::VERSION));
        $this->transport = $options['transport'] ?? null;
        $this->logger = $options['logger'] ?? null;
        $this->sleeper = $options['sleeper'] ?? static function (int $seconds): void {
            if ($seconds > 0) {
                sleep($seconds);
            }
        };
    }

    /**
     * Builds the API base URL from what a billing system stores as "hostname": `zap-hosting.com`,
     * `https://zap-hosting.com`, or a full base such as `https://staging.example.com/api/v1`.
     */
    public static function normalizeBaseUrl(string $hostOrUrl, bool $secure = true): string
    {
        $value = trim($hostOrUrl);
        if ($value === '') {
            return self::DEFAULT_BASE_URL;
        }
        if (!preg_match('#^https?://#i', $value)) {
            $value = ($secure ? 'https://' : 'http://') . $value;
        }
        $value = rtrim($value, '/');
        if (!preg_match('#/api/v\d+$#', $value)) {
            $value .= '/api/v1';
        }

        return $value;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    // ------------------------------------------------------------------
    // Reseller account
    // ------------------------------------------------------------------

    /** `GET /reseller`: active flag, profile, ramp-up limits, tier qualification. Needs `reseller.view`. */
    public function getResellerOverview(): array
    {
        return $this->request('GET', '/reseller');
    }

    /**
     * `GET /reseller/customers`.
     *
     * @param array{search?: string, externalId?: string, limit?: int, cursor?: string} $filter
     * @return array{customers: array<int, array<string, mixed>>, nextCursor: ?string}
     */
    public function listCustomers(array $filter = []): array
    {
        return $this->request('GET', '/reseller/customers', $filter);
    }

    public function findCustomerByExternalId(string $externalId): ?array
    {
        $page = $this->listCustomers(['externalId' => $externalId, 'limit' => 1]);
        $customers = $page['customers'] ?? [];

        return $customers[0] ?? null;
    }

    /** @param array{name: string, email?: ?string, externalId?: ?string, locale?: ?string} $input */
    public function createCustomer(array $input): array
    {
        return $this->request('POST', '/reseller/customers', null, $input);
    }

    public function getCustomer(string $customerId): array
    {
        return $this->request('GET', '/reseller/customers/' . rawurlencode($customerId));
    }

    /** @param array{name?: string, email?: ?string, externalId?: ?string, locale?: ?string} $input */
    public function updateCustomer(string $customerId, array $input): array
    {
        return $this->request('PATCH', '/reseller/customers/' . rawurlencode($customerId), null, $input);
    }

    /**
     * `POST /reseller/customers/{id}/login-url`: one-time sign-in link into your white-label panel for this end
     * customer (`{ url, expiresAt }`, valid 5 minutes, single use). Needs `reseller.manage` and an active panel
     * domain (`409 reseller_no_panel_domain`); a customer with `loginEnabled: false` gets
     * `409 reseller_customer_login_disabled`.
     *
     * @param string|null $redirectPath panel path to open after the sign-in, e.g. {@see ServiceTypes::panelPath()};
     *                                  default is the server list
     * @param string|null $locale       `en`, `de`, `pt-BR` ...; default is the locale of the end customer
     * @return array{url: string, expiresAt: string}
     */
    public function createCustomerLoginUrl(string $customerId, ?string $redirectPath = null, ?string $locale = null): array
    {
        $body = [];
        if ($redirectPath !== null && $redirectPath !== '') {
            $body['redirectPath'] = $redirectPath;
        }
        if ($locale !== null && preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $locale)) {
            $body['locale'] = $locale;
        }

        return $this->request('POST', '/reseller/customers/' . rawurlencode($customerId) . '/login-url', null, $body);
    }

    /** Refused with `409 reseller_customer_has_services` while services are still assigned. */
    public function deleteCustomer(string $customerId): array
    {
        return $this->request('DELETE', '/reseller/customers/' . rawurlencode($customerId));
    }

    /**
     * Finds the end customer by `externalId` (client id in the billing system), creates it when missing and
     * syncs name/e-mail when they changed. Safe against two parallel calls (409 -> re-read).
     */
    public function ensureCustomer(string $externalId, string $name, ?string $email = null, ?string $locale = null): array
    {
        $name = trim($name) !== '' ? trim($name) : ('Customer ' . $externalId);
        $name = function_exists('mb_substr') ? mb_substr($name, 0, 120) : substr($name, 0, 120);
        $email = $email !== null && trim($email) !== '' ? strtolower(trim($email)) : null;

        $existing = $this->findCustomerByExternalId($externalId);
        if ($existing === null) {
            $input = ['name' => $name, 'externalId' => $externalId];
            if ($email !== null) {
                $input['email'] = $email;
            }
            if ($locale !== null && $locale !== '') {
                $input['locale'] = $locale;
            }
            try {
                return $this->createCustomer($input);
            } catch (ApiException $e) {
                if ($e->getErrorCode() !== 'reseller_external_id_taken') {
                    throw $e;
                }
                $existing = $this->findCustomerByExternalId($externalId);
                if ($existing === null) {
                    throw $e;
                }
            }
        }

        $patch = [];
        if (($existing['name'] ?? null) !== $name) {
            $patch['name'] = $name;
        }
        if ($email !== null && ($existing['email'] ?? null) !== $email) {
            $patch['email'] = $email;
        }
        if ($patch !== []) {
            $existing = $this->updateCustomer((string) $existing['id'], $patch);
        }

        return $existing;
    }

    /**
     * `GET /reseller/assignments`.
     *
     * @param array{customerId?: string, externalServiceId?: string} $filter
     * @return array<int, array<string, mixed>>
     */
    public function listAssignments(array $filter = []): array
    {
        $data = $this->request('GET', '/reseller/assignments', $filter);

        return $data['assignments'] ?? [];
    }

    public function findAssignmentByExternalServiceId(string $externalServiceId): ?array
    {
        foreach ($this->listAssignments(['externalServiceId' => $externalServiceId]) as $assignment) {
            if (($assignment['externalServiceId'] ?? null) === $externalServiceId) {
                return $assignment;
            }
        }

        return null;
    }

    public function getAssignment(string $serviceType, string $serviceId): array
    {
        return $this->request('GET', $this->assignmentPath($serviceType, $serviceId));
    }

    /**
     * `PUT /reseller/assignments/{type}/{id}`. Only the keys present in `$input` are sent:
     * `customerId` (string, or null = keep the service with the reseller) and `externalServiceId`
     * (string, or null = clear).
     *
     * @param array{customerId?: ?string, externalServiceId?: ?string} $input
     */
    public function setAssignment(string $serviceType, string $serviceId, array $input): array
    {
        return $this->request('PUT', $this->assignmentPath($serviceType, $serviceId), null, $input);
    }

    /**
     * `PUT /reseller/assignments/{type}/{id}/suspension`. The flag alone does not stop the server and
     * billing with ZAP continues.
     */
    public function setSuspension(string $serviceType, string $serviceId, bool $suspended, ?string $reason = null): array
    {
        $body = ['suspended' => $suspended];
        if ($reason !== null && $reason !== '') {
            $body['reason'] = $reason;
        }

        return $this->request('PUT', $this->assignmentPath($serviceType, $serviceId) . '/suspension', null, $body);
    }

    // ------------------------------------------------------------------
    // Orders
    // ------------------------------------------------------------------

    /**
     * `POST /orders/preview`: validates and prices an order without creating anything.
     *
     * @param array<string, mixed> $order
     */
    public function previewOrder(array $order): array
    {
        $data = $this->request('POST', '/orders/preview', null, $order);

        return $data['preview'] ?? $data;
    }

    /**
     * `POST /orders`. Pass the billing system's service id (plus a generation counter) as idempotency key,
     * so a retried call never creates a second order. Add the reseller block to have ZapX assign the
     * service to the end customer as soon as it exists:
     * `['reseller' => ['customerId' => '...', 'externalServiceId' => '123']]`.
     *
     * @param array<string, mixed> $order
     * @return array{flow: string, orderId: string, productOrderId: string, status: string, clientSecret: ?string}
     */
    public function createOrder(array $order, ?string $idempotencyKey = null): array
    {
        $headers = [];
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $headers['Idempotency-Key'] = self::sanitizeIdempotencyKey($idempotencyKey);
        }
        // The checkout (payment, invoice) regularly takes longer than 30 s. A timeout is safe to retry thanks to the
        // idempotency key, but a longer wait avoids the second request.
        $data = $this->requestWithTimeout($this->orderTimeout, 'POST', '/orders', $order, $headers);

        return $data['order'] ?? $data;
    }

    /** `GET /orders/{orderId}`: payment status and `items[]` with `resourceType`/`resourceId`. */
    public function getOrder(string $orderId): array
    {
        $data = $this->request('GET', '/orders/' . rawurlencode($orderId));

        return $data['order'] ?? $data;
    }

    /**
     * `GET /reseller/orders/{orderId}`: `{ orderId, status: pending|resolved|failed, service: {type,id}|null,
     * customerId, externalServiceId, failureReason }` (needs `reseller.view`).
     *
     * `failureReason` is a reseller error code (e.g. `reseller_external_service_id_taken`), `order_<status>`
     * (failed, canceled, expired, refunded), `order_not_found`, `service_not_ready_within_24h` or `internal_error`.
     * Answers `404 reseller_order_not_found` for orders placed without a `reseller` block.
     */
    public function getResellerOrder(string $orderId): array
    {
        return $this->request('GET', '/reseller/orders/' . rawurlencode($orderId));
    }

    /** Idempotency keys: 1-200 characters of letters, digits, `_`, `.`, `:` or `-`. */
    public static function sanitizeIdempotencyKey(string $key): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_.:\-]/', '-', $key) ?? '';

        return substr($clean, 0, 200);
    }

    // ------------------------------------------------------------------
    // Catalog
    // ------------------------------------------------------------------

    /** `GET /products` (needs `orders.view`). @return array<int, array<string, mixed>> */
    public function listProducts(): array
    {
        $data = $this->request('GET', '/products');

        return $data['products'] ?? $data;
    }

    /**
     * `GET /products/{slug}/plans`: the plan catalog (`plans[]` with `planSlug`, `name`, `amountCents`,
     * `currency`, `billingCycles`, `resources`, `previewRequest`; `customTargetSchema`, `gamePricing`).
     * `gameSlug` prices gameserver plans for that game.
     */
    public function getPlanCatalog(string $productSlug, ?string $gameSlug = null): array
    {
        $query = $gameSlug !== null && $gameSlug !== '' ? ['gameSlug' => $gameSlug] : null;
        $data = $this->request('GET', '/products/' . rawurlencode($productSlug) . '/plans', $query);

        return $data['catalog'] ?? $data;
    }

    /** Plans of a product (`plans[]` of {@see getPlanCatalog()}). @return array<int, array<string, mixed>> */
    public function listPlans(string $productSlug, ?string $gameSlug = null): array
    {
        $catalog = $this->getPlanCatalog($productSlug, $gameSlug);

        return $catalog['plans'] ?? [];
    }

    /** `GET /products/{slug}/regions`. */
    public function listProductRegions(string $productSlug): array
    {
        $data = $this->request('GET', '/products/' . rawurlencode($productSlug) . '/regions');

        return $data['regions'] ?? $data;
    }

    /**
     * `GET /games` (needs `orders.view`): `gameSlug`, `name` and `variants[]` (`gameVariantSlug`, `name`, `minRamMb`,
     * `minDiskMb`), the choices of a game at order time, e.g. Rust with Vanilla, Oxide or Carbon. Send the slug as
     * `gameVariantSlug` next to `gameSlug` in {@see previewOrder()} and {@see createOrder()}.
     */
    public function listGames(): array
    {
        $data = $this->request('GET', '/games');

        return $data['games'] ?? $data;
    }

    /**
     * Variants of one game (`variants[]` of {@see listGames()}), empty when the game is unknown or has no choice.
     *
     * @return array<int, array{gameVariantSlug: string, name: string, minRamMb: ?int, minDiskMb: ?int}>
     */
    public function listGameVariants(string $gameSlug): array
    {
        foreach ($this->listGames() as $game) {
            if (($game['gameSlug'] ?? null) === $gameSlug) {
                return is_array($game['variants'] ?? null) ? $game['variants'] : [];
            }
        }

        return [];
    }

    /** `GET /regions`. */
    public function listRegions(): array
    {
        $data = $this->request('GET', '/regions');

        return $data['regions'] ?? $data;
    }

    // ------------------------------------------------------------------
    // Services
    // ------------------------------------------------------------------

    /** `GET /services` (optionally one `type`). */
    public function listServices(?string $type = null): array
    {
        $data = $this->request('GET', '/services', $type !== null ? ['type' => $type] : null);

        return $data['services'] ?? $data;
    }

    /** `GET /<collection>/{id}`, e.g. `/gameservers/{id}`. */
    public function getService(string $serviceType, string $serviceId): array
    {
        // Answers wrap the object in a per-type key (`gameserver`, `vserver`, `teamspeakServer`, ...).
        return self::unwrapSingle($this->request('GET', $this->servicePath($serviceType, $serviceId)));
    }

    /**
     * `POST /<collection>/{id}/start|stop|restart`. Answers `202` with an operation when queued.
     */
    public function power(string $serviceType, string $serviceId, string $action): array
    {
        if (!in_array($action, ['start', 'stop', 'restart'], true)) {
            throw new \InvalidArgumentException('Power action must be start, stop or restart');
        }
        if (!ServiceTypes::supportsPower($serviceType)) {
            throw new \InvalidArgumentException('Service type ' . $serviceType . ' has no power actions');
        }

        return $this->request('POST', $this->servicePath($serviceType, $serviceId) . '/' . $action, null, []);
    }

    public function start(string $serviceType, string $serviceId): array
    {
        return $this->power($serviceType, $serviceId, 'start');
    }

    public function stop(string $serviceType, string $serviceId): array
    {
        return $this->power($serviceType, $serviceId, 'stop');
    }

    public function restart(string $serviceType, string $serviceId): array
    {
        return $this->power($serviceType, $serviceId, 'restart');
    }

    /** `GET /jobs/{id}`: state of an async operation (`queued`, `running`, `succeeded`, `failed`). */
    public function getJob(string $operationId): array
    {
        $data = $this->request('GET', '/jobs/' . rawurlencode($operationId));

        return $data['operation'] ?? $data;
    }

    public function getPlanChangeOptions(string $serviceType, string $serviceId): array
    {
        return $this->request('GET', $this->servicePath($serviceType, $serviceId) . '/plan-change-options');
    }

    /**
     * @param array<string, mixed> $body e.g. `['target' => ['pricingMode' => 'package', 'targetPackageKey' => '...']]`
     */
    public function previewPlanChange(string $serviceType, string $serviceId, array $body): array
    {
        return $this->request('POST', $this->servicePath($serviceType, $serviceId) . '/plan-change-preview', null, $body);
    }

    /** @param array<string, mixed> $body same as {@see previewPlanChange()} plus `requestImmediateStart` */
    public function createPlanChange(string $serviceType, string $serviceId, array $body): array
    {
        return $this->request('POST', $this->servicePath($serviceType, $serviceId) . '/plan-changes', null, $body);
    }

    public function getBilling(string $serviceType, string $serviceId): array
    {
        return $this->request('GET', $this->servicePath($serviceType, $serviceId) . '/billing');
    }

    /**
     * `POST /<collection>/{id}/billing/cancel`: cancels to the end of the current term (the service keeps
     * running until then, nothing is refunded). `rating` (1-5) and `feedback` are optional.
     * The end date is `billing.cancellation.effectiveAt` of the answer.
     */
    public function cancelAtTermEnd(string $serviceType, string $serviceId, ?int $rating = null, ?string $feedback = null): array
    {
        $body = ['confirm' => true];
        if ($rating !== null) {
            $body['rating'] = max(1, min(5, $rating));
        }
        if ($feedback !== null && $feedback !== '') {
            $body['feedback'] = substr($feedback, 0, 2000);
        }

        return $this->request('POST', $this->servicePath($serviceType, $serviceId) . '/billing/cancel', null, $body);
    }

    /**
     * `POST /<collection>/{id}/billing/revoke-cancellation`: takes back a cancellation while the term still runs; the
     * service renews again at the end of the term. Nothing is charged now. Without a payment method the account balance
     * must cover the next renewal, otherwise `409 payment_method_required`. Needs `<type>.billing.renew`.
     */
    public function revokeCancellation(string $serviceType, string $serviceId): array
    {
        return $this->request(
            'POST',
            $this->servicePath($serviceType, $serviceId) . '/billing/revoke-cancellation',
            null,
            ['confirm' => true]
        );
    }

    /**
     * `GET /<collection>/{id}/billing/resume`: can a cancelled service whose term has ended be brought back, until when
     * (`dataDeletesAt`, `daysLeft`) and what is charged now (`priceCents`; 0 with `freeResume` set). Read only.
     * `available: false` comes with `code` and `reason`. Not for dedicated servers and domains. Needs `<type>.view`.
     *
     * @return array<string, mixed>
     */
    public function getResumeOffer(string $serviceType, string $serviceId): array
    {
        $data = $this->request('GET', $this->resumePath($serviceType, $serviceId));

        return $data['resume'] ?? $data;
    }

    /**
     * `POST /<collection>/{id}/billing/resume`: starts a new term of an ended service and CHARGES YOUR ZAPX ACCOUNT AT
     * ONCE. `$expectedPriceCents` is the `priceCents` of {@see getResumeOffer()} you confirmed; another price is refused
     * with `409 resume_price_changed` and nothing is charged. `status` is `activated` (paid) or `payment_required`
     * (`paymentUrl`, for the owner of the ZapX account only); calling again retries the same invoice, never a second
     * term. At most 10 calls per hour. Needs `<type>.billing.renew` and `orders.create`.
     *
     * @return array{serviceType: string, serviceId: string, priceCents: int, currency: string, status: string, declined: bool, requiresAction: bool, paymentUrl?: ?string}
     */
    public function resumeService(string $serviceType, string $serviceId, int $expectedPriceCents): array
    {
        $data = $this->requestWithTimeout($this->orderTimeout, 'POST', $this->resumePath($serviceType, $serviceId), [
            'confirm' => true,
            'expectedPriceCents' => $expectedPriceCents,
        ]);

        return $data['resume'] ?? $data;
    }

    // ------------------------------------------------------------------
    // Transport
    // ------------------------------------------------------------------

    /**
     * Sends one request and returns the `data` member of the success envelope.
     *
     * @param array<string, scalar|null>|null $query
     * @param array<string, mixed>|null $body
     * @param array<string, string> $headers
     * @return mixed
     */
    public function request(string $method, string $path, ?array $query = null, ?array $body = null, array $headers = [])
    {
        $method = strtoupper($method);
        $url = $this->baseUrl . '/' . ltrim($path, '/');
        if ($query) {
            $query = array_filter($query, static function ($v) {
                return $v !== null && $v !== '';
            });
            if ($query !== []) {
                $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            }
        }

        $payload = null;
        if ($body !== null) {
            $payload = json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($payload === false) {
                throw new \InvalidArgumentException('Request body is not JSON encodable');
            }
        }

        $requestHeaders = array_merge([
            'Authorization' => 'Bearer ' . $this->token,
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
        ], $payload !== null ? ['Content-Type' => 'application/json'] : [], $headers);

        $retrySafe = in_array($method, ['GET', 'HEAD', 'PUT', 'DELETE'], true) || isset($requestHeaders['Idempotency-Key']);
        $attempt = 0;

        while (true) {
            $attempt++;
            $started = microtime(true);
            $response = null;
            $transportError = null;
            try {
                $response = $this->send($method, $url, $requestHeaders, $payload);
            } catch (ApiException $e) {
                $transportError = $e;
            }
            $durationMs = (int) round((microtime(true) - $started) * 1000);

            $this->log([
                'method' => $method,
                'path' => $path,
                'status' => $response['status'] ?? 0,
                'attempt' => $attempt,
                'durationMs' => $durationMs,
                'requestBody' => $payload,
                'responseBody' => $response['body'] ?? null,
                'error' => $transportError ? $transportError->getMessage() : null,
            ]);

            if ($transportError !== null) {
                if ($retrySafe && $attempt <= $this->maxRetries) {
                    ($this->sleeper)(min($this->maxRetryAfter, $attempt * 2));
                    continue;
                }
                throw new ApiException($transportError->getMessage(), 0, null, null, null, $method, $path, $transportError);
            }

            $status = (int) $response['status'];
            $decoded = $response['body'] !== '' ? json_decode($response['body'], true) : null;

            if ($status >= 200 && $status < 300) {
                if (is_array($decoded) && array_key_exists('data', $decoded)) {
                    return $decoded['data'];
                }

                return $decoded ?? [];
            }

            $retryAfter = $this->retryAfterSeconds($response['headers']);
            $errorCode = is_array($decoded) && isset($decoded['code']) && is_string($decoded['code']) ? $decoded['code'] : null;
            // Only the short API rate limit is waited out; business 429s (e.g. `reseller_ramp_daily_services`, whose
            // Retry-After can be hours) and long waits are returned to the caller at once.
            $shortRateLimit = ($errorCode === null || $errorCode === 'api_rate_limited')
                && ($retryAfter === null || $retryAfter <= $this->maxRetryAfter);
            if ($status === 429 && $shortRateLimit && $attempt <= $this->maxRetries) {
                ($this->sleeper)(min($this->maxRetryAfter, max(1, $retryAfter ?? $attempt * 2)));
                continue;
            }
            if (in_array($status, [502, 503, 504], true) && $retrySafe && $attempt <= $this->maxRetries) {
                ($this->sleeper)(min($this->maxRetryAfter, max(1, $retryAfter ?? $attempt * 2)));
                continue;
            }

            $message = is_array($decoded) && isset($decoded['error']) && is_string($decoded['error'])
                ? $decoded['error']
                : ('HTTP ' . $status);
            $code = $errorCode;
            $details = is_array($decoded) ? ($decoded['details'] ?? null) : null;

            throw new ApiException($message, $status, $code, $details, $retryAfter, $method, $path);
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function send(string $method, string $url, array $headers, ?string $body): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $headers, $body, $this->timeout, $this->connectTimeout);
        }
        if (!function_exists('curl_init')) {
            throw new ApiException('The PHP curl extension is required', 0);
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $responseHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $result = curl_exec($ch);
        if ($result === false) {
            $error = curl_error($ch);
            $errno = curl_errno($ch);
            curl_close($ch);
            throw new ApiException('curl error ' . $errno . ': ' . $error, 0);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return ['status' => $status, 'headers' => $responseHeaders, 'body' => (string) $result];
    }

    /** @param array<string, string> $headers */
    private function retryAfterSeconds(array $headers): ?int
    {
        $value = null;
        foreach ($headers as $name => $headerValue) {
            if (strtolower((string) $name) === 'retry-after') {
                $value = trim((string) $headerValue);
                break;
            }
        }
        if ($value === null || $value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int) $value;
        }
        $date = strtotime($value);

        return $date !== false ? max(0, $date - time()) : null;
    }

    /** @param array<string, mixed> $entry */
    private function log(array $entry): void
    {
        if ($this->logger === null) {
            return;
        }
        try {
            ($this->logger)($entry);
        } catch (\Throwable $e) {
            // Logging must never break provisioning.
        }
    }

    /**
     * @param mixed $data
     * @return array<string, mixed>
     */
    private static function unwrapSingle($data): array
    {
        if (is_array($data) && count($data) === 1) {
            $first = reset($data);
            if (is_array($first) && !self::isList($first)) {
                return $first;
            }
        }

        return is_array($data) ? $data : [];
    }

    /** @param array<mixed> $value */
    private static function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return mixed
     */
    private function requestWithTimeout(int $timeout, string $method, string $path, array $body, array $headers = [])
    {
        $previous = $this->timeout;
        $this->timeout = $timeout;
        try {
            return $this->request($method, $path, null, $body, $headers);
        } finally {
            $this->timeout = $previous;
        }
    }

    private function resumePath(string $serviceType, string $serviceId): string
    {
        if (!ServiceTypes::supportsResume($serviceType)) {
            throw new \InvalidArgumentException('Service type ' . $serviceType . ' cannot be resumed after its term has ended');
        }

        return $this->servicePath($serviceType, $serviceId) . '/billing/resume';
    }

    private function servicePath(string $serviceType, string $serviceId): string
    {
        return '/' . ServiceTypes::collection($serviceType) . '/' . rawurlencode($serviceId);
    }

    private function assignmentPath(string $serviceType, string $serviceId): string
    {
        if (!ServiceTypes::isKnown($serviceType)) {
            throw new \InvalidArgumentException('Unknown ZapX service type: ' . $serviceType);
        }

        return '/reseller/assignments/' . rawurlencode($serviceType) . '/' . rawurlencode($serviceId);
    }
}
