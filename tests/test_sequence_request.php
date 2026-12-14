<?php

declare(strict_types=1);

use HaS3Sleep\Config;
use HaS3Sleep\Fs;
use HaS3Sleep\Interfaces;
use HaS3Sleep\Lock;
use HaS3Sleep\Paths;
use HaS3Sleep\Power;
use HaS3Sleep\Prechecks;
use HaS3Sleep\Request;
use HaS3Sleep\Result;
use HaS3Sleep\Sequence;
use HaS3Sleep\State;
use HaS3Sleep\Storage;
use HaS3Sleep\Workloads;

class SequenceFakePrechecks extends Prechecks
{
    /** @var list<string> */
    public array $calls = [];

    /** @var array{ok: bool, reason: string, checks: list<array<string, string>>} */
    public array $response = ['ok' => true, 'reason' => '', 'checks' => []];

    public function __construct()
    {
    }

    public function run(bool $force = false): array
    {
        $this->calls[] = 'prechecks';

        return $this->response;
    }

    public function arrayState(): string
    {
        return 'STARTED';
    }
}

class SequenceFakeStorage extends Storage
{
    /** @var list<string> */
    public array $calls = [];

    /** @var array<string, mixed> */
    public array $response = [
        'ok' => true,
        'skipped' => false,
        'devices' => ['sdb'],
        'forced' => [],
        'waited_s' => 0,
        'errors' => [],
    ];

    public function __construct()
    {
    }

    public function prepare(Config $config, bool $dryRun = false): array
    {
        $this->calls[] = 'storage';

        return $this->response;
    }
}

class SequenceFakeInterfaces extends Interfaces
{
    /** @var list<string> */
    public array $calls = [];

    /** @var list<string> */
    public array $selectedNames = ['eth0'];

    /** @var list<array<string, mixed>> */
    public array $applyResults = [
        ['name' => 'eth0', 'ok' => true, 'current' => 'g', 'error' => ''],
    ];

    /** @var array<string, string> */
    public array $macMap = ['eth0' => 'aa:bb:cc:dd:ee:01'];

    public function __construct()
    {
    }

    public function selected(Config $config): array
    {
        return $this->selectedNames;
    }

    public function applyWol(array $names, bool $dryRun = false): array
    {
        $this->calls[] = 'interfaces';

        return $this->applyResults;
    }

    public function macs(array $names): array
    {
        return $this->macMap;
    }
}

class SequenceFakeWorkloads extends Workloads
{
    /** @var list<string> */
    public array $calls = [];

    /** @var array<string, mixed> */
    public array $recordResponse = ['request_id' => '', 'vms' => [], 'docker' => []];

    /** @var array<string, mixed> */
    public array $stopResponse = ['ok' => true, 'failures' => [], 'stopped' => 0];

    /** @var array<string, mixed> */
    public array $restoreResponse = ['ok' => true, 'failures' => [], 'restored' => 0];

    public bool $recoverable = false;

    public function __construct()
    {
    }

    public function record(Config $config, string $requestId): array
    {
        $this->calls[] = 'record';

        return $this->recordResponse;
    }

    public function stopAll(Config $config, bool $dryRun = false): array
    {
        $this->calls[] = 'stop';

        return $this->stopResponse;
    }

    public function restoreAll(Config $config, bool $dryRun = false): array
    {
        $this->calls[] = 'restore';

        return $this->restoreResponse;
    }

    public function clear(): void
    {
        $this->calls[] = 'clear';
    }

    public function exists(): bool
    {
        return $this->recoverable;
    }

    public function hasStopped(): bool
    {
        return $this->recoverable;
    }
}

class SequenceFakePower extends Power
{
    /** @var list<bool> */
    public array $calls = [];

    /** @var array<string, mixed> */
    public array $response = [
        'ok' => true,
        'dry_run' => false,
        'woke_at' => '2026-12-14T10:00:00Z',
        'duration_s' => 120,
        'error' => '',
    ];

    public function __construct()
    {
    }

    public function suspend(bool $dryRun = false): array
    {
        $this->calls[] = $dryRun;

        return $this->response;
    }
}

/**
 * @return array{0: Sequence, 1: SequenceFakePrechecks, 2: SequenceFakeStorage, 3: SequenceFakeInterfaces, 4: SequenceFakeWorkloads, 5: SequenceFakePower, 6: State, 7: Lock, 8: stdClass}
 */
function sequenceFixture(array $config = []): array
{
    resetRuntimeFiles();

    $prechecks = new SequenceFakePrechecks();
    $storage = new SequenceFakeStorage();
    $interfaces = new SequenceFakeInterfaces();
    $workloads = new SequenceFakeWorkloads();
    $power = new SequenceFakePower();
    $state = new State();
    $lock = new Lock(null, static fn (int $pid): bool => $pid === 4242 || $pid === getmypid());
    $sleeper = new stdClass();
    $sleeper->seconds = [];

    $sequence = new Sequence(
        new Config(array_replace(['SLEEP_DELAY' => '0'], $config)),
        $state,
        quietLogger(),
        $lock,
        $prechecks,
        $storage,
        $interfaces,
        $workloads,
        $power,
        static function (int $seconds) use ($sleeper): void {
            $sleeper->seconds[] = $seconds;
        }
    );

    return [$sequence, $prechecks, $storage, $interfaces, $workloads, $power, $state, $lock, $sleeper];
}

test('sequence: happy path runs every stage in order and releases the lock', function (): void {
    [$sequence, $prechecks, $storage, $interfaces, $workloads, $power, $state, $lock] = sequenceFixture();

    $result = $sequence->run('req-1', 'mqtt');

    assertTrue($result['ok']);
    assertSame('idle', $result['stage']);
    assertSame(['prechecks'], $prechecks->calls);
    assertSame(['record', 'stop', 'restore', 'clear'], $workloads->calls);
    assertSame(['storage'], $storage->calls);
    assertSame(['interfaces', 'interfaces'], $interfaces->calls, 'WoL is armed before and after suspend');
    assertSame([false], $power->calls);

    $read = $state->read();
    assertSame('idle', $read['stage']);
    assertSame(false, $read['pending']);
    assertSame('2026-12-14T10:00:00Z', $read['last_wake']);
    assertSame(120, $read['sleep_duration_s']);
    assertSame(true, $read['wol_ready']);
    assertSame('aa:bb:cc:dd:ee:01', $read['interfaces'][0]['mac']);
    assertSame('req-1', $read['request_id']);
    assertSame('mqtt', $read['last_source']);
    assertSame('STARTED', $read['array_state']);
    assertFalse(is_file(Paths::lockFile()));
});

test('sequence: a handed-off lock is claimed by the child instead of rejected', function (): void {
    [$sequence, , , , , , $state, $lock] = sequenceFixture();
    $lock->acquire('req-handoff', 'mqtt');

    $result = $sequence->run('req-handoff', 'mqtt');

    assertTrue($result['ok']);
    assertSame('idle', $state->read()['stage']);
    assertFalse(is_file(Paths::lockFile()));
});

test('sequence: a different live request is still reported as busy', function (): void {
    [$sequence, , , , $workloads, $power, , $lock] = sequenceFixture();
    $lock->acquire('another-request', 'http');

    $result = $sequence->run('my-request', 'mqtt');

    assertFalse($result['ok']);
    assertSame('busy', $result['stage']);
    assertSame([], $workloads->calls);
    assertSame([], $power->calls);
});

test('sequence: pre-check refusal never touches workloads', function (): void {
    [$sequence, $prechecks, , , $workloads, $power, $state, $lock] = sequenceFixture();
    $prechecks->response = ['ok' => false, 'reason' => 'Parity check is running', 'checks' => []];

    $result = $sequence->run('req-2', 'http');

    assertFalse($result['ok']);
    assertContains('Parity', $result['reason']);
    assertSame([], $workloads->calls);
    assertSame([], $power->calls);
    assertSame('refused', $state->read()['stage']);
    assertSame('Parity check is running', $state->read()['last_refusal_reason']);
    assertFalse(is_file(Paths::lockFile()));
});

test('sequence: a failed WoL requirement rolls back the stopped workloads', function (): void {
    [$sequence, , , $interfaces, $workloads, $power, $state] = sequenceFixture();
    $interfaces->applyResults = [['name' => 'eth0', 'ok' => false, 'current' => 'd', 'error' => 'driver refused']];

    $result = $sequence->run('req-3', 'mqtt');

    assertFalse($result['ok']);
    assertContains('Wake-on-LAN', $result['reason']);
    assertSame(['record', 'stop', 'restore', 'clear'], $workloads->calls);
    assertSame([], $power->calls, 'suspend never happens without WoL');
    assertSame('refused', $state->read()['stage']);
});

test('sequence: WoL may be optional', function (): void {
    [$sequence, , , $interfaces, , $power] = sequenceFixture(['WOL_REQUIRE' => 'no']);
    $interfaces->applyResults = [['name' => 'eth0', 'ok' => false, 'current' => 'd', 'error' => 'driver refused']];

    $result = $sequence->run('req-4', 'mqtt');

    assertTrue($result['ok']);
    assertSame(1, count($power->calls));
});

test('sequence: a workload stop failure aborts and rolls back', function (): void {
    [$sequence, , , , $workloads, $power, $state] = sequenceFixture();
    $workloads->stopResponse = [
        'ok' => false,
        'failures' => [['kind' => 'vm', 'name' => 'win11', 'error' => 'guest refused']],
        'stopped' => 0,
    ];

    $result = $sequence->run('req-5', 'mqtt');

    assertFalse($result['ok']);
    assertContains('win11', $result['reason']);
    assertSame(['record', 'stop', 'restore', 'clear'], $workloads->calls);
    assertSame([], $power->calls);
    assertSame('refused', $state->read()['stage']);
});

test('sequence: a suspend failure rolls back and records the refusal', function (): void {
    [$sequence, , , , $workloads, $power, $state] = sequenceFixture();
    $power->response = ['ok' => false, 'dry_run' => false, 'woke_at' => '', 'duration_s' => 0, 'error' => 'kernel refused'];

    $result = $sequence->run('req-6', 'mqtt');

    assertFalse($result['ok']);
    assertContains('kernel refused', $result['reason']);
    assertSame(['record', 'stop', 'restore', 'clear'], $workloads->calls);
    assertSame('refused', $state->read()['stage']);
});

test('sequence: dry run passes the flag through and still restores', function (): void {
    [$sequence, , , , $workloads, $power, $state] = sequenceFixture();
    $power->response['dry_run'] = true;
    $power->response['duration_s'] = 0;

    $result = $sequence->run('req-7', 'ui', false, true);

    assertTrue($result['ok']);
    assertSame(true, $result['dry_run']);
    assertSame([true], $power->calls);
    assertSame(['record', 'stop', 'restore', 'clear'], $workloads->calls);
    assertSame(0, $state->read()['sleep_duration_s']);
});

test('sequence: the test cycle stops and restores without pre-checks or suspend', function (): void {
    [$sequence, $prechecks, $storage, $interfaces, $workloads, $power, $state] = sequenceFixture();

    $result = $sequence->run('req-8', 'ui', false, false, true);

    assertTrue($result['ok']);
    assertSame(true, $result['skipped_suspend']);
    assertSame([], $prechecks->calls);
    assertSame([], $storage->calls);
    assertSame([], $interfaces->calls);
    assertSame([], $power->calls);
    assertSame(['record', 'stop', 'restore', 'clear'], $workloads->calls);
    assertSame('idle', $state->read()['stage']);
});

test('sequence: restore failures are published and the record is kept', function (): void {
    [$sequence, , , , $workloads, , $state] = sequenceFixture();
    $workloads->restoreResponse = [
        'ok' => false,
        'failures' => [['kind' => 'docker', 'name' => 'plex', 'error' => 'port conflict']],
        'restored' => 1,
    ];

    $result = $sequence->run('req-9', 'mqtt');

    assertTrue($result['ok'], 'the host slept; restore failures are reported separately');
    assertSame(1, count($result['restore_failures']));
    assertFalse(in_array('clear', $workloads->calls, true), 'the record is kept for a retry');
    assertSame('port conflict', $state->read()['restore_failures'][0]['error']);
});

test('sequence: recover restores leftovers from an interrupted run', function (): void {
    [$sequence, , , , $workloads, , $state, $lock] = sequenceFixture();
    $workloads->recoverable = true;
    $workloads->restoreResponse = ['ok' => true, 'failures' => [], 'restored' => 2];

    Fs::writeJson(Paths::lockFile(), [
        'pid' => 999999,
        'request_id' => 'crashed',
        'source' => 'mqtt',
        'updated' => time() - 120,
    ]);

    $result = $sequence->recover();

    assertTrue($result['ok']);
    assertSame(2, $result['restored']);
    assertSame(['restore', 'clear'], $workloads->calls);
    assertFalse(is_file(Paths::lockFile()));
    assertSame('idle', $state->read()['stage']);
});

test('sequence: recover is a no-op when another sequence is alive', function (): void {
    [$sequence, , , , $workloads, , , $lock] = sequenceFixture();
    $workloads->recoverable = true;

    $lock->acquire('live', 'mqtt');
    // getmypid() is alive, so the lock is held by a running sequence.
    $result = $sequence->recover();

    assertTrue($result['skipped']);
    assertSame([], $workloads->calls);
});

test('request: submits a detached sequence and hands it the lock', function (): void {
    resetRuntimeFiles();
    $runner = new FakeRunner();
    $state = new State();
    $lock = new Lock(null, static fn (int $pid): bool => $pid === 4242);

    $request = new Request(new Config(), quietLogger(), $lock, $runner, $state, '/usr/local/emhttp/plugins/ha-s3-sleep/cli.php');
    $result = $request->submit('mqtt', true, true, true);

    assertTrue($result['ok']);
    assertSame(4242, $result['pid']);
    assertSame(4242, $lock->ownerPid());
    assertSame(true, $state->read()['pending']);

    assertSame(1, count($runner->calls));
    $argv = $runner->calls[0];
    assertSame(PHP_BINARY, $argv[0]);
    assertContains('cli.php', $argv[1]);
    assertTrue(in_array('sequence', $argv, true), 'the CLI sequence command is invoked');
    assertTrue(in_array('--force', $argv, true));
    assertTrue(in_array('--dry-run', $argv, true));
    assertTrue(in_array('--skip-suspend', $argv, true));

    $lock->release(true);
});

test('request: busy lock is rejected without spawning', function (): void {
    resetRuntimeFiles();
    $runner = new FakeRunner();
    $lock = new Lock(null, static fn (int $pid): bool => $pid > 0);
    $lock->acquire('existing', 'http');

    $request = new Request(new Config(), quietLogger(), $lock, $runner, new State(), '/cli.php');
    $result = $request->submit('mqtt');

    assertFalse($result['ok']);
    assertSame('busy', $result['reason']);
    assertSame([], $runner->calls);

    $lock->release(true);
});

test('request: a disabled service refuses immediately', function (): void {
    resetRuntimeFiles();
    $runner = new FakeRunner();
    $request = new Request(
        new Config(['SERVICE' => 'no']),
        quietLogger(),
        new Lock(),
        $runner,
        new State(),
        '/cli.php'
    );

    $result = $request->submit('mqtt');

    assertFalse($result['ok']);
    assertSame('service-disabled', $result['reason']);
    assertSame([], $runner->calls);
});

test('request: a spawn failure releases the lock and reports an error', function (): void {
    resetRuntimeFiles();
    $runner = new class extends FakeRunner {
        public function spawn(array $argv, string $logFile): int
        {
            $this->calls[] = $argv;

            return 0;
        }
    };
    $lock = new Lock(null, static fn (int $pid): bool => true);
    $state = new State();

    $request = new Request(new Config(), quietLogger(), $lock, $runner, $state, '/cli.php');
    $result = $request->submit('mqtt');

    assertFalse($result['ok']);
    assertSame('spawn-failed', $result['reason']);
    assertFalse(is_file(Paths::lockFile()));
    assertSame('error', $state->read()['stage']);
    assertSame(false, $state->read()['pending']);
});

test('request: cancel clears the lock and pending state', function (): void {
    resetRuntimeFiles();
    $lock = new Lock(null, static fn (int $pid): bool => true);
    $state = new State();
    $request = new Request(new Config(), quietLogger(), $lock, new FakeRunner(), $state, '/cli.php');

    $lock->acquire('req', 'mqtt');
    $request->cancel();

    assertFalse(is_file(Paths::lockFile()));
    assertSame(false, $state->read()['pending']);
    assertSame('idle', $state->read()['stage']);
});
