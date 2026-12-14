<?php

declare(strict_types=1);

/**
 * Tail either the RAM log or the optional persistent log for the live viewer.
 */

use HaS3Sleep\Fs;
use HaS3Sleep\Paths;

require __DIR__ . '/include/bootstrap.php';

$persistent = truthy($_GET['persistent'] ?? false);
$file = $persistent ? Paths::persistLogFile() : Paths::logFile();
$lines = (int) ($_GET['lines'] ?? 200);
$lines = max(1, min(2000, $lines));

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

echo implode("\n", Fs::tail($file, $lines)) . "\n";
