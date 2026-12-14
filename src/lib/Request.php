<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Accepts a sleep request, claims the single-flight lock and hands the work to
 * a detached sequence process.
 *
 * The transport must answer quickly (HTTP) and must never run the sequence in
 * its own process, because the sequence suspends the whole machine.
 */
class Request
{
    public function __construct(
        private Config $config,
        private Logger $logger,
        private Lock $lock,
        private Runner $runner,
        private State $state,
        private ?string $script = null,
    ) {
        $this->script ??= Paths::pluginDir() . '/cli.php';
    }

    /**
     * @return array{ok: bool, request_id: string, pid: int, reason: string, message: string}
     */
    public function submit(string $source, bool $force = false, bool $dryRun = false, bool $skipSuspend = false): array
    {
        if (!$this->config->bool('SERVICE')) {
            return $this->result(false, '', 0, 'service-disabled', 'The sleep listener is disabled.');
        }

        $requestId = bin2hex(random_bytes(8));
        $claim = $this->lock->acquire($requestId, $source);

        if (!$claim['ok']) {
            $this->state->patch([
                'last_refusal_reason' => 'a sleep request is already running',
            ]);

            return $this->result(
                false,
                $requestId,
                $claim['owner'],
                'busy',
                'A sleep request is already running (pid ' . $claim['owner'] . ').'
            );
        }

        $this->state->patch([
            'stage' => 'queued',
            'pending' => true,
            'request_id' => $requestId,
            'last_source' => $source,
            'last_refusal_reason' => '',
        ]);

        $argv = [
            PHP_BINARY,
            (string) $this->script,
            'sequence',
            '--request',
            $requestId,
            '--source',
            $source,
        ];

        if ($force) {
            $argv[] = '--force';
        }

        if ($dryRun) {
            $argv[] = '--dry-run';
        }

        if ($skipSuspend) {
            $argv[] = '--skip-suspend';
        }

        $this->logger->info('Accepted sleep request', [
            'request_id' => $requestId,
            'source' => $source,
            'force' => $force,
            'dry_run' => $dryRun,
            'skip_suspend' => $skipSuspend,
        ]);

        $pid = $this->runner->spawn($argv, Paths::runDir() . '/sequence.log');

        if ($pid <= 0) {
            $this->lock->release();
            $this->state->patch([
                'stage' => 'error',
                'pending' => false,
                'last_refusal_reason' => 'could not start the sleep sequence',
            ]);
            $this->logger->error('Could not start the sleep sequence', ['request_id' => $requestId]);

            return $this->result(false, $requestId, 0, 'spawn-failed', 'Could not start the sleep sequence.');
        }

        // The detached child may already have claimed the lock. Only overwrite
        // the PID when we are still the owner recorded by acquire().
        $current = $this->lock->read();

        if (is_array($current) && (int) ($current['pid'] ?? 0) === (int) getmypid()) {
            $this->lock->takeOwnership($pid, $requestId);
        }

        return $this->result(true, $requestId, $pid, '', 'Sleep request accepted.');
    }

    /**
     * Release a stale lock. A live sequence is never interrupted from here; it
     * owns the suspend path and must finish or crash on its own.
     */
    public function cancel(): bool
    {
        $owner = $this->lock->ownerPid();

        if ($owner > 0 && $owner !== (int) getmypid() && Process::alive($owner)) {
            return false;
        }

        $this->lock->release(true);
        $this->state->patch([
            'stage' => 'idle',
            'pending' => false,
        ]);

        return true;
    }

    /**
     * @return array{ok: bool, request_id: string, pid: int, reason: string, message: string}
     */
    private function result(bool $ok, string $requestId, int $pid, string $reason, string $message): array
    {
        return [
            'ok' => $ok,
            'request_id' => $requestId,
            'pid' => $pid,
            'reason' => $reason,
            'message' => $message,
        ];
    }
}
