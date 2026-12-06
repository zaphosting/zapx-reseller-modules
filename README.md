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

> Status: **0.1.0, preview.** Built against the ZapX reseller API phase 2 contract. Parts of that contract are still
> being rolled out on the ZapX side; they are marked `TODO(contract)` in the code and listed under
> [Known gaps](#known-gaps).

## How it works

- Your ZapX account runs in **reseller mode** and stays **owner and payer** of every service it orders. Your
  customers have no ZAP contract.
- Every client of your billing system becomes a ZapX **end customer** (`externalId` = client id).
- Every service of your billing system is linked to its ZapX service (`externalServiceId` = service id).
- Orders go through `POST /api/v1/orders` with a `reseller` block and an `Idempotency-Key`, so a retried or
  double-clicked "Create" never buys twice. ZapX links the service to the end customer as soon as it exists.
- Provisioning is asynchronous: the module waits a few seconds, then finishes in the background (webhook
  `service.ready`, plus a periodic sweep as backup).

## Requirements

- An **active ZapX reseller account** (ZapX dashboard, *Settings > Reseller*). Activation needs a verified e-mail,
  2FA or a passkey, at least one paid invoice, accepted reseller terms and DPA and an abuse contact.
- A **saved payment method** or account balance on the reseller account. Payments that need an interactive
  3-D Secure confirmation cannot complete through the API.
- An **API token** (ZapX dashboard, *API access*) with these permissions:

  | Purpose | Permissions |
  |---|---|
  | Reseller account, end customers, assignments | `reseller.view`, `reseller.manage` (account-wide; a token limited to single services does not satisfy them) |
  | Catalog and orders | `orders.view`, `orders.create` |
  | Status, power, plan changes, cancellation | per product type you sell: `<type>.view`, `<type>.start` / `.stop` / `.restart` (gameserver, discord_bot) or `<type>.power.start` / `.power.stop` / `.power.restart` (vserver, teamspeak, dedicated), `<type>.plan_change`, `<type>.billing.cancel`, `<type>.billing.renew` |
  | Webhooks (optional, to manage them by API) | `webhooks.view`, `webhooks.manage` |

  Example for gameservers: `gameserver.view gameserver.start gameserver.stop gameserver.restart
  gameserver.plan_change gameserver.billing.cancel gameserver.billing.renew`.
- PHP 8.1+ with `curl` and `json`. WHMCS 8.x, or Paymenter v1 (tested against the `master` extension API,
  release v1.6.0).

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
     Never change it once services exist.
   - Click **Test Connection**: it checks the token and that reseller mode is active.
3. Create a product (type *Other*), tab *Module Settings*, module **ZapX Reseller**, then pick
   *Product Type*, *Product Slug*, *Plan Slug*, *Region* and *Game* (dropdowns are loaded from the ZapX catalog).
   - *ZapX Billing Cycle* "Match" maps WHMCS Monthly / Quarterly / Semi-Annually / Annually; other cycles need a
     fixed ZapX cycle.
   - *Configuration JSON* is sent as `configuration` (vServers need e.g. `{"templateId": "..."}`).
   - Per service overrides: configurable options or custom fields named `plan`, `region`, `game`,
     `server name`, or `configuration.<key>` (e.g. `configuration.templateId|Operating System`).
   - *Request Immediate Start* sends `requestImmediateStart: true`, the express early-start request that ZapX
     requires for paid, withdrawable API orders (given by your reseller account, not by your end customer).
4. Optional: generate products from the catalog (dry run first):
   ```bash
   php modules/servers/zapxreseller/bin/import-catalog.php --server=1                       # list products
   php modules/servers/zapxreseller/bin/import-catalog.php --server=1 --product=<slug> --markup=30
   php modules/servers/zapxreseller/bin/import-catalog.php --server=1 --product=<slug> --markup=30 --group=2 --apply
   ```
   Products are created hidden, priced at the ZapX monthly price plus markup. Review them before going live.
5. The module adds admin-only custom fields per product on first use: `ZapX Order ID`, `ZapX Service`,
   `ZapX Customer ID`, `ZapX Order Generation`. Do not edit them by hand.
6. `hooks.php` is loaded automatically: the WHMCS cron (`AfterCronJob`) links pending orders, `ClientEdit` keeps
   end-customer name and e-mail in sync.

Module calls are logged in *Utilities > Logs > Module Log* (the API token and webhook secret are masked).

## Installation: Paymenter

1. Copy `paymenter/extensions/Servers/ZapX` to `<paymenter>/extensions/Servers/ZapX` (SDK bundled in `lib/zapx-sdk`).
2. Admin: *Servers > New*, extension **ZapX Reseller**: API base URL, API token, webhook secret, optional ID prefix.
   Saving runs the connection test.
3. Products: assign the ZapX server and pick product type, ZapX product, plan, billing cycle, region and game.
   Configurable options override per service via their environment variable: `plan`, `region`, `game`,
   `server_name`, `configuration.<key>`.
4. Make sure Paymenter's scheduler runs (`* * * * * php artisan schedule:run`), it drives the pending-order
   sweep (every 5 minutes) next to the webhook.
5. Optional *Panel link* adds a "Manage server" button (`{type}`, `{id}` placeholders) for the coming ZapX
   white-label panel.

## Lifecycle mapping

| Billing system action | ZapX API calls |
|---|---|
| Create (WHMCS CreateAccount, Paymenter createServer) | `GET /reseller/assignments?externalServiceId=` (adopt a service a lost answer already bought) -> `GET/POST/PATCH /reseller/customers` (ensure end customer) -> `POST /orders` with `reseller: {customerId, externalServiceId}` and `Idempotency-Key: whmcs:<serviceid>:<generation>` -> poll `GET /reseller/orders/{orderId}` up to *Wait Seconds* -> `PUT /reseller/assignments/{type}/{id}` |
| Pending order finished | webhook `service.ready` or periodic sweep -> `GET /reseller/orders/{orderId}` -> store the ZapX service |
| Suspend | `PUT /reseller/assignments/{type}/{id}/suspension` `{suspended: true, reason}` + `POST /<type>/{id}/stop` (configurable). ZAP keeps billing the reseller. |
| Unsuspend | `PUT .../suspension` `{suspended: false}` + `POST /<type>/{id}/start` |
| Terminate | `POST /<type>/{id}/billing/cancel` (cancel **at the end of the ZapX term**, nothing is deleted or refunded immediately) + `stop` + suspension flag + `externalServiceId` renamed to `<id>:terminated:<time>`; the billing service is unlinked and gets a new idempotency generation |
| Change package (upgrade/downgrade) | `POST /<type>/{id}/plan-changes` `{target: {pricingMode: "package", targetPackageKey: <planSlug>, targetBillingIntervalCount}, requestImmediateStart}`; upgrades are charged to the reseller immediately |
| Client area | `GET /<type>/{id}` (name, status, address) + power buttons `POST /<type>/{id}/start|stop|restart` |
| Admin area (WHMCS) | order id, service, status, assignment, current term / cancellation (`GET /<type>/{id}/billing`) |
| Test connection | `GET /reseller` (active, status) |

`<type>` collections: `gameservers`, `vservers`, `teamspeak-servers`, `discord-bots`, `dedicated-servers`.

Idempotency: ZapX replays the answer of an order key for 24 h. A payment that failed or needs 3-D Secure, a failed
order, a changed order payload (`422 idempotency_key_reused`) or a termination move the service to a new key
generation, so the next "Create" places a fresh order. `409 order_outcome_unknown` never does: check the ZapX
dashboard first.

## Webhooks

Create a webhook in the ZapX dashboard (*API access > Webhooks*) and subscribe at least to `service.ready`:

- WHMCS: `https://<your-whmcs>/modules/servers/zapxreseller/webhook.php`, secret into the server's *Access Hash*
- Paymenter: `https://<your-paymenter>/extensions/zapx/webhook`, secret into the server's *Webhook secret*

Deliveries are verified (`X-ZapX-Webhook-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">`, 5 minute
replay window). Handled events: `service.ready` (link the service), `service.suspended`, `service.cancelled`,
`service.expiring`, `service.crashed`, `reseller.balance_low`, `reseller.tier_changed` (logged for the admin: WHMCS
activity log, Paymenter application log). Deliveries may repeat; handling is idempotent.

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
require 'sdk/php/autoload.php'; // or composer require zaphosting/zapx-reseller-sdk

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

- `TODO(contract)`: `POST /orders` `reseller` block, `GET /reseller/orders/{orderId}`, `service.ready` data
  `orderId` / `reseller`, and the events `reseller.balance_low` / `reseller.tier_changed` belong to reseller phase 2.
  Until `GET /reseller/orders/{id}` is live, the modules fall back to `GET /orders/{orderId}` (`items[].resourceType`
  / `resourceId`) and assign the service themselves.
- Terminate cancels at the end of the ZapX term (no immediate deletion via the API); the server is stopped and
  flagged right away.
- The cancel endpoint requires a rating (1-5); the modules send a neutral 3 with a fixed feedback text.
- No end-customer login yet: the white-label panel follows in ZapX phase 3. Until then the client area shows status
  and power buttons only.
- Custom resource configurations (`resourceConfig`) are passed through on create, but plan changes support package
  plans only.

## Development

```bash
scripts/sync-sdk.sh    # copy sdk/php into both module bundles after an SDK change
scripts/check.sh       # php -l on every file, offline SDK tests, bundle freshness
```

## Support

- Integration questions and bugs: GitHub issues of this repository.
- ZapX account, billing and reseller status: ZAP-Hosting support (https://zap-hosting.com).
- Security issues: please report privately to ZAP-Hosting support instead of opening a public issue.

## License

MIT, see [LICENSE](LICENSE). Copyright (c) 2026 ZAP-Hosting GmbH.
