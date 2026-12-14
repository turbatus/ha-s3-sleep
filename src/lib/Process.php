<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Process and PID-file helpers.
 */
final class Process
{
    public static function alive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }

        if ($pid === (int) getmypid()) {
            return true;
        }

        // /proc is authoritative on Linux and also works without ext-posix.
        if (is_dir('/proc') && is_dir('/proc/' . $pid)) {
            return true;
        }

        if (function_exists('posix_kill')) {
            // EPERM means the process exists but belongs to someone else.
            if (@posix_kill($pid, 0)) {
                return true;
            }

            if (function_exists('posix_get_last_error') && posix_get_last_error() === 1) {
                return true;
            }
        }

        return false;
    }

    public static function readPid(string $file): int
    {
        if (!is_file($file)) {
            return 0;
        }

        $contents = trim((string) @file_get_contents($file));

        return preg_match('/^\d{1,7}$/', $contents) === 1 ? (int) $contents : 0;
    }

    public static function writePid(string $file, int $pid): void
    {
        Fs::atomicWrite($file, (string) $pid . "\n", 0644);
    }

    public static function removePid(string $file): void
    {
        Fs::remove($file);
    }

    public static function isRunning(string $pidFile): bool
    {
        return self::alive(self::readPid($pidFile));
    }
}
