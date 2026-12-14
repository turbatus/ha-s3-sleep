<?php

declare(strict_types=1);

use HaS3Sleep\Config;
use HaS3Sleep\Fs;
use HaS3Sleep\Logger;
use HaS3Sleep\Paths;
use HaS3Sleep\Power;
use HaS3Sleep\Result;
use HaS3Sleep\Storage;
use HaS3Sleep\Unraid;

class StorageFakeUnraid extends Unraid
{
    /** @var list<array<string, string>> */
    public array $disks = [];

    public function __construct()
    {
    }

    public function disks(): array
    {
        return $this->disks;
    }
}

function powerFixture(string $states = 'freeze mem disk', string $memSleep = "s2idle [deep]\n"): array
{
    $dir = testScratchDir('power');
    $state = $dir . '/state';
    $mem = $dir . '/mem_sleep';
    Fs::atomicWrite($state, $states . "\n");
    Fs::atomicWrite($mem, $memSleep);

    return [new Power(quietLogger(), $state, $mem), $state];
}

test('power: detects the mem sleep state and selected mode', function (): void {
    [$power] = powerFixture("freeze mem disk\n", "s2idle [deep]\n");

    assertTrue($power->memSupported());
    assertSame('freeze mem disk', $power->availableStates());
    assertSame('deep', $power->memSleepMode());

    [$power] = powerFixture("freeze disk\n", "s2idle\n");
    assertFalse($power->memSupported());
    assertSame('', $power->memSleepMode());
});

test('power: dry run does not touch /sys/power/state', function (): void {
    [$power, $state] = powerFixture();

    $result = $power->suspend(true);

    assertTrue($result['ok']);
    assertSame(true, $result['dry_run']);
    assertSame(0, $result['duration_s']);
    assertContains('freeze mem disk', (string) file_get_contents($state));
});

test('power: suspend writes mem and reports the wake timestamp', function (): void {
    [$power, $state] = powerFixture();

    $result = $power->suspend(false);

    assertTrue($result['ok']);
    assertSame(false, $result['dry_run']);
    assertSame('mem', file_get_contents($state));
    assertNotSame('', $result['woke_at']);
    assertTrue($result['duration_s'] >= 0);
});

test('power: refuses when mem is unsupported or the file cannot be opened', function (): void {
    [$power] = powerFixture("freeze disk\n");
    $result = $power->suspend(false);
    assertFalse($result['ok']);
    assertContains('mem', $result['error']);

    $dir = testScratchDir('power-dir');
    $power = new Power(quietLogger(), $dir, $dir . '/missing');
    $result = $power->suspend(false);
    assertFalse($result['ok']);
});

test('storage: filters array devices from disks.ini', function (): void {
    $unraid = new StorageFakeUnraid();
    $unraid->disks = [
        ['name' => 'disk1', 'device' => 'sdb'],
        ['name' => 'disk2', 'device' => 'sdc'],
        ['name' => 'cache', 'device' => 'nvme0n1'],
        ['name' => 'flash', 'device' => 'sda'],
        ['name' => 'dev1', 'device' => 'md1p1'],
        ['name' => 'loop', 'device' => 'loop0'],
        ['name' => 'dup', 'device' => 'sdb'],
        ['name' => 'bad', 'device' => 'sdb;reboot'],
        ['name' => 'empty', 'device' => ''],
    ];

    $storage = new Storage(new FakeRunner(), $unraid, quietLogger(), static fn (): null => null);

    assertSame(['sdb', 'sdc', 'nvme0n1', 'sda'], $storage->devices());
});

test('storage: wait mode sleeps and never forces a spindown', function (): void {
    $unraid = new StorageFakeUnraid();
    $unraid->disks = [['name' => 'disk1', 'device' => 'sdb']];

    $runner = new FakeRunner();
    $sleeps = [];
    $storage = new Storage($runner, $unraid, quietLogger(), static function (int $seconds) use (&$sleeps): void {
        $sleeps[] = $seconds;
    });

    $result = $storage->prepare(new Config(['SPINDOWN_WAIT_S' => '12']));

    assertTrue($result['ok']);
    assertSame(array_fill(0, 12, 1), $sleeps);
    assertSame([], $runner->calls);
    assertSame(['sdb'], $result['devices']);
});

test('storage: force mode runs hdparm -y per device and reports failures', function (): void {
    $unraid = new StorageFakeUnraid();
    $unraid->disks = [
        ['name' => 'disk1', 'device' => 'sdb'],
        ['name' => 'disk2', 'device' => 'sdc'],
    ];

    $runner = FakeRunner::withResponses([
        'hdparm -y /dev/sdb' => new Result(0),
        'hdparm -y /dev/sdc' => new Result(1, '', 'bad bridge'),
    ]);

    $storage = new Storage($runner, $unraid, quietLogger(), static fn (): null => null);
    $result = $storage->prepare(new Config(['SPINDOWN_FORCE' => 'yes']));

    assertSame(['sdb'], $result['forced']);
    assertSame(1, count($result['errors']));
    assertContains('bad bridge', $result['errors'][0]);
    assertSame(2, count($runner->calls));
});

test('storage: dry run never invokes hdparm or sleeps', function (): void {
    $unraid = new StorageFakeUnraid();
    $unraid->disks = [['name' => 'disk1', 'device' => 'sdb']];

    $runner = new FakeRunner();
    $sleeps = [];
    $storage = new Storage($runner, $unraid, quietLogger(), static function (int $seconds) use (&$sleeps): void {
        $sleeps[] = $seconds;
    });

    $result = $storage->prepare(new Config(['SPINDOWN_FORCE' => 'yes']), true);

    assertTrue($result['ok']);
    assertSame([], $runner->calls);
    assertSame([], $sleeps);
});

test('storage: a disabled check is skipped', function (): void {
    $unraid = new StorageFakeUnraid();
    $unraid->disks = [['name' => 'disk1', 'device' => 'sdb']];

    $result = (new Storage(new FakeRunner(), $unraid, quietLogger(), static fn (): null => null))
        ->prepare(new Config(['SPINDOWN_ENABLED' => 'no']));

    assertTrue($result['ok']);
    assertTrue($result['skipped']);
    assertSame([], $result['devices']);
});

test('storage: the stop flag cancels a disk settle wait', function (): void {
    resetRuntimeFiles();
    $unraid = new StorageFakeUnraid();
    $unraid->disks = [['name' => 'disk1', 'device' => 'sdb']];

    $sleeps = [];
    $storage = new Storage(
        new FakeRunner(),
        $unraid,
        quietLogger(),
        static function (int $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
            Fs::atomicWrite(Paths::stopFlag(), '1');
        }
    );

    $result = $storage->prepare(new Config(['SPINDOWN_WAIT_S' => '30']));

    assertFalse($result['ok']);
    assertSame([1], $sleeps);
    assertContains('cancelled', $result['errors'][0]);

    resetRuntimeFiles();
});
