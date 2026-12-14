<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Single source of truth for every configuration field.
 *
 * The settings page, the validator and the CLI all render/consume this schema,
 * so a new option only has to be added here (plus the code that uses it).
 */
final class Schema
{
    /**
     * @return array<string, string>
     */
    public static function sections(): array
    {
        return [
            'general' => 'Service',
            'mqtt' => 'MQTT',
            'http' => 'HTTP',
            'api' => 'Unraid API (optional, read-only)',
            'prechecks' => 'Sleep pre-checks',
            'vms' => 'Virtual machines',
            'docker' => 'Docker containers',
            'wol' => 'Wake-on-LAN',
            'spindown' => 'Disk spindown',
            'logging' => 'Logging',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function fields(): array
    {
        $yesNo = ['yes' => 'Yes', 'no' => 'No'];

        return [
            // ---------------------------------------------------------- general
            'SERVICE' => [
                'section' => 'general',
                'type' => 'bool',
                'default' => 'yes',
                'label' => 'Enable the sleep listener',
                'help' => 'When disabled the daemon stops and both transports are off. Wake-on-LAN is left as configured.',
            ],
            'SLEEP_DELAY' => [
                'section' => 'general',
                'type' => 'int',
                'default' => '10',
                'min' => 0,
                'max' => 3600,
                'label' => 'Delay before sleeping',
                'suffix' => 'seconds',
                'help' => 'Time between accepting a request and stopping workloads. Gives Home Assistant and the network time to settle.',
            ],
            'PURGE_ON_UNINSTALL' => [
                'section' => 'general',
                'type' => 'bool',
                'default' => 'no',
                'label' => 'Delete settings on uninstall',
                'help' => 'Off keeps /boot/config/plugins/ha-s3-sleep so a reinstall keeps its configuration, secrets and selection lists.',
            ],

            // ------------------------------------------------------------- mqtt
            'MQTT_ENABLED' => [
                'section' => 'mqtt',
                'type' => 'bool',
                'default' => 'yes',
                'label' => 'Enable MQTT',
                'help' => 'Primary transport. Needs a host below; otherwise the listener stays idle.',
            ],
            'MQTT_HOST' => [
                'section' => 'mqtt',
                'type' => 'host',
                'default' => '',
                'label' => 'Broker host',
                'placeholder' => '192.168.1.10 or mqtt.local',
                'help' => 'Hostname or IP address of the MQTT broker.',
            ],
            'MQTT_PORT' => [
                'section' => 'mqtt',
                'type' => 'port',
                'default' => '1883',
                'label' => 'Broker port',
            ],
            'MQTT_USER' => [
                'section' => 'mqtt',
                'type' => 'text',
                'default' => '',
                'label' => 'Username',
                'autocomplete' => 'off',
            ],
            'MQTT_TLS' => [
                'section' => 'mqtt',
                'type' => 'bool',
                'default' => 'no',
                'label' => 'Use TLS',
                'help' => 'Enables TLS with peer and hostname verification. Port 8883 is common.',
            ],
            'MQTT_CAFILE' => [
                'section' => 'mqtt',
                'type' => 'path',
                'default' => '',
                'label' => 'CA certificate file',
                'help' => 'Optional path to a PEM CA file for a self-signed broker. Empty uses the system trust store.',
                'placeholder' => '/boot/config/plugins/ha-s3-sleep/ca.pem',
            ],
            'MQTT_CLIENT_ID' => [
                'section' => 'mqtt',
                'type' => 'text',
                'default' => '',
                'label' => 'Client ID',
                'placeholder' => 'ha-s3-sleep-<hostname>',
                'help' => 'Must be unique on the broker. Empty uses ha-s3-sleep-<hostname>.',
            ],
            'MQTT_PREFIX' => [
                'section' => 'mqtt',
                'type' => 'topic',
                'default' => '',
                'label' => 'Topic prefix',
                'placeholder' => 'unraid/<hostname>',
                'help' => 'Commands arrive on <prefix>/sleep/set and state is published on <prefix>/state. Empty uses unraid/<hostname>.',
            ],
            'MQTT_DISCOVERY' => [
                'section' => 'mqtt',
                'type' => 'bool',
                'default' => 'yes',
                'label' => 'Home Assistant discovery',
                'help' => 'Creates a Sleep button and status sensors in Home Assistant. Removing it on uninstall is automatic.',
            ],
            'MQTT_DISCOVERY_PREFIX' => [
                'section' => 'mqtt',
                'type' => 'topic',
                'default' => 'homeassistant',
                'label' => 'Discovery prefix',
                'help' => 'Home Assistant default is homeassistant.',
            ],

            // ------------------------------------------------------------- http
            'HTTP_ENABLED' => [
                'section' => 'http',
                'type' => 'bool',
                'default' => 'no',
                'label' => 'Enable HTTP API',
                'help' => 'Optional secondary transport. Off by default; bind to localhost unless you have a reason not to.',
            ],
            'HTTP_PORT' => [
                'section' => 'http',
                'type' => 'port',
                'default' => '8765',
                'label' => 'Listen port',
            ],
            'HTTP_BIND' => [
                'section' => 'http',
                'type' => 'ip',
                'default' => '127.0.0.1',
                'label' => 'Bind address',
                'help' => '127.0.0.1 only accepts local connections. 0.0.0.0 exposes the API on every interface; use an allowlist and TLS reverse proxy if you do.',
            ],
            'HTTP_ALLOWLIST' => [
                'section' => 'http',
                'type' => 'cidrlist',
                'default' => '',
                'label' => 'IP allowlist',
                'placeholder' => '192.168.1.0/24, 10.0.0.5',
                'help' => 'Optional comma-separated IPs or CIDRs. Empty allows every source address. Checked before the token.',
            ],

            // -------------------------------------------------------------- api
            'API_ENABLED' => [
                'section' => 'api',
                'type' => 'bool',
                'default' => 'no',
                'label' => 'Enable Unraid API status',
                'help' => 'Read-only enrichment for the dashboard. Local files and CLIs stay authoritative; v1 never performs API mutations.',
            ],
            'API_URL' => [
                'section' => 'api',
                'type' => 'url',
                'default' => 'http://127.0.0.1/graphql',
                'label' => 'GraphQL endpoint',
                'help' => 'Plain HTTP is allowed for loopback only; remote endpoints must use HTTPS.',
            ],
            'API_TIMEOUT' => [
                'section' => 'api',
                'type' => 'int',
                'default' => '5',
                'min' => 1,
                'max' => 30,
                'label' => 'Timeout',
                'suffix' => 'seconds',
            ],

            // -------------------------------------------------------- prechecks
            'PRECHECK_PARITY' => [
                'section' => 'prechecks',
                'type' => 'bool',
                'default' => 'yes',
                'label' => 'Refuse while parity is running',
                'help' => 'Covers parity check, resync, rebuild, recovery and reshape.',
            ],
            'PRECHECK_PARITY_MODE' => [
                'section' => 'prechecks',
                'type' => 'enum',
                'default' => 'refuse',
                'options' => ['refuse' => 'Refuse immediately', 'wait' => 'Wait for it to finish'],
                'label' => 'Parity behaviour',
            ],
            'PRECHECK_PARITY_FORCE' => [
                'section' => 'prechecks',
                'type' => 'bool',
                'default' => 'no',
                'label' => 'Allow override',
                'help' => 'When on, the request may pass the check explicitly with force=1 (HTTP / UI). Normal MQTT presses still refuse.',
            ],
            'PRECHECK_MOVER' => [
                'section' => 'prechecks',
                'type' => 'bool',
                'default' => 'yes',
                'label' => 'Refuse while mover is running',
            ],
            'PRECHECK_MOVER_MODE' => [
                'section' => 'prechecks',
                'type' => 'enum',
                'default' => 'refuse',
                'options' => ['refuse' => 'Refuse immediately', 'wait' => 'Wait for it to finish'],
                'label' => 'Mover behaviour',
            ],
            'PRECHECK_MOVER_FORCE' => [
                'section' => 'prechecks',
                'type' => 'bool',
                'default' => 'no',
                'label' => 'Allow override',
            ],
            'PRECHECK_DISK' => [
                'section' => 'prechecks',
                'type' => 'bool',
                'default' => 'yes',
                'label' => 'Refuse during heavy disk writes',
            ],
            'PRECHECK_DISK_MODE' => [
                'section' => 'prechecks',
                'type' => 'enum',
                'default' => 'wait',
                'options' => ['refuse' => 'Refuse immediately', 'wait' => 'Wait for writes to settle'],
                'label' => 'Disk-write behaviour',
            ],
            'PRECHECK_DISK_FORCE' => [
                'section' => 'prechecks',
                'type' => 'bool',
                'default' => 'no',
                'label' => 'Allow override',
            ],
            'PRECHECK_DISK_KBPS' => [
                'section' => 'prechecks',
                'type' => 'int',
                'default' => '1024',
                'min' => 0,
                'max' => 1048576,
                'label' => 'Write threshold',
                'suffix' => 'KB/s',
                'help' => 'Sustained writes above this across whole disks count as heavy activity. 0 disables the threshold but keeps sampling.',
            ],
            'PRECHECK_DISK_SAMPLE_S' => [
                'section' => 'prechecks',
                'type' => 'int',
                'default' => '5',
                'min' => 1,
                'max' => 60,
                'label' => 'Sample window',
                'suffix' => 'seconds',
            ],
            'PRECHECK_WAIT_MAX_S' => [
                'section' => 'prechecks',
                'type' => 'int',
                'default' => '600',
                'min' => 0,
                'max' => 7200,
                'label' => 'Maximum wait',
                'suffix' => 'seconds',
                'help' => 'Upper bound for every wait-style pre-check.',
            ],

            // -------------------------------------------------------------- vms
            'VM_MODE' => [
                'section' => 'vms',
                'type' => 'enum',
                'default' => 'none',
                'options' => [
                    'none' => 'Leave VMs alone',
                    'pause' => 'Pause (suspend/resume)',
                    'shutdown' => 'Shut down gracefully',
                    'hibernate' => 'Save state (managedsave)',
                ],
                'label' => 'VM handling',
                'help' => 'Pause is fastest but keeps RAM allocated. Shutdown is clean but slow. Save state survives without power but can be slow and is sensitive to passthrough hardware.',
            ],
            'VM_SELECTION' => [
                'section' => 'vms',
                'type' => 'enum',
                'default' => 'all',
                'options' => ['all' => 'All running VMs except excluded', 'selected' => 'Only the selected VMs'],
                'label' => 'Which VMs',
            ],
            'VM_TIMEOUT' => [
                'section' => 'vms',
                'type' => 'int',
                'default' => '90',
                'min' => 10,
                'max' => 1800,
                'label' => 'Shutdown timeout',
                'suffix' => 'seconds',
            ],
            'VM_FORCE_OFF' => [
                'section' => 'vms',
                'type' => 'bool',
                'default' => 'yes',
                'label' => 'Force off after timeout',
                'help' => 'Runs virsh destroy (hard power off) when a graceful shutdown exceeds the timeout. Can lose guest data; disable to abort instead.',
            ],
            'VM_RESTORE' => [
                'section' => 'vms',
                'type' => 'bool',
                'default' => 'yes',
                'label' => 'Restore VMs after wake',
            ],
            'VM_RESTORE_DELAY' => [
                'section' => 'vms',
                'type' => 'int',
                'default' => '15',
                'min' => 0,
                'max' => 600,
                'label' => 'Restore delay',
                'suffix' => 'seconds',
                'help' => 'Extra wait after network is up, before starting VMs.',
            ],
            'VM_FAILURE_POLICY' => [
                'section' => 'vms',
                'type' => 'enum',
                'default' => 'abort',
                'options' => ['abort' => 'Abort sleep and roll back', 'continue' => 'Log and continue'],
                'label' => 'On failure',
            ],

            // ----------------------------------------------------------- docker
            'DOCKER_MODE' => [
                'section' => 'docker',
                'type' => 'enum',
                'default' => 'none',
                'options' => [
                    'none' => 'Leave containers alone',
                    'stop' => 'Stop containers',
                    'pause' => 'Pause containers',
                ],
                'label' => 'Docker handling',
                'help' => 'Stop is clean and frees memory. Pause is faster but containers keep their RAM and timers drift while the host sleeps.',
            ],
            'DOCKER_SELECTION' => [
                'section' => 'docker',
                'type' => 'enum',
                'default' => 'all',
                'options' => ['all' => 'All running containers except excluded', 'selected' => 'Only the selected containers'],
                'label' => 'Which containers',
            ],
            'DOCKER_TIMEOUT' => [
                'section' => 'docker',
                'type' => 'int',
                'default' => '30',
                'min' => 5,
                'max' => 600,
                'label' => 'Stop timeout',
                'suffix' => 'seconds',
            ],
            'DOCKER_RESTORE' => [
                'section' => 'docker',
                'type' => 'bool',
                'default' => 'yes',
                'label' => 'Restore containers after wake',
            ],
            'DOCKER_RESTORE_DELAY' => [
                'section' => 'docker',
                'type' => 'int',
                'default' => '15',
                'min' => 0,
                'max' => 600,
                'label' => 'Restore delay',
                'suffix' => 'seconds',
                'help' => 'Extra wait after network is up, before starting containers.',
            ],
            'DOCKER_START_GAP' => [
                'section' => 'docker',
                'type' => 'int',
                'default' => '2',
                'min' => 0,
                'max' => 60,
                'label' => 'Gap between starts',
                'suffix' => 'seconds',
            ],
            'DOCKER_FAILURE_POLICY' => [
                'section' => 'docker',
                'type' => 'enum',
                'default' => 'abort',
                'options' => ['abort' => 'Abort sleep and roll back', 'continue' => 'Log and continue'],
                'label' => 'On failure',
            ],

            // -------------------------------------------------------------- wol
            'WOL_ENABLED' => [
                'section' => 'wol',
                'type' => 'bool',
                'default' => 'yes',
                'label' => 'Prepare Wake-on-LAN before sleeping',
                'help' => 'Runs ethtool -s <iface> wol g on the selected physical interfaces and verifies Wake-on: g.',
            ],
            'WOL_INTERFACES' => [
                'section' => 'wol',
                'type' => 'text',
                'default' => '',
                'label' => 'Selected interfaces',
                'help' => 'Comma-separated names from the table above. Empty means every physical interface that reports WoL support.',
            ],
            'WOL_ON_BOOT' => [
                'section' => 'wol',
                'type' => 'bool',
                'default' => 'no',
                'label' => 'Re-apply WoL when the daemon starts',
            ],
            'WOL_REQUIRE' => [
                'section' => 'wol',
                'type' => 'bool',
                'default' => 'yes',
                'label' => 'Refuse to sleep without working WoL',
                'help' => 'Strongly recommended. Without WoL the only way back is the power button.',
            ],

            // --------------------------------------------------------- spindown
            'SPINDOWN_ENABLED' => [
                'section' => 'spindown',
                'type' => 'bool',
                'default' => 'yes',
                'label' => 'Wait for disks to spin down',
                'help' => 'Runs sync and waits for standby before suspending. Only forces spindown when explicitly enabled below.',
            ],
            'SPINDOWN_WAIT_S' => [
                'section' => 'spindown',
                'type' => 'int',
                'default' => '30',
                'min' => 0,
                'max' => 600,
                'label' => 'Spindown wait',
                'suffix' => 'seconds',
            ],
            'SPINDOWN_FORCE' => [
                'section' => 'spindown',
                'type' => 'bool',
                'default' => 'no',
                'label' => 'Force spindown',
                'help' => 'Runs hdparm -y when disks are still active after the wait. Leave off unless you know your disks tolerate it.',
            ],

            // ---------------------------------------------------------- logging
            'DEBUG' => [
                'section' => 'logging',
                'type' => 'bool',
                'default' => 'no',
                'label' => 'Debug logging',
                'help' => 'Adds command lines, MQTT topic/payload (redacted) and pre-check samples. Credentials are never logged.',
            ],
            'LOG_PERSIST' => [
                'section' => 'logging',
                'type' => 'bool',
                'default' => 'no',
                'label' => 'Keep a persistent log on flash',
                'help' => 'Mirrors the log to /boot/config/plugins/ha-s3-sleep. Flash is slow and has limited write cycles; the file is strictly capped.',
            ],
            'LOG_PERSIST_MAX_KB' => [
                'section' => 'logging',
                'type' => 'int',
                'default' => '256',
                'min' => 64,
                'max' => 4096,
                'label' => 'Persistent log cap',
                'suffix' => 'KB',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function defaults(): array
    {
        $defaults = [];

        foreach (self::fields() as $key => $field) {
            $defaults[$key] = (string) $field['default'];
        }

        return $defaults;
    }

    /**
     * @return array<string, string>
     */
    public static function secretKeys(): array
    {
        return [
            'MQTT_PASSWORD' => 'MQTT password',
            'HTTP_TOKEN' => 'HTTP token',
            'API_KEY' => 'Unraid API key',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function fieldsForSection(string $section): array
    {
        $fields = [];

        foreach (self::fields() as $key => $field) {
            if ($field['section'] === $section) {
                $fields[$key] = $field;
            }
        }

        return $fields;
    }

    /**
     * @return array<string, string>
     */
    public static function enumValues(string $key): array
    {
        $field = self::fields()[$key] ?? null;

        return is_array($field['options'] ?? null) ? $field['options'] : [];
    }
}
