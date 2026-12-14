<?php

declare(strict_types=1);

use HaS3Sleep\Paths;
use HaS3Sleep\Result;
use HaS3Sleep\Runner;
/**
 * Test doubles and fixture builders shared by the suite.
 */
final class FakeRunner extends Runner
{
    /** @var list<list<string>> */
    public array $calls = [];

    /** @var callable(list<string>): (Result|string|null) */
    private $handler;

    /** @var array<string, string|null> */
    private array $which = [];

    public function __construct(?callable $handler = null)
    {
        $this->handler = $handler ?? static fn (array $argv): Result => new Result(0);
    }

    /**
     * @param array<string, string|Result|callable> $responses keyed by a command prefix
     */
    public static function withResponses(array $responses): self
    {
        $runner = new self();

        $runner->handler = static function (array $argv) use ($responses): Result {
            $line = implode(' ', $argv);

            foreach ($responses as $prefix => $response) {
                if (str_starts_with($line, $prefix)) {
                    if ($response instanceof Result) {
                        return $response;
                    }

                    if (is_callable($response)) {
                        return $response($argv);
                    }

                    return new Result(0, $response);
                }
            }

            return new Result(127, '', 'no fake response for: ' . $line);
        };

        return $runner;
    }

    public function withWhich(array $which): self
    {
        $this->which = $which;

        return $this;
    }

    public function run(array $argv, int $timeout = 30, ?string $stdin = null): Result
    {
        $this->calls[] = array_values($argv);
        $result = ($this->handler)(array_values($argv));

        if ($result instanceof Result) {
            return $result;
        }

        return new Result(0, is_string($result) ? $result : '');
    }

    public function spawn(array $argv, string $logFile): int
    {
        $this->calls[] = array_values($argv);

        return 4242;
    }

    public function which(string $binary): ?string
    {
        if (array_key_exists($binary, $this->which)) {
            return $this->which[$binary];
        }

        if (in_array($binary, ['ethtool', 'virsh', 'docker', 'hdparm', 'mdcmd', 'ping', 'ip', 'logger', 'setsid'], true)) {
            return '/usr/sbin/' . $binary;
        }

        return parent::which($binary);
    }

    public function exists(string $binary): bool
    {
        return $this->which($binary) !== null;
    }
}

function quietLogger(): \HaS3Sleep\Logger
{
    return new \HaS3Sleep\Logger(testScratchDir('logger') . '/test.log');
}

function resetSysfs(): void
{
    $net = Paths::sysfs() . '/class/net';
    if (is_dir($net)) {
        removeTree($net);
    }

    \HaS3Sleep\Fs::ensureDir($net);
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        \HaS3Sleep\Fs::remove($path);

        return;
    }

    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $child = $path . '/' . $entry;

        if (is_dir($child) && !is_link($child)) {
            removeTree($child);
        } else {
            \HaS3Sleep\Fs::remove($child);
        }
    }

    @rmdir($path);
}

/**
 * Create one fake /sys/class/net entry.
 *
 * A null value creates a directory; a string creates a file.
 *
 * @param array<string, string|null> $files relative path => contents
 */
function fixtureNic(string $name, array $files = []): void
{
    $base = Paths::sysfs() . '/class/net/' . $name;
    \HaS3Sleep\Fs::ensureDir($base);

    foreach ($files as $relative => $contents) {
        $path = $base . '/' . $relative;

        if ($contents === null) {
            \HaS3Sleep\Fs::ensureDir($path);
            continue;
        }

        \HaS3Sleep\Fs::ensureDir(dirname($path));
        \HaS3Sleep\Fs::atomicWrite($path, $contents);
    }
}

function fixturePhysicalNic(string $name, string $mac = 'aa:bb:cc:dd:ee:01', array $extra = []): void
{
    fixtureNic($name, array_replace([
        'address' => $mac . "\n",
        'type' => "1\n",
        'operstate' => "up\n",
        'device/driver' => '',
    ], $extra));
}

function ethtoolSettings(string $wakeSupported = 'pumbg', string $wakeCurrent = 'd'): string
{
    return "Settings for eth0:\n"
        . "\tSupported ports: [ TP ]\n"
        . "\tSupported link modes:   10baseT/Half 10baseT/Full\n"
        . "\tWake-on: " . $wakeCurrent . "\n"
        . "\tSupports Wake-on: " . $wakeSupported . "\n"
        . "\tLink detected: yes\n";
}
