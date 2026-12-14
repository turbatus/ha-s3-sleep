<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Flush writes and give the array disks a chance to spin down before sleep.
 *
 * Waiting is the default. Forcing a spindown runs hdparm -y per array device
 * and is opt-in because some USB bridges and SMR drives dislike it.
 */
class Storage
{
    /** @var callable(int): void */
    private $sleep;

    public function __construct(
        private Runner $runner,
        private Unraid $unraid,
        private Logger $logger,
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * @return array{ok: bool, skipped: bool, devices: list<string>, forced: list<string>, waited_s: int, errors: list<string>}
     */
    public function prepare(Config $config, bool $dryRun = false): array
    {
        $result = [
            'ok' => true,
            'skipped' => false,
            'devices' => [],
            'forced' => [],
            'waited_s' => 0,
            'errors' => [],
        ];

        $this->sync();

        if (!$config->bool('SPINDOWN_ENABLED')) {
            $result['skipped'] = true;
            $this->logger->debug('Disk spindown preparation is disabled');

            return $result;
        }

        $devices = $this->devices();
        $result['devices'] = $devices;

        if ($config->bool('SPINDOWN_FORCE')) {
            if ($dryRun) {
                $this->logger->info('[dry-run] would force spindown', ['devices' => $devices]);

                return $result;
            }

            if (!$this->runner->exists('hdparm')) {
                $result['ok'] = false;
                $result['errors'][] = 'hdparm is not installed';

                return $result;
            }

            foreach ($devices as $device) {
                $command = $this->runner->run(['hdparm', '-y', '/dev/' . $device], 30);

                if ($command->ok()) {
                    $result['forced'][] = $device;
                } else {
                    $result['errors'][] = $device . ': ' . $command->lastError();
                    $this->logger->warn('Forced spindown failed', [
                        'device' => $device,
                        'error' => $command->lastError(),
                    ]);
                }
            }

            return $result;
        }

        $wait = $config->int('SPINDOWN_WAIT_S');
        $result['waited_s'] = $wait;

        if ($wait > 0) {
            if ($dryRun) {
                $this->logger->info('[dry-run] would wait for disks to settle', ['seconds' => $wait]);
            } else {
                $this->logger->info('Waiting for disks to settle before sleep', ['seconds' => $wait]);

                for ($elapsed = 0; $elapsed < $wait; $elapsed++) {
                    if (is_file(Paths::stopFlag())) {
                        $result['ok'] = false;
                        $result['errors'][] = 'sleep was cancelled while waiting for disks';

                        return $result;
                    }

                    ($this->sleep)(1);
                }
            }
        }

        return $result;
    }

    public function sync(): void
    {
        if (function_exists('sync')) {
            @sync();
        }

        $this->logger->debug('Filesystem buffers flushed');
    }

    /**
     * Array devices from disks.ini, never the flash or loop devices.
     *
     * @return list<string>
     */
    public function devices(): array
    {
        $devices = [];

        foreach ($this->unraid->disks() as $disk) {
            $device = strtolower(trim((string) ($disk['device'] ?? '')));

            if (preg_match('/^(sd[a-z]+|hd[a-z]+|nvme\d+n\d+)$/', $device) !== 1) {
                continue;
            }

            if (!in_array($device, $devices, true)) {
                $devices[] = $device;
            }
        }

        return $devices;
    }
}
