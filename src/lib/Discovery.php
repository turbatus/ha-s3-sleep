<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Home Assistant MQTT discovery for the Sleep button and status entities.
 *
 * Every discovery message is retained. The published topic list is recorded on
 * flash so uninstall can remove exactly what this plugin created, even after a
 * prefix change. Removal publishes an empty retained payload, which is how HA
 * deletes a discovered entity.
 */
class Discovery
{
    public function __construct(
        private Config $config,
        private Logger $logger,
        private ?string $registryFile = null,
    ) {
        $this->registryFile ??= Paths::discoveryTopics();
    }

    public function nodeId(): string
    {
        return 'ha-s3-sleep_' . sanitizeHostname(Config::hostname());
    }

    public function available(): bool
    {
        return $this->config->bool('MQTT_DISCOVERY');
    }

    /**
     * The discovery config topics, in publish order.
     *
     * @return list<string>
     */
    public function topics(): array
    {
        $node = $this->nodeId();
        $prefix = rtrim($this->config->discoveryPrefix(), '/');

        return [
            $prefix . '/button/' . $node . '/sleep/config',
            $prefix . '/binary_sensor/' . $node . '/listener/config',
            $prefix . '/binary_sensor/' . $node . '/wol/config',
            $prefix . '/sensor/' . $node . '/stage/config',
            $prefix . '/sensor/' . $node . '/last_wake/config',
            $prefix . '/sensor/' . $node . '/sleep_duration/config',
            $prefix . '/sensor/' . $node . '/array_state/config',
            $prefix . '/sensor/' . $node . '/last_refusal/config',
        ];
    }

    /**
     * Build every discovery payload.
     *
     * @param array<string, string> $macs interface name => MAC address
     * @return list<array{topic: string, payload: string}>
     */
    public function messages(array $macs = []): array
    {
        $node = $this->nodeId();
        $device = $this->device($macs);
        $stateTopic = $this->config->mqttPrefix() . '/state';
        $availability = $this->config->mqttPrefix() . '/availability';
        $availabilityBlock = [
            'availability_topic' => $availability,
            'payload_available' => 'online',
            'payload_not_available' => 'offline',
        ];

        $messages = [];

        $messages[] = $this->message('button', $node, 'sleep', array_replace([
            'name' => 'Sleep',
            'unique_id' => $node . '_sleep',
            'command_topic' => $this->config->mqttPrefix() . '/sleep/set',
            'payload_press' => 'PRESS',
            'icon' => 'mdi:power-sleep',
            'device' => $device,
        ], $availabilityBlock));

        $messages[] = $this->message('binary_sensor', $node, 'listener', array_replace([
            'name' => 'Listener',
            'unique_id' => $node . '_listener',
            'device_class' => 'connectivity',
            'state_topic' => $availability,
            'payload_on' => 'online',
            'payload_off' => 'offline',
            'device' => $device,
        ]));

        $messages[] = $this->message('binary_sensor', $node, 'wol', array_replace([
            'name' => 'Wake-on-LAN ready',
            'unique_id' => $node . '_wol',
            'icon' => 'mdi:ethernet',
            'state_topic' => $stateTopic,
            'value_template' => "{{ 'ON' if value_json.wol_ready else 'OFF' }}",
            'device' => $device,
        ], $availabilityBlock));

        $messages[] = $this->message('sensor', $node, 'stage', array_replace([
            'name' => 'Sleep stage',
            'unique_id' => $node . '_stage',
            'icon' => 'mdi:progress-clock',
            'state_topic' => $stateTopic,
            'value_template' => '{{ value_json.stage }}',
            'device' => $device,
        ], $availabilityBlock));

        $messages[] = $this->message('sensor', $node, 'last_wake', array_replace([
            'name' => 'Last wake',
            'unique_id' => $node . '_last_wake',
            'device_class' => 'timestamp',
            'state_topic' => $stateTopic,
            'value_template' => '{{ value_json.last_wake }}',
            'device' => $device,
        ], $availabilityBlock));

        $messages[] = $this->message('sensor', $node, 'sleep_duration', array_replace([
            'name' => 'Sleep duration',
            'unique_id' => $node . '_sleep_duration',
            'device_class' => 'duration',
            'unit_of_measurement' => 's',
            'state_class' => 'measurement',
            'state_topic' => $stateTopic,
            'value_template' => '{{ value_json.sleep_duration_s | default(0) }}',
            'device' => $device,
        ], $availabilityBlock));

        $messages[] = $this->message('sensor', $node, 'array_state', array_replace([
            'name' => 'Array state',
            'unique_id' => $node . '_array_state',
            'icon' => 'mdi:harddisk',
            'state_topic' => $stateTopic,
            'value_template' => '{{ value_json.array_state }}',
            'device' => $device,
        ], $availabilityBlock));

        $messages[] = $this->message('sensor', $node, 'last_refusal', array_replace([
            'name' => 'Last refusal',
            'unique_id' => $node . '_last_refusal',
            'icon' => 'mdi:alert-circle-outline',
            'entity_category' => 'diagnostic',
            'state_topic' => $stateTopic,
            'value_template' => '{{ value_json.last_refusal_reason }}',
            'device' => $device,
        ], $availabilityBlock));

        return $messages;
    }

    /**
     * Publish all discovery messages and remember their topics.
     *
     * @param array<string, string> $macs
     * @return array{ok: bool, published: int, errors: list<string>}
     */
    public function publish(MqttClientInterface $client, array $macs = []): array
    {
        if (!$this->available()) {
            return ['ok' => true, 'published' => 0, 'errors' => []];
        }

        $published = 0;
        $errors = [];

        foreach ($this->messages($macs) as $message) {
            try {
                $client->publish($message['topic'], $message['payload'], 1, true);
                $published++;
            } catch (\Throwable $throwable) {
                $errors[] = $message['topic'] . ': ' . $throwable->getMessage();
                $this->logger->warn('Could not publish Home Assistant discovery', [
                    'topic' => $message['topic'],
                    'error' => $throwable->getMessage(),
                ]);
            }
        }

        if ($errors === []) {
            $this->remember($this->topics());
        }

        $this->logger->info('Published Home Assistant discovery', ['entities' => $published]);

        return ['ok' => $errors === [], 'published' => $published, 'errors' => $errors];
    }

    /**
     * Remove every discovery entity this plugin has ever published.
     *
     * @return array{ok: bool, removed: int, errors: list<string>}
     */
    public function remove(MqttClientInterface $client): array
    {
        $topics = array_values(array_unique(array_merge($this->remembered(), $this->topics())));
        $removed = 0;
        $errors = [];

        foreach ($topics as $topic) {
            try {
                $client->publish($topic, '', 1, true);
                $removed++;
            } catch (\Throwable $throwable) {
                $errors[] = $topic . ': ' . $throwable->getMessage();
            }
        }

        if ($errors === []) {
            Fs::remove($this->registryFile);
        }

        $this->logger->info('Removed Home Assistant discovery', ['entities' => $removed]);

        return ['ok' => $errors === [], 'removed' => $removed, 'errors' => $errors];
    }

    /**
     * @return list<string>
     */
    public function remembered(): array
    {
        $stored = Fs::readJson($this->registryFile);

        if (!is_array($stored)) {
            return [];
        }

        $topics = [];

        foreach ($stored as $topic) {
            // Accept both the prefixed form and legacy unprefixed topics so an
            // upgrade can still remove entities published by an older build.
            if (is_string($topic) && preg_match('#^(?:[A-Za-z0-9_/]+/)?(?:button|binary_sensor|sensor)/[A-Za-z0-9_-]+/[A-Za-z0-9_-]+/config$#', $topic) === 1) {
                $topics[] = $topic;
            }
        }

        return array_values(array_unique($topics));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{topic: string, payload: string}
     */
    private function message(string $component, string $node, string $object, array $payload): array
    {
        return [
            'topic' => rtrim($this->config->discoveryPrefix(), '/') . '/' . $component . '/' . $node . '/' . $object . '/config',
            'payload' => (string) json_encode(
                array_filter($payload, static fn (mixed $value): bool => $value !== '' && $value !== []),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ),
        ];
    }

    /**
     * @param array<string, string> $macs
     * @return array<string, mixed>
     */
    private function device(array $macs): array
    {
        $node = $this->nodeId();

        $device = [
            'identifiers' => [$node],
            'name' => 'HA S3 sleep',
            'manufacturer' => 'turbatus',
            'model' => 'Unraid S3 sleep plugin',
            'sw_version' => Version::VERSION,
        ];

        $mac = '';

        foreach ($macs as $candidate) {
            if (preg_match('/^[0-9a-f]{2}(:[0-9a-f]{2}){5}$/i', $candidate) === 1) {
                $mac = strtolower($candidate);
                break;
            }
        }

        if ($mac !== '') {
            $device['connections'] = [['mac', $mac]];
        }

        return $device;
    }

    /**
     * @param list<string> $topics
     */
    private function remember(array $topics): void
    {
        if ($this->remembered() === $topics) {
            return;
        }

        Fs::writeJson($this->registryFile, $topics, 0644);
    }
}
