<?php

declare(strict_types=1);

namespace HaS3Sleep;

use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * PSR-3 bridge so php-mqtt/client logs through the plugin logger.
 *
 * The library logs at debug level for almost everything, so normal operation
 * stays quiet unless the user enabled debug logging.
 */
final class MqttLoggerBridge extends AbstractLogger
{
    public function __construct(private Logger $logger)
    {
    }

    /**
     * @param mixed $level
     * @param string|\Stringable $message
     * @param array<string, mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $text = $this->interpolate((string) $message, $context);

        switch ($level) {
            case LogLevel::EMERGENCY:
            case LogLevel::ALERT:
            case LogLevel::CRITICAL:
            case LogLevel::ERROR:
                $this->logger->error($text, $context);
                break;
            case LogLevel::WARNING:
                $this->logger->warn($text, $context);
                break;
            case LogLevel::NOTICE:
            case LogLevel::INFO:
                $this->logger->info($text, $context);
                break;
            default:
                $this->logger->debug($text, $context);
                break;
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function interpolate(string $message, array $context): string
    {
        $replace = [];

        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $replace['{' . $key . '}'] = (string) $value;
            }
        }

        return strtr($message, $replace);
    }
}
