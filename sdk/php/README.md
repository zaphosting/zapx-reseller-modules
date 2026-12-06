# ZapX reseller SDK for PHP

Dependency-free PHP 8.1+ client (`ext-curl`, `ext-json`) for the ZapX Public API, focused on the reseller
programme: end customers, service assignments, orders, catalog, power, plan changes, cancellation and webhook
verification. Used by the WHMCS module and the Paymenter extension in this repository.

```bash
composer require zaphosting/zapx-reseller-sdk   # or: require 'sdk/php/autoload.php';
```

```php
use ZapX\Reseller\Client;
use ZapX\Reseller\Provisioner;

$client = new Client(getenv('ZAPX_API_TOKEN'), Client::DEFAULT_BASE_URL);
$result = (new Provisioner($client))->provision([
    'externalCustomerId' => '42',
    'customerName' => 'Jane Doe',
    'customerEmail' => 'jane@example.com',
    'externalServiceId' => '1001',
    'idempotencyKey' => 'myshop:1001:1',
    'order' => [
        'productSlug' => '<productSlug>', 'planSlug' => '<planSlug>', 'billingCycleSlug' => 'monthly',
        'configuration' => ['serverName' => 'Jane SMP'], 'requestImmediateStart' => true,
    ],
]);
// $result['state'] is "resolved" (serviceType/serviceId set) or "pending" (resolve later with $provisioner->resolve()).
```

Tests (no network): `php tests/run.php`. See the repository README for the lifecycle mapping and limits.
