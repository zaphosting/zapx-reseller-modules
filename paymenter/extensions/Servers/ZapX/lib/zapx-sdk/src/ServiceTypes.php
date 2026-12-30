<?php

declare(strict_types=1);

namespace ZapX\Reseller;

/**
 * Public API service types and their REST collections (`/api/v1/<collection>/{id}`).
 */
final class ServiceTypes
{
    public const GAMESERVER = 'gameserver';
    public const VSERVER = 'vserver';
    public const TEAMSPEAK = 'teamspeak';
    public const DISCORD_BOT = 'discord_bot';
    public const DEDICATED = 'dedicated';
    public const DOMAIN = 'domain';

    /** Service types a billing module can order with `POST /api/v1/orders` and a plan (`planSlug`). */
    public const ORDERABLE_WITH_PLAN = [self::GAMESERVER, self::VSERVER, self::TEAMSPEAK, self::DISCORD_BOT];

    /** Service types a reseller can assign to an end customer. */
    public const ASSIGNABLE = [
        self::GAMESERVER,
        self::VSERVER,
        self::TEAMSPEAK,
        self::DEDICATED,
        self::DISCORD_BOT,
        self::DOMAIN,
    ];

    private const COLLECTIONS = [
        self::GAMESERVER => 'gameservers',
        self::VSERVER => 'vservers',
        self::TEAMSPEAK => 'teamspeak-servers',
        self::DISCORD_BOT => 'discord-bots',
        self::DEDICATED => 'dedicated-servers',
        self::DOMAIN => 'domains',
    ];

    /** Page of a service in the white-label panel (`redirectPath` of a login link). Dedicated and domains have none. */
    private const PANEL_PAGES = [
        self::GAMESERVER => '/gameservers/',
        self::VSERVER => '/vservers/',
        self::TEAMSPEAK => '/teamspeak/',
        self::DISCORD_BOT => '/discord-bots/',
    ];

    /** Service types with `start`/`stop`/`restart` endpoints. */
    private const POWER = [self::GAMESERVER, self::VSERVER, self::TEAMSPEAK, self::DISCORD_BOT, self::DEDICATED];

    /** Service types with `plan-changes` and `billing/cancel` endpoints. */
    private const BILLING = [self::GAMESERVER, self::VSERVER, self::TEAMSPEAK, self::DISCORD_BOT, self::DEDICATED];

    /** Service types that can be brought back after their term has ended (`billing/resume`). Dedicated servers cannot. */
    private const RESUME = [self::GAMESERVER, self::VSERVER, self::TEAMSPEAK, self::DISCORD_BOT];

    private function __construct()
    {
    }

    public static function isKnown(string $type): bool
    {
        return isset(self::COLLECTIONS[$type]);
    }

    public static function collection(string $type): string
    {
        if (!isset(self::COLLECTIONS[$type])) {
            throw new \InvalidArgumentException('Unknown ZapX service type: ' . $type);
        }

        return self::COLLECTIONS[$type];
    }

    /** Path of the service page in the white-label panel, or null when the type has no panel page. */
    public static function panelPath(string $type, string $serviceId): ?string
    {
        return isset(self::PANEL_PAGES[$type]) ? self::PANEL_PAGES[$type] . rawurlencode($serviceId) : null;
    }

    public static function supportsPower(string $type): bool
    {
        return in_array($type, self::POWER, true);
    }

    public static function supportsBilling(string $type): bool
    {
        return in_array($type, self::BILLING, true);
    }

    public static function supportsResume(string $type): bool
    {
        return in_array($type, self::RESUME, true);
    }

    /**
     * Billing cycle slugs of the order API and their interval count in days (same as ZapX
     * `billing-cycle-slug.ts`; plan changes take the day count as `targetBillingIntervalCount`).
     */
    public const BILLING_CYCLE_DAYS = [
        '3-day' => 3,
        'monthly' => 30,
        'quarterly' => 90,
        'semi-annual' => 180,
        'annual' => 365,
    ];
}
