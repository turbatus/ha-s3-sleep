<?php

declare(strict_types=1);

/**
 * PSR-4 autoloader for the vendored runtime dependencies.
 *
 * Everything is committed so the plugin never needs Composer or network access
 * at install or runtime. Versions are pinned in VERSIONS.md.
 */

$haS3SleepVendor = [
    'PhpMqtt\\Client\\' => __DIR__ . '/php-mqtt/client/src/',
    'Psr\\Log\\' => __DIR__ . '/psr/log/src/',
    'MyCLabs\\Enum\\' => __DIR__ . '/myclabs/php-enum/src/',
];

spl_autoload_register(static function (string $class) use ($haS3SleepVendor): void {
    foreach ($haS3SleepVendor as $prefix => $base) {
        $length = strlen($prefix);

        if (strncmp($class, $prefix, $length) !== 0) {
            continue;
        }

        $file = $base . str_replace('\\', '/', substr($class, $length)) . '.php';

        if (is_file($file)) {
            require $file;
        }

        return;
    }
});

unset($haS3SleepVendor);
