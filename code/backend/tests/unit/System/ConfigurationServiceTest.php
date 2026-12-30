<?php

declare(strict_types=1);

namespace TrackingPlatform\BackendTests\Unit\System;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\AccessRepository;
use TrackingPlatform\Shared\Config\RuntimeConfigLoader;
use TrackingPlatform\Shared\Legal\LegalDocumentLoader;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\System\ConfigurationException;
use TrackingPlatform\System\ConfigurationService;

final class ConfigurationServiceTest extends TestCase
{
    private string $directory;
    private ConfigurationTestRepository $repository;
    private ConfigurationService $service;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tracking-platform-configuration-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
        (new ProtectedFileStore($this->directory))->write('runtime.php', $this->validSource());
        $this->repository = new ConfigurationTestRepository();
        $this->repository->operators = [7];
        $this->service = new ConfigurationService($this->directory, new AccessPolicy($this->repository));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->directory)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                /** @var \SplFileInfo $file */
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->directory);
        }
    }

    public function testCurrentReturnsDaysAndMailValues(): void
    {
        $current = $this->service->current(7);

        self::assertSame(0.5, $current['idle_days']);
        self::assertSame(30.0, $current['absolute_days']);
        self::assertSame('noreply@example.invalid', $current['from_address']);
        self::assertSame('Tracking Platform', $current['from_name']);
        self::assertSame(90, $current['cleanup_retention_days']);
    }

    public function testCurrentRequiresOperator(): void
    {
        try {
            $this->service->current(42);
            self::fail('Expected ConfigurationException');
        } catch (ConfigurationException $exception) {
            self::assertSame('not_operator', $exception->reason);
        }
    }

    public function testUpdateTrimsFromAddress(): void
    {
        $this->service->update(7, '0.5', '30', "  operator@example.invalid\t", 'Tracking Platform');

        $config = (new RuntimeConfigLoader())->load($this->directory . '/runtime.php');
        self::assertSame('operator@example.invalid', $config->mail->fromAddress);
    }

    public function testUpdateHandlesCompactPhpLiteralFormat(): void
    {
        // SetupService writes sections compactly: the last scalar shares
        // its line with the closing bracket ('key' => 2592000],). The
        // value scanner must stop at ']' or it swallows the bracket.
        $compact = str_replace(
            ["'absolute_timeout_seconds' => 2592000,\n    ],", "'from_name' => 'Tracking Platform',\n    ],"],
            ["'absolute_timeout_seconds' => 2592000],", "'from_name' => 'Tracking Platform'],"],
            $this->validSource(),
        );
        self::assertNotSame($this->validSource(), $compact);
        (new ProtectedFileStore($this->directory))->write('runtime.php', $compact);

        $this->service->update(7, '1', '30', 'noreply@example.invalid', 'Tracking Platform');

        $config = (new RuntimeConfigLoader())->load($this->directory . '/runtime.php');
        self::assertSame(86400, $config->session->idleTimeoutSeconds);
        self::assertSame(2592000, $config->session->absoluteTimeoutSeconds);
        self::assertSame(0600, fileperms($this->directory . '/runtime.php') & 0777);
    }

    public function testUpdateConvertsDaysToSecondsAndPreservesTheRestOfTheFile(): void
    {
        $before = file_get_contents($this->directory . '/runtime.php');

        $this->service->update(7, '1.5', '45', 'operator@example.invalid', 'Tracking Platform');

        $config = (new RuntimeConfigLoader())->load($this->directory . '/runtime.php');
        self::assertSame(129600, $config->session->idleTimeoutSeconds);
        self::assertSame(3888000, $config->session->absoluteTimeoutSeconds);
        self::assertSame('operator@example.invalid', $config->mail->fromAddress);
        self::assertSame('Tracking Platform', $config->mail->fromName);
        $after = file_get_contents($this->directory . '/runtime.php');
        self::assertStringContainsString('// Lokaler Kommentar bleibt erhalten.', $after);
        self::assertStringContainsString(str_repeat('a', 64), $after);
        self::assertStringContainsString('REPLACE_WITH_DATABASE_PASSWORD', $after);
        self::assertStringNotContainsString('idle_timeout_seconds\' => 43200', $after);
        self::assertSame([], glob($this->directory . '/runtime.php.pending.*.php') ?: []);
        self::assertSame(0600, fileperms($this->directory . '/runtime.php') & 0777);
        self::assertNotSame($before, $after);
    }

    public function testUpdateRoundsFractionalDaysToSeconds(): void
    {
        $this->service->update(7, '0.25', '1', 'noreply@example.invalid', 'Tracking Platform');

        $config = (new RuntimeConfigLoader())->load($this->directory . '/runtime.php');
        self::assertSame(21600, $config->session->idleTimeoutSeconds);
        self::assertSame(86400, $config->session->absoluteTimeoutSeconds);
    }

    public function testUpdateAcceptsIdleEqualToAbsolute(): void
    {
        $this->service->update(7, '2', '2', 'noreply@example.invalid', 'Tracking Platform');

        $config = (new RuntimeConfigLoader())->load($this->directory . '/runtime.php');
        self::assertSame(172800, $config->session->idleTimeoutSeconds);
        self::assertSame(172800, $config->session->absoluteTimeoutSeconds);
    }

    public function testUpdateEscapesQuotesInFromName(): void
    {
        $this->service->update(7, '0.5', '30', 'noreply@example.invalid', "O'Brien");

        $config = (new RuntimeConfigLoader())->load($this->directory . '/runtime.php');
        self::assertSame("O'Brien", $config->mail->fromName);
    }

    public function testUpdateRejectsIdleGreaterThanAbsoluteWithoutTouchingTheFile(): void
    {
        $before = file_get_contents($this->directory . '/runtime.php');

        try {
            $this->service->update(7, '31', '30', 'noreply@example.invalid', 'Tracking Platform');
            self::fail('Expected ConfigurationException');
        } catch (ConfigurationException $exception) {
            self::assertSame('idle_exceeds_absolute', $exception->reason);
        }

        self::assertSame($before, file_get_contents($this->directory . '/runtime.php'));
        self::assertSame([], glob($this->directory . '/runtime.php.pending.*.php') ?: []);
    }

    public function testUpdateRejectsInvalidDayValues(): void
    {
        foreach ([['abc', '30'], ['0', '30'], ['-1', '30'], ['0.5', 'xyz'], ['0.5', '0']] as [$idle, $absolute]) {
            try {
                $this->service->update(7, $idle, $absolute, 'noreply@example.invalid', 'Tracking Platform');
                self::fail("Expected ConfigurationException for idle={$idle}, absolute={$absolute}");
            } catch (ConfigurationException $exception) {
                self::assertContains($exception->reason, ['idle_days', 'absolute_days']);
            }
        }
    }

    public function testUpdateRejectsNonFiniteDayValues(): void
    {
        foreach ([['1e999', '30'], ['0.5', '1e999']] as [$idle, $absolute]) {
            try {
                $this->service->update(7, $idle, $absolute, 'noreply@example.invalid', 'Tracking Platform');
                self::fail("Expected ConfigurationException for idle={$idle}, absolute={$absolute}");
            } catch (ConfigurationException $exception) {
                self::assertContains($exception->reason, ['idle_days', 'absolute_days']);
            }
        }
    }

    public function testUpdateRejectsInvalidMailValues(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('mail_address');
        $this->service->update(7, '0.5', '30', 'not-an-email', 'Tracking Platform');
    }

    public function testUpdateRejectsEmptyOrMultilineFromName(): void
    {
        foreach (['', '  ', "Line\nBreak"] as $name) {
            try {
                $this->service->update(7, '0.5', '30', 'noreply@example.invalid', $name);
                self::fail('Expected ConfigurationException for from_name');
            } catch (ConfigurationException $exception) {
                self::assertSame('mail_name', $exception->reason);
            }
        }
    }

    public function testUpdateUpsertsAndValidatesCleanupRetentionDays(): void
    {
        $this->service->update(7, '0.5', '30', 'noreply@example.invalid', 'Tracking Platform', '120');
        $config = (new RuntimeConfigLoader())->load($this->directory . '/runtime.php');
        self::assertSame(120, $config->limits->cleanupRetentionDays);

        $this->service->update(7, '0.5', '30', 'noreply@example.invalid', 'Tracking Platform', '0');
        $config = (new RuntimeConfigLoader())->load($this->directory . '/runtime.php');
        self::assertSame(0, $config->limits->cleanupRetentionDays);
        self::assertStringContainsString('// Lokaler Kommentar bleibt erhalten.', (string) file_get_contents($this->directory . '/runtime.php'));

        foreach (['-1', '3651', 'abc', '90.5', ''] as $invalid) {
            try {
                $this->service->update(7, '0.5', '30', 'noreply@example.invalid', 'Tracking Platform', $invalid);
                self::fail('Expected ConfigurationException for cleanup_retention_days=' . $invalid);
            } catch (ConfigurationException $exception) {
                self::assertSame('cleanup_retention_days', $exception->reason);
            }
        }
    }

    public function testUpdateRejectsNonOperators(): void
    {
        try {
            $this->service->update(42, '1', '30', 'noreply@example.invalid', 'Tracking Platform');
            self::fail('Expected ConfigurationException');
        } catch (ConfigurationException $exception) {
            self::assertSame('not_operator', $exception->reason);
        }
    }

    public function testUpdateLeavesFileUntouchedWhenThePendingResultFailsValidation(): void
    {
        $store = new ProtectedFileStore($this->directory);
        $broken = str_replace("'table_prefix' => 'tp_',", '', $store->read('runtime.php'));
        $store->write('runtime.php', $broken);
        $before = file_get_contents($this->directory . '/runtime.php');

        try {
            $this->service->update(7, '1', '30', 'noreply@example.invalid', 'Tracking Platform');
            self::fail('Expected ConfigurationException');
        } catch (ConfigurationException) {
            // The pending file must be cleaned up and runtime.php untouched.
        }

        self::assertSame($before, file_get_contents($this->directory . '/runtime.php'));
        self::assertSame([], glob($this->directory . '/runtime.php.pending.*.php') ?: []);
    }

    public function testUpdateRejectsOverflowingDaysAsValidationError(): void
    {
        foreach (['100000000', '1e20'] as $hugeDays) {
            try {
                $this->service->update(7, $hugeDays, $hugeDays, 'noreply@example.invalid', 'Tracking Platform');
                self::fail('Expected ConfigurationException for idle_days=' . $hugeDays);
            } catch (ConfigurationException $exception) {
                self::assertSame('idle_days', $exception->reason);
            }

            try {
                $this->service->update(7, '1', $hugeDays, 'noreply@example.invalid', 'Tracking Platform');
                self::fail('Expected ConfigurationException for absolute_days=' . $hugeDays);
            } catch (ConfigurationException $exception) {
                self::assertSame('absolute_days', $exception->reason);
            }
        }
    }

    public function testUpdateRejectsNulByteInFromName(): void
    {
        try {
            $this->service->update(7, '1', '30', 'noreply@example.invalid', "Tracking\0Platform");
            self::fail('Expected ConfigurationException for NUL byte in from_name');
        } catch (ConfigurationException $exception) {
            self::assertSame('mail_name', $exception->reason);
        }
    }

    public function testCurrentLegalReturnsDefaultsAndRequiresOperator(): void
    {
        $legal = $this->service->currentLegal(7);
        self::assertSame('v1', $legal['terms_version']);
        self::assertSame('v1', $legal['privacy_version']);
        self::assertNotSame('', $legal['terms_de']);
        self::assertNotSame('', $legal['privacy_en']);
        self::assertSame('', $legal['imprint_de']);
        self::assertFalse($legal['has_imprint']);

        try {
            $this->service->currentLegal(42);
            self::fail('Expected ConfigurationException');
        } catch (ConfigurationException $exception) {
            self::assertSame('not_operator', $exception->reason);
        }
    }

    public function testUpdateLegalWritesVersionedFilesArchivesOldVersionAndUpdatesRuntime(): void
    {
        $this->service->updateLegal(
            7,
            'v1',
            'v1',
            '## AGB v1',
            '## Terms v1',
            '## Datenschutz v1',
            '## Privacy v1',
            "## Anbieter\n\nBeispiel GmbH\nWeg 1",
            '',
        );
        $this->service->updateLegal(
            7,
            'v2',
            'v2',
            '## AGB v2',
            '## Terms v2',
            '## Datenschutz v2',
            '## Privacy v2',
            '',
            '',
        );

        $config = (new RuntimeConfigLoader())->load($this->directory . '/runtime.php');
        self::assertSame('v2', $config->legal->termsVersion);
        self::assertSame('v2', $config->legal->privacyVersion);
        self::assertSame('## AGB v1', LegalDocumentLoader::readEditableMarkdown($this->directory, 'de', 'terms', 'v1'));
        self::assertSame('## AGB v2', LegalDocumentLoader::readEditableMarkdown($this->directory, 'de', 'terms', 'v2'));
        self::assertSame('## Privacy v1', LegalDocumentLoader::readEditableMarkdown($this->directory, 'en', 'privacy', 'v1'));
        self::assertSame('## Privacy v2', LegalDocumentLoader::readEditableMarkdown($this->directory, 'en', 'privacy', 'v2'));
        self::assertFalse(LegalDocumentLoader::hasImprint($this->directory));
        self::assertStringContainsString('// Lokaler Kommentar bleibt erhalten.', (string) file_get_contents($this->directory . '/runtime.php'));
    }

    public function testUpdateLegalValidatesVersionsContentAndSize(): void
    {
        $before = file_get_contents($this->directory . '/runtime.php');
        foreach ([
            ['../bad', 'v1', 'a', 'b', 'c', 'd', 'legal_terms_version'],
            ['v1', 'bad version', 'a', 'b', 'c', 'd', 'legal_privacy_version'],
            ['v1', 'v1', '   ', 'b', 'c', 'd', 'legal_terms_empty'],
            ['v1', 'v1', 'a', 'b', 'c', '', 'legal_privacy_empty'],
            ['v1', 'v1', "a\0b", 'b', 'c', 'd', 'legal_document_invalid'],
            ['v1', 'v1', str_repeat('a', LegalDocumentLoader::MAX_DOCUMENT_BYTES + 1), 'b', 'c', 'd', 'legal_document_too_large'],
        ] as [$tv, $pv, $td, $te, $pd, $pe, $expected]) {
            try {
                $this->service->updateLegal(7, $tv, $pv, $td, $te, $pd, $pe, '', '');
                self::fail('Expected ConfigurationException: ' . $expected);
            } catch (ConfigurationException $exception) {
                self::assertSame($expected, $exception->reason);
            }
        }
        self::assertSame($before, file_get_contents($this->directory . '/runtime.php'));
    }

    private function validSource(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

// Lokaler Kommentar bleibt erhalten.
return [
    'app' => [
        'environment' => 'development',
        'debug' => true,
        'base_url' => 'http://127.0.0.1/TrackingPlatform/',
        'timezone' => 'UTC',
        'locale_default' => 'de',
        'locales_supported' => ['de', 'en'],
    ],
    'database' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'tracking_platform',
        'user' => 'tracking_platform',
        'password' => 'REPLACE_WITH_DATABASE_PASSWORD',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'table_prefix' => 'tp_',
    ],
    'session' => [
        'cookie_name' => 'tracking_platform_session',
        'cookie_secure' => false,
        'cookie_http_only' => true,
        'cookie_same_site' => 'Lax',
        'idle_timeout_seconds' => 43200,
        'absolute_timeout_seconds' => 2592000,
    ],
    'security' => [
        'bcrypt_pepper' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
    ],
    'mail' => [
        'transport' => 'mail',
        'from_address' => 'noreply@example.invalid',
        'from_name' => 'Tracking Platform',
    ],
    'legal' => [
        'terms_version' => 'v1',
        'privacy_version' => 'v1',
    ],
    'paths' => [
        'storage' => '/var/www/tracking/storage',
        'logs' => '/var/www/tracking/logs',
        'firmware' => '/var/www/tracking/firmware',
    ],
    'logging' => [
        'minimum_level' => 'debug',
    ],
    'limits' => [
        'devices_per_private_account' => 10,
        'positions_batch_max_items' => 100,
    ],
];
PHP;
    }
}

final class ConfigurationTestRepository implements AccessRepository
{
    /** @var list<int> */
    public array $operators = [];

    public function isActiveUser(int $userId): bool
    {
        return $userId > 0;
    }

    public function isActiveOperator(int $userId): bool
    {
        return in_array($userId, $this->operators, true);
    }

    public function effectiveDevicePermissions(int $granteeUserId, int $ownerUserId, int $deviceId): array
    {
        return [];
    }

    public function canManageAccount(int $granteeUserId, int $ownerUserId): bool
    {
        return false;
    }

    public function countActiveOperators(): int
    {
        return count($this->operators);
    }
}
