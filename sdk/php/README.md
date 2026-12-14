# ZapX reseller SDK for PHP

Dependency-free PHP 8.1+ client (`ext-curl`, `ext-json`) for the ZapX Public API, focused on the reseller
programme: end customers, service assignments, orders, catalog, power, plan changes, cancellation and webhook
verification. Used by the WHMCS module and the Paymenter extension in this repository.

```bash
# not on Packagist yet: unpack zapx-reseller-php-sdk-<version>.zip from the GitHub release
require 'zapx-reseller-sdk/autoload.php';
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
// $result['state']: "resolved" (serviceType/serviceId set), "pending" (resolve later with $provisioner->resolve()) or
// "payment_required" (order kept, payment open in the ZapX dashboard; $result['message'] says what to do).

// One-time sign-in of the end customer into your white-label panel, on the page of the service:
$link = $client->createCustomerLoginUrl($result['customerId'], \ZapX\Reseller\ServiceTypes::panelPath($result['serviceType'], $result['serviceId']));
header('Location: ' . $link['url']);
```

Tests (no network): `php tests/run.php`. See the repository README for the lifecycle mapping and limits.
