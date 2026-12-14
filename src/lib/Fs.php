<?php

declare(strict_types=1);

namespace HaS3Sleep;

use RuntimeException;

/**
 * Small filesystem helpers with atomic writes.
 *
 * Every file the plugin writes either lives in RAM (/var/...), on flash
 * (/boot/config/...), or is a temporary partial file. Writes are atomic so a
 * power cut cannot leave a half-written config or state file behind.
 */
final class Fs
{
    public static function ensureDir(string $dir, int $mode = 0755): void
    {
        if (is_dir($dir)) {
            return;
        }

        if (!@mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create directory: ' . $dir);
        }

        @chmod($dir, $mode);
    }

    public static function atomicWrite(string $path, string $data, int $mode = 0644): void
    {
        self::ensureDir(dirname($path));

        $temporary = $path . '.tmp.' . bin2hex(random_bytes(4));

        if (@file_put_contents($temporary, $data, LOCK_EX) === false) {
            throw new RuntimeException('Cannot write temporary file for: ' . $path);
        }

        @chmod($temporary, $mode);

        if (!@rename($temporary, $path)) {
            // Windows cannot always replace an existing file atomically.
            @unlink($path);
            if (!@rename($temporary, $path)) {
                @unlink($temporary);
                throw new RuntimeException('Cannot replace file: ' . $path);
            }
        }

        @chmod($path, $mode);
    }

    public static function readJson(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);
        if ($contents === false || trim($contents) === '') {
            return null;
        }

        $decoded = json_decode($contents, true);

        return is_array($decoded) ? $decoded : null;
    }

    public static function writeJson(string $path, array $data, int $mode = 0644): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false) {
            throw new RuntimeException('Cannot encode JSON for: ' . $path);
        }

        self::atomicWrite($path, $json . "\n", $mode);
    }

    /**
     * Read a line-oriented selection/order file.
     *
     * Blank lines and lines starting with "#" are ignored. Values are trimmed
     * but never otherwise modified, so a name containing spaces survives.
     *
     * @return list<string>
     */
    public static function readLines(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }

        $contents = @file_get_contents($path);
        if ($contents === false) {
            return [];
        }

        $lines = [];

        foreach (preg_split('/\r\n|\r|\n/', $contents) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @param array<int, string> $lines
     */
    public static function writeLines(string $path, array $lines, int $mode = 0644): void
    {
        $clean = [];

        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '' || str_contains($line, "\n") || str_contains($line, "\r") || str_contains($line, "\0")) {
                continue;
            }
            if (!in_array($line, $clean, true)) {
                $clean[] = $line;
            }
        }

        self::atomicWrite($path, $clean === [] ? '' : implode("\n", $clean) . "\n", $mode);
    }

    /**
     * Return the last $maxLines lines of a file without loading huge files.
     *
     * @return list<string>
     */
    public static function tail(string $path, int $maxLines = 200, int $maxBytes = 262144): array
    {
        if (!is_file($path)) {
            return [];
        }

        $size = @filesize($path);
        if ($size === false || $size === 0) {
            return [];
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }

        $offset = max(0, $size - $maxBytes);
        fseek($handle, $offset);
        $chunk = (string) fread($handle, $maxBytes);
        fclose($handle);

        if ($offset > 0) {
            $newline = strpos($chunk, "\n");
            $chunk = $newline === false ? '' : substr($chunk, $newline + 1);
        }

        $lines = preg_split('/\r\n|\r|\n/', $chunk) ?: [];
        $lines = array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));

        if (count($lines) > $maxLines) {
            $lines = array_slice($lines, -$maxLines);
        }

        return $lines;
    }

    public static function remove(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);
        }
    }
}
