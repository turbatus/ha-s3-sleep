<?php

declare(strict_types=1);

/**
 * Router for PHP's built-in web server, started by the supervisor as:
 *
 *   php -S 127.0.0.1:8765 -t /usr/local/emhttp/plugins/ha-s3-sleep http.php
 *
 * Every request is authenticated by Http; there are no static files.
 */

use HaS3Sleep\Http;

require __DIR__ . '/include/bootstrap.php';

ini_set('display_errors', '0');

try {
    $plugin = new HaS3Sleep\Plugin();

    $plugin->state->patch([
        'http_listening' => true,
        'listener' => 'online',
    ]);
    [$method, $uri, $remote, $headers, $body] = Http::fromGlobals();

    $response = (new Http($plugin->config, $plugin->state, $plugin->logger, $plugin->request, $plugin->unraid))
        ->handle($method, $uri, $remote, $headers, $body);
} catch (Throwable $throwable) {
    $response = [
        'status' => 500,
        'headers' => ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
        'body' => '{"ok":false,"error":"internal error"}',
    ];

    if (isset($plugin)) {
        $plugin->logger->error('Unhandled HTTP error', [
            'error' => $throwable->getMessage(),
        ]);
    }
}

http_response_code($response['status']);

foreach ($response['headers'] as $name => $value) {
    header($name . ': ' . $value);
}

echo $response['body'];
