<?php

declare(strict_types=1);

use HaS3Sleep\Lock;
use HaS3Sleep\State;

test('state: defaults are complete and versioned', function (): void {
    resetRuntimeFiles();
    $state = new State();
    $read = $state->read();

    assertSame('idle', $read['stage']);
    assertSame('offline', $read['listener']);
    assertSame(\HaS3Sleep\Version::VERSION, $read['version']);
    assertSame(false, $read['pending']);
    assertSame(false, $read['unraid_api']['connected']);
});

test('state: patch merges and preserves nested API defaults', function (): void {
    resetRuntimeFiles();
    $state = new State();

    $state->patch(['stage' => 'prechecks', 'pending' => true]);
    $state->patch(['unraid_api' => ['enabled' => true, 'connected' => true]]);

    $read = $state->read();
    assertSame('prechecks', $read['stage']);
    assertSame(true, $read['pending']);
    assertSame(true, $read['unraid_api']['enabled']);
    assertSame(true, $read['unraid_api']['connected']);
    assertSame(false, $read['unraid_api']['configured'], 'missing nested keys keep their defaults');
    assertSame('', $read['unraid_api']['last_error']);
});

test('state: update is atomic for concurrent writers', function (): void {
    resetRuntimeFiles();
    $state = new State();
    $state->write(['sleep_duration_s' => 10]);

    $state->update(static function (array $current): array {
        $current['sleep_duration_s'] = (int) $current['sleep_duration_s'] + 5;

        return $current;
    });

    assertSame(15, $state->read()['sleep_duration_s']);
});

test('lock: second acquire reports busy while the owner is alive', function (): void {
    resetRuntimeFiles();
    $alive = true;
    $lock = new Lock(null, static function (int $pid) use (&$alive): bool {
        return $alive && $pid > 0;
    });

    $first = $lock->acquire('req-1', 'test');
    assertTrue($first['ok']);
    assertSame(getmypid(), $first['owner']);

    $second = $lock->acquire('req-2', 'test');
    assertFalse($second['ok']);
    assertSame('busy', $second['reason']);
    assertSame(getmypid(), $second['owner']);
});

test('lock: a dead owner leaves a stale lock that can be replaced', function (): void {
    resetRuntimeFiles();
    $alive = false;
    $lock = new Lock(null, static function (int $pid) use (&$alive): bool {
        return $alive;
    });

    \HaS3Sleep\Fs::writeJson(\HaS3Sleep\Paths::lockFile(), [
        'pid' => 999999,
        'request_id' => 'old',
        'source' => 'mqtt',
        'updated' => time() - 60,
    ]);

    assertTrue($lock->isStale(15));
    assertFalse($lock->isHeld());

    $result = $lock->acquire('new', 'http');
    assertTrue($result['ok']);

    $lock->release();
    assertFalse(is_file(\HaS3Sleep\Paths::lockFile()));
});

test('lock: takeOwnership hands the lock to the sequence process', function (): void {
    resetRuntimeFiles();
    $lock = new Lock(null, static fn (int $pid): bool => $pid === 4242);

    $lock->acquire('req', 'mqtt');
    $lock->takeOwnership(4242, 'req');

    assertSame(4242, $lock->ownerPid());
    assertTrue($lock->isHeld());
});

test('lock: release only removes the current owner lock', function (): void {
    resetRuntimeFiles();
    $lock = new Lock(null, static fn (int $pid): bool => true);

    $lock->acquire('req', 'mqtt');
    $lock->takeOwnership(4242, 'req');
    $lock->release();

    assertTrue(is_file(\HaS3Sleep\Paths::lockFile()), 'a foreign owner must not be released');

    $lock->release(true);
    assertFalse(is_file(\HaS3Sleep\Paths::lockFile()));
});
