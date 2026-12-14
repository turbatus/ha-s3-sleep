<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Docker container control through the docker CLI.
 */
class Docker
{
    private string $autostartFile;

    public function __construct(
        private Runner $runner,
        private Logger $logger,
        ?string $autostartFile = null,
    ) {
        $this->autostartFile = $autostartFile ?? '/var/lib/docker/unraid-autostart';
    }

    public function available(): bool
    {
        return $this->runner->exists('docker');
    }

    /**
     * @return array{ok: bool, error: string, containers: list<array<string, mixed>>}
     */
    public function list(): array
    {
        if (!$this->available()) {
            return ['ok' => false, 'error' => 'docker is not installed', 'containers' => []];
        }

        $result = $this->runner->run(['docker', 'ps', '-a', '--format', '{{json .}}'], 20);

        if (!$result->ok()) {
            return ['ok' => false, 'error' => $result->lastError(), 'containers' => []];
        }

        $containers = [];

        foreach (preg_split('/\r\n|\r|\n/', $result->stdout) ?: [] as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $entry = json_decode($line, true);

            if (!is_array($entry)) {
                continue;
            }

            $name = trim((string) ($entry['Names'] ?? $entry['Name'] ?? ''));

            if ($name === '' || !Validator::isSafeName($name)) {
                continue;
            }

            $state = strtolower(trim((string) ($entry['State'] ?? 'unknown')));
            $running = in_array($state, ['running', 'restarting'], true);
            $paused = $state === 'paused' || str_contains(strtolower((string) ($entry['Status'] ?? '')), '(paused)');

            $containers[] = [
                'name' => $name,
                'id' => (string) ($entry['ID'] ?? ''),
                'state' => $state,
                'status' => (string) ($entry['Status'] ?? ''),
                'running' => $running,
                'paused' => $paused,
            ];
        }

        return ['ok' => true, 'error' => '', 'containers' => $containers];
    }

    /**
     * Unraid's autostart list, in start order.
     *
     * @return list<string>
     */
    public function startOrder(): array
    {
        $names = [];

        foreach (Fs::readLines($this->autostartFile) as $line) {
            if (Validator::isSafeName($line) && !in_array($line, $names, true)) {
                $names[] = $line;
            }
        }

        return $names;
    }

    /**
     * @return array{name: string, ok: bool, skipped: bool, action: string, error: string}
     */
    public function stop(string $name, string $mode, int $timeout, bool $dryRun = false): array
    {
        $result = ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => '', 'error' => ''];

        if (!Validator::isSafeName($name)) {
            $result['error'] = 'invalid container name';

            return $result;
        }

        if ($mode === 'none') {
            $result['ok'] = true;
            $result['skipped'] = true;
            $result['error'] = 'mode is none';

            return $result;
        }

        $state = $dryRun ? ['running' => true, 'paused' => false] : $this->inspect($name);

        if ($state === null) {
            $result['error'] = 'cannot inspect container';

            return $result;
        }

        if (!empty($state['paused'])) {
            $result['ok'] = true;
            $result['skipped'] = true;
            $result['error'] = 'already paused';

            return $result;
        }

        if (empty($state['running'])) {
            $result['ok'] = true;
            $result['skipped'] = true;
            $result['error'] = 'not running';

            return $result;
        }

        if ($dryRun) {
            $this->logger->info('[dry-run] would stop container', ['container' => $name, 'mode' => $mode]);
            $result['ok'] = true;
            $result['action'] = 'dry-run';

            return $result;
        }

        if ($mode === 'pause') {
            $pause = $this->runner->run(['docker', 'pause', $name], 30);

            if (!$pause->ok()) {
                $result['error'] = $pause->lastError();
                $result['action'] = 'pause';

                return $result;
            }

            $check = $this->inspect($name);

            if ($check !== null && !empty($check['paused'])) {
                $this->logger->info('Container paused', ['container' => $name]);

                return ['name' => $name, 'ok' => true, 'skipped' => false, 'action' => 'pause', 'error' => ''];
            }

            $result['error'] = 'container did not pause';
            $result['action'] = 'pause';

            return $result;
        }

        $stop = $this->runner->run(['docker', 'stop', '-t', (string) max(1, $timeout), $name], $timeout + 30);

        if (!$stop->ok()) {
            $result['error'] = $stop->lastError();
            $result['action'] = 'stop';

            return $result;
        }

        $check = $this->inspect($name);

        if ($check !== null && empty($check['running'])) {
            $this->logger->info('Container stopped', ['container' => $name]);

            return ['name' => $name, 'ok' => true, 'skipped' => false, 'action' => 'stop', 'error' => ''];
        }

        $result['error'] = 'container is still running';
        $result['action'] = 'stop';

        return $result;
    }

    /**
     * @return array{name: string, ok: bool, skipped: bool, action: string, error: string}
     */
    public function restore(string $name, string $mode, bool $dryRun = false): array
    {
        $result = ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => '', 'error' => ''];

        if (!Validator::isSafeName($name)) {
            $result['error'] = 'invalid container name';

            return $result;
        }

        if ($mode === 'none') {
            $result['ok'] = true;
            $result['skipped'] = true;
            $result['error'] = 'mode is none';

            return $result;
        }

        if ($dryRun) {
            $this->logger->info('[dry-run] would restore container', ['container' => $name, 'mode' => $mode]);
            $result['ok'] = true;
            $result['action'] = 'dry-run';

            return $result;
        }

        $state = $this->inspect($name);

        if ($state === null) {
            $result['error'] = 'cannot inspect container';

            return $result;
        }

        if ($mode === 'pause') {
            if (empty($state['paused'])) {
                $result['ok'] = true;
                $result['skipped'] = true;
                $result['error'] = 'not paused';

                return $result;
            }

            $unpause = $this->runner->run(['docker', 'unpause', $name], 30);

            if (!$unpause->ok()) {
                $result['error'] = $unpause->lastError();
                $result['action'] = 'unpause';

                return $result;
            }

            $this->logger->info('Container unpaused', ['container' => $name]);

            return ['name' => $name, 'ok' => true, 'skipped' => false, 'action' => 'unpause', 'error' => ''];
        }

        if (!empty($state['running'])) {
            $result['ok'] = true;
            $result['skipped'] = true;
            $result['error'] = 'already running';

            return $result;
        }

        $start = $this->runner->run(['docker', 'start', $name], 120);

        if (!$start->ok()) {
            $result['error'] = $start->lastError();
            $result['action'] = 'start';

            return $result;
        }

        $this->logger->info('Container started', ['container' => $name]);

        return ['name' => $name, 'ok' => true, 'skipped' => false, 'action' => 'start', 'error' => ''];
    }

    /**
     * @return array{running: bool, paused: bool}|null
     */
    public function inspect(string $name): ?array
    {
        if (!Validator::isSafeName($name)) {
            return null;
        }

        $result = $this->runner->run(
            ['docker', 'inspect', '--format', '{{.State.Running}}|{{.State.Paused}}', $name],
            15
        );

        if (!$result->ok()) {
            return null;
        }

        $line = trim($result->stdout);
        $parts = explode('|', $line);

        if (count($parts) < 2) {
            return null;
        }

        return [
            'running' => strtolower(trim($parts[0])) === 'true',
            'paused' => strtolower(trim($parts[1])) === 'true',
        ];
    }
}
