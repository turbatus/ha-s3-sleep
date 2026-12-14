<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Composition root shared by the CLI, HTTP child, MQTT child and the WebGUI.
 *
 * Everything is built from one Config so a daemon restart picks up saved
 * settings; tests can inject the pieces they care about.
 */
class Plugin
{
    public Config $config;
    public Logger $logger;
    public Runner $runner;
    public State $state;
    public Lock $lock;
    public Unraid $unraid;
    public Interfaces $interfaces;
    public Prechecks $prechecks;
    public Storage $storage;
    public Vms $vms;
    public Docker $docker;
    public Workloads $workloads;
    public Power $power;
    public Sequence $sequence;
    public Request $request;
    public Discovery $discovery;
    public Mqtt $mqtt;

    public function __construct(?Config $config = null, ?Logger $logger = null, ?Runner $runner = null)
    {
        $this->config = $config ?? Config::load();
        $this->logger = $logger ?? Logger::fromConfig($this->config);
        $this->runner = $runner ?? new Runner();
        $this->state = new State();
        $this->lock = new Lock();
        $this->unraid = new Unraid($this->runner, $this->logger);
        $this->interfaces = new Interfaces($this->runner, $this->logger);
        $this->prechecks = new Prechecks($this->config, $this->unraid, $this->logger);
        $this->storage = new Storage($this->runner, $this->unraid, $this->logger);
        $this->vms = new Vms($this->runner, $this->logger);
        $this->docker = new Docker($this->runner, $this->logger);
        $this->workloads = new Workloads($this->vms, $this->docker, $this->logger);
        $this->power = new Power($this->logger);
        $this->sequence = new Sequence(
            $this->config,
            $this->state,
            $this->logger,
            $this->lock,
            $this->prechecks,
            $this->storage,
            $this->interfaces,
            $this->workloads,
            $this->power
        );
        $this->request = new Request(
            $this->config,
            $this->logger,
            $this->lock,
            $this->runner,
            $this->state
        );
        $this->discovery = new Discovery($this->config, $this->logger);
        $this->mqtt = new Mqtt(
            $this->config,
            $this->state,
            $this->logger,
            $this->request,
            $this->discovery,
            $this->interfaces
        );
    }

    /**
     * @return array<string, string>
     */
    public function topics(): array
    {
        $prefix = $this->config->mqttPrefix();

        return [
            'command' => $prefix . '/sleep/set',
            'state' => $prefix . '/state',
            'availability' => $prefix . '/availability',
            'macs' => $prefix . '/macs',
            'discovery' => $this->config->discoveryPrefix(),
        ];
    }
}
