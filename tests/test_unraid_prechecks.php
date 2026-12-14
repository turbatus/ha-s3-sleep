<?php

declare(strict_types=1);

use HaS3Sleep\Config;
use HaS3Sleep\Logger;
use HaS3Sleep\Paths;
use HaS3Sleep\Prechecks;
use HaS3Sleep\Result;
use HaS3Sleep\Unraid;

class FakeUnraid extends Unraid
{
    /** @var array{busy: bool, action: string, source: string, detail: string} */
    public array $parity = ['busy' => false, 'action' => '', 'source' => 'fake', 'detail' => 'idle'];

    public bool $mover = false;

    public float $rate = 0.0;

    public int $diskSamples = 0;

    public function parityStatus(): array
    {
        return $this->parity;
    }

    public function moverRunning(): bool
    {
        return $this->mover;
    }

    public function diskWriteKbps(int $sampleSeconds, ?callable $sleep = null): float
    {
        $this->diskSamples++;

        if ($sleep !== null) {
            $sleep($sampleSeconds);
        }

        return $this->rate;
    }
}

function fakeUnraid(): FakeUnraid
{
    return new FakeUnraid(new FakeRunner(), quietLogger(), Paths::procfs(), Paths::emhttp());
}

test('unraid: parses mdstat idle and busy states', function (): void {
    $idle = "Personalities : [raid1]\nmd1 : active raid1 sdb1[1] sda1[0]\n      100 blocks super 1.2 [2/2] [UU]\n\nunused devices: <none>\n";
    $busy = "md1 : active raid1 sdb1[1] sda1[0]\n      [====>................]  resync = 22.5% (225/1000) finish=10min speed=100K/sec\n";

    $status = Unraid::parseMdstat($idle);
    assertFalse($status['busy']);
    assertSame('idle', $status['detail']);

    $status = Unraid::parseMdstat($busy);
    assertTrue($status['busy']);
    assertSame('resync', $status['action']);
    assertContains('22.5%', $status['detail']);
});

test('unraid: parses mdcmd status', function (): void {
    $idle = "mdState=STARTED\nmdResync=0\nmdResyncAction=\n";
    $busy = "mdState=STARTED\nmdResync=100\nmdResyncAction=check P\nmdResyncPos=25\nmdResyncSize=100\n";

    $status = Unraid::parseMdcmdStatus($idle);
    assertFalse($status['busy']);
    assertSame('', $status['action']);

    $status = Unraid::parseMdcmdStatus($busy);
    assertTrue($status['busy']);
    assertSame('check P', $status['action']);
    assertContains('25.0%', $status['detail']);
});

test('unraid: reads array state from var.ini', function (): void {
    \HaS3Sleep\Fs::ensureDir(Paths::emhttp());
    \HaS3Sleep\Fs::atomicWrite(Paths::emhttp() . '/var.ini', "mdState=\"STARTED\"\nfsState=\"Started\"\n");

    $unraid = new Unraid(new FakeRunner(), quietLogger());
    assertSame('STARTED', $unraid->arrayState());
    assertTrue($unraid->arrayStarted());
});

test('unraid: parityStatus prefers mdcmd and falls back to mdstat', function (): void {
    $runner = FakeRunner::withResponses(['mdcmd status' => "mdState=STARTED\nmdResync=0\nmdResyncAction=\n"]);
    $unraid = new Unraid($runner, quietLogger());

    $status = $unraid->parityStatus();
    assertSame('mdcmd', $status['source']);
    assertFalse($status['busy']);

    \HaS3Sleep\Fs::ensureDir(Paths::procfs());
    \HaS3Sleep\Fs::atomicWrite(Paths::procfs() . '/mdstat', "md1 : active raid1 sda1[0]\n  [==>...] recovery = 10.0%\n");

    $runner = (new FakeRunner())->withWhich(['mdcmd' => null]);
    $unraid = new Unraid($runner, quietLogger());

    $status = $unraid->parityStatus();
    assertSame('mdstat', $status['source']);
    assertTrue($status['busy']);
    assertSame('recovery', $status['action']);
});

test('unraid: detects the mover in the process table', function (): void {
    \HaS3Sleep\Fs::ensureDir(Paths::procfs() . '/123');
    \HaS3Sleep\Fs::atomicWrite(Paths::procfs() . '/123/cmdline', "/usr/local/sbin/mover\0start\0");
    \HaS3Sleep\Fs::atomicWrite(Paths::procfs() . '/123/comm', "mover\n");

    $unraid = new Unraid(new FakeRunner(), quietLogger());
    assertTrue($unraid->moverRunning());

    \HaS3Sleep\Fs::atomicWrite(Paths::procfs() . '/123/cmdline', "/usr/bin/php\0cli.php\0mover\0");
    \HaS3Sleep\Fs::atomicWrite(Paths::procfs() . '/123/comm', "php\n");
    assertFalse($unraid->moverRunning(), 'an argument name alone is not the mover');
});

test('unraid: diskstats parser ignores partitions, dm and loop devices', function (): void {
    $diskstats = implode("\n", [
        '   8       0 sda 100 0 200 10 50 0 400 20 0 0 0 0',
        '   8       1 sda1 50 0 100 5 20 0 100 10 0 0 0 0',
        ' 259       0 nvme0n1 100 0 200 10 50 0 800 20 0 0 0 0',
        ' 259       1 nvme0n1p1 50 0 100 5 20 0 100 10 0 0 0 0',
        '   7       0 loop0 1 0 1 0 1 0 1 0 0 0 0 0',
        ' 253       0 dm-0 1 0 1 0 1 0 1 0 0 0 0 0',
        '   9       0 md0 1 0 1 0 1 0 1 0 0 0 0 0',
        '   8      16 sdb 10 0 20 1 5 0 800 2 0 0 0 0',
    ]);

    $devices = Unraid::parseDiskstats($diskstats);

    assertSame(['sda' => 400, 'nvme0n1' => 800, 'sdb' => 800], $devices);
});

test('unraid: diskWriteKbps measures sectors written over the sample window', function (): void {
    \HaS3Sleep\Fs::ensureDir(Paths::procfs());
    $path = Paths::procfs() . '/diskstats';
    \HaS3Sleep\Fs::atomicWrite($path, "   8 0 sda 1 0 1 0 1 0 1000 0 0 0 0\n");
    $unraid = new Unraid(new FakeRunner(), quietLogger());

    $rate = $unraid->diskWriteKbps(5, static function () use ($path): void {
        \HaS3Sleep\Fs::atomicWrite($path, "   8 0 sda 1 0 1 0 1 0 3048 0 0 0 0\n");
    });

    // 2048 sectors * 512 bytes = 1 MiB over 5 seconds.
    assertSame(204.8, $rate);
});

test('prechecks: clear host passes', function (): void {
    $unraid = fakeUnraid();
    $prechecks = new Prechecks(new Config(), $unraid, quietLogger(), static fn (): null => null);

    $result = $prechecks->run();

    assertTrue($result['ok']);
    assertSame('', $result['reason']);
    assertSame(['parity', 'mover', 'disk'], array_column($result['checks'], 'name'));
});

test('prechecks: parity refuses by default and reports a reason', function (): void {
    $unraid = fakeUnraid();
    $unraid->parity = ['busy' => true, 'action' => 'check', 'source' => 'fake', 'detail' => 'check 10%'];
    $prechecks = new Prechecks(new Config(), $unraid, quietLogger(), static fn (): null => null);

    $result = $prechecks->run();

    assertFalse($result['ok']);
    assertContains('Parity', $result['reason']);
    assertSame('refused', $result['checks'][0]['status']);
});

test('prechecks: parity can be forced only with the override enabled', function (): void {
    $unraid = fakeUnraid();
    $unraid->parity = ['busy' => true, 'action' => 'check', 'source' => 'fake', 'detail' => 'check 10%'];

    $config = new Config(['PRECHECK_PARITY_FORCE' => 'yes']);
    $result = (new Prechecks($config, $unraid, quietLogger(), static fn (): null => null))->run(true);
    assertTrue($result['ok']);
    assertSame('forced', $result['checks'][0]['status']);

    $config = new Config(['PRECHECK_PARITY_FORCE' => 'no']);
    $result = (new Prechecks($config, $unraid, quietLogger(), static fn (): null => null))->run(true);
    assertFalse($result['ok']);
});

test('prechecks: mover wait clears when the mover finishes', function (): void {
    $unraid = fakeUnraid();
    $unraid->mover = true;

    $config = new Config([
        'PRECHECK_MOVER_MODE' => 'wait',
        'PRECHECK_WAIT_MAX_S' => '60',
    ]);

    $sleeper = static function () use ($unraid): void {
        $unraid->mover = false;
    };

    $result = (new Prechecks($config, $unraid, quietLogger(), $sleeper))->run();

    assertTrue($result['ok']);
    assertSame('ok', $result['checks'][1]['status']);
    assertContains('cleared', $result['checks'][1]['detail']);
});

test('prechecks: disabled checks are skipped', function (): void {
    $unraid = fakeUnraid();
    $unraid->mover = true;
    $unraid->parity = ['busy' => true, 'action' => 'check', 'source' => 'fake', 'detail' => 'check'];

    $config = new Config([
        'PRECHECK_PARITY' => 'no',
        'PRECHECK_MOVER' => 'no',
        'PRECHECK_DISK' => 'no',
    ]);

    $result = (new Prechecks($config, $unraid, quietLogger(), static fn (): null => null))->run();

    assertTrue($result['ok']);
    assertSame(['skipped', 'skipped', 'skipped'], array_column($result['checks'], 'status'));
});

test('prechecks: heavy disk writes refuse or force', function (): void {
    $unraid = fakeUnraid();
    $unraid->rate = 50000.0;

    $config = new Config(['PRECHECK_DISK_KBPS' => '1024', 'PRECHECK_DISK_MODE' => 'refuse']);
    $result = (new Prechecks($config, $unraid, quietLogger(), static fn (): null => null))->run();
    assertFalse($result['ok']);
    assertContains('Disk', $result['reason']);

    $config = new Config([
        'PRECHECK_DISK_KBPS' => '1024',
        'PRECHECK_DISK_MODE' => 'refuse',
        'PRECHECK_DISK_FORCE' => 'yes',
    ]);
    $result = (new Prechecks($config, $unraid, quietLogger(), static fn (): null => null))->run(true);
    assertTrue($result['ok']);
    assertSame('forced', $result['checks'][2]['status']);
});

test('prechecks: a wait with no budget times out immediately', function (): void {
    $unraid = fakeUnraid();
    $unraid->parity = ['busy' => true, 'action' => 'check', 'source' => 'fake', 'detail' => 'check'];

    $config = new Config(['PRECHECK_PARITY_MODE' => 'wait', 'PRECHECK_WAIT_MAX_S' => '0']);
    $result = (new Prechecks($config, $unraid, quietLogger(), static fn (): null => null))->run();

    assertFalse($result['ok']);
    assertSame('timeout', $result['checks'][0]['status']);
});
