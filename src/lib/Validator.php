<?php

declare(strict_types=1);

namespace HaS3Sleep;

/**
 * Shared validation for the settings page and every transport.
 *
 * The validator never executes anything and never logs values. It normalizes
 * booleans, checks ranges and formats, and produces field-keyed errors the UI
 * can show inline plus warnings that do not block saving.
 */
final class Validator
{
    /**
     * @param array<string, mixed>  $input          posted settings (may include secret inputs)
     * @param array<string, string> $currentSecrets existing secrets, used for "blank = keep"
     * @return array{values: array<string, string>, secrets: array<string, string>, errors: array<string, string>, warnings: array<string, string>}
     */
    public static function validate(array $input, array $currentSecrets = []): array
    {
        $errors = [];
        $warnings = [];
        $values = [];

        foreach (Schema::fields() as $key => $field) {
            $posted = array_key_exists($key, $input) ? $input[$key] : $field['default'];
        $raw = is_scalar($posted) ? (string) $posted : (string) $field['default'];

        if (!is_scalar($posted) && $posted !== null) {
            $errors[$key] = 'Invalid value.';
        }

            [$normalized, $error] = self::validateField($key, $field, $raw);

            if ($error !== null) {
                $errors[$key] = $error;
                // Keep a safe, deterministic value so a failed save cannot
                // write attacker-controlled garbage into the config file.
                $normalized = (string) $field['default'];
            }

            $values[$key] = $normalized;
        }

        $secrets = $currentSecrets;

        foreach (['MQTT_PASSWORD', 'API_KEY'] as $secretKey) {
            if (!array_key_exists($secretKey, $input)) {
                continue;
            }

            $clear = truthy($input['CLEAR_' . $secretKey] ?? false);
            $secretPosted = $input[$secretKey] ?? '';
            $value = is_scalar($secretPosted) ? trim((string) $secretPosted) : '';

            if (!is_scalar($secretPosted) && $secretPosted !== null) {
                $errors[$secretKey] = 'Invalid value.';
                continue;
            }

            if ($clear) {
                unset($secrets[$secretKey]);
                continue;
            }

            if ($value === '') {
                continue; // blank = keep the existing secret
            }

            $secretError = self::secretError($value);
            if ($secretError !== null) {
                $errors[$secretKey] = $secretError;
                continue;
            }

            $secrets[$secretKey] = $value;
        }

        self::crossField($values, $secrets, $errors, $warnings);

        return [
            'values' => $values,
            'secrets' => $secrets,
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param array<string, mixed> $field
     * @return array{0: string, 1: ?string}
     */
    private static function validateField(string $key, array $field, string $raw): array
    {
        $type = (string) ($field['type'] ?? 'text');
        $value = trim($raw);
        $label = (string) ($field['label'] ?? $key);

        switch ($type) {
            case 'bool':
                $normalized = strtolower($value);

                if (in_array($normalized, ['1', 'yes', 'y', 'true', 'on'], true)) {
                    return ['yes', null];
                }

                if (in_array($normalized, ['0', 'no', 'n', 'false', 'off', ''], true)) {
                    return ['no', null];
                }

                return ['no', $label . ' must be yes or no.'];

            case 'int':
            case 'port':
                if (preg_match('/^-?\d+$/', $value) !== 1) {
                    return ['0', $label . ' must be a whole number.'];
                }

                $number = (int) $value;
                $min = $type === 'port' ? 1 : (int) ($field['min'] ?? PHP_INT_MIN);
                $max = $type === 'port' ? 65535 : (int) ($field['max'] ?? PHP_INT_MAX);

                if ($number < $min || $number > $max) {
                    return ['0', sprintf('%s must be between %d and %d.', $label, $min, $max)];
                }

                return [(string) $number, null];

            case 'enum':
                $options = is_array($field['options'] ?? null) ? $field['options'] : [];

                if (!array_key_exists($value, $options)) {
                    return [(string) ($field['default'] ?? ''), $label . ' has an invalid value.'];
                }

                return [$value, null];

            case 'ip':
                if (filter_var($value, FILTER_VALIDATE_IP) === false) {
                    return ['', $label . ' must be an IPv4 or IPv6 address.'];
                }

                return [$value, null];

            case 'host':
                if ($value === '') {
                    return ['', null];
                }

                if (strlen($value) > 253 || preg_match('/[\s\x00-\x1f\x7f\/\\\\?#@]/', $value) === 1 || str_contains($value, '://')) {
                    return ['', $label . ' is not a valid hostname or IP address.'];
                }

                if (filter_var($value, FILTER_VALIDATE_IP) === false
                    && preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/', $value) !== 1) {
                    return ['', $label . ' is not a valid hostname or IP address.'];
                }

                return [$value, null];

            case 'url':
                if (filter_var($value, FILTER_VALIDATE_URL) === false) {
                    return ['', $label . ' must be a valid URL.'];
                }

                $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
                if (!in_array($scheme, ['http', 'https'], true)) {
                    return ['', $label . ' must use http or https.'];
                }

                if (parse_url($value, PHP_URL_USER) !== null || parse_url($value, PHP_URL_PASS) !== null) {
                    return ['', $label . ' must not contain credentials.'];
                }

                if (preg_match('/[\s\x00-\x1f\x7f]/', $value) === 1) {
                    return ['', $label . ' contains invalid characters.'];
                }

                return [$value, null];

            case 'path':
                if ($value === '') {
                    return ['', null];
                }

                if ($value[0] !== '/' || strlen($value) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                    return ['', $label . ' must be an absolute path without control characters.'];
                }

                return [$value, null];

            case 'topic':
                if ($value === '') {
                    return ['', null];
                }

                if (strlen($value) > 256
                    || preg_match('/[#+\s\x00-\x1f\x7f]/', $value) === 1
                    || str_starts_with($value, '/')
                    || str_ends_with($value, '/')
                    || str_contains($value, '//')) {
                    return ['', $label . ' is not a valid MQTT topic prefix.'];
                }

                return [$value, null];

            case 'cidrlist':
                if ($value === '') {
                    return ['', null];
                }

                $parts = preg_split('/[\s,]+/', $value) ?: [];
                $normalized = [];
                $seen = [];

                foreach ($parts as $part) {
                    $part = trim($part);
                    if ($part === '') {
                        continue;
                    }

                    if (!self::isIpOrCidr($part)) {
                        return ['', $label . ' contains an invalid address: ' . self::shorten($part)];
                    }

                    if (!isset($seen[$part])) {
                        $seen[$part] = true;
                        $normalized[] = $part;
                    }
                }

                return [implode(', ', $normalized), null];

            case 'text':
            default:
                if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value) === 1) {
                    return ['', $label . ' contains control characters.'];
                }

                if (strlen($value) > 512) {
                    return ['', $label . ' is too long.'];
                }

                if ($key === 'MQTT_CLIENT_ID' && $value !== '' && preg_match('/^[A-Za-z0-9._:-]+$/', $value) !== 1) {
                    return ['', $label . ' may only contain letters, digits, dot, dash, underscore and colon.'];
                }

                return [$value, null];
        }
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $secrets
     * @param array<string, string> $errors
     * @param array<string, string> $warnings
     */
    private static function crossField(array $values, array $secrets, array &$errors, array &$warnings): void
    {
        if (truthy($values['SERVICE']) && !truthy($values['MQTT_ENABLED']) && !truthy($values['HTTP_ENABLED'])) {
            $warnings['SERVICE'] = 'The service is enabled but neither MQTT nor HTTP is on; the daemon will idle.';
        }

        if (truthy($values['MQTT_ENABLED']) && $values['MQTT_HOST'] === '' && !isset($errors['MQTT_HOST'])) {
            $errors['MQTT_HOST'] = 'A broker host is required while MQTT is enabled.';
        }

        if (truthy($values['MQTT_TLS']) && $values['MQTT_PORT'] === '1883') {
            $warnings['MQTT_PORT'] = 'TLS is enabled on the plaintext MQTT port 1883; 8883 is more common.';
        }

        if ($values['MQTT_CAFILE'] !== '' && !is_file($values['MQTT_CAFILE'])) {
            $warnings['MQTT_CAFILE'] = 'The CA file does not exist (yet): ' . $values['MQTT_CAFILE'];
        }

        if (truthy($values['HTTP_ENABLED'])) {
            $bind = strtolower(trim($values['HTTP_BIND'], '[]'));
            $allInterfaces = in_array($bind, ['0.0.0.0', '::', ''], true);

            if ($allInterfaces && $values['HTTP_ALLOWLIST'] === '') {
                $warnings['HTTP_BIND'] = 'The HTTP API is bound to all interfaces with no allowlist. Use 127.0.0.1 or add an allowlist.';
            }

            if (($secrets['HTTP_TOKEN'] ?? '') === '') {
                $warnings['HTTP_ENABLED'] = 'No HTTP token exists yet; one will be generated when you save.';
            }
        }

        if (truthy($values['API_ENABLED'])) {
            if (($secrets['API_KEY'] ?? '') === '') {
                $errors['API_KEY'] = 'An API key is required while the Unraid API status is enabled.';
            }

            $url = $values['API_URL'];
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));

            if ($scheme === 'http' && !in_array($host, ['127.0.0.1', '::1', 'localhost'], true)) {
                $errors['API_URL'] = 'Plain HTTP is only allowed for a loopback endpoint; use HTTPS.';
            }
        }

        if (!truthy($values['WOL_ENABLED']) && truthy($values['WOL_REQUIRE'])) {
            $errors['WOL_REQUIRE'] = 'Wake-on-LAN cannot be required while WoL preparation is disabled.';
        }

        if ($values['VM_MODE'] !== 'none' && !truthy($values['VM_RESTORE'])) {
            $warnings['VM_RESTORE'] = 'VMs will be stopped for sleep but not restarted after wake.';
        }

        if ($values['DOCKER_MODE'] !== 'none' && !truthy($values['DOCKER_RESTORE'])) {
            $warnings['DOCKER_RESTORE'] = 'Containers will be stopped for sleep but not restarted after wake.';
        }

        if ($values['VM_MODE'] === 'hibernate') {
            $warnings['VM_MODE'] = 'Managed save writes guest RAM to the VM disk; passthrough devices and long saves can cause trouble.';
        }

        if ($values['VM_MODE'] === 'pause') {
            $warnings['VM_MODE'] = 'Paused VMs keep their RAM allocated and guest clocks may drift while suspended.';
        }

        if ($values['DOCKER_MODE'] === 'pause') {
            $warnings['DOCKER_MODE'] = 'Paused containers keep their RAM allocated and timing-sensitive services may misbehave after wake.';
        }
    }

    public static function isIpOrCidr(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        if (!str_contains($value, '/')) {
            return false;
        }

        [$address, $prefix] = explode('/', $value, 2);

        if (filter_var($address, FILTER_VALIDATE_IP) === false || preg_match('/^\d{1,3}$/', $prefix) !== 1) {
            return false;
        }

        $maximum = str_contains($address, ':') ? 128 : 32;
        $prefixNumber = (int) $prefix;

        return $prefixNumber >= 0 && $prefixNumber <= $maximum;
    }

    public static function isSafeName(string $name): bool
    {
        return $name !== ''
            && $name === trim($name)
            && strlen($name) <= 128
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9_. -]*$/', $name) === 1
            && preg_match('/[. -]$/', $name) !== 1;
    }

    /**
     * @param array<int, mixed> $names
     * @return array{0: list<string>, 1: list<string>}
     */
    public static function cleanNameList(array $names): array
    {
        $clean = [];
        $invalid = [];

        foreach ($names as $name) {
            $name = trim((string) $name);

            if ($name === '') {
                continue;
            }

            if (!self::isSafeName($name)) {
                $invalid[] = self::shorten($name);
                continue;
            }

            if (!in_array($name, $clean, true)) {
                $clean[] = $name;
            }
        }

        return [$clean, $invalid];
    }

    private static function secretError(string $value): ?string
    {
        if (strlen($value) > 1024) {
            return 'The value is too long.';
        }

        if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value) === 1) {
            return 'The value contains control characters.';
        }

        return null;
    }

    private static function shorten(string $value): string
    {
        $value = preg_replace('/[\x00-\x1f\x7f]/', '?', $value) ?? '';

        return strlen($value) > 40 ? substr($value, 0, 40) . '...' : $value;
    }
}
