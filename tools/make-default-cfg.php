<?php

declare(strict_types=1);

/**
 * Generate src/default.cfg from the single source of truth (Schema).
 * Usage: php tools/make-default-cfg.php [output.cfg]
 */

require dirname(__DIR__) . '/src/include/bootstrap.php';

use HaS3Sleep\Config;
use HaS3Sleep\Schema;

$lines = [
    '# HA S3 sleep - default configuration',
    '# Copied to /boot/config/plugins/ha-s3-sleep on first install.',
    '# Regenerate with: php tools/make-default-cfg.php',
    '',
];

foreach (array_keys(Schema::fields()) as $key) {
    $lines[] = $key . '=' . Config::quote((string) Schema::defaults()[$key]);
}

$output = $argv[1] ?? dirname(__DIR__) . '/src/default.cfg';

if (file_put_contents($output, implode("\n", $lines) . "\n") === false) {
    fwrite(STDERR, "Could not write {$output}\n");
    exit(1);
}

echo "Wrote {$output}\n";
