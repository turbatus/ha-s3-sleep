<?php

declare(strict_types=1);

use HaS3Sleep\Config;
use HaS3Sleep\Discovery;
use HaS3Sleep\Fs;
use HaS3Sleep\Interfaces;
use HaS3Sleep\Mqtt;
use HaS3Sleep\MqttClientInterface;
use HaS3Sleep\Paths;
use HaS3Sleep\PhpMqttAdapter;
use HaS3Sleep\Request;
use HaS3Sleep\State;

class FakeMqttClient implements MqttClientInterface
{
    public bool $connected = false;
    public bool $interrupted = false;
    public int $connectAttempts = 0;

    /** @var list<array{topic: string, payload: string, qos: int, retain: bool}> */
    public array $published = [];

    /** @var list<array{filter: string, callback: callable, qos: int}> */
    public array $subscribed = [];

    /** @var list<callable(float): void> */
    public array $loopCallbacks = [];

    /** @var list<string> */
    public array $unsubscribed = [];

    /** @var callable(FakeMqttClient): void|null */
    public $onTick = null;

    public ?string $connectError = null;

    public function connect(): void
    {
        $this->connectAttempts++;

        if ($this->connectError !== null) {
            throw new \RuntimeException($this->connectError);
        }

        $this->connected = true;
    }

    public function disconnect(): void
    {
        $this->connected = false;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function publish(string $topic, string $message, int $qualityOfService = 0, bool $retain = false): void
    {
        if (!$this->connected) {
            throw new \RuntimeException('publish while disconnected');
        }

        $this->published[] = ['topic' => $topic, 'payload' => $message, 'qos' => $qualityOfService, 'retain' => $retain];
    }

    public function subscribe(string $topicFilter, callable $callback, int $qualityOfService = 0): void
    {
        $this->subscribed[] = ['filter' => $topicFilter, 'callback' => $callback, 'qos' => $qualityOfService];
    }

    public function unsubscribe(string $topicFilter): void
    {
        $this->unsubscribed[] = $topicFilter;
    }

    public function loop(): void
    {
        if ($this->onTick !== null) {
            ($this->onTick)($this);
        }
    }

    public function interrupt(): void
    {
        $this->interrupted = true;
    }

    public function onLoop(callable $callback): void
    {
        $this->loopCallbacks[] = $callback;
    }

    /**
     * @return list<array{topic: string, payload: string, qos: int, retain: bool}>
     */
    public function publishedTo(string $topic): array
    {
        return array_values(array_filter($this->published, static fn (array $entry): bool => $entry['topic'] === $topic));
    }

    public function payload(string $topic): ?string
    {
        $entries = $this->publishedTo($topic);

        return $entries === [] ? null : $entries[count($entries) - 1]['payload'];
    }
}

class MqttFakeRequest extends Request
{
    /** @var list<array{source: string}> */
    public array $submitted = [];

    /** @var array{ok: bool, request_id: string, pid: int, reason: string, message: string} */
    public array $response = [
        'ok' => true,
        'request_id' => 'req-1',
        'pid' => 4242,
        'reason' => '',
        'message' => 'Sleep request accepted.',
    ];

    public function __construct()
    {
    }

    public function submit(string $source, bool $force = false, bool $dryRun = false, bool $skipSuspend = false): array
    {
        $this->submitted[] = ['source' => $source];

        return $this->response;
    }
}

class MqttFakeInterfaces extends Interfaces
{
    /** @var array<string, string> */
    public array $macMap = ['eth0' => 'aa:bb:cc:dd:ee:01'];

    public function __construct()
    {
    }

    public function selected(Config $config): array
    {
        return array_keys($this->macMap);
    }

    public function macs(array $names): array
    {
        return $this->macMap;
    }
}

/**
 * @return array{0: Mqtt, 1: FakeMqttClient, 2: MqttFakeRequest, 3: State, 4: Discovery}
 */
function mqttFixture(array $config = [], ?FakeMqttClient $client = null): array
{
    resetRuntimeFiles();

    $config = new Config(array_replace([
        'MQTT_HOST' => 'broker.local',
        'MQTT_ENABLED' => 'yes',
        'MQTT_DISCOVERY' => 'yes',
    ], $config));

    $state = new State();
    $request = new MqttFakeRequest();
    $discovery = new Discovery($config, quietLogger());
    $client ??= new FakeMqttClient();
    $interfaces = new MqttFakeInterfaces();

    $mqtt = new Mqtt(
        $config,
        $state,
        quietLogger(),
        $request,
        $discovery,
        $interfaces,
        static fn (): FakeMqttClient => $client,
        static fn (int $seconds): null => null
    );

    return [$mqtt, $client, $request, $state, $discovery];
}

test('discovery: publishes a complete retained entity set', function (): void {
    resetRuntimeFiles();
    $config = new Config(['MQTT_HOST' => 'broker.local']);
    $discovery = new Discovery($config, quietLogger());
    $client = new FakeMqttClient();
    $client->connect();

    $result = $discovery->publish($client, ['eth0' => 'AA:BB:CC:DD:EE:01']);

    assertTrue($result['ok']);
    assertSame(8, $result['published']);
    assertSame(8, count($discovery->topics()));

    $button = $client->publishedTo('homeassistant/button/ha-s3-sleep_unraid-test/sleep/config')[0];
    assertTrue($button['retain']);
    assertSame(1, $button['qos']);
    $payload = json_decode($button['payload'], true);
    assertSame('unraid/unraid-test/sleep/set', $payload['command_topic']);
    assertSame('PRESS', $payload['payload_press']);
    assertSame('unraid/unraid-test/availability', $payload['availability_topic']);
    assertSame('ha-s3-sleep_unraid-test', $payload['device']['identifiers'][0]);
    assertSame([['mac', 'aa:bb:cc:dd:ee:01']], $payload['device']['connections']);

    $stage = json_decode($client->payload('homeassistant/sensor/ha-s3-sleep_unraid-test/stage/config'), true);
    assertSame('unraid/unraid-test/state', $stage['state_topic']);
    assertContains('value_json.stage', $stage['value_template']);

    assertSame('homeassistant/sensor/ha-s3-sleep_unraid-test/stage/config', $discovery->topics()[3]);
    assertSame($discovery->topics(), $discovery->remembered());
});

test('discovery: honours a custom discovery prefix', function (): void {
    resetRuntimeFiles();
    $discovery = new Discovery(
        new Config(['MQTT_HOST' => 'broker.local', 'MQTT_DISCOVERY_PREFIX' => 'ha/custom']),
        quietLogger()
    );

    $messages = $discovery->messages();

    assertSame('ha/custom/button/ha-s3-sleep_unraid-test/sleep/config', $messages[0]['topic']);
    assertSame('ha/custom/button/ha-s3-sleep_unraid-test/sleep/config', $discovery->topics()[0]);
});

test('discovery: removal clears every remembered topic and the registry', function (): void {
    resetRuntimeFiles();
    $config = new Config(['MQTT_HOST' => 'broker.local']);
    $discovery = new Discovery($config, quietLogger());
    $client = new FakeMqttClient();
    $client->connect();
    $discovery->publish($client);

    // A topic from an older prefix that no longer computes must still be removed.
    Fs::writeJson(Paths::discoveryTopics(), array_merge($discovery->remembered(), ['button/old-node/sleep/config']));

    $result = $discovery->remove($client);

    assertTrue($result['ok']);
    assertSame(9, $result['removed']);
    assertSame('', $client->payload('homeassistant/button/ha-s3-sleep_unraid-test/sleep/config'));
    assertSame('', $client->payload('button/old-node/sleep/config'));
    assertFalse(is_file(Paths::discoveryTopics()));
    assertSame([], $discovery->remembered());
});

test('discovery: invalid MACs never reach the device block', function (): void {
    resetRuntimeFiles();
    $discovery = new Discovery(new Config(['MQTT_HOST' => 'broker.local']), quietLogger());

    $messages = $discovery->messages(['eth0' => 'not-a-mac']);
    $button = json_decode($messages[0]['payload'], true);

    assertFalse(isset($button['device']['connections']));
});

test('mqtt: only a live PRESS command reaches the sleep request', function (): void {
    [$mqtt, , $request] = mqttFixture();

    assertSame('retained', $mqtt->handleCommand($mqtt->commandTopic(), 'PRESS', true)['reason']);
    assertSame([], $request->submitted);

    assertSame('invalid-payload', $mqtt->handleCommand($mqtt->commandTopic(), 'press later')['reason']);
    assertSame([], $request->submitted);

    assertSame('oversized', $mqtt->handleCommand($mqtt->commandTopic(), str_repeat('P', 64))['reason']);
    assertSame([], $request->submitted);

    assertSame('unexpected-topic', $mqtt->handleCommand('other/topic', 'PRESS')['reason']);
    assertSame([], $request->submitted);

    $result = $mqtt->handleCommand($mqtt->commandTopic(), "  PRESS\n");

    assertTrue($result['accepted']);
    assertSame([['source' => 'mqtt']], $request->submitted);
});

test('mqtt: refusals are reported and never throw', function (): void {
    [$mqtt, , $request] = mqttFixture();
    $request->response = ['ok' => false, 'request_id' => '', 'pid' => 4242, 'reason' => 'busy', 'message' => 'Already running.'];

    $result = $mqtt->handleCommand($mqtt->commandTopic(), 'PRESS');

    assertFalse($result['accepted']);
    assertSame('busy', $result['reason']);
});

test('mqtt: a disabled service rejects the command without submitting', function (): void {
    [$mqtt, , $request] = mqttFixture(['SERVICE' => 'no']);

    $result = $mqtt->handleCommand($mqtt->commandTopic(), 'PRESS');

    assertFalse($result['accepted']);
    assertSame('service-disabled', $result['reason']);
    assertSame([], $request->submitted);
});

test('mqtt: connects, publishes discovery and retained state, then goes offline', function (): void {
    [$mqtt, $client, $request, $state] = mqttFixture();
    $connectedDuringLoop = null;
    $client->onTick = static function (FakeMqttClient $client) use (&$connectedDuringLoop, $state): void {
        $connectedDuringLoop = $state->read()['mqtt_connected'];

        foreach ($client->subscribed as $subscription) {
            if ($subscription['filter'] === 'unraid/unraid-test/sleep/set') {
                ($subscription['callback'])('unraid/unraid-test/sleep/set', 'PRESS', false, []);
            }
        }

        Fs::atomicWrite(Paths::stopFlag(), '1');
        foreach ($client->loopCallbacks as $callback) {
            $callback(1.0);
        }
    };

    $ok = $mqtt->run();

    assertTrue($ok);
    assertSame(true, $connectedDuringLoop);
    assertSame(1, $client->connectAttempts);
    assertSame([['source' => 'mqtt']], $request->submitted);

    assertSame('online', $client->publishedTo('unraid/unraid-test/availability')[0]['payload']);
    assertSame('offline', $client->payload('unraid/unraid-test/availability'));

    $statePayload = json_decode((string) $client->payload('unraid/unraid-test/state'), true);
    assertSame('idle', $statePayload['stage']);
    assertSame('unraid-test', Config::hostname());
    assertTrue(isset($statePayload['published_at']));

    $macs = json_decode((string) $client->payload('unraid/unraid-test/macs'), true);
    assertSame('aa:bb:cc:dd:ee:01', $macs['eth0']);

    assertSame(1, count($client->subscribed));
    assertSame(1, $client->subscribed[0]['qos']);
    assertSame(false, $state->read()['mqtt_connected']);
    assertSame('offline', $state->read()['listener']);
});

test('mqtt: reconnects with a capped backoff after a failed connect', function (): void {
    resetRuntimeFiles();
    $config = new Config(['MQTT_HOST' => 'broker.local']);
    $state = new State();
    $first = new FakeMqttClient();
    $first->connectError = 'connection refused';
    $second = new FakeMqttClient();
    $second->onTick = static function (FakeMqttClient $client): void {
        Fs::atomicWrite(Paths::stopFlag(), '1');
        foreach ($client->loopCallbacks as $callback) {
            $callback(1.0);
        }
    };

    $clients = [$first, $second];
    $index = 0;
    $sleeps = [];

    $mqtt = new Mqtt(
        $config,
        $state,
        quietLogger(),
        new MqttFakeRequest(),
        new Discovery($config, quietLogger()),
        new MqttFakeInterfaces(),
        static function () use (&$clients, &$index): FakeMqttClient {
            return $clients[min($index++, count($clients) - 1)];
        },
        static function (int $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        }
    );

    assertTrue($mqtt->run());
    assertSame(1, $first->connectAttempts);
    assertSame(1, $second->connectAttempts);
    assertSame([2], $sleeps);
});

test('mqtt: a failing client factory is retried rather than thrown', function (): void {
    resetRuntimeFiles();
    $config = new Config(['MQTT_HOST' => 'broker.local']);
    $good = new FakeMqttClient();
    $good->onTick = static function (FakeMqttClient $client): void {
        Fs::atomicWrite(Paths::stopFlag(), '1');
        foreach ($client->loopCallbacks as $callback) {
            $callback(1.0);
        }
    };

    $attempt = 0;
    $sleeps = [];
    $mqtt = new Mqtt(
        $config,
        new State(),
        quietLogger(),
        new MqttFakeRequest(),
        new Discovery($config, quietLogger()),
        new MqttFakeInterfaces(),
        static function () use (&$attempt, $good): MqttClientInterface {
            $attempt++;

            if ($attempt === 1) {
                throw new \RuntimeException('factory failed');
            }

            return $good;
        },
        static function (int $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        }
    );

    assertTrue($mqtt->run());
    assertSame(2, $attempt);
    assertSame([2], $sleeps);
    assertSame(1, $good->connectAttempts);
});

test('mqtt: disabled transport returns without touching the broker', function (): void {
    [$mqtt, $client] = mqttFixture(['MQTT_ENABLED' => 'no']);

    assertTrue($mqtt->run());
    assertSame(0, $client->connectAttempts);
});

test('mqtt: an enabled transport without a host logs and fails', function (): void {
    [$mqtt, $client] = mqttFixture(['MQTT_HOST' => '']);

    assertFalse($mqtt->run());
    assertSame(0, $client->connectAttempts);
});

test('mqtt adapter: builds the broker, last will and TLS settings', function (): void {
    resetRuntimeFiles();
    $config = new Config([
        'MQTT_HOST' => 'broker.local',
        'MQTT_PORT' => '8883',
        'MQTT_USER' => 'homeassistant',
        'MQTT_TLS' => 'yes',
        'MQTT_PREFIX' => 'unraid/tower',
    ]);
    Config::saveSecrets(['MQTT_PASSWORD' => 's3cret']);

    $adapter = new PhpMqttAdapter($config, quietLogger());
    $settings = $adapter->connectionSettings();

    assertSame('homeassistant', $settings->getUsername());
    assertSame('s3cret', $settings->getPassword());
    assertSame('unraid/tower/availability', $settings->getLastWillTopic());
    assertSame('offline', $settings->getLastWillMessage());
    assertSame(1, $settings->getLastWillQualityOfService());
    assertTrue($settings->shouldRetainLastWill());
    assertTrue($settings->shouldUseTls());
    assertTrue($settings->shouldTlsVerifyPeer());
    assertFalse($settings->shouldReconnectAutomatically());
    assertSame(10, $settings->getConnectTimeout());
    assertSame(30, $settings->getKeepAliveInterval());

    resetRuntimeFiles();
});
