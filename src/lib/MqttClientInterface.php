<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * The small slice of the MQTT client the transport needs.
 *
 * Keeping this interface means the vendor library is configured in exactly one
 * place (PhpMqttAdapter) and tests can drive the transport with a fake without
 * opening a socket.
 */
interface MqttClientInterface
{
    public function connect(): void;

    public function disconnect(): void;

    public function isConnected(): bool;

    public function publish(string $topic, string $message, int $qualityOfService = 0, bool $retain = false): void;

    /**
     * @param callable(string, string, bool, array<string, string>): void $callback
     */
    public function subscribe(string $topicFilter, callable $callback, int $qualityOfService = 0): void;

    public function unsubscribe(string $topicFilter): void;

    /**
     * Block and process incoming messages until interrupt() is called.
     */
    public function loop(): void;

    public function interrupt(): void;

    /**
     * @param callable(float): void $callback receives the elapsed loop seconds
     */
    public function onLoop(callable $callback): void;
}
