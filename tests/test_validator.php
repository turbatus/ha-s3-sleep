<?php

declare(strict_types=1);

use HaS3Sleep\Schema;
use HaS3Sleep\Validator;

function validInput(array $overrides = []): array
{
    $input = Schema::defaults();
    $input['MQTT_HOST'] = 'broker.local';

    return array_replace($input, $overrides);
}

test('validator: defaults are valid', function (): void {
    $result = Validator::validate(validInput());

    assertSame([], $result['errors'], 'no errors');
    assertSame('yes', $result['values']['SERVICE']);
    assertSame('10', $result['values']['SLEEP_DELAY']);
});

test('validator: normalizes booleans', function (): void {
    $result = Validator::validate(validInput(['DEBUG' => 'on', 'LOG_PERSIST' => '0', 'WOL_ON_BOOT' => 'TRUE']));

    assertSame('yes', $result['values']['DEBUG']);
    assertSame('no', $result['values']['LOG_PERSIST']);
    assertSame('yes', $result['values']['WOL_ON_BOOT']);
});

test('validator: rejects bad integers and ports', function (): void {
    $result = Validator::validate(validInput(['SLEEP_DELAY' => 'soon', 'HTTP_PORT' => '70000', 'MQTT_PORT' => '0']));

    assertTrue(isset($result['errors']['SLEEP_DELAY']));
    assertTrue(isset($result['errors']['HTTP_PORT']));
    assertTrue(isset($result['errors']['MQTT_PORT']));
    assertSame('10', $result['values']['SLEEP_DELAY'], 'falls back to a safe value');
});

test('validator: rejects invalid IPs and CIDRs', function (): void {
    $result = Validator::validate(validInput([
        'HTTP_BIND' => 'localhost',
        'HTTP_ALLOWLIST' => '192.168.1.0/24, 10.0.0.0/33, not-an-ip',
    ]));

    assertTrue(isset($result['errors']['HTTP_BIND']));
    assertTrue(isset($result['errors']['HTTP_ALLOWLIST']));
});

test('validator: accepts IPv6 and normalizes allowlists', function (): void {
    $result = Validator::validate(validInput([
        'HTTP_BIND' => '::1',
        'HTTP_ALLOWLIST' => 'fd00::/8 192.168.1.5,192.168.1.5',
    ]));

    assertSame([], $result['errors']);
    assertSame('fd00::/8, 192.168.1.5', $result['values']['HTTP_ALLOWLIST']);
});

test('validator: rejects topic wildcards and bad prefixes', function (): void {
    $result = Validator::validate(validInput([
        'MQTT_PREFIX' => 'unraid/#',
        'MQTT_DISCOVERY_PREFIX' => '/homeassistant/',
    ]));

    assertTrue(isset($result['errors']['MQTT_PREFIX']));
    assertTrue(isset($result['errors']['MQTT_DISCOVERY_PREFIX']));
});

test('validator: rejects shell metacharacters in the broker host', function (): void {
    foreach (['broker;reboot', 'broker$(reboot)', 'broker mqtt', 'http://broker', "broker\nX=1"] as $host) {
        $result = Validator::validate(validInput(['MQTT_HOST' => $host]));
        assertTrue(isset($result['errors']['MQTT_HOST']), 'should reject: ' . $host);
    }
});

test('validator: client id character set', function (): void {
    $result = Validator::validate(validInput(['MQTT_CLIENT_ID' => 'client id with spaces']));
    assertTrue(isset($result['errors']['MQTT_CLIENT_ID']));

    $result = Validator::validate(validInput(['MQTT_CLIENT_ID' => 'client_1:ok']));
    assertFalse(isset($result['errors']['MQTT_CLIENT_ID']));
});

test('validator: CA path must be absolute', function (): void {
    $result = Validator::validate(validInput(['MQTT_CAFILE' => 'relative/ca.pem']));
    assertTrue(isset($result['errors']['MQTT_CAFILE']));

    $result = Validator::validate(validInput(['MQTT_CAFILE' => '/boot/ca.pem']));
    assertFalse(isset($result['errors']['MQTT_CAFILE']));
});

test('validator: API URL errors and loopback rule', function (): void {
    $result = Validator::validate(validInput([
        'API_ENABLED' => 'yes',
        'API_URL' => 'http://192.168.1.10/graphql',
    ]), ['API_KEY' => 'abc']);

    assertTrue(isset($result['errors']['API_URL']), 'plain HTTP is loopback only');

    $result = Validator::validate(validInput([
        'API_ENABLED' => 'yes',
        'API_URL' => 'https://192.168.1.10/graphql',
    ]), ['API_KEY' => 'abc']);

    assertFalse(isset($result['errors']['API_URL']));

    $result = Validator::validate(validInput([
        'API_ENABLED' => 'yes',
        'API_URL' => 'http://user:pass@127.0.0.1/graphql',
    ]), ['API_KEY' => 'abc']);

    assertTrue(isset($result['errors']['API_URL']), 'credentials in URL are rejected');
});

test('validator: API key is required when the API is enabled', function (): void {
    $result = Validator::validate(validInput(['API_ENABLED' => 'yes']), []);
    assertTrue(isset($result['errors']['API_KEY']));
});

test('validator: MQTT host is required when MQTT is enabled', function (): void {
    $result = Validator::validate(validInput(['MQTT_HOST' => '']));
    assertTrue(isset($result['errors']['MQTT_HOST']));

    $result = Validator::validate(validInput(['MQTT_HOST' => '', 'MQTT_ENABLED' => 'no']));
    assertFalse(isset($result['errors']['MQTT_HOST']));
});

test('validator: WoL require without WoL enabled is rejected', function (): void {
    $result = Validator::validate(validInput(['WOL_ENABLED' => 'no', 'WOL_REQUIRE' => 'yes']));
    assertTrue(isset($result['errors']['WOL_REQUIRE']));
});

test('validator: warns about an open HTTP bind and exposes nothing blocking', function (): void {
    $result = Validator::validate(validInput([
        'HTTP_ENABLED' => 'yes',
        'HTTP_BIND' => '0.0.0.0',
        'HTTP_ALLOWLIST' => '',
    ]), ['HTTP_TOKEN' => str_repeat('a', 64)]);

    assertSame([], $result['errors']);
    assertTrue(isset($result['warnings']['HTTP_BIND']));
});

test('validator: array-valued inputs are rejected without casting warnings', function (): void {
    $result = Validator::validate([
        'MQTT_HOST' => ['broker.local'],
        'MQTT_PASSWORD' => ['secret'],
    ]);

    assertSame('Invalid value.', $result['errors']['MQTT_HOST']);
    assertSame('Invalid value.', $result['errors']['MQTT_PASSWORD']);
});

test('validator: HTTP token is generated when missing (warning only)', function (): void {
    $result = Validator::validate(validInput(['HTTP_ENABLED' => 'yes']), []);
    assertTrue(isset($result['warnings']['HTTP_ENABLED']));
    assertSame([], $result['errors']);
});

test('validator: blank secrets keep the current value, CLEAR removes it', function (): void {
    $result = Validator::validate(validInput([
        'MQTT_PASSWORD' => '',
        'API_KEY' => '',
    ]), ['MQTT_PASSWORD' => 'old-pass', 'API_KEY' => 'old-key']);

    assertSame('old-pass', $result['secrets']['MQTT_PASSWORD']);
    assertSame('old-key', $result['secrets']['API_KEY']);

    $result = Validator::validate(validInput([
        'CLEAR_MQTT_PASSWORD' => 'yes',
        'MQTT_PASSWORD' => '',
    ]), ['MQTT_PASSWORD' => 'old-pass']);

    assertFalse(isset($result['secrets']['MQTT_PASSWORD']));
});

test('validator: new secrets replace the old value', function (): void {
    $result = Validator::validate(validInput(['MQTT_PASSWORD' => 'new-pass']), ['MQTT_PASSWORD' => 'old-pass']);

    assertSame('new-pass', $result['secrets']['MQTT_PASSWORD']);
});

test('validator: name rules and list cleaning', function (): void {
    assertTrue(Validator::isSafeName('Windows 11'));
    assertTrue(Validator::isSafeName('win11'));
    assertTrue(Validator::isSafeName('plex-media_server.1'));
    assertFalse(Validator::isSafeName('-starts-with-dash'));
    assertFalse(Validator::isSafeName('has;metachar'));
    assertFalse(Validator::isSafeName('trailing-space '));
    assertFalse(Validator::isSafeName(''));
    assertFalse(Validator::isSafeName(str_repeat('a', 129)));

    [$clean, $invalid] = Validator::cleanNameList(['win11', 'bad;name', 'win11', '  docker1  ', 'Windows 11', '']);
    assertSame(['win11', 'docker1', 'Windows 11'], $clean);
    assertSame(['bad;name'], $invalid);
});
