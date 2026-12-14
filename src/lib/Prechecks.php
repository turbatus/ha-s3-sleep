<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Configurable safeguards that run before any workload is stopped.
 *
 * Each check can be disabled, refuse immediately, or wait for the host to
 * become quiet. A check may be forced only when its own override switch is on.
 */
class Prechecks
{
    /** @var callable(int): void */
    private $sleep;

    public function __construct(
        private Config $config,
        private Unraid $unraid,
        private Logger $logger,
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * The current Unraid array state, for the published status.
     */
    public function arrayState(): string
    {
        return $this->unraid->arrayState();
    }

    /**
     * @return array{ok: bool, reason: string, checks: list<array<string, string>>}
     */
    public function run(bool $force = false): array
    {
        $checks = [];
        $failure = '';

        foreach (['parity', 'mover', 'disk'] as $name) {
            if (!$this->config->bool('PRECHECK_' . strtoupper($name))) {
                $checks[] = ['name' => $name, 'status' => 'skipped', 'detail' => 'disabled'];
                continue;
            }

            $result = match ($name) {
                'parity' => $this->checkParity($force),
                'mover' => $this->checkMover($force),
                'disk' => $this->checkDisk($force),
                default => ['status' => 'skipped', 'detail' => 'unknown'],
            };

            $checks[] = ['name' => $name] + $result;

            if (in_array($result['status'], ['refused', 'timeout'], true) && $failure === '') {
                $failure = $result['detail'];
            }
        }

        // A wait-style check that timed out is a refusal; a forced check never
        // sets failure. Continue evaluating the remaining checks so the state
        // page can show every result.
        $ok = $failure === '';

        if (!$ok) {
            $this->logger->warn('Sleep pre-check refused', ['reason' => $failure]);
        }

        return ['ok' => $ok, 'reason' => $failure, 'checks' => $checks];
    }

    /**
     * @return array{status: string, detail: string}
     */
    private function checkParity(bool $force): array
    {
        $status = $this->unraid->parityStatus();

        if (!$status['busy']) {
            return ['status' => 'ok', 'detail' => 'idle'];
        }

        $detail = 'Parity/array activity: ' . $status['detail'];

        if ($force && $this->config->bool('PRECHECK_PARITY_FORCE')) {
            $this->logger->warn('Forcing sleep during parity activity', ['detail' => $status['detail']]);

            return ['status' => 'forced', 'detail' => $detail];
        }

        if ($this->config->get('PRECHECK_PARITY_MODE') === 'wait') {
            return $this->waitFor(
                'parity',
                $detail,
                function () use ($status): bool {
                    $current = $this->unraid->parityStatus();

                    return !$current['busy'];
                }
            );
        }

        return ['status' => 'refused', 'detail' => $detail . ' (refusing)'];
    }

    /**
     * @return array{status: string, detail: string}
     */
    private function checkMover(bool $force): array
    {
        if (!$this->unraid->moverRunning()) {
            return ['status' => 'ok', 'detail' => 'not running'];
        }

        if ($force && $this->config->bool('PRECHECK_MOVER_FORCE')) {
            $this->logger->warn('Forcing sleep while mover is running');

            return ['status' => 'forced', 'detail' => 'mover is running'];
        }

        if ($this->config->get('PRECHECK_MOVER_MODE') === 'wait') {
            return $this->waitFor(
                'mover',
                'Mover is running',
                fn (): bool => !$this->unraid->moverRunning()
            );
        }

        return ['status' => 'refused', 'detail' => 'Mover is running (refusing)'];
    }

    /**
     * @return array{status: string, detail: string}
     */
    private function checkDisk(bool $force): array
    {
        $threshold = $this->config->int('PRECHECK_DISK_KBPS');
        $sample = $this->config->int('PRECHECK_DISK_SAMPLE_S');
        $rate = $this->unraid->diskWriteKbps($sample, $this->sleep);
        $detail = sprintf('Disk writes: %.0f KB/s (threshold %d KB/s)', $rate, $threshold);

        if ($rate <= $threshold) {
            return ['status' => 'ok', 'detail' => $detail];
        }

        if ($force && $this->config->bool('PRECHECK_DISK_FORCE')) {
            $this->logger->warn('Forcing sleep during heavy disk writes', ['rate_kbps' => $rate]);

            return ['status' => 'forced', 'detail' => $detail];
        }

        if ($this->config->get('PRECHECK_DISK_MODE') === 'wait') {
            return $this->waitFor(
                'disk',
                $detail,
                function (): bool {
                    $current = $this->unraid->diskWriteKbps(
                        $this->config->int('PRECHECK_DISK_SAMPLE_S'),
                        $this->sleep
                    );

                    return $current <= $this->config->int('PRECHECK_DISK_KBPS');
                }
            );
        }

        return ['status' => 'refused', 'detail' => $detail . ' (refusing)'];
    }

    /**
     * Poll a condition until it is true or the configured wait expires.
     *
     * @param callable(): bool $isClear
     * @return array{status: string, detail: string}
     */
    private function waitFor(string $name, string $detail, callable $isClear): array
    {
        $maximum = $this->config->int('PRECHECK_WAIT_MAX_S');

        if ($maximum <= 0) {
            return ['status' => 'timeout', 'detail' => $detail . ' (wait disabled)'];
        }

        $this->logger->info('Waiting for pre-check', ['check' => $name, 'max_seconds' => $maximum]);

        $deadline = microtime(true) + $maximum;
        $interval = 5;

        do {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                break;
            }

            ($this->sleep)((int) min($interval, max(1, $remaining)));

            if ($this->stopRequested()) {
                return ['status' => 'refused', 'detail' => 'sleep was cancelled while waiting for ' . $name];
            }

            if ($isClear()) {
                $this->logger->info('Pre-check cleared', ['check' => $name]);

                return ['status' => 'ok', 'detail' => $detail . ' (cleared)'];
            }
        } while (microtime(true) < $deadline);

        return ['status' => 'timeout', 'detail' => $detail . ' (still busy after waiting)'];
    }

    private function stopRequested(): bool
    {
        return is_file(Paths::stopFlag());
    }
}
