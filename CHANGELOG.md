# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), versions follow [SemVer](https://semver.org/).

## [Unreleased]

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
