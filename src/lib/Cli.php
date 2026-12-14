<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Command-line surface used by init scripts, the WebGUI and the transports.
 *
 * Every machine-readable command prints JSON on stdout and never includes
 * secrets. The sleep sequence itself is normally started detached by Request;
 * the "sequence" command is that detached child.
 */
class Cli
{
    /** @var array<string, string> */
    private array $options = [];

    /** @var array<string, bool> */
    private array $flags = [];

    private ?string $pending = null;

    public function __construct(private Plugin $plugin)
    {
    }

    /**
     * @param list<string> $argv full argv including the script name
     */
    public static function main(array $argv): int
    {
        $args = array_values(array_slice($argv, 1));
        $command = $args[0] ?? 'help';
        $rest = array_slice($args, 1);

        try {
            Paths::ensureRuntimeDirs();

            if ($command === 'help' || $command === '--help' || $command === '-h') {
                echo self::usage();

                return 0;
            }

            $cli = new self(new Plugin());
            $cli->parse($rest);

            return $cli->dispatch($command);
        } catch (\Throwable $throwable) {
            fwrite(STDERR, 'ha-s3-sleep: ' . $throwable->getMessage() . "\n");

            return 1;
        }
    }

    public static function usage(): string
    {
        return <<<TXT
HA S3 sleep CLI

  cli.php status                      JSON state, daemon processes and topics
  cli.php interfaces                  detected physical NICs and WoL support
  cli.php vms                         list libvirt domains
  cli.php docker                      list containers
  cli.php test-wol [--apply]          probe/arm WoL (dry run unless --apply)
  cli.php sleep [--force] [--dry-run] request a sleep
  cli.php test-cycle [--apply]        stop and restore without suspending
  cli.php recover                     restore workloads left by a crash
  cli.php cancel                      clear a stuck lock
  cli.php refresh                     refresh the published array state
  cli.php http-address                print the address for php -S
  cli.php http-token [--ensure]       create the HTTP token if it is missing
  cli.php http-state --on|--off       record whether the HTTP listener is up
  cli.php show-token                  reveal the HTTP token once
  cli.php mqtt-remove                 remove discovery and the retained availability
  cli.php config                      validate the saved configuration
  cli.php topics                      show MQTT topics
  cli.php sequence --request=ID --source=SOURCE [--force] [--dry-run] [--skip-suspend]

TXT;
    }

    private function parse(array $args): void
    {
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--')) {
                $name = substr($arg, 2);

                if (str_contains($name, '=')) {
                    [$key, $value] = explode('=', $name, 2);
                    $this->options[$key] = $value;
                    $this->pending = null;
                    continue;
                }

                if (in_array($name, ['force', 'dry-run', 'skip-suspend', 'apply', 'on', 'off'], true)) {
                    $this->flags[$name] = true;
                    $this->pending = null;
                    continue;
                }

                $this->pending = $name;
                continue;
            }

            if ($this->pending !== null) {
                $this->options[$this->pending] = $arg;
                $this->pending = null;
            }
        }
    }

    private function dispatch(string $command): int
    {
        return match ($command) {
            'status' => $this->status(),
            'interfaces' => $this->interfaces(),
            'vms' => $this->vms(),
            'docker' => $this->docker(),
            'test-wol' => $this->testWol(),
            'sleep' => $this->sleep(),
            'test-cycle' => $this->testCycle(),
            'recover' => $this->recover(),
            'cancel' => $this->cancel(),
            'refresh' => $this->refresh(),
            'http-address' => $this->httpAddress(),
            'http-token' => $this->httpToken(),
            'http-state' => $this->httpState(),
            'show-token' => $this->showToken(),
            'mqtt-remove' => $this->mqttRemove(),
            'config', 'config-check' => $this->config(),
            'topics' => $this->write($this->plugin->topics()),
            'sequence' => $this->sequence(),
            default => $this->unknown($command),
        };
    }

    private function status(): int
    {
        $state = $this->plugin->state->read();

        return $this->write([
            'version' => Version::VERSION,
            'hostname' => Config::hostname(),
            'dry_run' => $this->dryRun(),
            'daemon' => [
                'supervisor' => Process::isRunning(Paths::supervisorPid()),
                'mqtt' => Process::isRunning(Paths::mqttPid()),
                'http' => Process::isRunning(Paths::httpPid()),
                'lock' => $this->plugin->lock->read(),
            ],
            'transports' => [
                'mqtt' => $this->plugin->config->bool('MQTT_ENABLED'),
                'http' => $this->plugin->config->bool('HTTP_ENABLED'),
                'api' => $this->plugin->config->bool('API_ENABLED'),
            ],
            'topics' => $this->plugin->topics(),
            'state' => $state,
        ]);
    }

    private function interfaces(): int
    {
        $detected = $this->plugin->interfaces->detect();
        $selected = $this->plugin->interfaces->selected($this->plugin->config);

        foreach ($detected as $index => $interface) {
            $detected[$index]['selected'] = in_array((string) $interface['name'], $selected, true);
        }

        return $this->write([
            'ok' => true,
            'interfaces' => $detected,
            'selected' => $selected,
            'macs' => $this->plugin->interfaces->macs($selected),
        ]);
    }

    private function vms(): int
    {
        $list = $this->plugin->vms->list();

        return $this->write($list, $list['ok'] ? 0 : 2);
    }

    private function docker(): int
    {
        $list = $this->plugin->docker->list();

        return $this->write($list, $list['ok'] ? 0 : 2);
    }

    private function testWol(): int
    {
        $dryRun = !$this->flag('apply');
        $selected = $this->plugin->interfaces->selected($this->plugin->config);
        $results = $this->plugin->interfaces->applyWol($selected, $dryRun);

        return $this->write([
            'ok' => Interfaces::anyReady($results),
            'dry_run' => $dryRun,
            'selected' => $selected,
            'results' => $results,
            'macs' => $this->plugin->interfaces->macs($selected),
        ], Interfaces::anyReady($results) ? 0 : 2);
    }

    private function sleep(): int
    {
        $result = $this->plugin->request->submit('cli', $this->flag('force'), $this->dryRun());

        return $this->write($result, $result['ok'] ? 0 : 2);
    }

    private function testCycle(): int
    {
        $dryRun = $this->flag('apply') ? false : true;
        $result = $this->plugin->request->submit('ui', $this->flag('force'), $dryRun, true);

        return $this->write($result, $result['ok'] ? 0 : 2);
    }

    private function recover(): int
    {
        $result = $this->plugin->sequence->recover();

        return $this->write($result, $result['ok'] ? 0 : 2);
    }

    private function cancel(): int
    {
        $cancelled = $this->plugin->request->cancel();

        return $this->write([
            'ok' => $cancelled,
            'stage' => $cancelled ? 'idle' : 'busy',
            'reason' => $cancelled ? '' : 'a sleep sequence is still running',
        ], $cancelled ? 0 : 2);
    }

    private function refresh(): int
    {
        $arrayState = $this->plugin->unraid->arrayState();
        $this->plugin->state->patch(['array_state' => $arrayState]);

        return $this->write(['ok' => true, 'array_state' => $arrayState]);
    }

    private function httpAddress(): int
    {
        echo Http::serverAddress($this->plugin->config) . "\n";

        return 0;
    }

    private function httpToken(): int
    {
        $token = Config::ensureHttpToken();

        return $this->write([
            'ok' => true,
            'configured' => $token !== '',
            'bytes' => strlen($token),
        ]);
    }

    private function httpState(): int
    {
        $listening = $this->flag('on') && !$this->flag('off');
        $current = $this->plugin->state->read();
        $online = $listening || truthy($current['mqtt_connected'] ?? false);

        $this->plugin->state->patch([
            'http_listening' => $listening,
            'listener' => $online ? 'online' : 'offline',
        ]);

        return $this->write(['ok' => true, 'http_listening' => $listening, 'listener' => $online ? 'online' : 'offline']);
    }

    private function showToken(): int
    {
        return $this->write([
            'ok' => true,
            'token' => Config::ensureHttpToken(),
        ]);
    }

    private function mqttRemove(): int
    {
        $host = trim($this->plugin->config->get('MQTT_HOST'));

        if ($host === '') {
            return $this->write(['ok' => true, 'skipped' => true, 'reason' => 'no broker host configured']);
        }

        $client = new PhpMqttAdapter($this->plugin->config, $this->plugin->logger);

        try {
            $client->connect();
        } catch (\Throwable $throwable) {
            $this->plugin->logger->warn('Could not connect to remove MQTT discovery', [
                'error' => $throwable->getMessage(),
            ]);

            return $this->write(['ok' => false, 'error' => 'could not connect to the broker'], 2);
        }

        try {
            $removal = $this->plugin->discovery->remove($client);
            $client->publish($this->plugin->config->mqttPrefix() . '/availability', 'offline', 1, true);
        } finally {
            try {
                $client->disconnect();
            } catch (\Throwable) {
                // Best effort while uninstalling.
            }
        }

        return $this->write($removal, $removal['ok'] ? 0 : 2);
    }

    private function config(): int
    {
        $result = Validator::validate($this->plugin->config->all(), Config::loadSecrets());

        return $this->write([
            'ok' => $result['errors'] === [],
            'errors' => $result['errors'],
            'warnings' => $result['warnings'],
            'values' => $result['values'],
        ], $result['errors'] === [] ? 0 : 2);
    }

    private function sequence(): int
    {
        $requestId = $this->options['request'] ?? 'cli-' . bin2hex(random_bytes(4));
        $source = $this->options['source'] ?? 'cli';

        $result = $this->plugin->sequence->run(
            $requestId,
            $source,
            $this->flag('force'),
            $this->dryRun(),
            $this->flag('skip-suspend')
        );

        return $this->write($result, $result['ok'] ? 0 : 2);
    }

    private function unknown(string $command): int
    {
        return $this->write([
            'ok' => false,
            'error' => 'unknown command: ' . $command,
            'usage' => self::usage(),
        ], 2);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function write(array $data, int $code = 0): int
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        echo ($json === false ? '{"ok":false,"error":"cannot encode output"}' : $json) . "\n";

        return $code;
    }

    private function option(string $key): ?string
    {
        return $this->options[$key] ?? null;
    }

    private function flag(string $key): bool
    {
        return $this->flags[$key] ?? false;
    }

    private function dryRun(): bool
    {
        return $this->flag('dry-run') || truthy(getenv('HA_S3_SLEEP_DRY_RUN'));
    }
}
