<?php

declare(strict_types=1);

/**
 * HA S3 sleep - bootstrap.
 *
 * Works from any entry point: the Unraid WebGUI page, the PHP built-in HTTP
 * server, the MQTT child, or the CLI. Registers a tiny PSR-4 style autoloader
 * for the plugin's own namespace and loads the vendored libraries.
 */

define('HA_S3_SLEEP_SRC', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    $prefix = 'HaS3Sleep\\';
    $length = strlen($prefix);

    if (strncmp($class, $prefix, $length) !== 0) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, $length));
    $file = __DIR__ . '/../lib/' . $relative . '.php';

    if (is_file($file)) {
        require $file;
    }
});

require HA_S3_SLEEP_SRC . '/include/helpers.php';

$vendorAutoload = HA_S3_SLEEP_SRC . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require $vendorAutoload;
}
