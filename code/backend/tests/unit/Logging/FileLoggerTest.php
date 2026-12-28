<?php

declare(strict_types=1);

namespace TrackingPlatform\BackendTests\Unit\Logging;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\Logging\LoggingException;
use TrackingPlatform\Shared\Logging\FileLogger;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;

final class FileLoggerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tracking-platform-logs-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testItFiltersBelowMinimumAndRedactsSecrets(): void
    {
        $store = new ProtectedFileStore($this->directory);
        $logger = new FileLogger($store, 'info');

        $logger->debug('debug should not be persisted');
        $logger->info('Authorization: Bearer dvt_abcdefghijklmnopqrstuvwxyz012345678901234567890', [
            'area' => 'auth',
            'password' => 'unit-test-password',
            'share_token' => 'shr_abcdefghijklmnopqrstuvwxyz012345678901234567890',
            'request_id' => 'req-1',
            'safe_value' => 'kept',
        ]);

        $file = $this->directory . '/application-' . gmdate('Y-m-d') . '.php';
        $payload = $store->read('application-' . gmdate('Y-m-d') . '.php');
        $record = json_decode(trim($payload), true, 512, JSON_THROW_ON_ERROR);
        self::assertFileExists($file);
        self::assertSame('info', $record['level']);
        self::assertSame('auth', $record['area']);
        self::assertSame('[REDACTED]', $record['context']['password']);
        self::assertSame('[REDACTED]', $record['context']['share_token']);
        self::assertSame('kept', $record['context']['safe_value']);
        self::assertStringNotContainsString('unit-test-password', $payload);
        self::assertStringNotContainsString('abcdefghijklmnopqrstuvwxyz012345678901234567890', $payload);
        self::assertStringContainsString('[REDACTED]', $payload);
    }

    public function testItWritesStructuredUtcRecordsAndKeepsDirectAccessEmpty(): void
    {
        $store = new ProtectedFileStore($this->directory);
        $logger = new FileLogger($store, 'debug');
        $logger->warning('temporary warning', ['request_id' => 'req-2']);
        $logger->critical('critical event');

        $fileName = 'application-' . gmdate('Y-m-d') . '.php';
        $lines = array_values(array_filter(explode("\n", trim($store->read($fileName)))));
        self::assertCount(2, $lines);
        $first = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('warning', $first['level']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T.*Z$/', $first['timestamp']);
        self::assertSame('req-2', $first['request_id']);

        $output = [];
        $status = 1;
        exec(PHP_BINARY . ' ' . escapeshellarg($this->directory . '/' . $fileName), $output, $status);
        self::assertSame(0, $status);
        self::assertSame([], $output);
    }

    public function testSecretsAreRedactedInsideOrdinaryContextStringsAndAllTokenKinds(): void
    {
        $store = new ProtectedFileStore($this->directory);
        $logger = new FileLogger($store, 'info');
        $secrets = [];
        foreach (['dvt', 'shr', 'ses', 'emv', 'rst', 'ect', 'fcs'] as $prefix) {
            $secrets[] = $prefix . '_' . str_repeat('A', 42) . '-';
        }
        $logger->info('Links: ' . implode(' ', $secrets), [
            'details' => ['reason' => 'Authorization: Bearer ' . $secrets[0], 'links' => array_map(static fn(string $token): string => 'https://example.invalid/#' . $token, $secrets)],
            'bcrypt_pepper' => 'synthetic-pepper',
            'csrf' => 'synthetic-csrf',
            'error' => '{"password": "synthetic password with spaces"}',
            'public_ids' => ['dev_public', 'trp_public'],
        ]);
        $payload = $store->read('application-' . gmdate('Y-m-d') . '.php');
        foreach ([...$secrets, 'synthetic-pepper', 'synthetic-csrf', 'synthetic password with spaces'] as $secret) {
            self::assertStringNotContainsString($secret, $payload);
        }
        $record = json_decode(trim($payload), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['dev_public', 'trp_public'], $record['context']['public_ids']);
        self::assertStringContainsString('[REDACTED]', $record['context']['details']['reason']);
    }

    public function testPrimaryWriteFailureUsesRedactedPrivateCriticalFallback(): void
    {
        $primaryDirectory = $this->directory . '/primary';
        $fallbackDirectory = $this->directory . '/fallback';
        mkdir($primaryDirectory, 0700, true);
        mkdir($fallbackDirectory, 0700, true);
        $fileName = 'application-' . gmdate('Y-m-d') . '.php';
        file_put_contents($primaryDirectory . '/' . $fileName, 'broken protected file');

        $logger = new FileLogger(
            new ProtectedFileStore($primaryDirectory),
            'info',
            criticalFallbackStore: new ProtectedFileStore($fallbackDirectory),
        );
        try {
            $logger->warning('position_identity_conflict', [
                'area' => 'positions',
                'raw_payload' => 'private-payload',
                'token' => 'dvt_private-token',
                'request_id' => 'req-fallback',
            ]);
            self::fail('The primary logging failure was not reported.');
        } catch (LoggingException $exception) {
            self::assertSame('Logging operation failed (write).', $exception->getMessage());
        }

        $fallback = (new ProtectedFileStore($fallbackDirectory))->read('critical-' . gmdate('Y-m-d') . '.php');
        $record = json_decode(trim($fallback), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('critical', $record['level']);
        self::assertSame('primary_log_write_failed', $record['message']);
        self::assertSame('position_identity_conflict', $record['context']['failed_event']);
        self::assertSame('req-fallback', $record['context']['request_id']);
        self::assertStringNotContainsString('private-payload', $fallback);
        self::assertStringNotContainsString('dvt_private-token', $fallback);

        foreach (glob($fallbackDirectory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($fallbackDirectory);
        foreach (glob($primaryDirectory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($primaryDirectory);
    }
}
