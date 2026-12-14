<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Shared WebGUI helpers: CSRF, one-request flash messages and the small text
 * files that hold VM/container include, exclude and start-order selections.
 */
final class Web
{
    public static function csrfToken(): string
    {
        global $var;

        if (is_array($var) && isset($var['csrf_token']) && is_string($var['csrf_token'])) {
            return $var['csrf_token'];
        }

        $ini = @parse_ini_file(Paths::emhttp() . '/var.ini', false, INI_SCANNER_RAW);

        return is_array($ini) ? (string) ($ini['csrf_token'] ?? '') : '';
    }

    /**
     * @param array<string, mixed>|null $post
     */
    public static function csrfValid(?array $post = null): bool
    {
        $post ??= $_POST;
        $expected = self::csrfToken();

        if ($expected === '' || !isset($post['csrf_token']) || !is_string($post['csrf_token'])) {
            return false;
        }

        return hash_equals($expected, $post['csrf_token']);
    }

    public static function denyCsrf(): never
    {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo '{"ok":false,"error":"Invalid CSRF token. Refresh the page and try again."}';

        exit;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function respond(int $status, array $data): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        exit;
    }

    /**
     * @param array<string, mixed> $flash
     */
    public static function flash(array $flash): void
    {
        self::session();
        $_SESSION['ha_s3_sleep_flash'] = $flash;
    }

    /**
     * @return array<string, mixed>
     */
    public static function takeFlash(): array
    {
        self::session();
        $flash = $_SESSION['ha_s3_sleep_flash'] ?? [];
        unset($_SESSION['ha_s3_sleep_flash']);

        return is_array($flash) ? $flash : [];
    }

    public static function redirect(string $uri): never
    {
        if (!str_starts_with($uri, '/') || str_starts_with($uri, '//') || str_contains($uri, "\n")) {
            $uri = '/Settings/HAS3sleep';
        }

        header('Location: ' . $uri);
        header('Cache-Control: no-store');

        exit;
    }

    /**
     * @return list<string>
     */
    public static function selections(string $kind): array
    {
        return array_values(Fs::readLines(self::selectionFile($kind)));
    }

    /**
     * @param list<string> $names
     */
    public static function saveSelections(string $kind, array $names): void
    {
        $clean = Validator::cleanNameList($names)[0];
        $old = self::selections($kind);

        if ($old === $clean) {
            return;
        }

        Fs::writeLines(self::selectionFile($kind), $clean);
    }

    private static function selectionFile(string $kind): string
    {
        return match ($kind) {
            'vm_include' => Paths::vmInclude(),
            'vm_exclude' => Paths::vmExclude(),
            'docker_include' => Paths::dockerInclude(),
            'docker_exclude' => Paths::dockerExclude(),
            'docker_order' => Paths::dockerOrder(),
            default => throw new \InvalidArgumentException('unknown selection list: ' . $kind),
        };
    }

    private static function session(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
    }
}
