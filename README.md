# ZapX reseller modules

Open-source billing integrations for the **ZapX reseller programme** by ZAP-Hosting: sell ZapX gameservers,
vServers, TeamSpeak servers and Discord bot hosting under your own brand, fully automated from your billing
system.

| Directory | What it is |
|---|---|
| [`whmcs/`](whmcs/modules/servers/zapxreseller) | WHMCS provisioning module `zapxreseller` (server module, hooks, webhook receiver, catalog import CLI) |
| [`paymenter/`](paymenter/extensions/Servers/ZapX) | Paymenter v1 server extension `ZapX` |
| [`sdk/php/`](sdk/php) | Dependency-free PHP 8.1+ client (`ZapX\Reseller\`), used by both modules, usable on its own |
| [`docker/`](docker) | Local Paymenter test setup and notes for WHMCS |

> Status: **1.1.0.** Built against the live ZapX reseller API (phases 1-3: reseller mode, end customers,
> order-time assignment, volume tiers, balance, white-label panel). The whole lifecycle was tested end to end against
> ZapX production, see [Tested](#tested).

## How it works

- Your ZapX account runs in **reseller mode** and stays **owner and payer** of every service it orders. Your
  customers have no ZAP contract.
- Every client of your billing system becomes a ZapX **end customer** (`externalId` = client id).
- Every service of your billing system is linked to its ZapX service (`externalServiceId` = service id).
- Orders go through `POST /api/v1/orders` with a `reseller` block and an `Idempotency-Key`, so a retried or
  double-clicked "Create" never buys twice. ZapX links the service to the end customer as soon as it exists.
- Provisioning is asynchronous: the module waits a few seconds, then finishes in the background (webhook
  `service.ready`, plus a periodic sweep as backup).
- Your clients manage their servers in your **white-label panel** (`<slug>.lanepanel.com` or your own domain, set up
  in the ZapX dashboard under *Settings > Reseller*). "Open Control Panel" signs them in with a one-time link and
  opens the page of that server.

## Requirements

- An **active ZapX reseller account** (ZapX dashboard, *Settings > Reseller*). Activation needs a verified e-mail,
  2FA or a passkey, at least one paid invoice, accepted reseller terms and DPA and an abuse contact.
- **Account balance** (recommended) or a saved payment method on the reseller account. Card payments that need an
  interactive 3-D Secure confirmation cannot complete through the API; ZapX may request 3-D Secure on the first card
  payment of an account and on card payments above 500 EUR. Top up the balance in the ZapX dashboard (*Settings >
  Reseller > Balance*, optionally with automatic top-up), then orders are paid from it without any challenge.
- For "Open Control Panel": an active **panel domain** with a brand (ZapX dashboard, *Settings > Reseller >
  Panel branding*).
- An **API token** (ZapX dashboard, *API access*) with these permissions:

  | Purpose | Permissions |
  |---|---|
  | Reseller account, end customers, assignments | `reseller.view`, `reseller.manage` (account-wide; a token limited to single services does not satisfy them) |
  | Catalog and orders | `orders.view`, `orders.create` |
  | Status, power, plan changes, cancellation | per product type you sell: `<type>.view`, `<type>.start` / `.stop` / `.restart` (gameserver, discord_bot) or `<type>.power.start` / `.power.stop` / `.power.restart` (vserver, teamspeak, dedicated), `<type>.plan_change`, `<type>.billing.cancel`, `<type>.billing.renew` |
  | Bringing back an ended or cancelled service | `<type>.billing.renew` **and** `orders.create` (a new term is charged at once) |
  | Webhooks (optional, to manage them by API) | `webhooks.view`, `webhooks.manage` |

  Example for gameservers: `gameserver.view gameserver.start gameserver.stop gameserver.restart
  gameserver.plan_change gameserver.billing.cancel gameserver.billing.renew`.
- PHP 8.1+ with `curl` and `json`. WHMCS 8.x, or Paymenter v1 (tested with v1.6.1, PHP 8.3).

API base URL: `https://zap-hosting.com/api/v1` (production). Staging and other environments use their own base URL,
which you can enter in full.

## Installation: WHMCS

1. Copy `whmcs/modules/servers/zapxreseller` to `<whmcs>/modules/servers/zapxreseller`. The PHP SDK is bundled in
   `lib/zapx-sdk`, Composer is not needed.
2. *System Settings > Servers > Add New Server*, module **ZapX Reseller**:
   - **Hostname**: empty for production, or the full API base URL (e.g. a staging URL)
   - **Password**: your ZapX API token
   - **Access Hash**: the webhook secret (`zapx_whsec_...`), see [Webhooks](#webhooks)
   - **Username** (optional): ID prefix such as `whmcs1:` if several billing systems share one ZapX account.
     Use a new prefix after reinstalling the billing system, because its service IDs start again at 1.
     Never change it once services exist.
   - Click **Test Connection**: it checks the token and that reseller mode is active.
3. Create a product (type *Other*), tab *Module Settings*, module **ZapX Reseller**, then pick
   *Product Type*, *Product Slug*, *Plan Slug*, *Region* and *Game* (dropdowns are loaded from the ZapX catalog).
   - *ZapX Billing Cycle* "Match" maps WHMCS Monthly / Quarterly / Semi-Annually / Annually; other cycles need a
     fixed ZapX cycle.
   - *Game Variant* is what gets installed for games with a choice, e.g. Paper, Fabric or Forge for Minecraft or Oxide
     for Rust. Empty = the standard variant of the game. See [Game variants](#game-variants).
   - *Resume On Unsuspend* is off by default, see [Bringing back an ended service](#bringing-back-an-ended-service).
   - *Configuration JSON* is sent as `configuration` (vServers need e.g. `{"templateId": "..."}`).
   - Per service overrides: configurable options or custom fields named `plan`, `region`, `game`,
     `game variant`, `server name`, or `configuration.<key>` (e.g. `configuration.templateId|Operating System`).
   - *Request Immediate Start* sends `requestImmediateStart: true`, the express early-start request that ZapX
     requires for paid, withdrawable API orders (given by your reseller account, not by your end customer).
4. Optional: generate products from the catalog (dry run first):
   ```bash
   php modules/servers/zapxreseller/bin/import-catalog.php --server=1                       # list products
   php modules/servers/zapxreseller/bin/import-catalog.php --server=1 --product=<slug> --markup=30
   php modules/servers/zapxreseller/bin/import-catalog.php --server=1 --product=<slug> --markup=30 --group=2 --apply
   ```
   `--game=<gameSlug>` and `--variant=<gameVariantSlug>` preset the game, `--variants=<gameSlug>` lists its variants.
   Products are created hidden, priced at the ZapX monthly price plus markup. Review them before going live.
5. The module adds admin-only custom fields per product on first use: `ZapX Order ID`, `ZapX Service`,
   `ZapX Customer ID`, `ZapX Order Generation`, `ZapX Resume Confirmation`. Do not edit them by hand.
6. `hooks.php` is loaded automatically: the WHMCS cron (`AfterCronJob`) links pending orders, `ClientEdit` keeps
   end-customer name and e-mail in sync.
7. Single sign-on: the client area shows **Open Control Panel** (WHMCS `ServiceSingleSignOn`), the admin service page
   **Open Panel as Client** (`AdminSingleSignOn`). Both create a one-time link (5 minutes, single use) into your
   white-label panel on the page of the service.

Module calls are logged in *Utilities > Logs > Module Log* (the API token and webhook secret are masked).

## Installation: Paymenter

1. Copy `paymenter/extensions/Servers/ZapX` to `<paymenter>/extensions/Servers/ZapX` (SDK bundled in `lib/zapx-sdk`).
2. Admin: *Servers > New*, extension **ZapX Reseller**: API base URL, API token, webhook secret, optional ID prefix
   (use a new one after reinstalling Paymenter). Saving runs the connection test.
3. Products: assign the ZapX server and pick product type, ZapX product, plan, billing cycle, region, game
   and [game variant](#game-variants). *Client chooses the game variant* shows the variants as a dropdown at checkout.
   Configurable options override per service via their environment variable: `plan`, `region`, `game`, `game_variant`,
   `server_name`, `configuration.<key>`.
4. Make sure Paymenter's scheduler runs (`* * * * * php artisan schedule:run`), it drives the pending-order
   sweep (every 5 minutes) next to the webhook.
5. *Control panel button* (on by default) adds **Open control panel** to the client's service page: a one-time
   sign-in into your white-label panel on the page of that server. Power actions and the panel button report errors
   as a notification on the service page. Below the actions, the service page shows a server card (status, address
   with copy button, game, slots, location), loaded live from ZapX.

6. *Extensions > ZapX resume* in the admin area (Paymenter 1.3 or later, permission to update services) brings back ended
   services, see [Bringing back an ended service](#bringing-back-an-ended-service).

## Game variants

Some games can be ordered in several variants (`variants[]` of `GET /api/v1/games`), e.g. Minecraft with Paper, Fabric or
Forge, or Rust with Vanilla, Oxide or Carbon. Without a choice ZapX sets up the standard variant, as before.

| | Fixed per product | Chosen by the client |
|---|---|---|
| WHMCS | module setting *Game Variant* | configurable option (dropdown) named `game variant\|Server type` with values like `rust-oxide\|Oxide`. `import-catalog.php --server=1 --variants=<gameSlug>` prints them ready to paste. |
| Paymenter | product setting *Game variant* | product setting *Client chooses the game variant*, or a configurable option with the environment variable `game_variant` |

The choice of the client wins over the product setting. A configurable option `configuration.gameVariantSlug` from 1.0.0
keeps working and also wins over the product setting. If a configurable option changes the *game*, the variant of the
product is not sent, because it belongs to another game. "from 4 GB RAM" in a dropdown is the minimum of that variant;
ZapX does not refuse a smaller plan. The variant is picked at order time, a package change does not alter it.

## Bringing back an ended service

When the ZapX term of a cancelled service is over (for example after "Terminate"), ZapX keeps its data for 7 days. Until
then the service can come back unchanged, with the same address and data:

- **WHMCS**: the admin service page shows *ZapX Resume* with price and deadline. The button **Resume ZapX Service** shows
  the price on the first click; a second click after a few seconds and within 10 minutes confirms it.
- **Paymenter**: *Extensions > ZapX resume*, action **Resume**. The dialog shows the price before you confirm.
  Paymenter sets a service to Active as soon as its invoice is paid, even if the unsuspend failed; look there as well.

What happens depends on the service:

| State | Resume does | Cost now |
|---|---|---|
| Term over, data still there | starts a new term and links the service again | one full term, **charged to your ZapX account at once** (balance first, then payment method) |
| Ended by an immediate cancellation in the last 24 hours | continues the paid term | nothing, renews at the end of the term |
| Terminated, but the paid term still runs | takes the cancellation back | nothing, renews at the end of the term |

- The module always sends the price you confirmed. If it changed in between, ZapX charges nothing and you confirm again.
- If the payment needs 3-D Secure or fails, nothing is linked yet. Pay the open invoice (the link is shown to you only,
  never to your client) and resume again. Repeating a resume never starts a second term.
- Resuming does not touch invoices, status or due date in your billing system: set a terminated service to Active there.
  A service that is suspended in the billing system stays suspended until you unsuspend it.
- Dedicated servers cannot be resumed after the end of their term, only a pending cancellation can be taken back. ZapX allows 10 attempts per hour and account.

**Unsuspend never starts a new term on its own.** For a service whose ZapX term is over, it now reports that instead of
claiming success. If you want a paid overdue invoice to bring such a service back automatically, switch on *Resume On
Unsuspend* (WHMCS) or *Resume ended ZapX term on unsuspend* (Paymenter) in the product. The option is off by default,
because **every unsuspend of an ended service then charges your ZapX account**. It only acts when the new ZapX term is as
long as the billing cycle of the service and can be paid.

## Lifecycle mapping

| Billing system action | ZapX API calls |
|---|---|
| Create (WHMCS CreateAccount, Paymenter createServer) | `GET /reseller/assignments?externalServiceId=` (adopt a service a lost answer already bought) -> `GET/POST/PATCH /reseller/customers` (ensure end customer) -> `POST /orders` with `reseller: {customerId, externalServiceId}` and `Idempotency-Key: whmcs:<serviceid>:<generation>` -> poll `GET /reseller/orders/{orderId}` up to *Wait Seconds* -> `PUT /reseller/assignments/{type}/{id}` |
| Pending order finished | webhook `service.ready` or periodic sweep -> `GET /reseller/orders/{orderId}` -> store the ZapX service |
| Suspend | `PUT /reseller/assignments/{type}/{id}/suspension` `{suspended: true, reason}` + `POST /<type>/{id}/stop` (configurable). ZAP keeps billing the reseller. |
| Unsuspend | `GET /<type>/{id}/billing/resume` (has the term ended?) -> `PUT .../suspension` `{suspended: false}` + `POST /<type>/{id}/start` |
| Resume (admin only) | `GET /<type>/{id}/billing/resume` (price) -> after confirmation `POST` on the same path `{confirm: true, expectedPriceCents}`, or `POST /<type>/{id}/billing/revoke-cancellation` while the term still runs -> `PUT /reseller/assignments/{type}/{id}` + `.../suspension` `{suspended: false}` + `start` |
| Terminate | `POST /<type>/{id}/billing/cancel` `{confirm: true}` (cancel **at the end of the ZapX term**, nothing is deleted or refunded immediately) + `stop` + suspension flag + `externalServiceId` renamed to `<id>:terminated:<time>`; the billing service is unlinked and gets a new idempotency generation |
| Change package (upgrade/downgrade) | `GET /<type>/{id}/plan-change-options` + `POST /<type>/{id}/plan-change-preview` (finds the accepted package key: the plan slug, or the option key with the plan's name) -> `POST /<type>/{id}/plan-changes` `{target: {pricingMode: "package", targetPackageKey, targetBillingIntervalCount}, requestImmediateStart}`; upgrades are charged to the reseller immediately |
| Client area | `GET /<type>/{id}` (server card: name, status, address, details) + power buttons `POST /<type>/{id}/start|stop|restart` |
| Open control panel (single sign-on) | `POST /reseller/customers/{customerId}/login-url` `{redirectPath: "/gameservers/{id}", locale}` -> redirect to the one-time link |
| Admin area (WHMCS) | order id, service, status, assignment, current term / cancellation (`GET /<type>/{id}/billing`) |
| Test connection | `GET /reseller` (active, status) |

`<type>` collections: `gameservers`, `vservers`, `teamspeak-servers`, `discord-bots`, `dedicated-servers`.

Idempotency: ZapX replays the answer of an order key for 24 h, so a timeout or a double click never buys twice. A
failed order (`GET /reseller/orders/{id}` `status: failed`), a changed order payload (`422 idempotency_key_reused`) or
a termination move the service to a new key generation, so the next "Create" places a fresh order. `409
order_outcome_unknown` never does: check the ZapX dashboard first.

Unpaid orders: when the payment of an order needs 3-D Secure or fails, ZapX keeps the order open and reserves the
`externalServiceId` for it. The module keeps that order too: "Create" shows the reason and leaves the service pending.
Pay the open invoice in the ZapX dashboard and the service is linked automatically (cron / scheduler). An order that is
never paid fails after at most 24 hours; then "Create" places a new one.

## Webhooks

Create a webhook in the ZapX dashboard (*API access > Webhooks*) and subscribe at least to `service.ready`:

- WHMCS: `https://<your-whmcs>/modules/servers/zapxreseller/webhook.php`, secret into the server's *Access Hash*
- Paymenter: `https://<your-paymenter>/extensions/zapx/webhook`, secret into the server's *Webhook secret*

Deliveries are verified (`X-ZapX-Webhook-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">`, 5 minute
replay window). Handled events: `service.ready` (link the service; `data.orderId`, `data.reseller.externalServiceId`),
`service.suspended`, `service.reactivated`, `service.cancelled`, `service.expiring`, `service.crashed`, `reseller.balance_low` (available
balance, threshold), `reseller.tier_changed` (old and new tier percentage) - logged for the admin (WHMCS activity log,
Paymenter application log). Deliveries may repeat; handling is idempotent. The webhook is optional: without it the
cron / scheduler sweep links new services within about 5 minutes.

Using the SDK directly:

```php
$verifier = new ZapX\Reseller\WebhookVerifier(getenv('ZAPX_WEBHOOK_SECRET'));
$event = $verifier->parse(file_get_contents('php://input'), $_SERVER['HTTP_X_ZAPX_WEBHOOK_SIGNATURE'] ?? null);
```

## Limits

- **API rate limit**: 120 requests per minute per token, and per account across all tokens (more tokens do not
  raise it). The SDK waits for `Retry-After` and retries `429` up to three times. Order creation has an additional
  per-account and per-IP order brake.
- **Ramp-up limits** of new reseller accounts, enforced on order creation: days 0-30 at most 500 EUR of new orders
  per 30 days and 15 new services per 24 h, days 31-90 2,000 EUR and 50, then open. A dispute or abuse strike holds
  the stage. Refusals: `403 reseller_ramp_paused`, `409 reseller_ramp_monthly_cap`, `429 reseller_ramp_daily_services`
  (with `Retry-After`; the SDK does not wait these out, the module shows the error and "Create" can be retried
  later). `GET /api/v1/reseller` shows the current stage.
- **One open order per `externalServiceId`**: while an order with that id is pending, a second one is refused with
  `409 reseller_external_service_id_taken`. Cancel or finish the first order (ZapX dashboard) before retrying.
- **End customers**: up to 5,000 per reseller (soft cap, ask support to raise it).
- **Volume tiers**: discounts on monthly net revenue apply automatically once you have at least 3 end customers with
  an active assigned service; not combinable with coupons or partner codes.
- Supported product types for ordering: gameserver, vServer, TeamSpeak, Discord bot (plan based). Dedicated servers
  and domains can be assigned but not ordered by these modules yet.

## SDK

```php
require 'sdk/php/autoload.php'; // or the SDK ZIP of the GitHub release (not on Packagist yet)

$client = new ZapX\Reseller\Client(getenv('ZAPX_API_TOKEN'));            // production base URL by default
$customer = $client->ensureCustomer('42', 'Jane Doe', 'jane@example.com');
$order = $client->createOrder([
    'productSlug' => 'minecraft', 'planSlug' => '...', 'billingCycleSlug' => 'monthly',
    'configuration' => ['serverName' => 'Jane SMP'], 'requestImmediateStart' => true,
    'reseller' => ['customerId' => $customer['id'], 'externalServiceId' => '1001'],
], 'shop:1001:1');
```

Errors throw `ZapX\Reseller\ApiException` (`getStatus()`, `getErrorCode()`, `getDetails()`, `describe()`). The
`Provisioner` class wraps the whole lifecycle above for your own integrations.

## Known gaps

- Terminate cancels at the end of the ZapX term (no immediate deletion via the API); the server is stopped, flagged
  and unlinked right away.
- A game variant cannot be changed by the module after the order.
- Discord bot orders send no `service.ready` webhook today; they are linked by the cron / scheduler sweep (about 5-7
  minutes after the order).
- The white-label panel covers gameservers, vServers, TeamSpeak and Discord bots; dedicated servers and domains have no
  panel page (no "Open Control Panel" for them) and cannot be ordered by these modules.
- Custom resource configurations (`resourceConfig`) are passed through on create, but plan changes support package
  plans only.
- WHMCS: the module functions are tested live against ZapX with WHMCS-like parameters (`tests/live/whmcs_lifecycle.php`);
  report problems with a specific WHMCS version as a GitHub issue.

## Tested

1.0.0 was tested end to end against ZapX production with a test reseller account (December 2026):

| Step | WHMCS module | Paymenter extension |
|---|---|---|
| Test connection | yes | yes |
| Create (end customer, order, link) | TeamSpeak, linked synchronously | Discord bot (linked by the sweep), Minecraft gameserver (linked synchronously, `service.ready` webhook delivered and verified) |
| Create again / retry after a timeout | no second order | no second order (order call timed out, retry with the same key) |
| Unpaid order (3-D Secure) | kept, reason shown, no second order | - |
| Power start / stop / restart | yes | yes (errors shown as notification) |
| Suspend / unsuspend | flag + stop/start | flag + stop/start |
| Change package | `ts-10` -> `ts-30` | `dbot-1gb` -> `dbot-2gb` |
| Open control panel | one-time link | button -> server page in the white-label panel |
| Terminate | cancelled at term end, unlinked | cancelled at term end, unlinked |

New in 1.1.0 (December 2026): the WHMCS module functions were tested against ZapX production (order with a game variant,
take back a cancellation, resume an ended service including the charge, unsuspend with and without the automatic resume).
The Paymenter extension was tested in Paymenter v1.6.1 and v1.2.11 against a simulated ZapX API.

## Development

```bash
scripts/sync-sdk.sh    # copy sdk/php into both module bundles after an SDK change
scripts/check.sh       # php -l on every file, offline SDK tests, bundle freshness
scripts/package.sh     # release ZIPs into dist/ (WHMCS, Paymenter, SDK) + SHA256SUMS
```

Live test of the WHMCS module against a real ZapX account (places real orders, use a test account):
`ZAPX_API_TOKEN=... ZAPX_E2E_ORDER='{"type":"teamspeak","productSlug":"teamspeak","planSlug":"ts-10"}' php tests/live/whmcs_lifecycle.php`

## Support

- Integration questions and bugs: GitHub issues of this repository.
- ZapX account, billing and reseller status: ZAP-Hosting support (https://zap-hosting.com).
- Security issues: please report privately to ZAP-Hosting support instead of opening a public issue.

## License

MIT, see [LICENSE](LICENSE). Copyright (c) 2026 ZAP-Hosting GmbH.
