<?php

declare(strict_types=1);

use HaS3Sleep\Runner;

test('runner: captures stdout, stderr and exit code', function (): void {
    $runner = new Runner();
    $php = PHP_BINARY;

    $result = $runner->run([$php, '-r', 'fwrite(STDOUT, "out"); fwrite(STDERR, "err"); exit(3);'], 10);

    assertSame(3, $result->exitCode);
    assertSame('out', $result->stdout);
    assertSame('err', $result->stderr);
    assertFalse($result->ok());
});

test('runner: passes stdin to the child', function (): void {
    $runner = new Runner();
    $result = $runner->run([PHP_BINARY, '-r', '$d = stream_get_contents(STDIN); fwrite(STDOUT, strtoupper($d));'], 10, 'hello');

    assertTrue($result->ok());
    assertSame('HELLO', $result->stdout);
});

test('runner: enforces a timeout', function (): void {
    $runner = new Runner();
    $started = microtime(true);
    $result = $runner->run([PHP_BINARY, '-r', 'sleep(30);'], 1);
    $elapsed = microtime(true) - $started;

    assertTrue($result->timedOut);
    assertFalse($result->ok());
    assertTrue($elapsed < 10, 'timeout should terminate the child promptly');
});

test('runner: reports a missing binary without throwing', function (): void {
    $runner = new Runner();
    $result = $runner->run(['definitely-not-a-real-binary-ha-s3-sleep'], 5);

    assertFalse($result->ok());
    assertSame(127, $result->exitCode);
});

test('runner: which finds the PHP binary', function (): void {
    $runner = new Runner();
    $found = $runner->which(PHP_BINARY);

    assertSame(PHP_BINARY, $found);
    assertSame(null, $runner->which('definitely-not-a-real-binary-ha-s3-sleep'));
});
