<?php

declare(strict_types=1);

namespace ZapX\Reseller;

/**
 * Normalises the detail answer of `GET /<collection>/{id}` (different fields per service type) into what a billing
 * system shows its client: name, status, connection address, product details and location.
 *
 * White-label: host names of ZAP-Hosting (e.g. `*.zap.cloud`) are never returned as address, only IPs and the
 * reseller's own custom domains.
 */
final class ServiceSummary
{
    /** Status groups for colouring: `ok` (running), `off` (stopped), `busy` (installing, starting...), `error`. */
    public const TONE_OK = 'ok';
    public const TONE_OFF = 'off';
    public const TONE_BUSY = 'busy';
    public const TONE_ERROR = 'error';

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $detail answer of {@see Client::getService()}
     * @return array{name: string, status: string, statusLabel: string, tone: string, address: ?string, details: array<string, string>}
     */
    public static function fromDetail(string $serviceType, array $detail): array
    {
        $status = strtolower((string) ($detail['status'] ?? ''));
        $details = [];
        $address = null;

        switch ($serviceType) {
            case ServiceTypes::GAMESERVER:
                $address = self::endpoint($detail['primaryEndpoint'] ?? null);
                self::put($details, 'Game', self::humanize((string) ($detail['game'] ?? '')) . (!empty($detail['variant']) ? ' (' . self::humanize((string) $detail['variant']) . ')' : ''));
                if (!empty($detail['slots'])) {
                    self::put($details, 'Slots', (string) $detail['slots']);
                }
                break;
            case ServiceTypes::VSERVER:
                $ip = (string) ($detail['primaryIp'] ?? '');
                $address = self::isIp($ip) ? $ip : null;
                self::put($details, 'Operating system', (string) ($detail['template'] ?? ''));
                if (!empty($detail['ipv6Address']) && self::isIp((string) $detail['ipv6Address'])) {
                    self::put($details, 'IPv6', (string) $detail['ipv6Address']);
                }
                break;
            case ServiceTypes::TEAMSPEAK:
                $host = (string) ($detail['customDomain'] ?? '');
                if ($host !== '' && !self::isProviderHost($host)) {
                    $address = $host . (!empty($detail['port']) ? ':' . (int) $detail['port'] : '');
                }
                if (!empty($detail['slots'])) {
                    self::put($details, 'Slots', (string) $detail['slots']);
                }
                break;
            case ServiceTypes::DISCORD_BOT:
                $address = self::endpoint($detail['primaryEndpoint'] ?? null);
                $template = is_array($detail['template'] ?? null) && empty($detail['template']['isBlank']) ? (string) ($detail['template']['name'] ?? '') : '';
                self::put($details, 'Bot', $template !== '' ? $template : 'Custom bot');
                $resources = [];
                if (!empty($detail['ramMb'])) {
                    $resources[] = self::megabytes((int) $detail['ramMb']) . ' RAM';
                }
                if (!empty($detail['diskMb'])) {
                    $resources[] = self::megabytes((int) $detail['diskMb']) . ' storage';
                }
                self::put($details, 'Resources', implode(', ', $resources));
                break;
        }
        self::put($details, 'Location', (string) ($detail['regionDisplayName'] ?? ''));

        return [
            'name' => (string) ($detail['name'] ?? ''),
            'status' => $status,
            'statusLabel' => $status !== '' ? self::humanize($status) : 'Unknown',
            'tone' => self::tone($status),
            'address' => $address,
            'details' => $details,
        ];
    }

    public static function tone(string $status): string
    {
        $status = strtolower($status);
        if (in_array($status, ['running', 'online', 'active', 'started'], true)) {
            return self::TONE_OK;
        }
        if (in_array($status, ['stopped', 'offline', 'off', 'suspended', 'expired', 'cancelled'], true)) {
            return self::TONE_OFF;
        }
        if (preg_match('/error|fail|crash|broken/', $status)) {
            return self::TONE_ERROR;
        }

        return self::TONE_BUSY;
    }

    /** Host names that would reveal the provider behind a white-label service. */
    public static function isProviderHost(string $host): bool
    {
        return (bool) preg_match('/(^|\.)(zap\.cloud|zap-hosting\.com|zap-srv\.com|zap-srv2\.com|zapx\.\w+)$/i', rtrim(strtolower($host), '.'));
    }

    /** @param mixed $endpoint */
    private static function endpoint($endpoint): ?string
    {
        if (!is_array($endpoint) || empty($endpoint['address'])) {
            return null;
        }
        $host = (string) $endpoint['address'];
        if (!self::isIp($host) && self::isProviderHost($host)) {
            return null;
        }
        $port = isset($endpoint['port']) ? (int) $endpoint['port'] : 0;
        if ($port <= 0) {
            return $host;
        }

        return (strpos($host, ':') !== false ? '[' . $host . ']' : $host) . ':' . $port;
    }

    private static function isIp(string $value): bool
    {
        return $value !== '' && filter_var($value, FILTER_VALIDATE_IP) !== false;
    }

    /** @param array<string, string> $details */
    private static function put(array &$details, string $label, string $value): void
    {
        $value = trim($value);
        if ($value !== '' && $value !== '()') {
            $details[$label] = $value;
        }
    }

    private static function humanize(string $value): string
    {
        $value = trim(str_replace(['_', '-'], ' ', $value));

        return $value === '' ? '' : ucfirst($value);
    }

    private static function megabytes(int $mb): string
    {
        return $mb >= 1024 ? rtrim(rtrim(number_format($mb / 1024, 1, '.', ''), '0'), '.') . ' GB' : $mb . ' MB';
    }
}
