<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * The sleep sequence shared by every transport.
 *
 * Order: pre-checks, record and stop workloads, flush/spindown, arm Wake-on-
 * LAN, suspend, then restore in reverse. Every failure before suspend rolls
 * back what was already stopped. The lock is held for the whole sequence and
 * released in a finally block so a crash cannot wedge the next request.
 */
class Sequence
{
    /** @var callable(int): void */
    private $sleep;

    public function __construct(
        private Config $config,
        private State $state,
        private Logger $logger,
        private Lock $lock,
        private Prechecks $prechecks,
        private Storage $storage,
        private Interfaces $interfaces,
        private Workloads $workloads,
        private Power $power,
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function run(string $requestId, string $source, bool $force = false, bool $dryRun = false, bool $skipSuspend = false): array
    {
        $lockState = $this->lock->read();
        $sameRequest = is_array($lockState)
            && (string) ($lockState['request_id'] ?? '') === $requestId;

        // The submitting process hands the lock over after spawning this child.
        // A lock with our request id is ours to claim, not a busy signal.
        if ($sameRequest) {
            $this->lock->takeOwnership((int) getmypid(), $requestId);
        } elseif ($this->lock->isHeld()) {
            return [
                'ok' => false,
                'reason' => 'another sleep sequence is already running',
                'stage' => 'busy',
                'dry_run' => $dryRun,
            ];
        }

        $this->lock->takeOwnership((int) getmypid(), $requestId);
        $this->state->patch([
            'stage' => 'starting',
            'pending' => true,
            'request_id' => $requestId,
            'last_source' => $source,
            'last_sleep_request' => nowIso(),
            'last_refusal_reason' => '',
            'restore_failures' => [],
        ]);

        $this->logger->info('Sleep sequence started', [
            'request_id' => $requestId,
            'source' => $source,
            'force' => $force,
            'dry_run' => $dryRun,
            'skip_suspend' => $skipSuspend,
        ]);

        try {
            if (!$this->config->bool('SERVICE')) {
                return $this->refused('the sleep listener is disabled', $dryRun);
            }

            if ($skipSuspend) {
                return $this->testCycle($requestId, $force, $dryRun);
            }

            $delay = $this->config->int('SLEEP_DELAY');

            if ($delay > 0) {
                $this->logger->info('Waiting before sleeping', ['seconds' => $delay]);

                if (!$this->wait($delay)) {
                    return $this->refused('sleep was cancelled before it started', $dryRun);
                }
            }

            $this->state->patch([
                'stage' => 'prechecks',
                'array_state' => $this->prechecks->arrayState(),
            ]);
            $prechecks = $this->prechecks->run($force);
            $this->state->patch(['precheck_results' => $prechecks['checks']]);

            if (!$prechecks['ok']) {
                return $this->refused($prechecks['reason'], $dryRun);
            }

            $this->state->patch(['stage' => 'stopping']);
            $this->workloads->record($this->config, $requestId);
            $stop = $this->workloads->stopAll($this->config, $dryRun);

            if (!$stop['ok']) {
                return $this->rollbackRefused($this->failureReason('workload stop', $stop['failures']), $dryRun);
            }

            if ($stop['failures'] !== []) {
                $this->logger->warn('Some workloads could not be stopped; continuing by policy', [
                    'failures' => $stop['failures'],
                ]);
            }

            if ($this->stopRequested()) {
                return $this->rollbackRefused('sleep was cancelled while stopping workloads', $dryRun);
            }

            $this->state->patch(['stage' => 'spindown']);
            $storage = $this->storage->prepare($this->config, $dryRun);

            if (!$storage['ok']) {
                $this->logger->warn('Disk preparation reported errors', ['errors' => $storage['errors']]);
            }

            $this->state->patch(['stage' => 'wol']);
            $wol = $this->armWol($dryRun);

            if ($this->config->bool('WOL_ENABLED') && $this->config->bool('WOL_REQUIRE') && !$wol['ready']) {
                return $this->rollbackRefused('Wake-on-LAN could not be armed on any selected interface', $dryRun);
            }

            if ($this->stopRequested()) {
                return $this->rollbackRefused('sleep was cancelled before suspending', $dryRun);
            }

            $this->state->patch([
                'stage' => 'suspending',
                'pending' => false,
                'wol_ready' => $wol['ready'],
            ]);

            $suspend = $this->power->suspend($dryRun);

            if (!$suspend['ok']) {
                return $this->rollbackRefused('suspend failed: ' . $suspend['error'], $dryRun);
            }

            $this->state->patch([
                'stage' => 'resuming',
                'pending' => false,
                'last_wake' => $suspend['woke_at'],
                'sleep_duration_s' => $suspend['duration_s'],
            ]);

            $this->logger->info('Resuming after sleep', [
                'sleep_duration_s' => $suspend['duration_s'],
                'dry_run' => $dryRun,
            ]);

            // Firmware and some drivers forget the WoL setting across S3.
            if ($this->config->bool('WOL_ENABLED')) {
                $this->armWol($dryRun);
            }

            $this->state->patch(['stage' => 'restoring']);
            $this->wait($this->restoreDelay());

            $restore = $this->workloads->restoreAll($this->config, $dryRun);
            $this->finishRestore($restore);

            return [
                'ok' => true,
                'reason' => '',
                'stage' => 'idle',
                'dry_run' => $dryRun,
                'duration_s' => $suspend['duration_s'],
                'restore_failures' => $restore['failures'],
            ];
        } finally {
            if ($this->lock->ownerPid() === (int) getmypid()) {
                $this->lock->release();
            }
        }
    }

    /**
     * Restore workloads left behind by a crash or power loss during a sequence.
     *
     * @return array{ok: bool, restored: int, failures: list<array<string, string>>, skipped: bool}
     */
    public function recover(): array
    {
        if ($this->lock->isHeld()) {
            return ['ok' => true, 'restored' => 0, 'failures' => [], 'skipped' => true];
        }

        if ($this->lock->isStale(0)) {
            $this->lock->release(true);
        }

        if (!$this->workloads->exists() || !$this->workloads->hasStopped()) {
            return ['ok' => true, 'restored' => 0, 'failures' => [], 'skipped' => true];
        }

        $this->logger->warn('Restoring workloads left by an interrupted sleep sequence');
        $this->state->patch(['stage' => 'recovering']);

        $this->wait($this->restoreDelay());
        $restore = $this->workloads->restoreAll($this->config);
        $this->finishRestore($restore);

        return [
            'ok' => $restore['ok'],
            'restored' => $restore['restored'],
            'failures' => $restore['failures'],
            'skipped' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function testCycle(string $requestId, bool $force, bool $dryRun): array
    {
        $this->state->patch(['stage' => 'testing']);
        $this->logger->info('Testing workload stop and restore without sleeping', ['dry_run' => $dryRun]);

        $this->workloads->record($this->config, $requestId);
        $stop = $this->workloads->stopAll($this->config, $dryRun);

        if (!$stop['ok']) {
            return $this->rollbackRefused($this->failureReason('workload stop', $stop['failures']), $dryRun);
        }

        $restore = $this->workloads->restoreAll($this->config, $dryRun);
        $this->finishRestore($restore);

        return [
            'ok' => $restore['ok'],
            'reason' => $restore['ok'] ? '' : 'some workloads could not be restored',
            'stage' => 'idle',
            'dry_run' => $dryRun,
            'skipped_suspend' => true,
            'stopped' => $stop['stopped'],
            'restored' => $restore['restored'],
            'restore_failures' => $restore['failures'],
        ];
    }

    /**
     * @return array{ready: bool, results: list<array<string, mixed>>, interfaces: list<array<string, mixed>>}
     */
    private function armWol(bool $dryRun): array
    {
        if (!$this->config->bool('WOL_ENABLED')) {
            $this->state->patch(['wol_ready' => false, 'interfaces' => []]);

            return ['ready' => true, 'results' => [], 'interfaces' => []];
        }

        $names = $this->interfaces->selected($this->config);
        $results = $this->interfaces->applyWol($names, $dryRun);
        $ready = Interfaces::anyReady($results);
        $macs = $this->interfaces->macs($names);

        $interfaces = [];

        foreach ($results as $result) {
            $name = (string) ($result['name'] ?? '');
            $interfaces[] = [
                'name' => $name,
                'mac' => (string) ($macs[$name] ?? ''),
                'ok' => (bool) ($result['ok'] ?? false),
                'current' => (string) ($result['current'] ?? ''),
                'error' => (string) ($result['error'] ?? ''),
            ];
        }

        $this->state->patch(['wol_ready' => $ready, 'interfaces' => $interfaces]);

        return ['ready' => $ready, 'results' => $results, 'interfaces' => $interfaces];
    }

    /**
     * @param array{ok: bool, restored: int, failures: list<array<string, string>>} $restore
     */
    private function finishRestore(array $restore): void
    {
        $this->state->patch([
            'stage' => 'idle',
            'pending' => false,
            'restore_failures' => $restore['failures'],
        ]);

        if ($restore['ok']) {
            $this->workloads->clear();
            $this->logger->info('Sleep sequence finished', ['restored' => $restore['restored']]);

            return;
        }

        $this->logger->warn('Some workloads could not be restored', [
            'failures' => $restore['failures'],
        ]);
        // Keep the record so the next boot/daemon start can retry.
    }

    /**
     * @return array<string, mixed>
     */
    private function refused(string $reason, bool $dryRun): array
    {
        $this->logger->warn('Sleep request refused', ['reason' => $reason]);

        $this->state->patch([
            'stage' => 'refused',
            'pending' => false,
            'last_refusal_reason' => $reason,
        ]);

        return [
            'ok' => false,
            'reason' => $reason,
            'stage' => 'refused',
            'dry_run' => $dryRun,
        ];
    }

    /**
     * Roll back everything the plugin stopped, then refuse the request.
     *
     * @return array<string, mixed>
     */
    private function rollbackRefused(string $reason, bool $dryRun): array
    {
        $this->logger->warn('Rolling back stopped workloads', ['reason' => $reason]);
        $this->state->patch(['stage' => 'rolling-back']);

        $restore = $this->workloads->restoreAll($this->config, $dryRun);
        $this->finishRestore($restore);

        $result = $this->refused($reason, $dryRun);
        $result['restore_failures'] = $restore['failures'];

        return $result;
    }

    /**
     * @param list<array<string, string>> $failures
     */
    private function failureReason(string $phase, array $failures): string
    {
        if ($failures === []) {
            return $phase . ' failed';
        }

        $first = $failures[0];
        $name = $first['name'] !== '' ? $first['name'] . ': ' : '';

        return $phase . ' failed for ' . $name . $first['error'];
    }

    private function restoreDelay(): int
    {
        $delay = 0;

        if ($this->config->bool('VM_RESTORE') && $this->config->get('VM_MODE') !== 'none') {
            $delay = max($delay, $this->config->int('VM_RESTORE_DELAY'));
        }

        if ($this->config->bool('DOCKER_RESTORE') && $this->config->get('DOCKER_MODE') !== 'none') {
            $delay = max($delay, $this->config->int('DOCKER_RESTORE_DELAY'));
        }

        return $delay;
    }

    /**
     * Sleep in one-second steps so a daemon stop can interrupt the wait.
     */
    private function wait(int $seconds): bool
    {
        for ($elapsed = 0; $elapsed < $seconds; $elapsed++) {
            if ($this->stopRequested()) {
                return false;
            }

            ($this->sleep)(1);
        }

        return !$this->stopRequested();
    }

    private function stopRequested(): bool
    {
        return is_file(Paths::stopFlag());
    }
}
