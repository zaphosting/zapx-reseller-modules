<?php

use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Servers\ZapX\ZapX;

// Signed by ZapX (X-ZapX-Webhook-Signature), so CSRF protection does not apply. The CSRF middleware class was
// renamed in Laravel 13 (PreventRequestForgery); exclude whichever one this Paymenter version uses.
$csrfMiddleware = array_values(array_filter([
    'Illuminate\\Foundation\\Http\\Middleware\\PreventRequestForgery',
    'Illuminate\\Foundation\\Http\\Middleware\\VerifyCsrfToken',
    'App\\Http\\Middleware\\VerifyCsrfToken',
], 'class_exists'));

Route::post('/extensions/zapx/webhook', [ZapX::class, 'webhook'])
    ->withoutMiddleware($csrfMiddleware)
    ->name('extensions.servers.zapx.webhook');
