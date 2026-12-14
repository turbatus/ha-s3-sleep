<?php

declare(strict_types=1);

/**
 * Test runner. All paths are redirected into a scratch tree before the plugin
 * bootstrap is loaded, so nothing on the real host is ever touched.
 */

$base = getenv('HA_S3_SLEEP_TEST_ROOT');

if ($base === false || $base === '') {
    $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ha-s3-sleep-tests-' . getmypid() . '-' . bin2hex(random_bytes(3));
}

$base = rtrim($base, '/\\');
@mkdir($base, 0777, true);

putenv('HA_S3_SLEEP_TEST_ROOT=' . $base);
putenv('HA_S3_SLEEP_PLUGIN_DIR=' . $base . '/plugin');
putenv('HA_S3_SLEEP_BOOT_DIR=' . $base . '/boot');
putenv('HA_S3_SLEEP_VAR_DIR=' . $base . '/var');
putenv('HA_S3_SLEEP_RUN_DIR=' . $base . '/run');
putenv('HA_S3_SLEEP_LOG_FILE=' . $base . '/log/ha-s3-sleep.log');
putenv('HA_S3_SLEEP_STATE_FILE=' . $base . '/var/state.json');
putenv('HA_S3_SLEEP_WORKLOADS_FILE=' . $base . '/var/workloads.json');
putenv('HA_S3_SLEEP_LOCK_FILE=' . $base . '/run/sleep.lock');
putenv('HA_S3_SLEEP_CONFIG_FILE=' . $base . '/boot/ha-s3-sleep.cfg');
putenv('HA_S3_SLEEP_SECRETS_FILE=' . $base . '/boot/secrets.cfg');
putenv('HA_S3_SLEEP_PERSIST_LOG_FILE=' . $base . '/boot/ha-s3-sleep.log');
putenv('HA_S3_SLEEP_SYSFS=' . $base . '/sys');
putenv('HA_S3_SLEEP_PROCFS=' . $base . '/proc');
putenv('HA_S3_SLEEP_EMHTTP=' . $base . '/emhttp');
putenv('HA_S3_SLEEP_HOSTNAME=unraid-test');

require dirname(__DIR__) . '/src/include/bootstrap.php';
require __DIR__ . '/harness.php';
require __DIR__ . '/support.php';

$files = glob(__DIR__ . '/test_*.php') ?: [];
sort($files);

foreach ($files as $file) {
    require $file;
}

exit(TestHarness::summary());
