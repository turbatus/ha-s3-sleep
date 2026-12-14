<?php

declare(strict_types=1);

use HaS3Sleep\Cli;
use HaS3Sleep\Config;

/**
 * Run a CLI command and return [exit code, decoded JSON].
 *
 * @param list<string> $args
 * @return array{0: int, 1: array<string, mixed>|null, 2: string}
 */
function runCli(array $args): array
{
    ob_start();
    $code = Cli::main(array_merge(['cli.php'], $args));
    $output = (string) ob_get_clean();
    $json = json_decode($output, true);

    return [$code, is_array($json) ? $json : null, $output];
}

test('cli: help lists the supported commands', function (): void {
    ob_start();
    $code = Cli::main(['cli.php', 'help']);
    $output = (string) ob_get_clean();

    assertSame(0, $code);
    assertContains('cli.php sleep', $output);
    assertContains('test-cycle', $output);
    assertContains('recover', $output);
});

test('cli: topics prints the MQTT topic map as JSON', function (): void {
    [$code, $json, $raw] = runCli(['topics']);

    assertSame(0, $code);
    assertTrue($json !== null, 'output must be JSON: ' . $raw);
    assertSame('unraid/unraid-test/sleep/set', $json['command']);
    assertSame('unraid/unraid-test/state', $json['state']);
    assertSame('unraid/unraid-test/availability', $json['availability']);
    assertSame('homeassistant', $json['discovery']);
});

test('cli: config validates a complete saved configuration', function (): void {
    resetRuntimeFiles();
    (new Config())->save(['MQTT_HOST' => 'broker.local']);

    [$code, $json, $raw] = runCli(['config']);

    assertSame(0, $code, $raw);
    assertTrue($json !== null, 'output must be JSON: ' . $raw);
    assertSame(true, $json['ok']);
    assertSame([], $json['errors']);

    resetRuntimeFiles();
});

test('cli: config refuses an enabled MQTT transport without a host', function (): void {
    resetRuntimeFiles();

    [$code, $json, $raw] = runCli(['config']);

    assertSame(2, $code, $raw);
    assertTrue($json !== null, 'output must be JSON: ' . $raw);
    assertSame(false, $json['ok']);
    assertTrue(array_key_exists('MQTT_HOST', $json['errors']));

    resetRuntimeFiles();
});

test('cli: status reports daemon processes, transports and state', function (): void {
    [$code, $json, $raw] = runCli(['status']);

    assertSame(0, $code, $raw);
    assertTrue($json !== null, 'output must be JSON: ' . $raw);
    assertSame('unraid-test', $json['hostname']);
    assertSame(false, $json['daemon']['supervisor']);
    assertSame(false, $json['daemon']['mqtt']);
    assertSame(false, $json['daemon']['http']);
    assertSame('offline', $json['state']['listener']);
    assertSame('idle', $json['state']['stage']);
});

test('cli: http-state records listener status for HTTP-only setups', function (): void {
    resetRuntimeFiles();
    $state = new \HaS3Sleep\State();

    [$code] = runCli(['http-state', '--on']);
    assertSame(0, $code);
    assertSame(true, $state->read()['http_listening']);
    assertSame('online', $state->read()['listener']);

    [$code] = runCli(['http-state', '--off']);
    assertSame(0, $code);
    assertSame(false, $state->read()['http_listening']);
    assertSame('offline', $state->read()['listener']);

    resetRuntimeFiles();
});

test('cli: an unknown command fails with usage', function (): void {
    [$code, $json, $raw] = runCli(['frobnicate']);

    assertSame(2, $code);
    assertTrue($json !== null, 'output must be JSON: ' . $raw);
    assertSame(false, $json['ok']);
    assertContains('unknown command', $json['error']);
    assertTrue(array_key_exists('usage', $json));
});
