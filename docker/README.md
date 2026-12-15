# Local test environments

## Paymenter

```bash
cd docker/paymenter
cp .env.example .env        # local-only passwords
docker compose up -d
docker compose exec paymenter php artisan app:init "ZapX test" http://localhost:8080
```

Then create the first admin user as described in the Paymenter installation docs (https://paymenter.org/docs).

Open http://localhost:8080/admin, then **Servers > New server > ZapX**. Use the API token of a test reseller account
(orders are real). Tested with the image tag `v1.6.1` (pin `image: ghcr.io/paymenter/paymenter:v1.6.1` for a
reproducible setup). The extension's routes and scheduler task register once the server record exists. The pending-order sweep is a Laravel scheduler task: run
`docker compose exec paymenter php artisan schedule:run` (or add the usual every-minute cron) to trigger it; the
webhook makes it unnecessary in normal operation.
To receive webhooks locally, expose port 8080 with a tunnel (e.g. `cloudflared tunnel --url http://localhost:8080`)
and register `https://<tunnel>/extensions/zapx/webhook` in the ZapX dashboard.

## WHMCS

WHMCS is commercial software and cannot be redistributed, so there is no container here. Use a WHMCS
development license (https://www.whmcs.com/develop/) on any PHP 8.1+ web server, then copy
`whmcs/modules/servers/zapxreseller` into `<whmcs>/modules/servers/`.

## Offline checks

`scripts/check.sh` runs `php -l` on every file, the SDK tests (fake HTTP transport, no network) and verifies that the
bundled SDK copies are up to date. Without a local PHP it uses `docker run php:8.1-cli`.
