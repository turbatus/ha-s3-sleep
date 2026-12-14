<?php

declare(strict_types=1);

use HaS3Sleep\Fs;
use HaS3Sleep\Paths;
use HaS3Sleep\Web;

function webCsrfFixture(string $token): void
{
    Fs::atomicWrite(Paths::emhttp() . '/var.ini', 'csrf_token="' . $token . "\"\nname=test\n");
    unset($GLOBALS['var']);
}

test('web: CSRF token is read from the WebGUI var.ini', function (): void {
    webCsrfFixture('large-random-token');

    assertSame('large-random-token', Web::csrfToken());
    assertTrue(Web::csrfValid(['csrf_token' => 'large-random-token']));
    assertFalse(Web::csrfValid(['csrf_token' => 'wrong']));
    assertFalse(Web::csrfValid([]));
});

test('web: an empty server-side token fails closed', function (): void {
    webCsrfFixture('');

    assertSame('', Web::csrfToken());
    assertFalse(Web::csrfValid(['csrf_token' => '']));
});

test('web: selection lists round-trip and reject unsafe names', function (): void {
    resetRuntimeFiles();

    Web::saveSelections('vm_exclude', ['win11', 'win10', 'bad$name', 'win11']);
    assertSame(['win11', 'win10'], Web::selections('vm_exclude'));

    Web::saveSelections('docker_order', ['plex', 'nextcloud', 'homeassistant']);
    assertSame(['plex', 'nextcloud', 'homeassistant'], Web::selections('docker_order'));

    Web::saveSelections('vm_include', ['../escape', 'a$b']);
    assertSame([], Web::selections('vm_include'));
});

test('web: an unknown selection list is rejected', function (): void {
    assertThrows(
        static function (): void {
            Web::selections('bogus');
        },
        'unknown selection list'
    );
});
