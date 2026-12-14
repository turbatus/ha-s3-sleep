<?php

declare(strict_types=1);

use HaS3Sleep\Docker;
use HaS3Sleep\Logger;
use HaS3Sleep\Result;
use HaS3Sleep\Vms;

test('vms: lists domains and classifies their state', function (): void {
    $states = [
        'win11' => 'running',
        'ubuntu' => 'paused',
        'nas' => 'shut off',
        'bad;name' => 'running',
    ];

    $runner = new FakeRunner(function (array $argv) use ($states): Result {
        if ($argv === ['virsh', 'list', '--all', '--name']) {
            return new Result(0, "win11\nubuntu\nnas\nbad;name\n");
        }

        if ($argv[0] === 'virsh' && $argv[1] === 'domstate') {
            return new Result(0, ($states[$argv[2]] ?? '') . "\n");
        }

        return new Result(127, '', 'unexpected');
    });

    $list = (new Vms($runner, quietLogger()))->list();

    assertTrue($list['ok']);
    assertSame(['win11', 'ubuntu', 'nas'], array_column($list['vms'], 'name'));
    assertSame(true, $list['vms'][0]['running']);
    assertSame(true, $list['vms'][1]['paused']);
    assertSame(true, $list['vms'][2]['off']);
});

test('vms: pause suspends a running domain and skips paused or off ones', function (): void {
    $runner = FakeRunner::withResponses([
        'virsh domstate win11' => "running\n",
        'virsh suspend win11' => '',
        'virsh domstate paused' => "paused\n",
        'virsh domstate off' => "shut off\n",
    ]);

    $vms = new Vms($runner, quietLogger());

    $result = $vms->stop(['name' => 'win11'], 'pause', 90, true);
    assertTrue($result['ok']);
    assertSame('suspend', $result['action']);
    assertSame(true, in_array(['virsh', 'suspend', 'win11'], $runner->calls, true));

    $result = $vms->stop(['name' => 'paused'], 'pause', 90, true);
    assertTrue($result['ok']);
    assertTrue($result['skipped']);
    assertContains('already paused', $result['error']);

    $result = $vms->stop(['name' => 'off'], 'pause', 90, true);
    assertTrue($result['skipped']);
    assertContains('not running', $result['error']);

    $result = $vms->stop(['name' => 'win11'], 'none', 90, true);
    assertTrue($result['skipped']);
});

test('vms: shutdown waits for the guest to stop', function (): void {
    $checks = 0;
    $sleeps = 0;

    $runner = new FakeRunner(function (array $argv) use (&$checks): Result {
        if ($argv[1] === 'shutdown') {
            return new Result(0);
        }

        if ($argv[1] === 'domstate') {
            $checks++;

            return new Result(0, $checks >= 3 ? "shut off\n" : "in shutdown\n");
        }

        return new Result(127);
    });

    $vms = new Vms($runner, quietLogger(), function (int $seconds) use (&$sleeps): void {
        $sleeps += $seconds;
    });

    $result = $vms->stop(['name' => 'win11'], 'shutdown', 30, true);

    assertTrue($result['ok']);
    assertSame(2, $sleeps);
    assertSame(3, $checks);
});

test('vms: shutdown timeout refuses unless force off is allowed', function (): void {
    $runner = FakeRunner::withResponses([
        'virsh shutdown win11' => '',
        'virsh domstate win11' => "running\n",
        'virsh destroy win11' => '',
    ]);

    $vms = new Vms($runner, quietLogger(), static function (): void {
        usleep(20000);
    });

    $result = $vms->stop(['name' => 'win11'], 'shutdown', 1, false);
    assertFalse($result['ok']);
    assertContains('timed out', $result['error']);
    assertFalse(in_array(['virsh', 'destroy', 'win11'], $runner->calls, true));

    $result = $vms->stop(['name' => 'win11'], 'shutdown', 1, true);
    assertTrue($result['ok']);
    assertSame('destroy', $result['action']);
    assertTrue(in_array(['virsh', 'destroy', 'win11'], $runner->calls, true));
});

test('vms: hibernate saves the machine state', function (): void {
    $runner = FakeRunner::withResponses([
        'virsh domstate win11' => "running\n",
        'virsh managedsave win11' => '',
    ]);

    $result = (new Vms($runner, quietLogger()))->stop(['name' => 'win11'], 'hibernate', 90, false);

    assertTrue($result['ok']);
    assertSame('managedsave', $result['action']);
});

test('vms: restore resumes or starts depending on mode and state', function (): void {
    $runner = FakeRunner::withResponses([
        'virsh domstate paused' => "paused\n",
        'virsh resume paused' => '',
        'virsh domstate off' => "shut off\n",
        'virsh start off' => '',
        'virsh domstate running' => "running\n",
    ]);

    $vms = new Vms($runner, quietLogger());

    $result = $vms->restore(['name' => 'paused'], 'pause');
    assertTrue($result['ok']);
    assertSame('resume', $result['action']);

    $result = $vms->restore(['name' => 'off'], 'shutdown');
    assertTrue($result['ok']);
    assertSame('start', $result['action']);

    $result = $vms->restore(['name' => 'off'], 'hibernate');
    assertSame('start', $result['action']);

    $result = $vms->restore(['name' => 'running'], 'shutdown');
    assertTrue($result['skipped']);
});

test('vms: dry run never invokes virsh', function (): void {
    $runner = new FakeRunner();
    $vms = new Vms($runner, quietLogger());

    $result = $vms->stop(['name' => 'win11', 'state' => 'running'], 'shutdown', 90, true, true);
    assertTrue($result['ok']);
    assertSame('dry-run', $result['action']);

    $result = $vms->restore(['name' => 'win11'], 'shutdown', true);
    assertTrue($result['ok']);
    assertSame('dry-run', $result['action']);

    assertSame([], $runner->calls);
});

test('vms: rejects invalid names before running anything', function (): void {
    $runner = new FakeRunner();
    $vms = new Vms($runner, quietLogger());

    $result = $vms->stop(['name' => 'win11;reboot'], 'pause', 90, true);
    assertFalse($result['ok']);
    assertContains('invalid', $result['error']);
    assertSame([], $runner->calls);
});

test('docker: parses the json container list', function (): void {
    $lines = implode("\n", [
        json_encode(['Names' => 'plex', 'ID' => 'abc', 'State' => 'running', 'Status' => 'Up 2 hours']),
        json_encode(['Names' => 'arr', 'ID' => 'def', 'State' => 'restarting', 'Status' => 'Restarting (1) 5 seconds ago']),
        json_encode(['Names' => 'paused', 'ID' => 'ghi', 'State' => 'paused', 'Status' => 'Up 1 hour (Paused)']),
        json_encode(['Names' => 'old', 'ID' => 'jkl', 'State' => 'exited', 'Status' => 'Exited (0) 2 days ago']),
        json_encode(['Names' => 'bad;name', 'ID' => 'mno', 'State' => 'running', 'Status' => 'Up']),
    ]);

    $runner = FakeRunner::withResponses([
        'docker ps -a --format' => $lines,
    ]);

    $list = (new Docker($runner, quietLogger()))->list();

    assertTrue($list['ok']);
    assertSame(['plex', 'arr', 'paused', 'old'], array_column($list['containers'], 'name'));
    assertSame(true, $list['containers'][0]['running']);
    assertSame(true, $list['containers'][1]['running'], 'restarting containers count as running');
    assertSame(true, $list['containers'][2]['paused']);
    assertSame(false, $list['containers'][3]['running']);
});

test('docker: stop uses the configured timeout and verifies the result', function (): void {
    $running = true;

    $runner = new FakeRunner(function (array $argv) use (&$running): Result {
        if ($argv[1] === 'inspect') {
            return new Result(0, ($running ? 'true' : 'false') . '|false');
        }

        if ($argv[1] === 'stop') {
            $running = false;

            return new Result(0);
        }

        return new Result(127);
    });

    $docker = new Docker($runner, quietLogger());
    $result = $docker->stop('plex', 'stop', 30);

    assertTrue($result['ok']);
    assertSame('stop', $result['action']);
    assertTrue(in_array(['docker', 'stop', '-t', '30', 'plex'], $runner->calls, true));
});

test('docker: already paused or stopped containers are skipped', function (): void {
    $runner = new FakeRunner(function (array $argv): Result {
        if ($argv[1] === 'inspect') {
            return str_contains(implode(' ', $argv), 'paused')
                ? new Result(0, 'true|true')
                : new Result(0, 'false|false');
        }

        return new Result(127);
    });

    $docker = new Docker($runner, quietLogger());

    $result = $docker->stop('paused', 'pause', 30);
    assertTrue($result['skipped']);
    assertContains('already paused', $result['error']);

    $result = $docker->stop('old', 'stop', 30);
    assertTrue($result['skipped']);
    assertContains('not running', $result['error']);
});

test('docker: pause and unpause round-trip', function (): void {
    $paused = false;

    $runner = new FakeRunner(function (array $argv) use (&$paused): Result {
        if ($argv[1] === 'inspect') {
            return new Result(0, 'true|' . ($paused ? 'true' : 'false'));
        }

        if ($argv[1] === 'pause') {
            $paused = true;

            return new Result(0);
        }

        if ($argv[1] === 'unpause') {
            $paused = false;

            return new Result(0);
        }

        return new Result(127);
    });

    $docker = new Docker($runner, quietLogger());

    $result = $docker->stop('plex', 'pause', 30);
    assertTrue($result['ok']);
    assertSame('pause', $result['action']);

    $result = $docker->restore('plex', 'pause');
    assertTrue($result['ok']);
    assertSame('unpause', $result['action']);
});

test('docker: start and restore guard against a running container', function (): void {
    $running = false;

    $runner = new FakeRunner(function (array $argv) use (&$running): Result {
        if ($argv[1] === 'inspect') {
            return new Result(0, ($running ? 'true' : 'false') . '|false');
        }

        if ($argv[1] === 'start') {
            $running = true;

            return new Result(0);
        }

        return new Result(127);
    });

    $docker = new Docker($runner, quietLogger());

    $result = $docker->restore('plex', 'stop');
    assertTrue($result['ok']);
    assertSame('start', $result['action']);

    $result = $docker->restore('plex', 'stop');
    assertTrue($result['skipped']);
});

test('docker: dry run never mutates a container', function (): void {
    $runner = new FakeRunner();
    $docker = new Docker($runner, quietLogger());

    $result = $docker->stop('plex', 'stop', 30, true);
    assertTrue($result['ok']);
    assertSame('dry-run', $result['action']);

    $result = $docker->restore('plex', 'stop', true);
    assertTrue($result['ok']);
    assertSame('dry-run', $result['action']);

    assertSame([], $runner->calls);
});

test('docker: autostart order is read, cleaned and de-duplicated', function (): void {
    $file = testScratchDir('autostart') . '/unraid-autostart';
    \HaS3Sleep\Fs::writeLines($file, ['plex', 'arr', 'plex', 'bad;name', '']);

    $docker = new Docker(new FakeRunner(), quietLogger(), $file);

    assertSame(['plex', 'arr'], $docker->startOrder());
    assertSame([], (new Docker(new FakeRunner(), quietLogger(), $file . '.missing'))->startOrder());
});
