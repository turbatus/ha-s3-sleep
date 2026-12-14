<?php

declare(strict_types=1);

namespace HaS3Sleep;

use RuntimeException;

/**
 * Runs external commands with argv arrays (never a shell) and bounded time.
 *
 * All privileged actions go through this class so tests can inject fake output
 * and the dry-run mode can bypass mutations entirely.
 */
class Runner
{
    /** @var array<string, string|null> */
    private static array $whichCache = [];

    /**
     * @param list<string> $argv
     */
    public function run(array $argv, int $timeout = 30, ?string $stdin = null): Result
    {
        if ($argv === []) {
            throw new RuntimeException('Empty command');
        }

        $tempOut = tempnam(sys_get_temp_dir(), 'hass-out-');
        $tempErr = tempnam(sys_get_temp_dir(), 'hass-err-');

        if ($tempOut === false || $tempErr === false) {
            return new Result(127, '', 'cannot create temporary files', false);
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $tempOut, 'w'],
            2 => ['file', $tempErr, 'w'],
        ];

        $process = @proc_open(
            array_values($argv),
            $descriptors,
            $pipes,
            null,
            null,
            PHP_OS_FAMILY === 'Windows' ? ['bypass_shell' => true] : []
        );

        if (!is_resource($process)) {
            Fs::remove($tempOut);
            Fs::remove($tempErr);

            return new Result(127, '', 'cannot start command', false);
        }

        $timedOut = false;
        $exitCode = -1;
        $started = microtime(true);

        if (isset($pipes[0]) && is_resource($pipes[0])) {
            if ($stdin !== null && $stdin !== '') {
                @fwrite($pipes[0], $stdin);
            }
            @fclose($pipes[0]);
        }

        while (true) {
            $status = @proc_get_status($process);

            if (!is_array($status) || !($status['running'] ?? false)) {
                $exitCode = is_array($status) ? (int) ($status['exitcode'] ?? -1) : -1;
                break;
            }

            if ($timeout > 0 && (microtime(true) - $started) > $timeout) {
                $timedOut = true;
                @proc_terminate($process, 9);
                usleep(200000);
                $exitCode = -1;
                break;
            }

            usleep(20000);
        }

        @proc_close($process);

        $stdout = (string) @file_get_contents($tempOut);
        $stderr = (string) @file_get_contents($tempErr);
        Fs::remove($tempOut);
        Fs::remove($tempErr);

        // Keep memory bounded even if a command misbehaves.
        if (strlen($stdout) > 262144) {
            $stdout = substr($stdout, -262144);
        }
        if (strlen($stderr) > 262144) {
            $stderr = substr($stderr, -262144);
        }

        return new Result($exitCode, $stdout, $stderr, $timedOut);
    }

    /**
     * Spawn a detached child. Returns its PID (0 when it could not start).
     *
     * @param list<string> $argv
     */
    public function spawn(array $argv, string $logFile): int
    {
        Fs::ensureDir(dirname($logFile));

        $command = array_values($argv);

        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (['/usr/bin/setsid', '/bin/setsid'] as $setsid) {
                if (is_executable($setsid)) {
                    array_unshift($command, $setsid);
                    break;
                }
            }
        }

        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

        $descriptors = [
            0 => ['file', $null, 'r'],
            1 => ['file', $logFile, 'a'],
            2 => ['file', $logFile, 'a'],
        ];

        $process = @proc_open(
            $command,
            $descriptors,
            $pipes,
            null,
            null,
            PHP_OS_FAMILY === 'Windows' ? ['bypass_shell' => true] : []
        );

        if (!is_resource($process)) {
            return 0;
        }

        $status = @proc_get_status($process);

        return is_array($status) ? (int) ($status['pid'] ?? 0) : 0;
    }

    public function which(string $binary): ?string
    {
        if (array_key_exists($binary, self::$whichCache)) {
            return self::$whichCache[$binary];
        }

        if (str_contains($binary, '/') || str_contains($binary, '\\')) {
            $found = is_executable($binary) ? $binary : null;

            return self::$whichCache[$binary] = $found;
        }

        $path = getenv('PATH');
        $extensions = PHP_OS_FAMILY === 'Windows'
            ? array_filter(explode(';', (string) getenv('PATHEXT')))
            : [''];

        foreach (explode(PATH_SEPARATOR, $path === false ? '' : $path) as $directory) {
            if ($directory === '') {
                continue;
            }

            foreach ($extensions as $extension) {
                $candidate = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $binary . $extension;

                if (is_file($candidate) && (PHP_OS_FAMILY === 'Windows' || is_executable($candidate))) {
                    return self::$whichCache[$binary] = $candidate;
                }
            }
        }

        return self::$whichCache[$binary] = null;
    }

    public function exists(string $binary): bool
    {
        return $this->which($binary) !== null;
    }
}
