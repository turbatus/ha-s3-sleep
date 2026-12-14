<?php

declare(strict_types=1);

/**
 * Download the selected log as a file. GET only: no side effects, no secrets.
 */

use HaS3Sleep\Paths;

require __DIR__ . '/include/bootstrap.php';

$persistent = truthy($_GET['persistent'] ?? false);
$file = $persistent ? Paths::persistLogFile() : Paths::logFile();
$name = $persistent ? 'ha-s3-sleep-persistent.log' : 'ha-s3-sleep.log';

header('Content-Type: text/plain; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Cache-Control: no-store');

if (is_file($file)) {
    readfile($file);
}
