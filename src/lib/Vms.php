<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * libvirt VM control through virsh.
 *
 * Only running VMs are touched. Already-paused VMs are left alone and are not
 * restored, because the plugin did not stop them.
 */
class Vms
{
    /** @var callable(int): void */
    private $sleep;

    public function __construct(
        private Runner $runner,
        private Logger $logger,
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    public function available(): bool
    {
        return $this->runner->exists('virsh');
    }

    /**
     * @return array{ok: bool, error: string, vms: list<array<string, mixed>>}
     */
    public function list(): array
    {
        if (!$this->available()) {
            return ['ok' => false, 'error' => 'virsh is not installed', 'vms' => []];
        }

        $result = $this->runner->run(['virsh', 'list', '--all', '--name'], 15);

        if (!$result->ok()) {
            return ['ok' => false, 'error' => $result->lastError(), 'vms' => []];
        }

        $vms = [];

        foreach (preg_split('/\r\n|\r|\n/', $result->stdout) ?: [] as $name) {
            $name = trim($name);

            if ($name === '' || !Validator::isSafeName($name)) {
                continue;
            }

            $state = $this->state($name);

            if ($state === '') {
                // The domain disappeared between the list and the query.
                continue;
            }

            $vms[] = [
                'name' => $name,
                'state' => $state,
                'running' => $state === 'running',
                'paused' => in_array($state, ['paused', 'pmsuspended'], true),
                'off' => in_array($state, ['shut off', 'crashed'], true),
            ];
        }

        return ['ok' => true, 'error' => '', 'vms' => $vms];
    }

    public function state(string $name): string
    {
        $result = $this->runner->run(['virsh', 'domstate', $name], 10);

        if (!$result->ok()) {
            $this->logger->debug('virsh domstate failed', ['vm' => $name, 'error' => $result->lastError()]);

            return '';
        }

        $line = preg_split('/\r\n|\r|\n/', trim($result->stdout))[0] ?? '';

        return strtolower(trim($line));
    }

    /**
     * @param array<string, mixed> $vm
     * @return array{name: string, ok: bool, skipped: bool, action: string, error: string}
     */
    public function stop(array $vm, string $mode, int $timeout, bool $forceOff, bool $dryRun = false): array
    {
        $name = (string) ($vm['name'] ?? '');
        $result = ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => '', 'error' => ''];

        if (!Validator::isSafeName($name)) {
            $result['error'] = 'invalid VM name';

            return $result;
        }

        if ($mode === 'none') {
            $result['ok'] = true;
            $result['skipped'] = true;
            $result['error'] = 'mode is none';

            return $result;
        }

        $state = $dryRun ? (string) ($vm['state'] ?? 'running') : $this->state($name);

        if ($state === '') {
            $result['error'] = 'cannot read VM state';

            return $result;
        }

        if (in_array($state, ['paused', 'pmsuspended'], true)) {
            $result['ok'] = true;
            $result['skipped'] = true;
            $result['error'] = 'already paused';

            return $result;
        }

        if (in_array($state, ['shut off', 'crashed'], true)) {
            $result['ok'] = true;
            $result['skipped'] = true;
            $result['error'] = 'not running';

            return $result;
        }

        if ($dryRun) {
            $this->logger->info('[dry-run] would stop VM', ['vm' => $name, 'mode' => $mode]);
            $result['ok'] = true;
            $result['action'] = 'dry-run';

            return $result;
        }

        return match ($mode) {
            'pause' => $this->pause($name),
            'shutdown' => $this->shutdown($name, $timeout, $forceOff),
            'hibernate' => $this->hibernate($name, max(300, $timeout)),
            default => ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => 'none', 'error' => 'unknown VM mode'],
        };
    }

    /**
     * @param array<string, mixed> $vm
     * @return array{name: string, ok: bool, skipped: bool, action: string, error: string}
     */
    public function restore(array $vm, string $mode, bool $dryRun = false): array
    {
        $name = (string) ($vm['name'] ?? '');
        $result = ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => '', 'error' => ''];

        if (!Validator::isSafeName($name)) {
            $result['error'] = 'invalid VM name';

            return $result;
        }

        if ($mode === 'none') {
            $result['ok'] = true;
            $result['skipped'] = true;
            $result['error'] = 'mode is none';

            return $result;
        }

        if ($dryRun) {
            $this->logger->info('[dry-run] would restore VM', ['vm' => $name, 'mode' => $mode]);
            $result['ok'] = true;
            $result['action'] = 'dry-run';

            return $result;
        }

        $state = $this->state($name);

        if ($state === '') {
            $result['error'] = 'cannot read VM state';

            return $result;
        }

        if ($state === 'running') {
            $result['ok'] = true;
            $result['skipped'] = true;
            $result['error'] = 'already running';

            return $result;
        }

        if ($mode === 'pause') {
            if (in_array($state, ['paused', 'pmsuspended'], true)) {
                return $this->resume($name);
            }

            $result['error'] = 'VM is ' . $state . ', cannot resume';

            return $result;
        }

        if (in_array($state, ['paused', 'pmsuspended'], true)) {
            return $this->resume($name);
        }

        return $this->start($name);
    }

    /**
     * @return array{name: string, ok: bool, skipped: bool, action: string, error: string}
     */
    private function pause(string $name): array
    {
        $result = $this->runner->run(['virsh', 'suspend', $name], 30);

        if (!$result->ok()) {
            return ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => 'suspend', 'error' => $result->lastError()];
        }

        $this->logger->info('VM paused', ['vm' => $name]);

        return ['name' => $name, 'ok' => true, 'skipped' => false, 'action' => 'suspend', 'error' => ''];
    }

    /**
     * @return array{name: string, ok: bool, skipped: bool, action: string, error: string}
     */
    private function shutdown(string $name, int $timeout, bool $forceOff): array
    {
        $result = $this->runner->run(['virsh', 'shutdown', $name], 30);

        if (!$result->ok()) {
            return ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => 'shutdown', 'error' => $result->lastError()];
        }

        $deadline = microtime(true) + max(1, $timeout);

        while (microtime(true) < $deadline) {
            $state = $this->state($name);

            if (in_array($state, ['shut off', 'crashed'], true)) {
                $this->logger->info('VM shut down', ['vm' => $name]);

                return ['name' => $name, 'ok' => true, 'skipped' => false, 'action' => 'shutdown', 'error' => ''];
            }

            ($this->sleep)(2);
        }

        if (!$forceOff) {
            return [
                'name' => $name,
                'ok' => false,
                'skipped' => false,
                'action' => 'shutdown',
                'error' => 'graceful shutdown timed out after ' . $timeout . 's',
            ];
        }

        $destroy = $this->runner->run(['virsh', 'destroy', $name], 30);

        if (!$destroy->ok()) {
            return ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => 'destroy', 'error' => $destroy->lastError()];
        }

        $this->logger->warn('VM forced off after shutdown timeout', ['vm' => $name, 'timeout' => $timeout]);

        return ['name' => $name, 'ok' => true, 'skipped' => false, 'action' => 'destroy', 'error' => ''];
    }

    /**
     * @return array{name: string, ok: bool, skipped: bool, action: string, error: string}
     */
    private function hibernate(string $name, int $timeout): array
    {
        $result = $this->runner->run(['virsh', 'managedsave', $name], $timeout);

        if (!$result->ok()) {
            return ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => 'managedsave', 'error' => $result->lastError()];
        }

        $this->logger->info('VM state saved', ['vm' => $name]);

        return ['name' => $name, 'ok' => true, 'skipped' => false, 'action' => 'managedsave', 'error' => ''];
    }

    /**
     * @return array{name: string, ok: bool, skipped: bool, action: string, error: string}
     */
    private function resume(string $name): array
    {
        $result = $this->runner->run(['virsh', 'resume', $name], 60);

        if (!$result->ok()) {
            return ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => 'resume', 'error' => $result->lastError()];
        }

        $this->logger->info('VM resumed', ['vm' => $name]);

        return ['name' => $name, 'ok' => true, 'skipped' => false, 'action' => 'resume', 'error' => ''];
    }

    /**
     * @return array{name: string, ok: bool, skipped: bool, action: string, error: string}
     */
    private function start(string $name): array
    {
        $result = $this->runner->run(['virsh', 'start', $name], 180);

        if (!$result->ok()) {
            return ['name' => $name, 'ok' => false, 'skipped' => false, 'action' => 'start', 'error' => $result->lastError()];
        }

        $this->logger->info('VM started', ['vm' => $name]);

        return ['name' => $name, 'ok' => true, 'skipped' => false, 'action' => 'start', 'error' => ''];
    }
}
