<?php

declare(strict_types=1);

namespace TrackingPlatform\BackendTests\Unit\Config;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use TrackingPlatform\Shared\Config\ConfigurationException;
use TrackingPlatform\Shared\Config\RuntimeConfigLoader;
use TrackingPlatform\Shared\Config\StaticPhpArrayParser;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;

final class RuntimeConfigLoaderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tracking-platform-config-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testItLoadsTheCompleteStaticDevelopmentContract(): void
    {
        $path = $this->write($this->validSource());

        $config = (new RuntimeConfigLoader())->load($path);

        self::assertSame('development', $config->app->environment);
        self::assertSame('tp_', $config->database->tablePrefix);
        self::assertSame(str_repeat('a', 64), $config->security->bcryptPepper);
        self::assertSame('/var/www/tracking/storage', $config->paths->storage);
        self::assertSame(['de', 'en'], $config->app->localesSupported);
        self::assertSame(100, $config->limits->positionsBatchMaxItems);
        self::assertSame(100000, $config->limits->mapMaxSourcePoints);
    }

    public function testItParsesUnicodeEscapesWithoutExecutingTheFile(): void
    {
        $source = str_replace("'Tracking Platform'", '"Tracking \\u{1F30D}"', $this->validSource());
        $path = $this->write($source);

        $config = (new RuntimeConfigLoader())->load($path);

        self::assertSame("Tracking 🌍", $config->mail->fromName);
        $output = [];
        $status = 1;
        exec(PHP_BINARY . ' ' . escapeshellarg($path), $output, $status);
        self::assertSame(0, $status);
        self::assertSame([], $output);
    }

    public function testItRejectsExecutableExpressionsBeforeTheyCanRun(): void
    {
        $marker = $this->directory . '/executed';
        $source = str_replace(
            "'REPLACE_WITH_DATABASE_PASSWORD'",
            "file_put_contents(" . var_export($marker, true) . ", 'executed')",
            $this->validSource(),
        );
        $path = $this->write($source);

        try {
            (new RuntimeConfigLoader())->load($path);
            self::fail('The executable expression was accepted.');
        } catch (ConfigurationException $exception) {
            self::assertStringNotContainsString($marker, $exception->getMessage());
        }
        self::assertFileDoesNotExist($marker);
    }

    public function testItRejectsUnknownGroupsAndDoesNotExposeValuesInErrors(): void
    {
        $source = str_replace(
            "    'limits' => [",
            "    'installer' => ['token' => 'unit-test-secret'],\n    'limits' => [",
            $this->validSource(),
        );
        $path = $this->write($source);

        $this->expectException(ConfigurationException::class);
        try {
            (new RuntimeConfigLoader())->load($path);
        } catch (ConfigurationException $exception) {
            self::assertStringNotContainsString('unit-test-secret', $exception->getMessage());
            throw $exception;
        }
    }

    public function testItRejectsMissingFilesAndExampleNames(): void
    {
        $loader = new RuntimeConfigLoader();
        $this->expectException(ConfigurationException::class);
        $loader->load($this->directory . '/runtime.example.php');
    }

    public function testItRejectsAnUnprotectedRuntimeFile(): void
    {
        $path = $this->directory . '/runtime.php';
        self::assertNotFalse(file_put_contents($path, $this->validSource()));

        $this->expectException(ConfigurationException::class);
        (new RuntimeConfigLoader())->load($path);
    }

    public function testItRejectsSymlinkedRuntimeFiles(): void
    {
        if (!function_exists('symlink')) {
            self::markTestSkipped('Symlinks are unavailable.');
        }
        $target = $this->write($this->validSource(), 'actual.php');
        $link = $this->directory . '/runtime.php';
        if (!symlink($target, $link)) {
            self::markTestSkipped('The test environment does not permit symlinks.');
        }

        $this->expectException(ConfigurationException::class);
        (new RuntimeConfigLoader())->load($link);
    }

    public function testItRejectsProductionDebugAndInsecureCookies(): void
    {
        $source = str_replace(
            ["'development'", "'http://127.0.0.1/TrackingPlatform/'", "'debug' => true", "'cookie_secure' => false"],
            ["'production'", "'https://example.invalid/'", "'debug' => false", "'cookie_secure' => false"],
            $this->validSource(),
        );
        $path = $this->write($source);
        $this->expectException(ConfigurationException::class);
        (new RuntimeConfigLoader())->load($path);
    }

    public function testProductionValidationDoesNotExposeTheConfiguredPepper(): void
    {
        $pepper = str_repeat('b', 64);
        $source = str_replace(
            [str_repeat('a', 64), "'development'", "'debug' => true"],
            [$pepper, "'production'", "'debug' => true"],
            $this->validSource(),
        );
        $path = $this->write($source);

        try {
            (new RuntimeConfigLoader())->load($path);
            self::fail('The invalid production configuration was accepted.');
        } catch (ConfigurationException $exception) {
            self::assertStringNotContainsString($pepper, $exception->getMessage());
        }
    }

    public function testItRejectsRelativePathsAndInvalidPrefixes(): void
    {
        $source = str_replace("'table_prefix' => 'tp_'", "'table_prefix' => 'Bad Prefix'", $this->validSource());
        $source = str_replace("'/var/www/tracking/storage'", "'relative/storage'", $source);
        $path = $this->write($source);

        $this->expectException(ConfigurationException::class);
        (new RuntimeConfigLoader())->load($path);
    }

    #[DataProvider('invalidPepperProvider')]
    public function testItRejectsInvalidBcryptPeppers(string $pepper): void
    {
        $source = str_replace(str_repeat('a', 64), $pepper, $this->validSource());
        $path = $this->write($source);

        $this->expectException(ConfigurationException::class);
        (new RuntimeConfigLoader())->load($path);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPepperProvider(): iterable
    {
        yield 'too short' => [str_repeat('a', 63)];
        yield 'too long' => [str_repeat('a', 65)];
        yield 'uppercase' => [str_repeat('A', 64)];
        yield 'non hexadecimal' => [str_repeat('g', 64)];
        yield 'placeholder' => ['REPLACE_WITH_64_LOWERCASE_HEX_BCRYPT_PEPPER'];
    }

    public function testItRequiresTheTestFilenameForTheTestEnvironment(): void
    {
        $source = str_replace("'development'", "'test'", $this->validSource());
        $path = $this->write($source);

        $this->expectException(ConfigurationException::class);
        (new RuntimeConfigLoader())->load($path);
    }

    #[DataProvider('unsupportedConfigurationProvider')]
    public function testItRejectsConfigurationThatTheRuntimeCannotHonor(string $original, string $replacement): void
    {
        $source = str_replace($original, $replacement, $this->validSource());
        $this->expectException(ConfigurationException::class);
        (new RuntimeConfigLoader())->load($this->write($source));
    }

    /** @return iterable<string, array{string, string}> */
    public static function unsupportedConfigurationProvider(): iterable
    {
        yield 'base URL query' => ["http://127.0.0.1/TrackingPlatform/", "http://127.0.0.1/TrackingPlatform/?route=foreign"];
        yield 'base URL fragment' => ["http://127.0.0.1/TrackingPlatform/", "http://127.0.0.1/TrackingPlatform/#secret"];
        yield 'invalid cookie path' => ["http://127.0.0.1/TrackingPlatform/", "http://127.0.0.1/TrackingPlatform;other/"];
        yield 'local timezone' => ["'timezone' => 'UTC'", "'timezone' => 'Europe/Berlin'"];
        yield 'unsupported locale' => ["['de', 'en']", "['de', 'en', 'fr']"];
        yield 'missing required locale' => ["['de', 'en']", "['de']"];
        yield 'unimplemented SMTP' => ["'transport' => 'mail'", "'transport' => 'smtp'"];
        yield 'mail header injection' => ["'Tracking Platform'", "'Tracking\r\nBcc: other@example.invalid'"];
        yield 'locale cookie collision' => ["'tracking_platform_session'", "'tracking_locale'"];
        yield 'form CSRF cookie collision' => ["'tracking_platform_session'", "'tracking_form_csrf'"];
        yield 'database host DSN separator' => ["'host' => '127.0.0.1'", "'host' => '127.0.0.1;dbname=other'"];
        yield 'database name DSN separator' => ["'name' => 'tracking_platform'", "'name' => 'tracking_platform;charset=latin1'"];
        yield 'database host whitespace' => ["'host' => '127.0.0.1'", "'host' => '127.0.0.1 '"];
        foreach (['terms_version', 'privacy_version'] as $key) {
            yield $key . ' over column limit' => ["'" . $key . "' => 'v1'", "'" . $key . "' => '" . str_repeat('🌍', 129) . "'"];
            yield $key . ' invalid UTF-8' => ["'" . $key . "' => 'v1'", "'" . $key . "' => " . var_export("\xC3\x28", true)];
        }
    }

    public function testProductionAcceptsHttpHostsWithUsableSessionCookies(): void
    {
        foreach (['http://tracker.lan:8080/app/', 'http://public.example.org/', 'http://192.168.2.68/',
            'http://localhost/', 'http://[fd00::1]:8080/'] as $url) {
            $source = str_replace(
                ["'development'", "'debug' => true", "'http://127.0.0.1/TrackingPlatform/'"],
                ["'production'", "'debug' => false", var_export($url, true)],
                $this->validSource(),
            );
            $config = (new RuntimeConfigLoader())->load($this->write($source));
            self::assertSame(rtrim($url, '/'), rtrim($config->app->baseUrl, '/'));
            self::assertFalse($config->session->cookieSecure);
            self::assertTrue($config->session->cookieHttpOnly);
        }
    }

    public function testLegalVersionsKeepTheFullUnicodeColumnLimit(): void
    {
        $version = str_repeat('🌍', 128);
        $source = str_replace("'v1'", var_export($version, true), $this->validSource());
        $config = (new RuntimeConfigLoader())->load($this->write($source));
        self::assertSame($version, $config->legal->termsVersion);
        self::assertSame($version, $config->legal->privacyVersion);
    }

    #[DataProvider('cookiePrefixProvider')]
    public function testCookiePrefixesRequireTheAttributesUsedByBrowsers(string $name, bool $secure, bool $httpOnly, string $url, bool $accepted): void
    {
        $source = str_replace(
            ["'tracking_platform_session'", "'cookie_secure' => false", "'cookie_http_only' => true", "'http://127.0.0.1/TrackingPlatform/'"],
            [var_export($name, true), "'cookie_secure' => " . var_export($secure, true), "'cookie_http_only' => " . var_export($httpOnly, true), var_export($url, true)],
            $this->validSource(),
        );
        if (!$accepted) {
            $this->expectException(ConfigurationException::class);
            $this->expectExceptionMessage('session_cookie_policy');
        }
        $config = (new RuntimeConfigLoader())->load($this->write($source));
        self::assertSame($name, $config->session->cookieName);
    }

    /** @return iterable<string, array{string, bool, bool, string, bool}> */
    public static function cookiePrefixProvider(): iterable
    {
        foreach (['__Secure-session', '__SECURE-session', '__Host-session', '__HOST-session', '__Http-session', '__HTTP-session', '__Host-Http-session'] as $name) {
            yield $name . ' insecure' => [$name, false, true, 'https://example.test/', false];
            yield $name . ' valid' => [$name, true, true, 'https://example.test/', true];
        }
        yield 'host subpath' => ['__Host-session', true, true, 'https://example.test/tracking/', false];
        yield 'host http subpath' => ['__Host-Http-session', true, true, 'https://example.test/tracking/', false];
        yield 'secure subpath' => ['__Secure-session', true, false, 'https://example.test/tracking/', true];
        yield 'http without HttpOnly' => ['__Http-session', true, false, 'https://example.test/', false];
        yield 'host http without HttpOnly' => ['__HOST-HTTP-session', true, false, 'https://example.test/', false];
        yield 'host without explicit URL path' => ['__Host-session', true, true, 'https://example.test', true];
        yield 'prefix-like regular name' => ['__Secure', false, false, 'http://127.0.0.1/tracking/', true];
    }

    public function testTimeoutsRejectEndTimesBeyondTheDatabaseRange(): void
    {
        $values = (new StaticPhpArrayParser())->parse($this->validSource());
        self::assertIsArray($values['session'] ?? null);
        self::assertIsArray($values['limits'] ?? null);
        $values['limits']['command_timeout_seconds'] = ['set_time' => 300, 'report_hardware' => 900, 'firmware_update' => 86400];
        $tooLong = (new \DateTimeImmutable('9999-12-31T23:59:59Z'))->getTimestamp() - time() + 86400;
        foreach ([PHP_INT_MAX, $tooLong] as $seconds) {
            foreach (['idle_timeout_seconds', 'absolute_timeout_seconds', 'set_time', 'report_hardware', 'firmware_update', 'set_operation_mode'] as $key) {
                $candidate = $values;
                if (str_ends_with($key, '_timeout_seconds')) {
                    $candidate['session']['absolute_timeout_seconds'] = $seconds;
                    $candidate['session'][$key] = $seconds;
                    $reason = $key === 'idle_timeout_seconds' ? 'session_idle' : 'session_absolute';
                } else {
                    $candidate['limits']['command_timeout_seconds'][$key] = $seconds;
                    $reason = 'command_timeout_' . $key;
                }
                try {
                    (new RuntimeConfigLoader())->fromArray($candidate);
                    self::fail('Unrepresentable timeout accepted: ' . $key);
                } catch (ConfigurationException $exception) {
                    self::assertSame($reason, $exception->reason);
                }
            }
        }
    }

    public function testLegacyDebugTimeoutMapsToOperationModeTimeout(): void
    {
        $values = (new StaticPhpArrayParser())->parse($this->validSource());
        self::assertIsArray($values['limits'] ?? null);
        $values['limits']['command_timeout_seconds'] = [
            'set_time' => 300,
            'report_hardware' => 900,
            'firmware_update' => 86400,
            'set_debug' => 17,
        ];
        $config = (new RuntimeConfigLoader())->fromArray($values);
        self::assertSame(17, $config->limits->commandTimeoutSeconds['set_operation_mode']);
        self::assertArrayNotHasKey('set_debug', $config->limits->commandTimeoutSeconds);
    }

    public function testTimeoutsAllowRepresentableEndTimesNearTheDatabaseLimit(): void
    {
        $values = (new StaticPhpArrayParser())->parse($this->validSource());
        self::assertIsArray($values['session'] ?? null);
        self::assertIsArray($values['limits'] ?? null);
        $seconds = (new \DateTimeImmutable('9999-12-30T00:00:00Z'))->getTimestamp() - time();
        $values['session']['idle_timeout_seconds'] = $seconds;
        $values['session']['absolute_timeout_seconds'] = $seconds;
        $values['limits']['command_timeout_seconds'] = ['set_time' => $seconds, 'report_hardware' => $seconds, 'firmware_update' => $seconds];
        $config = (new RuntimeConfigLoader())->fromArray($values);
        self::assertSame($seconds, $config->session->absoluteTimeoutSeconds);
        self::assertSame($seconds, $config->limits->commandTimeoutSeconds['firmware_update']);
        self::assertSame('9999', (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+' . $seconds . ' seconds')->format('Y'));
    }

    public function testCleanupRetentionDaysDefaultsToNinetyAndValidatesBounds(): void
    {
        $values = (new StaticPhpArrayParser())->parse($this->validSource());
        self::assertIsArray($values['limits'] ?? null);
        self::assertSame(90, (new RuntimeConfigLoader())->fromArray($values)->limits->cleanupRetentionDays);

        foreach ([0, 1, 90, 3650] as $days) {
            $candidate = $values;
            $candidate['limits']['cleanup_retention_days'] = $days;
            self::assertSame($days, (new RuntimeConfigLoader())->fromArray($candidate)->limits->cleanupRetentionDays);
        }

        foreach ([-1, 3651, '90', 90.5, null, true] as $invalid) {
            $candidate = $values;
            $candidate['limits']['cleanup_retention_days'] = $invalid;
            try {
                (new RuntimeConfigLoader())->fromArray($candidate);
                self::fail('Expected ConfigurationException for invalid cleanup_retention_days');
            } catch (ConfigurationException $exception) {
                self::assertSame('limit_cleanup_retention_days', $exception->reason);
            }
        }
    }

    private function write(string $source, string $name = 'runtime.php'): string
    {
        $path = $this->directory . '/' . $name;
        (new ProtectedFileStore($this->directory))->write($name, $source);
        return $path;
    }

    private function validSource(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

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
