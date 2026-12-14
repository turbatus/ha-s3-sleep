<?php

declare(strict_types=1);

use HaS3Sleep\Config;
use HaS3Sleep\Docker;
use HaS3Sleep\Fs;
use HaS3Sleep\Paths;
use HaS3Sleep\Vms;
use HaS3Sleep\Workloads;

class WorkloadFakeVms extends Vms
{
    /** @var list<array<string, mixed>> */
    public array $listed = [];

    public string $listError = '';

    /** @var list<array<string, mixed>> */
    public array $calls = [];

    /** @var array<string, string> */
    public array $stopFailures = [];

    /** @var array<string, string> */
    public array $restoreFailures = [];

    public function __construct()
    {
    }

    public function list(): array
    {
        if ($this->listError !== '') {
            return ['ok' => false, 'error' => $this->listError, 'vms' => []];
        }

        return ['ok' => true, 'error' => '', 'vms' => $this->listed];
    }

    public function stop(array $vm, string $mode, int $timeout, bool $forceOff, bool $dryRun = false): array
    {
        $name = (string) $vm['name'];
        $this->calls[] = ['stop', $name, $mode, $dryRun];

        if (isset($this->stopFailures[$name])) {
            return ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => $mode, 'error' => $this->stopFailures[$name]];
        }

        return ['name' => $name, 'ok' => true, 'skipped' => false, 'action' => $mode, 'error' => ''];
    }

    public function restore(array $vm, string $mode, bool $dryRun = false): array
    {
        $name = (string) $vm['name'];
        $this->calls[] = ['restore', $name, $mode, $dryRun];

        if (isset($this->restoreFailures[$name])) {
            return ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => $mode, 'error' => $this->restoreFailures[$name]];
        }

        return ['name' => $name, 'ok' => true, 'skipped' => false, 'action' => $mode, 'error' => ''];
    }
}

class WorkloadFakeDocker extends Docker
{
    /** @var list<array<string, mixed>> */
    public array $listed = [];

    public string $listError = '';

    /** @var list<string> */
    public array $order = [];

    /** @var list<array<string, mixed>> */
    public array $calls = [];

    /** @var array<string, string> */
    public array $stopFailures = [];

    /** @var array<string, string> */
    public array $restoreFailures = [];

    public function __construct()
    {
    }

    public function list(): array
    {
        if ($this->listError !== '') {
            return ['ok' => false, 'error' => $this->listError, 'containers' => []];
        }

        return ['ok' => true, 'error' => '', 'containers' => $this->listed];
    }

    public function startOrder(): array
    {
        return $this->order;
    }

    public function stop(string $name, string $mode, int $timeout, bool $dryRun = false): array
    {
        $this->calls[] = ['stop', $name, $mode, $dryRun];

        if (isset($this->stopFailures[$name])) {
            return ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => $mode, 'error' => $this->stopFailures[$name]];
        }

        return ['name' => $name, 'ok' => true, 'skipped' => false, 'action' => $mode, 'error' => ''];
    }

    public function restore(string $name, string $mode, bool $dryRun = false): array
    {
        $this->calls[] = ['restore', $name, $mode, $dryRun];

        if (isset($this->restoreFailures[$name])) {
            return ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => $mode, 'error' => $this->restoreFailures[$name]];
        }

        return ['name' => $name, 'ok' => true, 'skipped' => false, 'action' => $mode, 'error' => ''];
    }
}

/**
 * @return array{0: WorkloadFakeVms, 1: WorkloadFakeDocker, 2: Workloads, 3: stdClass}
 */
function workloadFixture(): array
{
    resetRuntimeFiles();

    $vms = new WorkloadFakeVms();
    $vms->listed = [
        ['name' => 'win11', 'state' => 'running', 'running' => true, 'paused' => false, 'off' => false],
        ['name' => 'ubuntu', 'state' => 'running', 'running' => true, 'paused' => false, 'off' => false],
        ['name' => 'offvm', 'state' => 'shut off', 'running' => false, 'paused' => false, 'off' => true],
    ];

    $docker = new WorkloadFakeDocker();
    $docker->order = ['plex', 'arr', 'sonarr'];
    $docker->listed = [
        ['name' => 'plex', 'id' => '1', 'state' => 'running', 'running' => true, 'paused' => false],
        ['name' => 'arr', 'id' => '2', 'state' => 'running', 'running' => true, 'paused' => false],
        ['name' => 'sonarr', 'id' => '3', 'state' => 'running', 'running' => true, 'paused' => false],
        ['name' => 'old', 'id' => '4', 'state' => 'exited', 'running' => false, 'paused' => false],
    ];

    $sleeper = new stdClass();
    $sleeper->sleeps = [];

    $workloads = new Workloads(
        $vms,
        $docker,
        quietLogger(),
        Paths::workloadsFile(),
        static function (int $seconds) use ($sleeper): void {
            $sleeper->sleeps[] = $seconds;
        }
    );

    return [$vms, $docker, $workloads, $sleeper];
}

/**
 * @param list<array<string, mixed>> $calls
 * @return list<array<string, mixed>>
 */
function workloadCalls(array $calls, string $kind): array
{
    return array_values(array_filter($calls, static fn (array $call): bool => $call[0] === $kind));
}

test('workloads: record captures only running, selected and non-excluded items', function (): void {
    [$vms, $docker, $workloads] = workloadFixture();

    Fs::writeLines(Paths::vmExclude(), ['ubuntu']);
    Fs::writeLines(Paths::dockerExclude(), ['old']);

    $config = new Config(['VM_MODE' => 'pause', 'DOCKER_MODE' => 'stop']);
    $record = $workloads->record($config, 'req-1');

    assertSame('req-1', $record['request_id']);
    assertSame(['win11'], array_column($record['vms'], 'name'));
    assertSame(['plex', 'arr', 'sonarr'], array_column($record['docker'], 'name'));
    assertSame('pause', $record['vms'][0]['mode']);
    assertSame(false, $record['vms'][0]['stopped']);
    assertSame(0, $record['docker'][0]['order']);
    assertTrue($workloads->exists());
});

test('workloads: selected mode uses the include lists', function (): void {
    [$vms, $docker, $workloads] = workloadFixture();

    Fs::writeLines(Paths::vmInclude(), ['ubuntu']);
    Fs::writeLines(Paths::dockerInclude(), ['arr', 'sonarr']);

    $config = new Config([
        'VM_MODE' => 'shutdown',
        'VM_SELECTION' => 'selected',
        'DOCKER_MODE' => 'stop',
        'DOCKER_SELECTION' => 'selected',
    ]);

    $record = $workloads->record($config, 'req-2');

    assertSame(['ubuntu'], array_column($record['vms'], 'name'));
    assertSame(['arr', 'sonarr'], array_column($record['docker'], 'name'));
});

test('workloads: stopAll stops VMs first, then containers in reverse autostart order', function (): void {
    [$vms, $docker, $workloads] = workloadFixture();

    $config = new Config(['VM_MODE' => 'pause', 'DOCKER_MODE' => 'stop']);
    $workloads->record($config, 'req-3');

    $result = $workloads->stopAll($config);

    assertTrue($result['ok']);
    assertSame(5, $result['stopped']);
    assertSame(['stop', 'win11', 'pause', false], $vms->calls[0]);
    assertSame(['stop', 'ubuntu', 'pause', false], $vms->calls[1]);
    assertSame(
        [['stop', 'sonarr', 'stop', false], ['stop', 'arr', 'stop', false], ['stop', 'plex', 'stop', false]],
        $docker->calls
    );

    $record = $workloads->read();
    assertSame(true, $record['vms'][0]['stopped']);
    assertSame(true, $record['docker'][0]['stopped']);
    assertTrue($workloads->hasStopped());
});

test('workloads: docker-order.list overrides the default stop order', function (): void {
    [$vms, $docker, $workloads] = workloadFixture();
    Fs::writeLines(Paths::dockerOrder(), ['plex']);

    $config = new Config(['VM_MODE' => 'none', 'DOCKER_MODE' => 'stop']);
    $workloads->record($config, 'req-4');
    $workloads->stopAll($config);

    assertSame(['plex', 'sonarr', 'arr'], array_column($docker->calls, 1));
});

test('workloads: abort policy stops the sequence and returns the failure', function (): void {
    [$vms, $docker, $workloads] = workloadFixture();
    $vms->stopFailures['win11'] = 'guest refused to pause';

    $config = new Config(['VM_MODE' => 'pause', 'DOCKER_MODE' => 'stop']);
    $workloads->record($config, 'req-5');

    $result = $workloads->stopAll($config);

    assertFalse($result['ok']);
    assertSame(0, $result['stopped']);
    assertSame(1, count($result['failures']));
    assertSame([], $docker->calls, 'the sequence aborts before touching Docker');

    $record = $workloads->read();
    assertContains('guest refused', $record['vms'][0]['error']);
});

test('workloads: continue policy keeps going and reports failures without aborting', function (): void {
    [$vms, $docker, $workloads] = workloadFixture();
    $vms->stopFailures['win11'] = 'guest refused to pause';
    $docker->stopFailures['arr'] = 'container stuck';

    $config = new Config([
        'VM_MODE' => 'pause',
        'VM_FAILURE_POLICY' => 'continue',
        'DOCKER_MODE' => 'stop',
        'DOCKER_FAILURE_POLICY' => 'continue',
    ]);

    $workloads->record($config, 'req-6');
    $result = $workloads->stopAll($config);

    assertTrue($result['ok'], 'a continue policy allows the sequence to proceed');
    assertSame(2, count($result['failures']));
    assertSame(3, $result['stopped']);
    assertSame(
        ['sonarr', 'arr', 'plex'],
        array_column($docker->calls, 1)
    );
});

test('workloads: a listing failure honours the abort policy', function (): void {
    [$vms, $docker, $workloads] = workloadFixture();
    $vms->listError = 'virsh failed';

    $config = new Config(['VM_MODE' => 'pause', 'DOCKER_MODE' => 'stop']);
    $workloads->record($config, 'req-7');

    $result = $workloads->stopAll($config);

    assertFalse($result['ok']);
    assertSame([], $vms->calls);
    assertSame([], $docker->calls);
    assertSame('virsh failed', $workloads->read()['vms_error']);
});

test('workloads: restore only touches what the plugin stopped, in start order', function (): void {
    [$vms, $docker, $workloads, $sleeper] = workloadFixture();

    $config = new Config(['VM_MODE' => 'pause', 'DOCKER_MODE' => 'stop']);
    $workloads->record($config, 'req-8');
    $workloads->stopAll($config);

    $result = $workloads->restoreAll($config);

    assertTrue($result['ok']);
    assertSame(5, $result['restored']);
    assertSame(
        [['restore', 'plex', 'stop', false], ['restore', 'arr', 'stop', false], ['restore', 'sonarr', 'stop', false]],
        workloadCalls($docker->calls, 'restore')
    );
    assertSame(
        [['restore', 'win11', 'pause', false], ['restore', 'ubuntu', 'pause', false]],
        workloadCalls($vms->calls, 'restore')
    );
    assertSame([2, 2], $sleeper->sleeps);
    assertFalse($workloads->hasStopped());
});

test('workloads: restore failures are isolated and do not stop the rest', function (): void {
    [$vms, $docker, $workloads] = workloadFixture();
    $docker->restoreFailures['arr'] = 'port conflict';

    $config = new Config(['VM_MODE' => 'pause', 'DOCKER_MODE' => 'stop']);
    $workloads->record($config, 'req-9');
    $workloads->stopAll($config);

    $result = $workloads->restoreAll($config);

    assertFalse($result['ok']);
    assertSame(1, count($result['failures']));
    assertSame(4, $result['restored']);
    assertSame(['plex', 'arr', 'sonarr'], array_column(workloadCalls($docker->calls, 'restore'), 1));
    assertSame(
        [['restore', 'win11', 'pause', false], ['restore', 'ubuntu', 'pause', false]],
        workloadCalls($vms->calls, 'restore'),
        'VMs are still restored'
    );

    $record = $workloads->read();
    assertContains('port conflict', $record['docker'][1]['error']);
    assertSame(true, $record['docker'][1]['stopped'], 'a failed restore stays in the record');
});

test('workloads: restore can be disabled per feature', function (): void {
    [$vms, $docker, $workloads] = workloadFixture();

    $config = new Config(['VM_MODE' => 'pause', 'DOCKER_MODE' => 'stop']);
    $workloads->record($config, 'req-10');
    $workloads->stopAll($config);

    $config = new Config([
        'VM_MODE' => 'pause',
        'VM_RESTORE' => 'no',
        'DOCKER_MODE' => 'stop',
        'DOCKER_RESTORE' => 'no',
    ]);

    $result = $workloads->restoreAll($config);

    assertTrue($result['ok']);
    assertSame(0, $result['restored']);
    assertSame([], workloadCalls($vms->calls, 'restore'));
    assertSame([], workloadCalls($docker->calls, 'restore'));
    assertFalse($workloads->hasStopped());
});

test('workloads: a missing record is a no-op (fresh boot / no state file)', function (): void {
    [$vms, $docker, $workloads] = workloadFixture();

    assertFalse($workloads->exists());

    $result = $workloads->restoreAll(new Config(['VM_MODE' => 'pause', 'DOCKER_MODE' => 'stop']));

    assertTrue($result['ok']);
    assertSame(0, $result['restored']);
    assertSame([], $vms->calls);
    assertSame([], $docker->calls);
});

test('workloads: clear removes the record', function (): void {
    [$vms, $docker, $workloads] = workloadFixture();

    $config = new Config(['VM_MODE' => 'pause', 'DOCKER_MODE' => 'stop']);
    $workloads->record($config, 'req-11');
    assertTrue($workloads->exists());

    $workloads->clear();
    assertFalse($workloads->exists());
    assertSame([], $workloads->read()['vms']);
});
