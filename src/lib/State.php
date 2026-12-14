<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * The single source of truth for the plugin's published status.
 *
 * Stored as JSON in /var/local (survives S3, not reboot). Writes are atomic and
 * serialized with a sidecar lock so the MQTT child, HTTP child and sequence
 * process can update it independently.
 */
final class State
{
    private string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? Paths::stateFile();
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'listener' => 'offline',
            'mqtt_connected' => false,
            'http_listening' => false,
            'unraid_api' => [
                'enabled' => false,
                'configured' => false,
                'connected' => false,
                'last_error' => '',
            ],
            'version' => Version::VERSION,
            'last_sleep_request' => '',
            'last_refusal_reason' => '',
            'array_state' => 'unknown',
            'stage' => 'idle',
            'pending' => false,
            'precheck_results' => [],
            'wol_ready' => false,
            'interfaces' => [],
            'last_wake' => '',
            'sleep_duration_s' => 0,
            'restore_failures' => [],
            'last_source' => '',
            'request_id' => '',
            'daemon_pid' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function read(): array
    {
        $stored = Fs::readJson($this->file);
        $state = array_replace(self::defaults(), $stored ?? []);

        // Keep the nested API block complete even after a partial write from an
        // older version.
        $state['unraid_api'] = array_replace(
            self::defaults()['unraid_api'],
            is_array($state['unraid_api'] ?? null) ? $state['unraid_api'] : []
        );

        return $state;
    }

    /**
     * @param array<string, mixed> $state
     */
    public function write(array $state): void
    {
        Fs::writeJson($this->file, array_replace(self::defaults(), $state), 0644);
    }

    /**
     * Merge changes into the current state under a cross-process lock.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public function patch(array $changes): array
    {
        return $this->update(static fn (array $state): array => array_replace($state, $changes));
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $mutator
     * @return array<string, mixed>
     */
    public function update(callable $mutator): array
    {
        Fs::ensureDir(dirname($this->file));

        $lockPath = $this->file . '.lock';
        $handle = @fopen($lockPath, 'c');

        if ($handle === false) {
            $state = $mutator($this->read());
            $this->write($state);

            return $state;
        }

        try {
            @flock($handle, LOCK_EX);
            $state = $mutator($this->read());
            $this->write($state);

            return $state;
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    public function resetStage(): void
    {
        $this->patch([
            'stage' => 'idle',
            'pending' => false,
            'restore_failures' => [],
        ]);
    }
}
