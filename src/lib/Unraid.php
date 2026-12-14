<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Read-only probes for the Unraid host.
 *
 * Local files and CLIs are authoritative: /var/local/emhttp, /proc/mdstat,
 * mdcmd, /proc/diskstats and the process table. Nothing here mutates the
 * array. The optional Unraid API is only used to enrich the dashboard.
 */
class Unraid
{
    private string $procfs;
    private string $emhttp;

    public function __construct(
        private Runner $runner,
        private Logger $logger,
        ?string $procfs = null,
        ?string $emhttp = null,
    ) {
        $this->procfs = $procfs ?? Paths::procfs();
        $this->emhttp = $emhttp ?? Paths::emhttp();
    }

    public function arrayState(): string
    {
        $ini = $this->varIni();

        foreach (['mdState', 'fsState'] as $key) {
            $value = strtoupper(trim((string) ($ini[$key] ?? '')));

            if ($value !== '') {
                return $value;
            }
        }

        return 'unknown';
    }

    public function arrayStarted(): bool
    {
        return $this->arrayState() === 'STARTED';
    }

    /**
     * @return array{busy: bool, action: string, source: string, detail: string}
     */
    public function parityStatus(): array
    {
        if ($this->runner->exists('mdcmd')) {
            $result = $this->runner->run(['mdcmd', 'status'], 10);

            if ($result->ok() && trim($result->stdout) !== '') {
                $status = self::parseMdcmdStatus($result->stdout);

                if ($status['busy'] || $status['action'] !== '') {
                    return [
                        'busy' => $status['busy'],
                        'action' => $status['action'],
                        'source' => 'mdcmd',
                        'detail' => $status['detail'],
                    ];
                }

                // mdResync=0 means idle; no need to parse mdstat.
                return ['busy' => false, 'action' => '', 'source' => 'mdcmd', 'detail' => 'idle'];
            }
        }

        $mdstatPath = $this->procfs . '/mdstat';
        $contents = @file_get_contents($mdstatPath);

        if (!is_string($contents)) {
            return ['busy' => false, 'action' => '', 'source' => 'none', 'detail' => 'no status source'];
        }

        $status = self::parseMdstat($contents);

        return [
            'busy' => $status['busy'],
            'action' => $status['action'],
            'source' => 'mdstat',
            'detail' => $status['detail'],
        ];
    }

    public function moverRunning(): bool
    {
        if (!is_dir($this->procfs)) {
            return false;
        }

        $self = (int) getmypid();

        foreach (scandir($this->procfs) ?: [] as $entry) {
            if (preg_match('/^\d+$/', $entry) !== 1 || (int) $entry === $self) {
                continue;
            }

            $base = $this->procfs . '/' . $entry;
            $args = @file_get_contents($base . '/cmdline');

            if (is_string($args) && $args !== '') {
                foreach (explode("\0", $args) as $argument) {
                    // Only absolute paths ending in /mover; a bare "mover"
                    // argument (for example our own CLI) must not match.
                    if ($argument !== '' && str_contains($argument, '/') && basename($argument) === 'mover') {
                        return true;
                    }
                }
            }

            $comm = trim((string) @file_get_contents($base . '/comm'));

            if ($comm === 'mover') {
                return true;
            }
        }

        return false;
    }

    /**
     * Aggregate write throughput of whole physical disks, in KB/s.
     *
     * @param callable(int): void|null $sleep injected by tests
     */
    public function diskWriteKbps(int $sampleSeconds, ?callable $sleep = null): float
    {
        $sampleSeconds = max(1, $sampleSeconds);
        $path = $this->procfs . '/diskstats';

        $first = @file_get_contents($path);

        if (!is_string($first)) {
            return 0.0;
        }

        $before = self::parseDiskstats($first);

        if ($sleep !== null) {
            $sleep($sampleSeconds);
        } else {
            sleep($sampleSeconds);
        }

        $second = @file_get_contents($path);

        if (!is_string($second)) {
            return 0.0;
        }

        $after = self::parseDiskstats($second);
        $sectors = 0;

        foreach ($after as $device => $written) {
            $sectors += max(0, $written - ($before[$device] ?? 0));
        }

        return round(($sectors * 512 / 1024) / $sampleSeconds, 2);
    }

    /**
     * @return array<string, string>
     */
    public function varIni(): array
    {
        $path = $this->emhttp . '/var.ini';
        $contents = @file_get_contents($path);

        return is_string($contents) ? self::parseIni($contents) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function disks(): array
    {
        $path = $this->emhttp . '/disks.ini';
        $contents = @file_get_contents($path);

        return is_string($contents) ? self::parseIniBlocks($contents) : [];
    }

    /**
     * Parse a simple key="value" file (Unraid var.ini style).
     *
     * @return array<string, string>
     */
    public static function parseIni(string $contents): array
    {
        $values = [];

        foreach (preg_split('/\r\n|\r|\n/', $contents) ?: [] as $line) {
            if (preg_match('/^\s*([A-Za-z0-9_]+)\s*=\s*(.*)$/', $line, $matches) !== 1) {
                continue;
            }

            $value = trim($matches[2]);

            if (strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
                $value = stripcslashes(substr($value, 1, -1));
            } elseif (strlen($value) >= 2 && $value[0] === "'" && str_ends_with($value, "'")) {
                $value = substr($value, 1, -1);
            }

            $values[$matches[1]] = $value;
        }

        return $values;
    }

    /**
     * Parse the "[section]" blocks used by disks.ini.
     *
     * @return list<array<string, string>>
     */
    public static function parseIniBlocks(string $contents): array
    {
        $blocks = [];
        $current = null;

        foreach (preg_split('/\r\n|\r|\n/', $contents) ?: [] as $line) {
            if (preg_match('/^\s*\[([^\]]+)\]\s*$/', $line, $matches) === 1) {
                if ($current !== null) {
                    $blocks[] = $current;
                }

                $current = ['name' => $matches[1]];
                continue;
            }

            if ($current !== null && preg_match('/^\s*([A-Za-z0-9_]+)\s*=\s*(.*)$/', $line, $matches) === 1) {
                $value = trim($matches[2]);
                if (strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
                    $value = stripcslashes(substr($value, 1, -1));
                }
                $current[$matches[1]] = $value;
            }
        }

        if ($current !== null) {
            $blocks[] = $current;
        }

        return $blocks;
    }

    /**
     * @return array{busy: bool, action: string, detail: string}
     */
    public static function parseMdstat(string $contents): array
    {
        $action = '';

        if (preg_match('/\b(resync|recovery|check|reshape)=/i', $contents, $matches) === 1) {
            $action = strtolower($matches[1]);
        } elseif (preg_match('/\b(resync|recovery|check|reshape)\b/i', $contents, $matches) === 1) {
            $action = strtolower($matches[1]);
        }

        $detail = 'idle';

        if (preg_match('/\[[=>.]+\]\s*([a-z]+)\s*=\s*([0-9.]+)%/i', $contents, $matches) === 1) {
            $action = strtolower($matches[1]);
            $detail = $matches[1] . ' ' . $matches[2] . '%';
        } elseif ($action !== '') {
            $detail = $action . ' running';
        }

        return ['busy' => $action !== '', 'action' => $action, 'detail' => $detail];
    }

    /**
     * @return array{busy: bool, action: string, detail: string}
     */
    public static function parseMdcmdStatus(string $contents): array
    {
        $status = self::parseIni($contents);
        $resync = (int) ($status['mdResync'] ?? 0);
        $action = trim((string) ($status['mdResyncAction'] ?? ''));

        if (in_array(strtolower($action), ['', 'idle', 'none'], true)) {
            $action = '';
        }

        $busy = $resync > 0 || $action !== '';

        $detail = 'idle';

        if ($busy) {
            $detail = $action !== '' ? $action : 'resync';
            $position = (int) ($status['mdResyncPos'] ?? 0);
            $size = (int) ($status['mdResyncSize'] ?? 0);

            if ($position > 0 && $size > 0) {
                $detail .= sprintf(' %.1f%%', min(100, $position / $size * 100));
            }
        }

        return ['busy' => $busy, 'action' => $action, 'detail' => $detail];
    }

    /**
     * Sectors written per whole disk.
     *
     * @return array<string, int>
     */
    public static function parseDiskstats(string $contents): array
    {
        $devices = [];

        foreach (preg_split('/\r\n|\r|\n/', $contents) ?: [] as $line) {
            $fields = preg_split('/\s+/', trim($line)) ?: [];

            if (count($fields) < 10) {
                continue;
            }

            $name = $fields[2];

            if (preg_match('/^(sd[a-z]+|vd[a-z]+|hd[a-z]+|xvd[a-z]+|nvme\d+n\d+|mmcblk\d+)$/', $name) !== 1) {
                continue;
            }

            $devices[$name] = (int) $fields[9];
        }

        return $devices;
    }
}
