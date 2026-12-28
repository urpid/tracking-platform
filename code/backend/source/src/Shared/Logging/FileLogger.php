<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Logging;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\Storage\StorageException;

final class FileLogger implements Logger
{
    /** @var array<string, int> */
    private const LEVELS = [
        'debug' => 10,
        'info' => 20,
        'warning' => 30,
        'error' => 40,
        'critical' => 50,
    ];

    private readonly int $minimumLevel;

    public function __construct(
        private readonly ProtectedFileStore $store,
        string $minimumLevel,
        private readonly SensitiveDataRedactor $redactor = new SensitiveDataRedactor(),
        private readonly ?ProtectedFileStore $criticalFallbackStore = null,
    ) {
        if (!isset(self::LEVELS[$minimumLevel])) {
            throw new LoggingException('level');
        }
        $this->minimumLevel = self::LEVELS[$minimumLevel];
    }

    /** @param array<string, mixed> $context */
    public function log(string $level, string $message, array $context = []): void
    {
        if (!isset(self::LEVELS[$level])) {
            throw new LoggingException('level');
        }
        if (self::LEVELS[$level] < $this->minimumLevel) {
            return;
        }

        /** @var array<string, mixed> $context */
        $context = $this->redactor->context($context);
        $record = [
            'timestamp' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
            'level' => $level,
            'area' => is_string($context['area'] ?? null) ? $context['area'] : 'application',
            'message' => $this->redactor->text($message),
            'context' => $context,
        ];
        if (array_key_exists('request_id', $context)) {
            $record['request_id'] = $context['request_id'];
        }

        try {
            $line = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            $file = 'application-' . gmdate('Y-m-d') . '.php';
            $this->store->append($file, $line);
        } catch (JsonException|StorageException $exception) {
            $this->writeCriticalFallback($level, $message, $context, $exception);
            throw new LoggingException('write', $exception);
        }
    }

    /** @param array<string, mixed> $context */
    private function writeCriticalFallback(string $level, string $message, array $context, \Throwable $primaryFailure): void
    {
        if ($this->criticalFallbackStore === null) {
            return;
        }
        try {
            $fallbackContext = [
                'area' => 'logging',
                'failed_level' => $level,
                'failed_event' => $this->redactor->text($message),
                'primary_failure' => get_class($primaryFailure),
            ];
            if (is_string($context['request_id'] ?? null)) {
                $fallbackContext['request_id'] = $context['request_id'];
            }
            $record = [
                'timestamp' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
                'level' => 'critical',
                'area' => 'logging',
                'message' => 'primary_log_write_failed',
                'context' => $fallbackContext,
            ];
            $line = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            $this->criticalFallbackStore->append('critical-' . gmdate('Y-m-d') . '.php', $line);
        } catch (\Throwable) {
            // The fallback must never alter the original operation's result.
        }
    }

    /** @param array<string, mixed> $context */
    public function debug(string $message, array $context = []): void
    {
        $this->log('debug', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function critical(string $message, array $context = []): void
    {
        $this->log('critical', $message, $context);
    }
}
