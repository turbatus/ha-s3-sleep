<?php

declare(strict_types=1);

use HaS3Sleep\Config;
use HaS3Sleep\Interfaces;
use HaS3Sleep\Logger;
use HaS3Sleep\Result;

test('interfaces: detects only physical Ethernet NICs', function (): void {
    resetSysfs();

    fixturePhysicalNic('eth0', 'aa:bb:cc:dd:ee:01');
    fixturePhysicalNic('eth3', 'aa:bb:cc:dd:ee:03');

    fixtureNic('eth1', ['address' => 'aa:bb:cc:dd:ee:11', 'type' => "1\n", 'device/driver' => null, 'phy80211' => null]);
    fixtureNic('eth2', ['address' => 'aa:bb:cc:dd:ee:12', 'type' => "1\n"]);
    fixtureNic('docker0', ['address' => '02:42:ac:11:00:01', 'type' => "1\n", 'device/driver' => null]);
    fixtureNic('veth123', ['address' => 'aa:bb:cc:dd:ee:13', 'type' => "1\n", 'device/driver' => null]);
    fixtureNic('br0', ['address' => 'aa:bb:cc:dd:ee:14', 'type' => "1\n", 'device/driver' => null, 'bridge' => null]);
    fixtureNic('bond0', ['address' => 'aa:bb:cc:dd:ee:15', 'type' => "1\n", 'device/driver' => null, 'bonding' => null]);
    fixtureNic('eth4.100', ['address' => 'aa:bb:cc:dd:ee:16', 'type' => "1\n", 'device/driver' => null]);
    fixtureNic('lo', ['address' => '00:00:00:00:00:00', 'type' => "772\n"]);

    $runner = FakeRunner::withResponses([
        'ethtool -i eth0' => "driver: igb\nversion: 5.6.0\n",
        'ethtool -P eth0' => "Permanent address: aa:bb:cc:dd:ee:01\n",
        'ethtool eth0' => ethtoolSettings('pumbg', 'd'),
        'ethtool -i eth3' => "driver: r8169\n",
        'ethtool eth3' => ethtoolSettings('pumbg', 'g'),
    ]);

    $interfaces = (new Interfaces($runner, quietLogger()))->detect();
    $names = array_column($interfaces, 'name');

    assertSame(['eth0', 'eth3'], $names);
    assertSame('aa:bb:cc:dd:ee:01', $interfaces[0]['mac']);
    assertSame('igb', $interfaces[0]['driver']);
    assertSame(['p', 'u', 'm', 'b', 'g'], $interfaces[0]['wol_supported']);
    assertSame('d', $interfaces[0]['wol_current']);
    assertSame(true, $interfaces[0]['wol_capable']);
});

test('interfaces: selection defaults to every magic-packet capable NIC', function (): void {
    resetSysfs();

    fixturePhysicalNic('eth0', 'aa:bb:cc:dd:ee:01');
    fixturePhysicalNic('eth3', 'aa:bb:cc:dd:ee:03');
    fixturePhysicalNic('eth5', 'aa:bb:cc:dd:ee:05');

    $runner = FakeRunner::withResponses([
        'ethtool eth0' => ethtoolSettings('pumbg', 'd'),
        'ethtool eth3' => ethtoolSettings('pumbg', 'g'),
        'ethtool eth5' => ethtoolSettings('umb', 'd'),
    ]);

    $interfaces = new Interfaces($runner, quietLogger());
    $config = new Config(['WOL_INTERFACES' => '']);

    assertSame(['eth0', 'eth3'], $interfaces->selected($config));

    $config = new Config(['WOL_INTERFACES' => 'eth3']);
    assertSame(['eth3'], $interfaces->selected($config));

    $config = new Config(['WOL_INTERFACES' => 'eth3,eth9']);
    assertSame(['eth3'], $interfaces->selected($config), 'missing interfaces are skipped');
});

test('interfaces: bridge masters are skipped but their members are kept', function (): void {
    resetSysfs();

    fixtureNic('br0', ['address' => 'aa:bb:cc:dd:ee:10', 'type' => "1\n", 'device/driver' => null, 'bridge' => null]);
    fixtureNic('br0/brif', []);
    fixturePhysicalNic('eth0', 'aa:bb:cc:dd:ee:01');

    $runner = FakeRunner::withResponses([
        'ethtool eth0' => ethtoolSettings('pumbg', 'd'),
    ]);

    $names = array_column((new Interfaces($runner, quietLogger()))->detect(), 'name');
    assertSame(['eth0'], $names);
});

test('interfaces: parses ethtool output', function (): void {
    $wol = Interfaces::parseWol("Settings for eth0:\n\tSupports Wake-on: pumbg\n\tWake-on: d\n");

    assertSame(['p', 'u', 'm', 'b', 'g'], $wol['supported']);
    assertSame('d', $wol['current']);

    assertSame('igb', Interfaces::parseDriver("driver: igb\nversion: 5.6.0\n"));
    assertSame('aa:bb:cc:dd:ee:01', Interfaces::parsePermanentMac("Permanent address: AA:BB:CC:DD:EE:01\n"));
    assertSame('', Interfaces::parsePermanentMac("Permanent address: not-a-mac\n"));

    assertTrue(Interfaces::isValidMac('aa:bb:cc:dd:ee:01'));
    assertFalse(Interfaces::isValidMac('00:00:00:00:00:00'));
    assertFalse(Interfaces::isValidMac('aa:bb:cc:dd:ee'));
});

test('interfaces: arms WoL and verifies the result', function (): void {
    resetSysfs();
    fixturePhysicalNic('eth0', 'aa:bb:cc:dd:ee:01');

    $armed = false;
    $runner = new FakeRunner(function (array $argv) use (&$armed): Result {
        $line = implode(' ', $argv);

        if ($line === 'ethtool -s eth0 wol g') {
            $armed = true;

            return new Result(0);
        }

        if ($line === 'ethtool eth0') {
            return new Result(0, ethtoolSettings('pumbg', $armed ? 'g' : 'd'));
        }

        return new Result(0);
    });

    $results = (new Interfaces($runner, quietLogger()))->applyWol(['eth0']);

    assertSame(1, count($results));
    assertTrue($results[0]['ok']);
    assertSame('g', $results[0]['current']);
    assertTrue($armed);
    assertSame(['ethtool', '-s', 'eth0', 'wol', 'd'], $runner->calls[0]);
    assertSame(['ethtool', '-s', 'eth0', 'wol', 'g'], $runner->calls[1]);
});

test('interfaces: WoL verification retries once and reports failure', function (): void {
    resetSysfs();
    fixturePhysicalNic('eth0', 'aa:bb:cc:dd:ee:01');

    $setCalls = 0;
    $runner = new FakeRunner(function (array $argv) use (&$setCalls): Result {
        $line = implode(' ', $argv);

        if ($line === 'ethtool -s eth0 wol g') {
            $setCalls++;

            return new Result(0);
        }

        if ($line === 'ethtool eth0') {
            return new Result(0, ethtoolSettings('pumbg', 'd'));
        }

        return new Result(0);
    });

    $results = (new Interfaces($runner, quietLogger()))->applyWol(['eth0']);

    assertFalse($results[0]['ok']);
    assertSame(2, $setCalls, 'two attempts, then give up');
    assertContains('still', $results[0]['error']);
});

test('interfaces: dry run never calls ethtool -s', function (): void {
    resetSysfs();
    fixturePhysicalNic('eth0', 'aa:bb:cc:dd:ee:01');

    $runner = new FakeRunner();
    $results = (new Interfaces($runner, quietLogger()))->applyWol(['eth0'], true);

    assertTrue($results[0]['ok']);
    assertSame([], $runner->calls);
});

test('interfaces: rejects unknown and unsafe interface names', function (): void {
    resetSysfs();
    fixturePhysicalNic('eth0', 'aa:bb:cc:dd:ee:01');

    $runner = new FakeRunner();
    $interfaces = new Interfaces($runner, quietLogger());

    $results = $interfaces->applyWol(['eth9', 'eth0;reboot']);
    assertFalse($results[0]['ok']);
    assertFalse($results[1]['ok']);
    assertSame([], $runner->calls, 'nothing is executed for invalid names');
});

test('interfaces: missing ethtool is reported clearly', function (): void {
    resetSysfs();
    fixturePhysicalNic('eth0', 'aa:bb:cc:dd:ee:01');

    $runner = (new FakeRunner())->withWhich(['ethtool' => null]);
    $results = (new Interfaces($runner, quietLogger()))->applyWol(['eth0']);

    assertFalse($results[0]['ok']);
    assertContains('ethtool', strtolower($results[0]['error']));
});

test('interfaces: MAC map only contains requested valid addresses', function (): void {
    resetSysfs();
    fixturePhysicalNic('eth0', 'aa:bb:cc:dd:ee:01');
    fixtureNic('eth2', ['address' => 'aa:bb:cc:dd:ee:02', 'type' => "1\n"]);

    $runner = FakeRunner::withResponses([
        'ethtool eth0' => ethtoolSettings('pumbg', 'g'),
    ]);

    $macs = (new Interfaces($runner, quietLogger()))->macs(['eth0', 'eth2']);

    assertSame(['eth0' => 'aa:bb:cc:dd:ee:01'], $macs);
});
