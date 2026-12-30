# Paymenter marketplace listing: ZapX Reseller

- **Name:** ZapX Reseller (Gameservers, VPS, TeamSpeak, Discord bots)
- **Type:** Server extension, free (MIT, open source)
- **Developer:** ZAP-Hosting GmbH
- **Source / Download:** https://github.com/zaphosting/zapx-reseller-modules/releases/latest (`zapx-reseller-paymenter-<version>.zip`)
- **Support:** https://github.com/zaphosting/zapx-reseller-modules/issues
- **Compatibility:** Paymenter v1 (tested with the version named in the release notes), PHP 8.2+

## Short description

Sell ZAP-Hosting gameservers, VPS, TeamSpeak servers and Discord bot hosting under your own brand, fully automated.

## Description

The ZapX extension connects Paymenter to the ZapX reseller programme of ZAP-Hosting. When a client pays, the
extension orders the server on your ZapX reseller account and links it to the client. Suspensions, upgrades and
cancellations follow your invoices automatically.

- Gameservers, VPS, TeamSpeak 3 servers and Discord bot hosting from the live ZapX catalog
- "Open control panel": your client signs in to the white-label panel with your brand and domain, straight on the
  server page
- Start, stop and restart in the client area
- Game variants such as Paper, Fabric or Oxide, fixed per product or chosen by the client at checkout
- Bring back a terminated service while its data is still kept, with the price shown before you confirm
- Idempotent orders (never buys twice), webhook plus scheduled sweep for servers that take longer
- Volume discounts up to 40 % on your ZapX costs

**Requirements:** a ZapX account with reseller mode switched on (Settings > Reseller), an API token, a saved
payment method or account balance, Paymenter v1 with the scheduler cron.

## Installation

1. Download `zapx-reseller-paymenter-<version>.zip` from the GitHub release and unpack it into
   `<paymenter>/extensions/Servers/ZapX`.
2. Admin: *Servers > New*, extension **ZapX Reseller**, enter the API token (and the webhook secret).
3. Create products, assign the server and pick product, plan, region and game.

## Screenshots (in `screenshots/`)

1. Client service page with status, power buttons and "Open control panel"
2. White-label panel after sign-on
3. Product settings with the ZapX catalog
