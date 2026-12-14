<?php

declare(strict_types=1);

/**
 * Settings save endpoint. Every POST is checked against the WebGUI CSRF token;
 * all values go through the same Validator used by the CLI.
 */

use HaS3Sleep\Config;
use HaS3Sleep\Runner;
use HaS3Sleep\Validator;
use HaS3Sleep\Web;

require __DIR__ . '/include/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Web::respond(405, ['ok' => false, 'error' => 'POST required']);
}

if (!Web::csrfValid()) {
    Web::denyCsrf();
}

$return = (string) ($_POST['return'] ?? '/Settings/HAS3sleep');
$result = Validator::validate($_POST, Config::loadSecrets());

if ($result['errors'] !== []) {
    Web::flash([
        'status' => 'error',
        'message' => 'Settings were not saved. Correct the highlighted fields.',
        'errors' => $result['errors'],
        'warnings' => $result['warnings'],
    ]);
    Web::redirect($return);
}

$config = new Config();
$config->save($result['values']);
Config::saveSecrets($result['secrets']);

if ($config->bool('HTTP_ENABLED')) {
    Config::ensureHttpToken();
}

foreach ([
    'vm_include' => 'VM_INCLUDE',
    'vm_exclude' => 'VM_EXCLUDE',
    'docker_include' => 'DOCKER_INCLUDE',
    'docker_exclude' => 'DOCKER_EXCLUDE',
    'docker_order' => 'DOCKER_ORDER',
] as $kind => $field) {
    $names = $_POST[$field] ?? [];

    if (is_string($names)) {
        $names = preg_split('/[\s,]+/', $names) ?: [];
    }

    Web::saveSelections($kind, is_array($names) ? $names : []);
}

$restart = (new Runner())->run([
    __DIR__ . '/scripts/ha-s3-sleep',
    'restart',
], 30);

$message = 'Settings saved.';
$status = 'ok';

if (!$restart->ok()) {
    $status = 'warn';
    $message = 'Settings saved, but the daemon restart failed: ' . $restart->lastError();
}

Web::flash([
    'status' => $status,
    'message' => $message,
    'errors' => [],
    'warnings' => $result['warnings'],
]);

Web::redirect($return);
