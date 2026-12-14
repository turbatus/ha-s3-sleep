<?php

declare(strict_types=1);

/**
 * MQTT daemon child, started and restarted by the supervisor.
 */

use HaS3Sleep\Fs;
use HaS3Sleep\Paths;
use HaS3Sleep\Plugin;

require __DIR__ . '/include/bootstrap.php';

// On Unraid, ext-pcntl is present and lets the child exit through the normal
// retain-offline path instead of being killed mid-publish. Portable PHP builds
// without pcntl simply skip this; the supervisor still stops the child.
if (function_exists('pcntl_async_signals') && defined('SIGTERM')) {
    pcntl_async_signals(true);

    $stop = static function (): void {
        Fs::atomicWrite(Paths::stopFlag(), '1');
    };

    pcntl_signal(SIGTERM, $stop);

    if (defined('SIGINT')) {
        pcntl_signal(SIGINT, $stop);
    }
}

$plugin = new Plugin();

exit($plugin->mqtt->run() ? 0 : 1);
