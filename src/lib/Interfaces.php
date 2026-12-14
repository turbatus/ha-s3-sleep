<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Physical network interface discovery and Wake-on-LAN handling.
 *
 * Only interfaces that can actually carry a magic packet are considered:
 * Ethernet devices with a hardware backing, excluding loopback, container,
 * virtual-machine, tunnel and wireless interfaces. Bridge and bond slaves are
 * included because that is where the NIC really lives.
 */
class Interfaces
{
    private const SKIP_PREFIXES = ['lo', 'docker', 'veth', 'virbr', 'vhost', 'tun', 'tap', 'wg'];

    private string $sysClassNet;

    public function __construct(
        private Runner $runner,
        private Logger $logger,
        private ?string $sysfs = null,
    ) {
        $this->sysfs ??= Paths::sysfs();
        $this->sysClassNet = rtrim($this->sysfs, '/') . '/class/net';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function detect(): array
    {
        if (!is_dir($this->sysClassNet)) {
            $this->logger->warn('Interface discovery failed: sysfs is missing', ['path' => $this->sysClassNet]);

            return [];
        }

        $hasEthtool = $this->runner->exists('ethtool');
        $interfaces = [];

        foreach (scandir($this->sysClassNet) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $interface = $this->inspect($name, $hasEthtool);

            if ($interface !== null) {
                $interfaces[] = $interface;
            }
        }

        usort($interfaces, static fn (array $a, array $b): int => strnatcmp((string) $a['name'], (string) $b['name']));

        return $interfaces;
    }

    /**
     * Names the plugin should arm before sleeping.
     *
     * Configured names win, but only if they still exist. With no explicit
     * selection every interface that advertises magic-packet support is used.
     *
     * @return list<string>
     */
    public function selected(Config $config): array
    {
        $detected = $this->detect();
        $byName = [];

        foreach ($detected as $interface) {
            $byName[(string) $interface['name']] = $interface;
        }

        $configured = $config->interfaces();

        if ($configured !== []) {
            $selected = [];

            foreach ($configured as $name) {
                if (!isset($byName[$name])) {
                    $this->logger->warn('Configured interface is missing; skipping', ['interface' => $name]);
                    continue;
                }

                $selected[] = $name;
            }

            return $selected;
        }

        $selected = [];

        foreach ($detected as $interface) {
            if (in_array('g', (array) $interface['wol_supported'], true)) {
                $selected[] = (string) $interface['name'];
            }
        }

        return $selected;
    }

    /**
     * Arm Wake-on-LAN (magic packet) and verify it stuck.
     *
     * @param list<string> $names
     * @return list<array{name: string, ok: bool, current: string, error: string}>
     */
    public function applyWol(array $names, bool $dryRun = false): array
    {
        $results = [];

        if ($names === []) {
            return [['name' => '', 'ok' => false, 'current' => '', 'error' => 'no eligible interfaces']];
        }

        if (!$this->runner->exists('ethtool') && !$dryRun) {
            return [['name' => '', 'ok' => false, 'current' => '', 'error' => 'ethtool is not installed']];
        }

        foreach ($names as $name) {
            $name = trim($name);

            if (preg_match('/^[A-Za-z0-9_.-]+$/', $name) !== 1 || !is_dir($this->sysClassNet . '/' . $name)) {
                $results[] = ['name' => $name, 'ok' => false, 'current' => '', 'error' => 'interface does not exist'];
                continue;
            }

            if ($dryRun) {
                $this->logger->info('[dry-run] would enable Wake-on-LAN', ['interface' => $name]);
                $results[] = ['name' => $name, 'ok' => true, 'current' => 'g', 'error' => 'dry run'];
                continue;
            }

            $result = $this->applyOne($name);
            $results[] = $result;

            if ($result['ok']) {
                $this->logger->info('Wake-on-LAN armed', ['interface' => $name, 'current' => $result['current']]);
            } else {
                $this->logger->warn('Wake-on-LAN could not be armed', ['interface' => $name, 'error' => $result['error']]);
            }
        }

        return $results;
    }

    /**
     * @param list<array{name: string, ok: bool}> $results
     */
    public static function anyReady(array $results): bool
    {
        foreach ($results as $result) {
            if ($result['ok']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $names
     * @return array<string, string>
     */
    public function macs(array $names): array
    {
        $wanted = array_flip($names);
        $macs = [];

        foreach ($this->detect() as $interface) {
            if (isset($wanted[(string) $interface['name']]) && $interface['mac'] !== '') {
                $macs[(string) $interface['name']] = (string) $interface['mac'];
            }
        }

        return $macs;
    }

    /**
     * Parse the Wake-on fields from `ethtool <iface>` output.
     *
     * @return array{supported: list<string>, current: string}
     */
    public static function parseWol(string $output): array
    {
        $supported = '';
        $current = '';

        if (preg_match('/^\s*Supports Wake-on:\s*(\S+)/mi', $output, $matches) === 1) {
            $supported = $matches[1];
        }

        if (preg_match('/^\s*Wake-on:\s*(\S+)/mi', $output, $matches) === 1) {
            $current = $matches[1];
        }

        return [
            'supported' => $supported === '' ? [] : str_split($supported),
            'current' => $current,
        ];
    }

    public static function parseDriver(string $output): string
    {
        return preg_match('/^\s*driver:\s*(\S+)/mi', $output, $matches) === 1 ? $matches[1] : '';
    }

    public static function parsePermanentMac(string $output): string
    {
        return preg_match('/^\s*Permanent address:\s*([0-9a-f:]{17})/mi', $output, $matches) === 1 ? strtolower($matches[1]) : '';
    }

    public static function isValidMac(string $mac): bool
    {
        return preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/i', $mac) === 1
            && $mac !== '00:00:00:00:00:00';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function inspect(string $name, bool $hasEthtool): ?array
    {
        if (preg_match('/^[A-Za-z0-9_.-]+$/', $name) !== 1) {
            return null;
        }

        foreach (self::SKIP_PREFIXES as $prefix) {
            if ($name === $prefix || str_starts_with($name, $prefix)) {
                return null;
            }
        }

        if (str_contains($name, '.') || str_ends_with($name, '.vlan')) {
            return null;
        }

        $base = $this->sysClassNet . '/' . $name;

        // A bridge/bond master has a bridge/ or bonding/ directory. It is not
        // the hardware; its members are detected separately.
        if (is_dir($base . '/bridge') || is_dir($base . '/bonding')) {
            return null;
        }

        // Wireless interfaces cannot use Ethernet Wake-on-LAN reliably.
        if (is_dir($base . '/phy80211')) {
            return null;
        }

        $type = trim((string) @file_get_contents($base . '/type'));
        if ($type !== '1') {
            return null;
        }

        // Only hardware-backed interfaces. This drops dummy/virtual devices.
        if (!is_dir($base . '/device')) {
            return null;
        }

        $mac = strtolower(trim((string) @file_get_contents($base . '/address')));
        $permanentMac = '';

        $wolSupported = [];
        $wolCurrent = '';
        $driver = '';

        if ($hasEthtool) {
            $settings = $this->runner->run(['ethtool', $name], 10);
            if ($settings->ok()) {
                $wol = self::parseWol($settings->stdout);
                $wolSupported = $wol['supported'];
                $wolCurrent = $wol['current'];
            }

            $driverInfo = $this->runner->run(['ethtool', '-i', $name], 10);
            if ($driverInfo->ok()) {
                $driver = self::parseDriver($driverInfo->stdout);
            }

            $permanent = $this->runner->run(['ethtool', '-P', $name], 10);
            if ($permanent->ok()) {
                $permanentMac = self::parsePermanentMac($permanent->stdout);
            }
        }

        if ($driver === '') {
            $driverLink = $base . '/device/driver';
            if (is_link($driverLink) || is_dir($driverLink)) {
                $driver = basename((string) @readlink($driverLink));
            }
        }

        if (self::isValidMac($permanentMac)) {
            $mac = $permanentMac;
        }

        if (!self::isValidMac($mac)) {
            $mac = '';
        }

        $speed = trim((string) @file_get_contents($base . '/speed'));
        $operstate = trim((string) @file_get_contents($base . '/operstate'));

        return [
            'name' => $name,
            'mac' => $mac,
            'driver' => $driver,
            'type' => 'ethernet',
            'operstate' => $operstate === '' ? 'unknown' : $operstate,
            'speed' => preg_match('/^\d+$/', $speed) === 1 ? (int) $speed : 0,
            'wol_supported' => $wolSupported,
            'wol_current' => $wolCurrent,
            'wol_capable' => in_array('g', $wolSupported, true),
        ];
    }

    /**
     * @return array{name: string, ok: bool, current: string, error: string}
     */
    private function applyOne(string $name): array
    {
        $lastError = '';

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            // Realtek r8169/RTL8125 commonly keeps reporting "g" while its
            // PME logic is stale. Toggling off then on reprograms the chip.
            $this->runner->run(['ethtool', '-s', $name, 'wol', 'd'], 10);

            $set = $this->runner->run(['ethtool', '-s', $name, 'wol', 'g'], 10);

            if (!$set->ok()) {
                $lastError = $set->lastError();
                continue;
            }

            $check = $this->runner->run(['ethtool', $name], 10);

            if (!$check->ok()) {
                $lastError = $check->lastError();
                continue;
            }

            $wol = self::parseWol($check->stdout);

            if (str_contains($wol['current'], 'g')) {
                return ['name' => $name, 'ok' => true, 'current' => $wol['current'], 'error' => ''];
            }

            $lastError = 'Wake-on is still "' . $wol['current'] . '"';
        }

        return ['name' => $name, 'ok' => false, 'current' => '', 'error' => $lastError === '' ? 'unknown error' : $lastError];
    }
}
