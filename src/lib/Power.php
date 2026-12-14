<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Suspend-to-RAM (S3) control through /sys/power/state.
 *
 * Writing "mem" to /sys/power/state blocks until the machine wakes, so the
 * call doubles as the wake detector and the duration measurement. The kernel
 * only lists states it supports; "mem" must be one of them.
 */
class Power
{
    public function __construct(
        private Logger $logger,
        private ?string $stateFile = null,
        private ?string $memSleepFile = null,
    ) {
        $this->stateFile ??= Paths::powerState();
        $this->memSleepFile ??= Paths::memSleep();
    }

    /**
     * Raw content of /sys/power/state, for diagnostics.
     */
    public function availableStates(): string
    {
        $contents = @file_get_contents($this->stateFile);

        return is_string($contents) ? trim($contents) : '';
    }

    public function memSupported(): bool
    {
        return preg_match('/\bmem\b/', $this->availableStates()) === 1;
    }

    /**
     * The selected mem sleep mode, for example "deep" or "s2idle".
     */
    public function memSleepMode(): string
    {
        $contents = @file_get_contents($this->memSleepFile);

        if (!is_string($contents)) {
            return '';
        }

        if (preg_match('/\[([a-z0-9]+)\]/i', $contents, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return '';
    }

    /**
     * Suspend the host and return when it wakes.
     *
     * @return array{ok: bool, dry_run: bool, woke_at: string, duration_s: int, error: string}
     */
    public function suspend(bool $dryRun = false): array
    {
        if (!$this->memSupported()) {
            return [
                'ok' => false,
                'dry_run' => $dryRun,
                'woke_at' => '',
                'duration_s' => 0,
                'error' => 'the kernel does not support the "mem" sleep state',
            ];
        }

        if ($dryRun) {
            $this->logger->info('[dry-run] would suspend to RAM', [
                'state_file' => $this->stateFile,
                'mem_sleep' => $this->memSleepMode(),
            ]);

            return ['ok' => true, 'dry_run' => true, 'woke_at' => nowIso(), 'duration_s' => 0, 'error' => ''];
        }

        // Flush filesystem buffers before the kernel freezes devices.
        if (function_exists('sync')) {
            @sync();
        }

        $this->logger->info('Suspending to RAM', [
            'mem_sleep' => $this->memSleepMode(),
            'available' => $this->availableStates(),
        ]);

        $startedAt = nowIso();
        $started = microtime(true);

        $handle = @fopen($this->stateFile, 'w');

        if ($handle === false) {
            return [
                'ok' => false,
                'dry_run' => false,
                'woke_at' => '',
                'duration_s' => 0,
                'error' => 'cannot open ' . $this->stateFile . ' for writing',
            ];
        }

        $written = @fwrite($handle, 'mem');
        @fflush($handle);
        @fclose($handle);

        $duration = (int) round(microtime(true) - $started);

        if ($written === false || $written < 3) {
            return [
                'ok' => false,
                'dry_run' => false,
                'woke_at' => '',
                'duration_s' => $duration,
                'error' => 'the kernel rejected the suspend request',
            ];
        }

        $wokeAt = nowIso();

        $this->logger->info('Woke from suspend', [
            'requested_at' => $startedAt,
            'woke_at' => $wokeAt,
            'duration_s' => $duration,
        ]);

        return ['ok' => true, 'dry_run' => false, 'woke_at' => $wokeAt, 'duration_s' => $duration, 'error' => ''];
    }
}
