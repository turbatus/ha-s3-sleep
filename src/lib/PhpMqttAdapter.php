<?php

declare(strict_types=1);

namespace HaS3Sleep;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\Repositories\MemoryRepository;

/**
 * Translates the plugin configuration into php-mqtt/client connection settings.
 *
 * TLS verification is always on; a private CA can be supplied through
 * MQTT_CAFILE. Credentials stay in memory and in the connection handshake only.
 */
class PhpMqttAdapter implements MqttClientInterface
{
    private ?MqttClient $client = null;

    private ConnectionSettings $settings;

    public function __construct(
        private Config $config,
        private Logger $logger,
    ) {
        $this->settings = $this->buildSettings();
    }

    public function connectionSettings(): ConnectionSettings
    {
        return $this->settings;
    }

    public function connect(): void
    {
        // A clean session discards commands queued while the host slept, which
        // is exactly what we want: a stale "sleep" must never fire on resume.
        $this->client()->connect($this->settings, true);
    }

    public function disconnect(): void
    {
        if ($this->client !== null && $this->client->isConnected()) {
            $this->client->disconnect();
        }

        $this->client = null;
    }

    public function isConnected(): bool
    {
        return $this->client !== null && $this->client->isConnected();
    }

    public function publish(string $topic, string $message, int $qualityOfService = 0, bool $retain = false): void
    {
        $this->client()->publish($topic, $message, $qualityOfService, $retain);
    }

    public function subscribe(string $topicFilter, callable $callback, int $qualityOfService = 0): void
    {
        $this->client()->subscribe($topicFilter, $callback, $qualityOfService);
    }

    public function unsubscribe(string $topicFilter): void
    {
        $this->client()->unsubscribe($topicFilter);
    }

    public function loop(): void
    {
        $this->client()->loop(true);
    }

    public function interrupt(): void
    {
        $this->client?->interrupt();
    }

    public function onLoop(callable $callback): void
    {
        $this->client()->registerLoopEventHandler(
            static function (MqttClient $client, float $elapsed) use ($callback): void {
                $callback($elapsed);
            }
        );
    }

    private function client(): MqttClient
    {
        if ($this->client === null) {
            $host = $this->config->get('MQTT_HOST');
            $port = $this->config->int('MQTT_PORT');
            $clientId = $this->config->mqttClientId();

            $this->client = new MqttClient(
                $host,
                $port,
                $clientId,
                MqttClient::MQTT_3_1_1,
                new MemoryRepository(),
                new \PhpMqtt\Client\Logger($host, $port, $clientId, new MqttLoggerBridge($this->logger))
            );
        }

        return $this->client;
    }

    private function buildSettings(): ConnectionSettings
    {
        $settings = (new ConnectionSettings())
            ->setConnectTimeout(10)
            ->setSocketTimeout(5)
            ->setResendTimeout(10)
            ->setKeepAliveInterval(30)
            // Reconnects are handled by Mqtt with our own capped backoff, so a
            // broker outage never blocks the listener forever inside the library.
            ->setReconnectAutomatically(false)
            ->setLastWillTopic($this->config->mqttPrefix() . '/availability')
            ->setLastWillMessage('offline')
            ->setLastWillQualityOfService(1)
            ->setRetainLastWill(true);

        $user = trim($this->config->get('MQTT_USER'));

        if ($user !== '') {
            $settings = $settings->setUsername($user);
        }

        $password = $this->config->secret('MQTT_PASSWORD');

        if ($password !== '') {
            $settings = $settings->setPassword($password);
        }

        if ($this->config->bool('MQTT_TLS')) {
            $settings = $settings
                ->setUseTls(true)
                ->setTlsVerifyPeer(true)
                ->setTlsVerifyPeerName(true)
                ->setTlsSelfSignedAllowed(false);

            $caFile = trim($this->config->get('MQTT_CAFILE'));

            if ($caFile !== '' && is_file($caFile)) {
                $settings = $settings->setTlsCertificateAuthorityFile($caFile);
            }
        }

        return $settings;
    }
}
