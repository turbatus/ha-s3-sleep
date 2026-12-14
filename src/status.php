<?php

declare(strict_types=1);

/**
 * Lightweight JSON status for the settings page's live panel.
 */

use HaS3Sleep\Plugin;

require __DIR__ . '/include/bootstrap.php';

$plugin = new Plugin();
$state = $plugin->state->read();

$status = [
    'ok' => true,
    'version' => \HaS3Sleep\Version::VERSION,
    'hostname' => \HaS3Sleep\Config::hostname(),
    'dry_run' => truthy(getenv('HA_S3_SLEEP_DRY_RUN')),
    'daemon' => [
        'supervisor' => \HaS3Sleep\Process::isRunning(\HaS3Sleep\Paths::supervisorPid()),
        'mqtt' => \HaS3Sleep\Process::isRunning(\HaS3Sleep\Paths::mqttPid()),
        'http' => \HaS3Sleep\Process::isRunning(\HaS3Sleep\Paths::httpPid()),
        'lock' => $plugin->lock->read(),
    ],
    'transports' => [
        'mqtt' => $plugin->config->bool('MQTT_ENABLED'),
        'http' => $plugin->config->bool('HTTP_ENABLED'),
        'api' => $plugin->config->bool('API_ENABLED'),
    ],
    'topics' => $plugin->topics(),
    'state' => $state,
];

\HaS3Sleep\Web::respond(200, $status);
