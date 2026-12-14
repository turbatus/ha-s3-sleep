<?php

declare(strict_types=1);

use HaS3Sleep\Config;
use HaS3Sleep\Fs;
use HaS3Sleep\Paths;

test('config: defaults include every schema field', function (): void {
    $config = new Config();

    foreach (array_keys(\HaS3Sleep\Schema::fields()) as $key) {
        assertTrue($config->get($key) !== '' || in_array($key, ['MQTT_HOST', 'MQTT_USER', 'MQTT_CLIENT_ID', 'MQTT_PREFIX', 'MQTT_CAFILE', 'HTTP_ALLOWLIST', 'WOL_INTERFACES'], true), 'Missing default for ' . $key);
    }
});

test('config: round-trips awkward values through the shell-safe file', function (): void {
    resetRuntimeFiles();

    $values = \HaS3Sleep\Schema::defaults();
    $values['MQTT_USER'] = "user name with 'quotes' and \"double\" and \$dollar";
    $values['MQTT_PREFIX'] = 'unraid/my-tower';
    $values['MQTT_CAFILE'] = '/boot/config/plugins/ha-s3-sleep/a b/ca.pem';

    (new Config())->save($values);

    $loaded = Config::load();
    assertSame($values['MQTT_USER'], $loaded->get('MQTT_USER'));
    assertSame($values['MQTT_PREFIX'], $loaded->get('MQTT_PREFIX'));
    assertSame($values['MQTT_CAFILE'], $loaded->get('MQTT_CAFILE'));

    $contents = (string) file_get_contents(Paths::configFile());
    assertContains("MQTT_USER='user name with '\\''quotes'\\''", $contents, 'shell quoting escapes single quotes');
});

test('config: parser accepts single, double and bare assignments', function (): void {
    $parsed = Config::parse(<<<'CFG'
# comment
A='one two'
B="three\"four"
C=bare
D='it'\''s'
EMPTY=''
CFG);

    assertSame('one two', $parsed['A']);
    assertSame('three"four', $parsed['B']);
    assertSame('bare', $parsed['C']);
    assertSame("it's", $parsed['D']);
    assertSame('', $parsed['EMPTY']);
});

test('config: bool and int accessors are strict', function (): void {
    $config = new Config(['DEBUG' => 'yes', 'SLEEP_DELAY' => '042', 'HTTP_PORT' => 'not-a-port']);

    assertSame(true, $config->bool('DEBUG'));
    assertSame(true, $config->bool('SERVICE'));
    assertSame(42, $config->int('SLEEP_DELAY'));
    assertSame(0, $config->int('HTTP_PORT'));
});

test('config: topic helpers fall back to the hostname', function (): void {
    putenv('HA_S3_SLEEP_HOSTNAME=My_Tower.Home');

    $config = new Config();

    assertSame('unraid/my-tower-home', $config->mqttPrefix());
    assertSame('ha-s3-sleep-my-tower-home', $config->mqttClientId());
    assertSame('homeassistant', $config->discoveryPrefix());

    $config = new Config(['MQTT_PREFIX' => 'custom/tower', 'MQTT_CLIENT_ID' => 'client-1']);
    assertSame('custom/tower', $config->mqttPrefix());
    assertSame('client-1', $config->mqttClientId());

    putenv('HA_S3_SLEEP_HOSTNAME=unraid-test');
});

test('config: secrets are stored with 0600 on POSIX', function (): void {
    resetRuntimeFiles();

    Config::saveSecrets(['MQTT_PASSWORD' => "pa'ss", 'API_KEY' => 'key-123']);

    $secrets = Config::loadSecrets();
    assertSame("pa'ss", $secrets['MQTT_PASSWORD']);
    assertSame('key-123', $secrets['API_KEY']);

    if (PHP_OS_FAMILY !== 'Windows') {
        assertSame('0600', substr(sprintf('%o', fileperms(Paths::secretsFile())), -4));
    }
});

test('config: missing files never throw', function (): void {
    resetRuntimeFiles();

    $config = Config::load();
    assertSame('yes', $config->get('SERVICE'));
    assertSame([], Config::loadSecrets());
});

test('fs: atomic write replaces content and readLines ignores comments', function (): void {
    $dir = testScratchDir('fs-lines');
    $file = $dir . '/list.txt';

    Fs::writeLines($file, ['one', 'two', 'one', '  three  ', '', '# comment', "bad\nname"]);
    assertSame(['one', 'two', 'three'], Fs::readLines($file));

    Fs::atomicWrite($file, 'replaced');
    assertSame('replaced', file_get_contents($file));
});

test('fs: tail returns the last lines of a large file', function (): void {
    $dir = testScratchDir('fs-tail');
    $file = $dir . '/log.txt';

    $lines = [];
    for ($i = 1; $i <= 500; $i++) {
        $lines[] = 'line-' . $i;
    }

    Fs::atomicWrite($file, implode("\n", $lines) . "\n");
    $tail = Fs::tail($file, 5);

    assertSame(['line-496', 'line-497', 'line-498', 'line-499', 'line-500'], $tail);
});
