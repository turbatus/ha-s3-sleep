<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Result of one subprocess invocation.
 */
final class Result
{
    public function __construct(
        public readonly int $exitCode,
        public readonly string $stdout = '',
        public readonly string $stderr = '',
        public readonly bool $timedOut = false,
    ) {
    }

    public function ok(): bool
    {
        return !$this->timedOut && $this->exitCode === 0;
    }

    public function output(): string
    {
        $stdout = trim($this->stdout);
        $stderr = trim($this->stderr);

        if ($stdout !== '' && $stderr !== '') {
            return $stdout . "\n" . $stderr;
        }

        return $stdout !== '' ? $stdout : $stderr;
    }

    public function lastError(): string
    {
        $error = trim($this->stderr);

        if ($error !== '') {
            return $error;
        }

        if ($this->timedOut) {
            return 'command timed out';
        }

        return 'exit code ' . $this->exitCode;
    }
}
