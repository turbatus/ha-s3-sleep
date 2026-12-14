<?php

declare(strict_types=1);

use HaS3Sleep\Fs;
use HaS3Sleep\Paths;

/**
 * Tiny zero-dependency test harness.
 *
 * Works on Linux and Windows so the parser/validator logic can be tested
 * locally; the CI job additionally runs the shell suite and a real build.
 */

final class TestHarness
{
    private static int $passed = 0;

    /** @var list<string> */
    private static array $failures = [];

    private static string $current = '';

    private static int $assertions = 0;

    public static function run(string $name, callable $fn): void
    {
        self::$current = $name;

        try {
            $fn();
            self::$passed++;
            fwrite(STDOUT, "  ok   {$name}\n");
        } catch (Throwable $throwable) {
            self::$failures[] = $name . ': ' . $throwable->getMessage();
            fwrite(STDOUT, "  FAIL {$name}\n        " . $throwable->getMessage() . "\n");
        }
    }

    public static function assertion(): void
    {
        self::$assertions++;
    }

    public static function summary(): int
    {
        fwrite(STDOUT, "\n" . self::$passed . ' passed, ' . count(self::$failures) . ' failed, ' . self::$assertions . " assertions\n");

        if (self::$failures !== []) {
            fwrite(STDERR, "\nFailures:\n");

            foreach (self::$failures as $failure) {
                fwrite(STDERR, ' - ' . $failure . "\n");
            }

            return 1;
        }

        return 0;
    }
}

function test(string $name, callable $fn): void
{
    TestHarness::run($name, $fn);
}

function fail(string $message): never
{
    throw new RuntimeException($message);
}

function assertTrue(mixed $condition, string $message = 'Expected true'): void
{
    TestHarness::assertion();

    if ($condition !== true) {
        fail($message);
    }
}

function assertFalse(mixed $condition, string $message = 'Expected false'): void
{
    TestHarness::assertion();

    if ($condition !== false) {
        fail($message);
    }
}

function assertSame(mixed $expected, mixed $actual, string $message = ''): void
{
    TestHarness::assertion();

    if ($expected !== $actual) {
        fail(($message !== '' ? $message . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertNotSame(mixed $unexpected, mixed $actual, string $message = ''): void
{
    TestHarness::assertion();

    if ($unexpected === $actual) {
        fail(($message !== '' ? $message . ': ' : '') . 'did not expect ' . var_export($actual, true));
    }
}

function assertContains(string $needle, string $haystack, string $message = ''): void
{
    TestHarness::assertion();

    if (!str_contains($haystack, $needle)) {
        fail(($message !== '' ? $message . ': ' : '') . var_export($needle, true) . ' not found in ' . var_export($haystack, true));
    }
}

function assertNotContains(string $needle, string $haystack, string $message = ''): void
{
    TestHarness::assertion();

    if (str_contains($haystack, $needle)) {
        fail(($message !== '' ? $message . ': ' : '') . var_export($needle, true) . ' unexpectedly found in ' . var_export($haystack, true));
    }
}

function assertThrows(callable $fn, string $messageContains = ''): void
{
    TestHarness::assertion();

    try {
        $fn();
    } catch (Throwable $throwable) {
        if ($messageContains !== '' && !str_contains($throwable->getMessage(), $messageContains)) {
            fail('Exception message ' . var_export($throwable->getMessage(), true) . ' does not contain ' . var_export($messageContains, true));
        }

        return;
    }

    fail('Expected an exception, none was thrown');
}

function testScratchDir(string $name): string
{
    $base = getenv('HA_S3_SLEEP_TEST_ROOT') ?: sys_get_temp_dir();
    $dir = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . 'scratch-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($name)) . '-' . bin2hex(random_bytes(3));

    Fs::ensureDir($dir);

    return $dir;
}

/**
 * Remove every runtime file the plugin would use, so tests start clean.
 */
function resetRuntimeFiles(): void
{
    foreach ([
        Paths::configFile(),
        Paths::secretsFile(),
        Paths::stateFile(),
        Paths::stateFile() . '.lock',
        Paths::workloadsFile(),
        Paths::lockFile(),
        Paths::lockFile() . '.guard',
        Paths::stopFlag(),
        Paths::logFile(),
        Paths::logFile() . '.1',
        Paths::persistLogFile(),
        Paths::persistLogFile() . '.1',
        Paths::vmInclude(),
        Paths::vmExclude(),
        Paths::dockerInclude(),
        Paths::dockerExclude(),
        Paths::dockerOrder(),
        Paths::discoveryTopics(),
    ] as $file) {
        Fs::remove($file);
    }
}
