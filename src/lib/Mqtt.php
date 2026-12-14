<?php

declare(strict_types=1);

namespace HaS3Sleep;

use Throwable;

/**
 * MQTT transport: subscribes to the sleep command and publishes availability,
 * discovery and the retained JSON state.
 *
 * Reconnects are handled here rather than by the library because the plugin
 * needs a capped backoff, a clean session on every connect and full
 * re-subscription after a resume from S3.
 */
class Mqtt
{
    /** @var callable(): MqttClientInterface */
    private $clientFactory;

    /** @var callable(int): void */
    private $sleep;

    private string $commandTopic;
    private string $stateTopic;
    private string $availabilityTopic;
    private string $macsTopic;

    private string $lastStateHash = '';
    private float $lastStateCheck = 0.0;

    public function __construct(
        private Config $config,
        private State $state,
        private Logger $logger,
        private Request $request,
        private Discovery $discovery,
        private ?Interfaces $interfaces = null,
        ?callable $clientFactory = null,
        ?callable $sleep = null,
    ) {
        $prefix = $this->config->mqttPrefix();
        $this->commandTopic = $prefix . '/sleep/set';
        $this->stateTopic = $prefix . '/state';
        $this->availabilityTopic = $prefix . '/availability';
        $this->macsTopic = $prefix . '/macs';
        $this->clientFactory = $clientFactory ?? fn (): MqttClientInterface => new PhpMqttAdapter($this->config, $this->logger);
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    public function commandTopic(): string
    {
        return $this->commandTopic;
    }

    /**
     * Run until the daemon stop flag appears. Never throws: transport errors are
     * logged and retried with backoff.
     */
    public function run(): bool
    {
        if (!$this->config->bool('MQTT_ENABLED')) {
            $this->logger->info('MQTT transport is disabled');

            return true;
        }

        if (trim($this->config->get('MQTT_HOST')) === '') {
            $this->logger->error('MQTT transport is enabled but no broker host is configured');
            $this->markConnected(false);

            return false;
        }

        $failures = 0;

        while (!$this->stopRequested()) {
            $client = null;

            try {
                $client = ($this->clientFactory)();
                $client->connect();
                $failures = 0;

                $this->markConnected(true);
                $this->publishOnline($client);

                $macs = $this->macs();

                if ($macs !== []) {
                    $client->publish($this->macsTopic, (string) json_encode($macs, JSON_UNESCAPED_SLASHES), 1, true);
                }

                $this->discovery->publish($client, $macs);
                $this->publishState($client);

                $client->subscribe(
                    $this->commandTopic,
                    function (string $topic, string $message, bool $retained, array $wildcards = []): void {
                        $this->handleCommand($topic, $message, $retained);
                    },
                    1
                );

                $client->onLoop(function (float $elapsed): void {
                    $this->tick($elapsed);
                });

                $this->logger->info('MQTT connected', [
                    'host' => $this->config->get('MQTT_HOST'),
                    'port' => $this->config->int('MQTT_PORT'),
                    'command_topic' => $this->commandTopic,
                ]);

                $client->loop();
            } catch (Throwable $throwable) {
                $this->logger->warn('MQTT connection lost', [
                    'error' => $throwable->getMessage(),
                ]);
            } finally {
                $this->activeClient = null;
                $this->markConnected(false);

                if ($client !== null) {
                    try {
                        if ($client->isConnected() && $this->stopRequested()) {
                            $client->publish($this->availabilityTopic, 'offline', 1, true);
                        }
                    } catch (Throwable) {
                        // The last will covers a broker that is already gone.
                    }

                    try {
                        $client->disconnect();
                    } catch (Throwable) {
                        // Nothing useful to do while tearing down a dead socket.
                    }
                }
            }

            if ($this->stopRequested()) {
                break;
            }

            $failures++;
            $delay = min(60, 2 ** min($failures, 6));
            $this->logger->info('Reconnecting to the MQTT broker', [
                'attempt' => $failures,
                'delay_s' => $delay,
            ]);
            ($this->sleep)($delay);
        }

        $this->logger->info('MQTT transport stopped');

        return true;
    }

    /**
     * Process one message from the command topic.
     *
     * @return array{accepted: bool, reason: string}
     */
    public function handleCommand(string $topic, string $message, bool $retained = false): array
    {
        if ($topic !== $this->commandTopic) {
            return ['accepted' => false, 'reason' => 'unexpected-topic'];
        }

        // A retained command is a stale command from a previous publish. It must
        // never wake a listener into sleeping, especially not right after resume.
        if ($retained) {
            $this->logger->debug('Ignoring a retained sleep command');

            return ['accepted' => false, 'reason' => 'retained'];
        }

        $payload = trim($message);

        if (strlen($payload) > 32) {
            $this->logger->warn('Ignoring an oversized sleep command', ['bytes' => strlen($payload)]);

            return ['accepted' => false, 'reason' => 'oversized'];
        }

        if (strcasecmp($payload, 'PRESS') !== 0) {
            $this->logger->debug('Ignoring a sleep command with an unexpected payload', ['payload' => $payload]);

            return ['accepted' => false, 'reason' => 'invalid-payload'];
        }

        if (!$this->config->bool('SERVICE')) {
            $this->logger->warn('Refusing a sleep command because the service is disabled');

            return ['accepted' => false, 'reason' => 'service-disabled'];
        }

        $result = $this->request->submit('mqtt');

        if (!$result['ok']) {
            $this->logger->warn('Sleep command was not accepted', [
                'reason' => $result['reason'],
                'message' => $result['message'],
            ]);

            return ['accepted' => false, 'reason' => $result['reason']];
        }

        $this->logger->info('Sleep command accepted', [
            'request_id' => $result['request_id'],
            'pid' => $result['pid'],
        ]);

        return ['accepted' => true, 'reason' => ''];
    }

    /**
     * Publish the current state if it changed. Called from the MQTT loop.
     */
    private function tick(float $elapsed): void
    {
        if (is_file(Paths::stopFlag())) {
            $this->logger->info('Stop flag detected; interrupting the MQTT loop');
            $this->activeClient?->interrupt();

            return;
        }

        if (microtime(true) - $this->lastStateCheck < 1.0) {
            return;
        }

        $this->lastStateCheck = microtime(true);

        try {
            $this->publishStateIfChanged();
        } catch (Throwable $throwable) {
            $this->logger->debug('State publish failed', ['error' => $throwable->getMessage()]);
        }
    }

    private function publishStateIfChanged(): void
    {
        // The client is only available inside run(); tick() is bound there.
        $client = $this->activeClient;

        if ($client === null || !$client->isConnected()) {
            return;
        }

        $state = $this->state->read();
        $hash = sha1((string) json_encode($state));

        if ($hash === $this->lastStateHash) {
            return;
        }

        $this->publishState($client);
    }

    private ?MqttClientInterface $activeClient = null;

    private function publishOnline(MqttClientInterface $client): void
    {
        $this->activeClient = $client;
        $client->publish($this->availabilityTopic, 'online', 1, true);
        $this->logger->info('Published MQTT availability', ['topic' => $this->availabilityTopic, 'payload' => 'online']);
    }

    private function publishState(MqttClientInterface $client): void
    {
        $state = $this->state->read();
        $state['published_at'] = nowIso();
        $payload = (string) json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $client->publish($this->stateTopic, $payload, 1, true);
        $this->lastStateHash = sha1((string) json_encode($this->state->read()));
        $this->lastStateCheck = microtime(true);
        $this->logger->debug('Published MQTT state', ['topic' => $this->stateTopic, 'bytes' => strlen($payload)]);
    }

    private function markConnected(bool $connected): void
    {
        $this->state->update(static function (array $state) use ($connected): array {
            $state['mqtt_connected'] = $connected;
            $state['listener'] = ($connected || truthy($state['http_listening'] ?? false))
                ? 'online'
                : 'offline';

            return $state;
        });
    }

    /**
     * Interface name => MAC for the selected Wake-on-LAN interfaces.
     *
     * @return array<string, string>
     */
    private function macs(): array
    {
        if ($this->interfaces !== null) {
            return $this->interfaces->macs($this->interfaces->selected($this->config));
        }

        $macs = [];

        foreach ($this->state->read()['interfaces'] as $interface) {
            if (is_array($interface) && isset($interface['name'], $interface['mac'])) {
                $macs[(string) $interface['name']] = (string) $interface['mac'];
            }
        }

        return $macs;
    }

    private function stopRequested(): bool
    {
        return is_file(Paths::stopFlag());
    }
}
