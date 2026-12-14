<?php

declare(strict_types=1);

/**
 * Single-purpose POST endpoint for the settings page buttons.
 */

use HaS3Sleep\Config;
use HaS3Sleep\Discovery;
use HaS3Sleep\Interfaces;
use HaS3Sleep\PhpMqttAdapter;
use HaS3Sleep\Plugin;
use HaS3Sleep\Runner;
use HaS3Sleep\Web;

require __DIR__ . '/include/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Web::respond(405, ['ok' => false, 'error' => 'POST required']);
}

if (!Web::csrfValid()) {
    Web::denyCsrf();
}

$action = (string) ($_POST['action'] ?? '');
$apply = truthy($_POST['apply'] ?? false);
$force = truthy($_POST['force'] ?? false);
$plugin = new Plugin();

try {
    switch ($action) {
        case 'test-mqtt':
            $client = new PhpMqttAdapter($plugin->config, $plugin->logger);
            $client->connect();

            try {
                $connected = $client->isConnected();
            } finally {
                $client->disconnect();
            }

            Web::respond($connected ? 200 : 409, [
                'ok' => $connected,
                'message' => $connected ? 'Connected to the MQTT broker.' : 'The connection was not established.',
            ]);
            // no break

        case 'test-wol':
            $selected = $plugin->interfaces->selected($plugin->config);
            $results = $plugin->interfaces->applyWol($selected, !$apply);
            $ready = Interfaces::anyReady($results);

            Web::respond($ready ? 200 : 409, [
                'ok' => $ready,
                'dry_run' => !$apply,
                'selected' => $selected,
                'results' => $results,
            ]);
            // no break

        case 'test-cycle':
            $result = $plugin->request->submit('ui', $force, !$apply, true);

            Web::respond($result['ok'] ? 202 : 409, [
                'ok' => $result['ok'],
                'dry_run' => !$apply,
                'message' => $result['message'],
                'request_id' => $result['request_id'],
            ]);
            // no break

        case 'test-sleep':
            if (!truthy($_POST['confirm'] ?? false)) {
                Web::respond(400, ['ok' => false, 'error' => 'Confirmation is required to sleep the server.']);
            }

            $result = $plugin->request->submit('ui', $force, !$apply);

            Web::respond($result['ok'] ? 202 : 409, [
                'ok' => $result['ok'],
                'dry_run' => !$apply,
                'message' => $result['message'],
                'request_id' => $result['request_id'],
            ]);
            // no break

        case 'restart':
            $command = (new Runner())->run([__DIR__ . '/scripts/ha-s3-sleep', 'restart'], 30);

            Web::respond($command->ok() ? 200 : 500, [
                'ok' => $command->ok(),
                'message' => $command->ok() ? 'Daemon restarted.' : 'Restart failed: ' . $command->lastError(),
            ]);
            // no break

        case 'cancel':
            $cancelled = $plugin->request->cancel();

            Web::respond($cancelled ? 200 : 409, [
                'ok' => $cancelled,
                'message' => $cancelled ? 'Stale lock cleared.' : 'A sleep sequence is still running.',
            ]);
            // no break

        case 'recover':
            $result = $plugin->sequence->recover();

            Web::respond($result['ok'] ? 200 : 409, [
                'ok' => $result['ok'],
                'restored' => $result['restored'],
                'failures' => $result['failures'],
            ]);
            // no break

        case 'remove-discovery':
            $host = trim($plugin->config->get('MQTT_HOST'));

            if ($host === '') {
                Web::respond(200, ['ok' => true, 'skipped' => true, 'message' => 'No broker configured.']);
            }

            $client = new PhpMqttAdapter($plugin->config, $plugin->logger);
            $client->connect();

            try {
                $discovery = new Discovery($plugin->config, $plugin->logger);
                $removal = $discovery->remove($client);
                $client->publish($plugin->config->mqttPrefix() . '/availability', 'offline', 1, true);
            } finally {
                $client->disconnect();
            }

            Web::respond($removal['ok'] ? 200 : 409, [
                'ok' => $removal['ok'],
                'removed' => $removal['removed'] ?? 0,
                'errors' => $removal['errors'] ?? [],
            ]);
            // no break

        case 'show-token':
            Web::respond(200, [
                'ok' => true,
                'token' => Config::ensureHttpToken(),
            ]);
            // no break

        case 'rotate-token':
            $token = Config::rotateHttpToken();

            Web::respond(200, [
                'ok' => true,
                'token' => $token,
                'message' => 'Copy the new token now; it is not shown again.',
            ]);
            // no break

        default:
            Web::respond(400, ['ok' => false, 'error' => 'Unknown action.']);
    }
} catch (Throwable $throwable) {
    $plugin->logger->error('Settings action failed', [
        'action' => $action,
        'error' => $throwable->getMessage(),
    ]);

    Web::respond(500, ['ok' => false, 'error' => 'The action failed. Check the plugin log for details.']);
}
