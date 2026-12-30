# WHMCS Marketplace listing: ZapX Reseller

- **Name:** ZapX Reseller - Gameservers, VPS, TeamSpeak & Discord bots
- **Category:** Provisioning Modules (secondary: Gaming)
- **Type:** Free (MIT, open source)
- **Developer:** ZAP-Hosting GmbH
- **Website:** https://zap-hosting.com/reseller
- **Support URL:** https://github.com/zaphosting/zapx-reseller-modules/issues
- **Download / Documentation:** https://github.com/zaphosting/zapx-reseller-modules/releases/latest
- **Compatibility:** WHMCS 8.x, PHP 8.1 or newer (curl, json)

## Short description (one line)

Sell ZAP-Hosting gameservers, VPS, TeamSpeak servers and Discord bot hosting under your own brand, fully automated.

## Description

Resell ZapX by ZAP-Hosting from your own WHMCS, under your own brand and on your own domain.

The module orders, provisions, suspends, upgrades and cancels ZapX services automatically. Your clients manage
their servers in a white-label control panel with your name, logo and colours, on `yourbrand.lanepanel.com` or your
own domain. They never see ZAP-Hosting.

**What you get**

- Automatic provisioning of gameservers (hundreds of games), VPS, TeamSpeak 3 servers and Discord bot hosting
- Single sign-on: "Open Control Panel" logs your client straight into their server in your white-label panel
- Suspend, unsuspend, terminate and upgrade/downgrade straight from WHMCS
- Start, stop and restart buttons in the client area
- Game variants such as Paper, Fabric or Oxide, fixed per product or chosen by the client
- Bring back a terminated service while its data is still kept, with the price shown before you confirm
- Products generated from the ZapX catalog with your markup (CLI importer)
- Safe ordering: idempotent orders, a retried or double-clicked "Create" never buys twice
- Webhooks: services link themselves as soon as they are ready, low balance and tier changes show up in the
  activity log
- Volume discounts up to 40 % on your ZapX costs, applied automatically

**How the reseller programme works**

- Switch reseller mode on in your ZapX account (Settings > Reseller). No application, no contract negotiation.
- You stay the owner and payer of every service. Your clients have no contract with ZAP-Hosting.
- Support for your clients: by you, or by ZAP-Hosting under your brand at no extra cost (your choice).

**Requirements**

- A ZapX account with reseller mode switched on and an API token
- A saved payment method or account balance on the ZapX account
- WHMCS 8.x, PHP 8.1+

## Screenshots (in `screenshots/`)

1. Client area: server status, power buttons, "Open Control Panel"
2. White-label panel after single sign-on (reseller brand, server page)
3. Admin services tab: ZapX order, service, assignment, term
4. Product module settings (catalog dropdowns)
5. Server record with "Test Connection"

## Changelog

See https://github.com/zaphosting/zapx-reseller-modules/blob/main/CHANGELOG.md
