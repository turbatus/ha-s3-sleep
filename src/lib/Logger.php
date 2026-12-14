<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Plugin logger: syslog (tag ha-s3-sleep), a rotating RAM log, and an optional
 * strictly capped persistent log on flash.
 *
 * Credentials are redacted by key name before anything is written. Values are
 * stripped of control characters and truncated so a malicious MQTT payload
 * cannot forge log lines.
 */
final class Logger
{
    private const ROTATE_BYTES = 1048576;
    private const MAX_MESSAGE = 4000;

    private static bool $syslogOpen = false;

    private bool $fileBroken = false;
    private bool $persistBroken = false;

    public function __construct(
        private ?string $file = null,
        private bool $debugEnabled = false,
        private bool $persist = false,
        private ?string $persistFile = null,
        private int $persistMaxKb = 256,
    ) {
        $this->file ??= Paths::logFile();
        $this->persistFile ??= Paths::persistLogFile();
        $this->persistMaxKb = clampInt($this->persistMaxKb, 64, 4096);
    }

    public static function fromConfig(?Config $config = null): self
    {
        $config ??= Config::load();

        return new self(
            Paths::logFile(),
            $config->bool('DEBUG'),
            $config->bool('LOG_PERSIST'),
            Paths::persistLogFile(),
            $config->int('LOG_PERSIST_MAX_KB'),
        );
    }

    public function debug(string $message, array $context = []): void
    {
        if ($this->debugEnabled) {
            $this->log('debug', $message, $context);
        }
    }

    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    public function warn(string $message, array $context = []): void
    {
        $this->log('warn', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $level = in_array($level, ['debug', 'info', 'warn', 'error'], true) ? $level : 'info';
        $line = $this->format($level, $message, $context);

        $this->writeSyslog($level, $line);
        $this->writeFile($line);
        if ($this->persist) {
            $this->writePersistent($line);
        }
    }

    public function isDebug(): bool
    {
        return $this->debugEnabled;
    }

    /**
     * Redact values whose keys look like credentials.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function redact(array $context): array
    {
        $redacted = [];

        foreach ($context as $key => $value) {
            $lower = strtolower((string) $key);

            if (preg_match('/pass|secret|token|api[_-]?key|authorization|credential/', $lower) === 1) {
                $redacted[$key] = '***';
                continue;
            }

            $redacted[$key] = $value;
        }

        return $redacted;
    }

    private function format(string $level, string $message, array $context): string
    {
        $message = $this->sanitize($message, 2000);
        $parts = [nowIso(), '[' . $level . ']', $message];

        foreach (self::redact($context) as $key => $value) {
            $parts[] = $key . '=' . $this->stringify($value);
        }

        $line = implode(' ', $parts);

        return strlen($line) > self::MAX_MESSAGE ? substr($line, 0, self::MAX_MESSAGE) . '...' : $line;
    }

    private function stringify(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            return $this->sanitize((string) $value, 500);
        }

        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->sanitize($json === false ? '[unencodable]' : $json, 1000);
    }

    private function sanitize(string $value, int $maxLength): string
    {
        $value = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value) ?? '';

        return strlen($value) > $maxLength ? substr($value, 0, $maxLength) . '...' : $value;
    }

    private function writeSyslog(string $level, string $line): void
    {
        if (!function_exists('syslog') || !function_exists('openlog')) {
            return;
        }

        if (!self::$syslogOpen) {
            openlog('ha-s3-sleep', LOG_PID | LOG_NDELAY, LOG_DAEMON);
            self::$syslogOpen = true;
        }

        $priority = match ($level) {
            'debug' => LOG_DEBUG,
            'warn' => LOG_WARNING,
            'error' => LOG_ERR,
            default => LOG_INFO,
        };

        @syslog($priority, $line);
    }

    private function writeFile(string $line): void
    {
        if ($this->fileBroken || $this->file === null) {
            return;
        }

        try {
            Fs::ensureDir(dirname($this->file));

            $size = @filesize($this->file);
            if (is_int($size) && $size > self::ROTATE_BYTES) {
                @unlink($this->file . '.1');
                @rename($this->file, $this->file . '.1');
            }

            $handle = @fopen($this->file, 'ab');

            if ($handle === false) {
                $this->fileBroken = true;
                return;
            }

            if (@flock($handle, LOCK_EX)) {
                @fwrite($handle, $line . "\n");
                @fflush($handle);
                @flock($handle, LOCK_UN);
            }

            @fclose($handle);
            @chmod($this->file, 0644);
        } catch (\Throwable) {
            // Logging must never take the daemon down.
            $this->fileBroken = true;
        }
    }

    private function writePersistent(string $line): void
    {
        if ($this->persistBroken || $this->persistFile === null) {
            return;
        }

        try {
            Fs::ensureDir(dirname($this->persistFile));

            $cap = $this->persistMaxKb * 1024;
            $size = @filesize($this->persistFile);

            if (is_int($size) && $size + strlen($line) + 1 > $cap) {
                @unlink($this->persistFile . '.1');
                @rename($this->persistFile, $this->persistFile . '.1');
            }

            $handle = @fopen($this->persistFile, 'ab');

            if ($handle === false) {
                $this->persistBroken = true;
                return;
            }

            if (@flock($handle, LOCK_EX)) {
                @fwrite($handle, $line . "\n");
                @fflush($handle);
                @flock($handle, LOCK_UN);
            }

            @fclose($handle);
            @chmod($this->persistFile, 0644);
        } catch (\Throwable) {
            $this->persistBroken = true;
        }
    }
}
