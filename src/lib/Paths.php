<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * All filesystem locations used by the plugin.
 *
 * Runtime data lives in RAM (/var) and is lost on reboot; persistent config
 * lives on flash under /boot/config/plugins/ha-s3-sleep. Every location can be
 * overridden with an environment variable so tests never touch the real host.
 */
final class Paths
{
    public static function pluginDir(): string
    {
        return self::env('HA_S3_SLEEP_PLUGIN_DIR', '/usr/local/emhttp/plugins/ha-s3-sleep');
    }

    public static function srcDir(): string
    {
        return dirname(__DIR__);
    }

    public static function bootDir(): string
    {
        return self::env('HA_S3_SLEEP_BOOT_DIR', '/boot/config/plugins/ha-s3-sleep');
    }

    public static function varDir(): string
    {
        return self::env('HA_S3_SLEEP_VAR_DIR', '/var/local/ha-s3-sleep');
    }

    public static function runDir(): string
    {
        return self::env('HA_S3_SLEEP_RUN_DIR', '/var/run/ha-s3-sleep');
    }

    public static function logFile(): string
    {
        return self::env('HA_S3_SLEEP_LOG_FILE', '/var/log/ha-s3-sleep.log');
    }

    public static function persistLogFile(): string
    {
        return self::env('HA_S3_SLEEP_PERSIST_LOG_FILE', self::bootDir() . '/ha-s3-sleep.log');
    }

    public static function configFile(): string
    {
        return self::env('HA_S3_SLEEP_CONFIG_FILE', self::bootDir() . '/ha-s3-sleep.cfg');
    }

    public static function secretsFile(): string
    {
        return self::env('HA_S3_SLEEP_SECRETS_FILE', self::bootDir() . '/secrets.cfg');
    }

    public static function stateFile(): string
    {
        return self::env('HA_S3_SLEEP_STATE_FILE', self::varDir() . '/state.json');
    }

    public static function workloadsFile(): string
    {
        return self::env('HA_S3_SLEEP_WORKLOADS_FILE', self::varDir() . '/workloads.json');
    }

    public static function inventoryFile(): string
    {
        return self::env('HA_S3_SLEEP_INVENTORY_FILE', self::varDir() . '/inventory.json');
    }

    public static function lockFile(): string
    {
        return self::env('HA_S3_SLEEP_LOCK_FILE', self::runDir() . '/sleep.lock');
    }

    public static function stopFlag(): string
    {
        return self::runDir() . '/stop.flag';
    }

    public static function supervisorPid(): string
    {
        return self::runDir() . '/supervisor.pid';
    }

    public static function mqttPid(): string
    {
        return self::runDir() . '/mqtt.pid';
    }

    public static function httpPid(): string
    {
        return self::runDir() . '/http.pid';
    }

    public static function discoveryTopics(): string
    {
        return self::bootDir() . '/discovery-topics.list';
    }

    public static function vmInclude(): string
    {
        return self::bootDir() . '/vm-include.list';
    }

    public static function vmExclude(): string
    {
        return self::bootDir() . '/vm-exclude.list';
    }

    public static function dockerInclude(): string
    {
        return self::bootDir() . '/docker-include.list';
    }

    public static function dockerExclude(): string
    {
        return self::bootDir() . '/docker-exclude.list';
    }

    public static function dockerOrder(): string
    {
        return self::bootDir() . '/docker-order.list';
    }

    public static function sysfs(): string
    {
        return self::env('HA_S3_SLEEP_SYSFS', '/sys');
    }

    public static function procfs(): string
    {
        return self::env('HA_S3_SLEEP_PROCFS', '/proc');
    }

    public static function emhttp(): string
    {
        return self::env('HA_S3_SLEEP_EMHTTP', '/var/local/emhttp');
    }

    public static function powerState(): string
    {
        return self::sysfs() . '/power/state';
    }

    public static function memSleep(): string
    {
        return self::sysfs() . '/power/mem_sleep';
    }

    public static function defaultConfig(): string
    {
        return self::srcDir() . '/default.cfg';
    }

    /**
     * Create the RAM directories the daemon needs.
     */
    public static function ensureRuntimeDirs(): void
    {
        Fs::ensureDir(self::varDir(), 0755);
        Fs::ensureDir(self::runDir(), 0755);
    }

    private static function env(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : rtrim($value, '/');
    }
}
