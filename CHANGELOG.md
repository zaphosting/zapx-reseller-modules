# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), versions follow [SemVer](https://semver.org/).

## [Unreleased]

### Changed
- README: ZapX no longer caps new orders of new reseller accounts; only paused accounts are refused
  (`403 reseller_ramp_paused`).

## [1.1.0] - 2026-12-30

### Added
- Bring back an ended service while ZapX keeps its data (7 days): SDK `Client::getResumeOffer()`,
  `Client::resumeService()`, `ServiceTypes::supportsResume()` and the class `Reactivator`; WHMCS admin button "Resume ZapX
  Service" (first click shows the price, second click confirms) and the admin field "ZapX Resume"; Paymenter admin page
  "ZapX resume". Also takes back a cancellation while the paid term still runs, and finds the service again after
  "Terminate". Needs the token permissions `<type>.billing.renew` and `orders.create`.
- Optional, off by default: resume an ended service when the billing system unsuspends it (WHMCS "Resume On Unsuspend",
  Paymenter "Resume ended ZapX term on unsuspend"). Every such resume charges your ZapX account.
- Game variants (e.g. Paper, Fabric, Oxide): SDK `Client::listGameVariants()`, product settings "Game Variant" (WHMCS) and
  "Game variant" (Paymenter), choice of the client through a configurable option `game variant` / `game_variant` or the
  Paymenter checkout dropdown; `import-catalog.php --variant` and `--variants`.
- `service.reactivated` is logged; `service.suspended` with reason `term_ended` points to the resume button.

### Changed
- Unsuspending a service whose ZapX term is over reports that instead of success; the server was not coming back.
- Existing setups need no change: without a variant orders are sent as before, `configuration.gameVariantSlug` keeps
  working, and the new WHMCS module settings are appended after the existing ones.

### Fixed
- White label: the client area showed TeamSpeak servers with a provider host name (`<n>.zap-ts3.com:<port>`). It shows IP
  and port now, looked up in DNS; your own domain stays as it is, and without a DNS answer no address is shown.

## [1.0.0] - 2026-12-15

First stable release, tested end to end against ZapX production (WHMCS module functions and Paymenter v1.6.1).

### Added
- White-label panel sign-on: SDK `Client::createCustomerLoginUrl()` and `ServiceTypes::panelPath()`; WHMCS
  `ServiceSingleSignOn` ("Open Control Panel" in the client area) and `AdminSingleSignOn` ("Open Panel as Client");
  Paymenter action "Open control panel". The link is created on click (5 minutes, single use) and opens the page of
  the service.
- Readable failure reasons of `GET /reseller/orders/{id}` (`order_expired`, `service_not_ready_within_24h`, ...).
- `reseller.balance_low` and `reseller.tier_changed` are logged with balance, threshold and tier percentages.
- Server card on the service page: Paymenter shows a "Server" view (name, status badge, address with copy button,
  game/slots, operating system, resources, location), WHMCS shows the same summary in the client area. Built from
  the new SDK class `ServiceSummary`, which also hides provider host names (white label).
- `scripts/package.sh` (release ZIPs + checksums), `tests/live/whmcs_lifecycle.php` (live lifecycle test),
  marketplace listing drafts.

### Changed
- All `TODO(contract)` parts now follow the live API; the `GET /orders/{id}` fallback for resolving services is gone.
- Unpaid orders (3-D Secure, failed payment) are kept instead of moving to a new idempotency key: ZapX reserves the
  `externalServiceId` for the open order, so a new order would be refused. "Create" shows the reason, the service is
  linked once the order is paid in ZapX.
- Plan changes find the accepted package key with `plan-change-preview` (plan slug, or the plan-change option with
  the plan's name); some products accept only one of them.
- The service address is read from the documented fields (`primaryEndpoint`, `primaryIp`, TeamSpeak domain); before,
  the client area showed no address.
- Cancellation sends only `confirm: true` (no fixed rating and feedback text anymore).
- `POST /orders` waits up to 120 s (option `orderTimeout`); a timeout is still retried safely with the same key.
- Paymenter: power and panel errors are shown as a notification instead of failing silently; the default server name
  is the product name plus the service id. The setting *Panel link* was replaced by *Control panel button*.

## [0.1.0] - 2026-12-06

### Added
- PHP SDK `zaphosting/zapx-reseller-sdk` (`ZapX\Reseller\`): curl client for the reseller, order, catalog,
  service power, plan change and billing endpoints; `ApiException` with API error code; retry on `429`
  (`Retry-After`) and on network/5xx errors for idempotent requests; `Idempotency-Key` support;
  `WebhookVerifier` for `X-ZapX-Webhook-Signature`; `Provisioner` with the shared billing lifecycle;
  offline test runner.
- WHMCS provisioning module `zapxreseller`: catalog-driven product settings, TestConnection, CreateAccount
  (end customer + order with reseller block, async completion), Suspend/Unsuspend, Terminate (cancel at term end),
  ChangePackage, client area with power buttons, admin services tab, cron hook for pending orders, client sync
  hook, webhook receiver, catalog import CLI.
- Paymenter v1 server extension `ZapX`: same lifecycle, product config from the ZapX catalog, power and panel
  actions, webhook route, scheduled pending-order sweep.
- Local Paymenter docker compose, lint/test scripts.

### Known gaps
- Reseller phase 2 contract parts (`reseller` order block, `GET /reseller/orders/{id}`, extended `service.ready`,
  `reseller.*` events) are coded against the agreed contract and marked `TODO(contract)`.
