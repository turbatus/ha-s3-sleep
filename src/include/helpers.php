<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * HTML-escape a value for output. Null becomes an empty string.
 */
function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Current UTC time in ISO 8601.
 */
function nowIso(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

/**
 * Normalize a human boolean to "yes" / "no".
 */
function boolstr(mixed $value): string
{
    return truthy($value) ? 'yes' : 'no';
}

/**
 * Interpret common human boolean spellings.
 */
function truthy(mixed $value): bool
{
    if (is_bool($value)) {
        return $value;
    }

    if (is_int($value) || is_float($value)) {
        return $value != 0;
    }

    $normalized = strtolower(trim((string) $value));

    return in_array($normalized, ['1', 'yes', 'y', 'true', 'on', 'enable', 'enabled'], true);
}

/**
 * Reduce a hostname to characters that are safe in an MQTT topic and client id.
 */
function sanitizeHostname(string $hostname): string
{
    $hostname = strtolower(trim($hostname));
    $hostname = preg_replace('/[^a-z0-9-]+/', '-', $hostname) ?? '';

    return trim($hostname, '-') ?: 'unraid';
}

/**
 * Format a byte count for humans.
 */
function humanBytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }

    if ($bytes < 1024 * 1024) {
        return round($bytes / 1024, 1) . ' KB';
    }

    return round($bytes / (1024 * 1024), 2) . ' MB';
}

/**
 * Clamp an integer into a range.
 */
function clampInt(int $value, int $min, int $max): int
{
    return max($min, min($max, $value));
}
