<?php

/**
 * ZapX Reseller - catalog import helper for WHMCS (CLI).
 *
 * Creates one hidden WHMCS product per ZapX plan of a product, preconfigured with this module (product type,
 * product slug, plan slug), priced at the ZapX monthly price plus your markup. Review prices, descriptions and
 * visibility in WHMCS afterwards. Dry run by default.
 *
 *   php modules/servers/zapxreseller/bin/import-catalog.php --server=<server id> --product=<productSlug> \
 *       --group=<product group id> [--markup=30] [--currency=1] [--game=<gameSlug>] [--variant=<gameVariantSlug>] \
 *       [--region=<regionSlug>] [--apply]
 *
 * Without --product it lists the orderable ZapX products. With --variants=<gameSlug> it lists the variants of a game in
 * the `value|Label` form of a WHMCS configurable option (name the option "game variant|Server type").
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

require_once __DIR__ . '/../../../../init.php';
require_once __DIR__ . '/../lib/Support.php';

use WHMCS\Database\Capsule;
use ZapX\Reseller\Provisioner;
use ZapX\Reseller\ServiceTypes;
use ZapXResellerWhmcs\Support;

$args = getopt('', ['server:', 'product::', 'group::', 'markup::', 'currency::', 'game::', 'variant::', 'variants::', 'region::', 'apply']);

$serverRow = null;
foreach (Support::servers() as $row) {
    if ((int) $row->id === (int) ($args['server'] ?? 0)) {
        $serverRow = $row;
    }
}
if ($serverRow === null) {
    fwrite(STDERR, "--server=<id> must be the id of a ZapX Reseller server (Setup > Servers)\n");
    exit(1);
}

$client = Support::client(Support::serverParamsFromRow($serverRow));

if (!empty($args['variants'])) {
    foreach ($client->listGameVariants((string) $args['variants']) as $variant) {
        echo $variant['gameVariantSlug'] . '|' . Provisioner::gameVariantLabel($variant) . "\n";
    }
    exit(0);
}

$products = $client->listProducts();

if (empty($args['product'])) {
    foreach ($products as $product) {
        if (in_array($product['productKind'] ?? '', ServiceTypes::ORDERABLE_WITH_PLAN, true)) {
            printf("%-30s %-12s %s\n", $product['productSlug'], $product['productKind'], $product['name']);
        }
    }
    exit(0);
}

$product = null;
foreach ($products as $candidate) {
    if (($candidate['productSlug'] ?? '') === $args['product']) {
        $product = $candidate;
    }
}
if ($product === null || !in_array($product['productKind'] ?? '', ServiceTypes::ORDERABLE_WITH_PLAN, true)) {
    fwrite(STDERR, "Unknown or unsupported product slug\n");
    exit(1);
}

$groupId = (int) ($args['group'] ?? 0);
$markup = (float) ($args['markup'] ?? 30);
$currencyId = (int) ($args['currency'] ?? 1);
$apply = isset($args['apply']);
if ($apply && $groupId <= 0) {
    fwrite(STDERR, "--group=<product group id> is required with --apply\n");
    exit(1);
}

$plans = $client->listPlans((string) $product['productSlug'], $args['game'] ?? null);
foreach ($plans as $plan) {
    $cycles = array_column($plan['billingCycles'] ?? [], 'slug');
    if (!in_array('monthly', $cycles, true)) {
        printf("skip  %-30s (no monthly cycle)\n", $plan['planSlug']);
        continue;
    }
    // Markup on the list price; `resellerPrice` (informational, tier discount) is shown as your current cost.
    $price = round(($plan['amountCents'] / 100) * (1 + $markup / 100), 2);
    $cost = isset($plan['resellerPrice']) ? sprintf(' (your tier price %.2f)', $plan['resellerPrice'] / 100) : '';
    $name = $product['name'] . ' ' . $plan['name'];
    $exists = Capsule::table('tblproducts')
        ->where('servertype', Support::MODULE)
        ->where('configoption2', $product['productSlug'])
        ->where('configoption3', $plan['planSlug'])
        ->exists();
    if ($exists) {
        printf("exists %-30s %s\n", $plan['planSlug'], $name);
        continue;
    }
    printf("%s %-30s %-40s list %.2f %s%s -> price %.2f\n", $apply ? 'add  ' : 'plan ', $plan['planSlug'], $name, $plan['amountCents'] / 100, $plan['currency'] ?? '', $cost, $price);
    if (!$apply) {
        continue;
    }
    $result = localAPI('AddProduct', [
        'type' => 'other',
        'gid' => $groupId,
        'name' => $name,
        'paytype' => 'recurring',
        'hidden' => true,
        'module' => Support::MODULE,
        'autosetup' => 'payment',
        'configoption1' => (string) $product['productKind'],
        'configoption2' => (string) $product['productSlug'],
        'configoption3' => (string) $plan['planSlug'],
        'configoption4' => 'match',
        'configoption5' => (string) ($args['region'] ?? ''),
        'configoption6' => (string) ($args['game'] ?? ''),
        'configoption9' => 'on',
        'configoption10' => 'on',
        'configoption11' => '20',
        'configoption12' => (string) ($args['variant'] ?? ''),
        'pricing' => [$currencyId => ['monthly' => $price]],
    ]);
    if (($result['result'] ?? '') !== 'success') {
        printf("  failed: %s\n", $result['message'] ?? 'unknown error');
        continue;
    }
    // Pin the product to the ZapX server group is left to the admin (Module Settings > Server Group).
    printf("  product id %d\n", $result['pid']);
}

if (!$apply) {
    echo "\nDry run. Add --apply --group=<id> to create the products (hidden).\n";
}
