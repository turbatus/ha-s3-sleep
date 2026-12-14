<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Single-flight lock for the sleep sequence.
 *
 * The file holds the owning PID so a crashed sequence can be detected and
 * recovered without ever running two sequences at once.
 */
final class Lock
{
    private string $file;

    /** @var callable(int): bool */
    private $alive;

    public function __construct(?string $file = null, ?callable $alive = null)
    {
        $this->file = $file ?? Paths::lockFile();
        $this->alive = $alive ?? static fn (int $pid): bool => Process::alive($pid);
    }

    /**
     * @return array{ok: bool, reason: string, owner: int}
     */
    public function acquire(string $requestId, string $source): array
    {
        Fs::ensureDir(dirname($this->file));

        $guard = @fopen($this->file . '.guard', 'c');
        if ($guard === false) {
            return ['ok' => false, 'reason' => 'cannot create lock', 'owner' => 0];
        }

        try {
            @flock($guard, LOCK_EX);

            $current = $this->read();

            if ($current !== null) {
                $pid = (int) ($current['pid'] ?? 0);
                if ($pid > 0 && ($this->alive)($pid)) {
                    return ['ok' => false, 'reason' => 'busy', 'owner' => $pid];
                }
            }

            $now = time();
            Fs::writeJson($this->file, [
                'pid' => getmypid(),
                'request_id' => $requestId,
                'source' => $source,
                'updated' => $now,
                'updated_at' => nowIso(),
            ], 0644);

            return ['ok' => true, 'reason' => '', 'owner' => (int) getmypid()];
        } finally {
            @flock($guard, LOCK_UN);
            @fclose($guard);
        }
    }

    /**
     * Hand the lock to a detached sequence process.
     */
    public function takeOwnership(int $pid, ?string $requestId = null): void
    {
        Fs::ensureDir(dirname($this->file));

        $guard = @fopen($this->file . '.guard', 'c');
        if ($guard === false) {
            return;
        }

        try {
            @flock($guard, LOCK_EX);

            $current = $this->read() ?? [];
            $current['pid'] = $pid;
            $current['updated'] = time();
            $current['updated_at'] = nowIso();

            if ($requestId !== null) {
                $current['request_id'] = $requestId;
            }

            Fs::writeJson($this->file, $current, 0644);
        } finally {
            @flock($guard, LOCK_UN);
            @fclose($guard);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function read(): ?array
    {
        return Fs::readJson($this->file);
    }

    public function ownerPid(): int
    {
        $current = $this->read();

        return (int) ($current['pid'] ?? 0);
    }

    public function isHeld(): bool
    {
        $pid = $this->ownerPid();

        return $pid > 0 && ($this->alive)($pid);
    }

    /**
     * A lock is stale when the owner is gone. The grace period protects the
     * short window between spawning the sequence and it claiming ownership.
     */
    public function isStale(int $graceSeconds = 15): bool
    {
        $current = $this->read();

        if ($current === null) {
            return false;
        }

        $pid = (int) ($current['pid'] ?? 0);

        if ($pid > 0 && ($this->alive)($pid)) {
            return false;
        }

        $updated = (int) ($current['updated'] ?? 0);

        return $updated === 0 || (time() - $updated) >= $graceSeconds;
    }

    public function release(bool $force = false): void
    {
        $guard = @fopen($this->file . '.guard', 'c');
        if ($guard === false) {
            Fs::remove($this->file);
            return;
        }

        try {
            @flock($guard, LOCK_EX);

            if ($force || $this->ownerPid() === (int) getmypid()) {
                Fs::remove($this->file);
            }
        } finally {
            @flock($guard, LOCK_UN);
            @fclose($guard);
        }
    }
}
