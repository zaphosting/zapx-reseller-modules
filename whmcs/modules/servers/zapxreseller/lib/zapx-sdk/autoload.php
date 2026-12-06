<?php

declare(strict_types=1);

/*
 * PSR-4 autoloader for installations without Composer (WHMCS, Paymenter bundles).
 * Registers `ZapX\Reseller\*` -> src/*.php. Harmless when Composer already loaded the classes.
 */
if (!class_exists('ZapX\\Reseller\\Client', false)) {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'ZapX\\Reseller\\';
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            return;
        }
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}
