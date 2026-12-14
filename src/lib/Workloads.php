<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Records what the plugin stopped and restores only that.
 *
 * The record is written before the first stop and updated after every
 * successful stop, so a crash or power loss during the sequence leaves an
 * accurate list (in RAM) of workloads that need restoring.
 */
class Workloads
{
    private string $file;

    /** @var callable(int): void */
    private $sleep;

    public function __construct(
        private Vms $vms,
        private Docker $docker,
        private Logger $logger,
        ?string $file = null,
        ?callable $sleep = null,
    ) {
        $this->file = $file ?? Paths::workloadsFile();
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    public function exists(): bool
    {
        return is_file($this->file);
    }

    /**
     * @return array<string, mixed>
     */
    public function read(): array
    {
        $data = Fs::readJson($this->file) ?? [];

        return [
            'request_id' => (string) ($data['request_id'] ?? ''),
            'created_at' => (string) ($data['created_at'] ?? ''),
            'vms_error' => (string) ($data['vms_error'] ?? ''),
            'docker_error' => (string) ($data['docker_error'] ?? ''),
            'vms' => is_array($data['vms'] ?? null) ? array_values($data['vms']) : [],
            'docker' => is_array($data['docker'] ?? null) ? array_values($data['docker']) : [],
        ];
    }

    /**
     * Write the plan before anything is stopped.
     *
     * @return array<string, mixed>
     */
    public function record(Config $config, string $requestId): array
    {
        $record = [
            'request_id' => $requestId,
            'created_at' => nowIso(),
            'vms_error' => '',
            'docker_error' => '',
            'vms' => [],
            'docker' => [],
        ];

        $vmMode = $config->get('VM_MODE');

        if ($vmMode !== 'none') {
            $list = $this->vms->list();

            if (!$list['ok']) {
                $record['vms_error'] = $list['error'];
                $this->logger->warn('Cannot list VMs', ['error' => $list['error']]);
            } else {
                foreach ($this->selectVms($list['vms'], $config) as $index => $vm) {
                    $record['vms'][] = [
                        'name' => $vm['name'],
                        'mode' => $vmMode,
                        'order' => $index,
                        'stopped' => false,
                        'error' => '',
                    ];
                }
            }
        }

        $dockerMode = $config->get('DOCKER_MODE');

        if ($dockerMode !== 'none') {
            $list = $this->docker->list();

            if (!$list['ok']) {
                $record['docker_error'] = $list['error'];
                $this->logger->warn('Cannot list containers', ['error' => $list['error']]);
            } else {
                $order = $this->startOrderMap($list['containers']);

                foreach ($this->selectContainers($list['containers'], $config) as $container) {
                    $name = (string) $container['name'];
                    $record['docker'][] = [
                        'name' => $name,
                        'id' => (string) ($container['id'] ?? ''),
                        'mode' => $dockerMode,
                        'order' => $order[$name] ?? 0,
                        'stopped' => false,
                        'error' => '',
                    ];
                }
            }
        }

        $this->save($record);
        $this->logger->debug('Recorded workloads', [
            'vms' => array_column($record['vms'], 'name'),
            'docker' => array_column($record['docker'], 'name'),
        ]);

        return $record;
    }

    /**
     * Stop everything in the record.
     *
     * @return array{ok: bool, failures: list<array{kind: string, name: string, error: string}>, stopped: int}
     */
    public function stopAll(Config $config, bool $dryRun = false): array
    {
        if (!$this->exists()) {
            $this->record($config, '');
        }

        $record = $this->read();
        $failures = [];
        $stopped = 0;

        if ($config->get('VM_MODE') !== 'none') {
            $policy = $config->get('VM_FAILURE_POLICY');

            if ($record['vms_error'] !== '') {
                $failures[] = ['kind' => 'vm', 'name' => '', 'error' => $record['vms_error']];
                $this->logger->warn('VM stop skipped: listing failed', ['error' => $record['vms_error']]);

                if ($policy === 'abort') {
                    return ['ok' => false, 'failures' => $failures, 'stopped' => $stopped];
                }
            } else {
                foreach ($record['vms'] as $item) {
                    if (!empty($item['stopped'])) {
                        continue;
                    }

                    $result = $this->vms->stop(
                        $item,
                        (string) ($item['mode'] ?? 'none'),
                        $config->int('VM_TIMEOUT'),
                        $config->bool('VM_FORCE_OFF'),
                        $dryRun
                    );

                    if ($result['ok'] && !$result['skipped']) {
                        $stopped++;
                        $this->updateItem('vms', (string) $item['name'], ['stopped' => true]);
                    } elseif (!$result['ok']) {
                        $failures[] = ['kind' => 'vm', 'name' => (string) $item['name'], 'error' => $result['error']];
                        $this->updateItem('vms', (string) $item['name'], ['error' => $result['error']]);
                        $this->logger->warn('VM stop failed', ['vm' => $item['name'], 'error' => $result['error']]);

                        if ($policy === 'abort') {
                            return ['ok' => false, 'failures' => $failures, 'stopped' => $stopped];
                        }
                    }
                }
            }
        }

        if ($config->get('DOCKER_MODE') !== 'none') {
            $policy = $config->get('DOCKER_FAILURE_POLICY');

            if ($record['docker_error'] !== '') {
                $failures[] = ['kind' => 'docker', 'name' => '', 'error' => $record['docker_error']];
                $this->logger->warn('Docker stop skipped: listing failed', ['error' => $record['docker_error']]);

                if ($policy === 'abort') {
                    return ['ok' => false, 'failures' => $failures, 'stopped' => $stopped];
                }
            } else {
                foreach ($this->dockerStopOrder($record['docker']) as $item) {
                    if (!empty($item['stopped'])) {
                        continue;
                    }

                    $result = $this->docker->stop(
                        (string) $item['name'],
                        (string) ($item['mode'] ?? 'none'),
                        $config->int('DOCKER_TIMEOUT'),
                        $dryRun
                    );

                    if ($result['ok'] && !$result['skipped']) {
                        $stopped++;
                        $this->updateItem('docker', (string) $item['name'], ['stopped' => true]);
                    } elseif (!$result['ok']) {
                        $failures[] = ['kind' => 'docker', 'name' => (string) $item['name'], 'error' => $result['error']];
                        $this->updateItem('docker', (string) $item['name'], ['error' => $result['error']]);
                        $this->logger->warn('Container stop failed', ['container' => $item['name'], 'error' => $result['error']]);

                        if ($policy === 'abort') {
                            return ['ok' => false, 'failures' => $failures, 'stopped' => $stopped];
                        }
                    }
                }
            }
        }

        return ['ok' => true, 'failures' => $failures, 'stopped' => $stopped];
    }

    /**
     * Restore only the items this plugin actually stopped.
     *
     * @return array{ok: bool, failures: list<array{kind: string, name: string, error: string}>, restored: int}
     */
    public function restoreAll(Config $config, bool $dryRun = false): array
    {
        if (!$this->exists()) {
            return ['ok' => true, 'failures' => [], 'restored' => 0];
        }

        $record = $this->read();
        $failures = [];
        $restored = 0;

        if ($config->get('DOCKER_MODE') !== 'none') {
            $items = array_values(array_filter(
                $record['docker'],
                static fn (array $item): bool => !empty($item['stopped'])
            ));
            usort($items, static fn (array $a, array $b): int => ((int) $a['order']) <=> ((int) $b['order']));

            foreach ($items as $index => $item) {
                $name = (string) $item['name'];

                if (!$config->bool('DOCKER_RESTORE')) {
                    $this->updateItem('docker', $name, ['stopped' => false, 'error' => 'restore disabled']);
                    continue;
                }

                $result = $this->docker->restore($name, (string) ($item['mode'] ?? 'none'), $dryRun);

                if ($result['ok']) {
                    $restored++;
                    $this->updateItem('docker', $name, ['stopped' => false]);
                } else {
                    $failures[] = ['kind' => 'docker', 'name' => $name, 'error' => $result['error']];
                    $this->updateItem('docker', $name, ['error' => $result['error']]);
                    $this->logger->warn('Container restore failed', ['container' => $name, 'error' => $result['error']]);
                }

                if ($config->int('DOCKER_START_GAP') > 0 && $index < count($items) - 1) {
                    ($this->sleep)($config->int('DOCKER_START_GAP'));
                }
            }
        }

        if ($config->get('VM_MODE') !== 'none') {
            $items = array_values(array_filter(
                $record['vms'],
                static fn (array $item): bool => !empty($item['stopped'])
            ));
            usort($items, static fn (array $a, array $b): int => ((int) $a['order']) <=> ((int) $b['order']));

            foreach ($items as $item) {
                $name = (string) $item['name'];

                if (!$config->bool('VM_RESTORE')) {
                    $this->updateItem('vms', $name, ['stopped' => false, 'error' => 'restore disabled']);
                    continue;
                }

                $result = $this->vms->restore($item, (string) ($item['mode'] ?? 'none'), $dryRun);

                if ($result['ok']) {
                    $restored++;
                    $this->updateItem('vms', $name, ['stopped' => false]);
                } else {
                    $failures[] = ['kind' => 'vm', 'name' => $name, 'error' => $result['error']];
                    $this->updateItem('vms', $name, ['error' => $result['error']]);
                    $this->logger->warn('VM restore failed', ['vm' => $name, 'error' => $result['error']]);
                }
            }
        }

        return ['ok' => $failures === [], 'failures' => $failures, 'restored' => $restored];
    }

    public function hasStopped(): bool
    {
        $record = $this->read();

        foreach (['vms', 'docker'] as $kind) {
            foreach ($record[$kind] as $item) {
                if (!empty($item['stopped'])) {
                    return true;
                }
            }
        }

        return false;
    }

    public function clear(): void
    {
        Fs::remove($this->file);
    }

    /**
     * @param list<array<string, mixed>> $vms
     * @return list<array<string, mixed>>
     */
    public function selectVms(array $vms, Config $config): array
    {
        $include = Fs::readLines(Paths::vmInclude());
        $exclude = Fs::readLines(Paths::vmExclude());
        $onlySelected = $config->get('VM_SELECTION') === 'selected';
        $selected = [];

        foreach ($vms as $vm) {
            $name = (string) ($vm['name'] ?? '');

            if (empty($vm['running']) || in_array($name, $exclude, true)) {
                continue;
            }

            if ($onlySelected && !in_array($name, $include, true)) {
                continue;
            }

            $selected[] = $vm;
        }

        return $selected;
    }

    /**
     * @param list<array<string, mixed>> $containers
     * @return list<array<string, mixed>>
     */
    public function selectContainers(array $containers, Config $config): array
    {
        $include = Fs::readLines(Paths::dockerInclude());
        $exclude = Fs::readLines(Paths::dockerExclude());
        $onlySelected = $config->get('DOCKER_SELECTION') === 'selected';
        $selected = [];

        foreach ($containers as $container) {
            $name = (string) ($container['name'] ?? '');

            if (empty($container['running']) || in_array($name, $exclude, true)) {
                continue;
            }

            if ($onlySelected && !in_array($name, $include, true)) {
                continue;
            }

            $selected[] = $container;
        }

        return $selected;
    }

    /**
     * Map container name to its autostart position.
     *
     * @param list<array<string, mixed>> $containers
     * @return array<string, int>
     */
    private function startOrderMap(array $containers): array
    {
        $order = [];

        foreach ($this->docker->startOrder() as $index => $name) {
            $order[$name] = $index;
        }

        $next = count($order);

        foreach ($containers as $container) {
            $name = (string) ($container['name'] ?? '');

            if ($name !== '' && !isset($order[$name])) {
                $order[$name] = $next++;
            }
        }

        return $order;
    }

    /**
     * Stop order: custom docker-order.list first (top = stopped first), then
     * everything else in reverse autostart order.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function dockerStopOrder(array $items): array
    {
        $byName = [];

        foreach ($items as $item) {
            $byName[(string) $item['name']] = $item;
        }

        $ordered = [];

        foreach (Fs::readLines(Paths::dockerOrder()) as $name) {
            if (isset($byName[$name])) {
                $ordered[$name] = $byName[$name];
                unset($byName[$name]);
            }
        }

        $remaining = array_values($byName);
        usort($remaining, static fn (array $a, array $b): int => ((int) $b['order']) <=> ((int) $a['order']));

        return array_merge(array_values($ordered), $remaining);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function save(array $record): void
    {
        Fs::writeJson($this->file, $record, 0600);
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function updateItem(string $kind, string $name, array $changes): void
    {
        $record = $this->read();

        foreach ($record[$kind] as $index => $item) {
            if ((string) $item['name'] === $name) {
                $record[$kind][$index] = array_replace($item, $changes);
                break;
            }
        }

        $this->save($record);
    }
}
