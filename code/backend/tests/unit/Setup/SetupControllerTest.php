<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Setup;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Setup\SetupController;
use TrackingPlatform\Setup\SetupService;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\View\View;

final class SetupControllerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/tracking-setup-controller-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/config', 0770, true);
        copy(dirname(__DIR__, 3) . '/source/config/runtime.example.php', $this->directory . '/config/runtime.example.php');
        copy(dirname(__DIR__, 3) . '/source/backend-release.json', $this->directory . '/backend-release.json');
    }

    protected function tearDown(): void
    {
        if (isset($this->directory) && is_dir($this->directory)) {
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
        parent::tearDown();
    }

    public function testShowUsesEmptyDatabaseHostAndNameDefaultsAndRendersSetupFormHelpers(): void
    {
        $response = $this->controller('de')->show(new Request('GET', 'installer', headers: ['host' => 'tp.justweird.one'], scriptPath: '/tracking-test/index.php'));
        self::assertSame(200, $response->status);
        $body = $this->body($response);
        self::assertStringContainsString('name="database_host" value=""', $body);
        self::assertStringContainsString('name="database_name" value=""', $body);
        self::assertStringContainsString('name="database_port" type="number" min="1" max="65535" value="3306"', $body);
        self::assertStringContainsString('name="table_prefix" value="tp_"', $body);
        self::assertStringContainsString('id="drop_existing_tables" name="drop_existing_tables" value="1" checked', $body);
        self::assertStringContainsString('<br>Entwicklung: Log-Level debug', $body);
        self::assertStringContainsString('<script src="assets/setup-form.js?v=1" defer></script>', $body);
        self::assertStringContainsString('name="terms_accepted" value="1"', $body);
        self::assertStringContainsString('name="privacy_accepted" value="1"', $body);
        self::assertStringContainsString('minlength="8"', $body);
        self::assertStringContainsString('Mindestens 8 und höchstens 1024 Zeichen.', $body);
        self::assertStringContainsString('de%2Fagb', $body);
        self::assertStringContainsString('de%2Fdatenschutz', $body);

        $english = $this->controller('en')->show(new Request('GET', 'installer', headers: ['host' => 'tp.justweird.one'], scriptPath: '/tracking-test/index.php'));
        self::assertSame(200, $english->status);
        $englishBody = $this->body($english);
        self::assertStringContainsString('<br>Development: debug log level', $englishBody);
        self::assertStringContainsString('Between 8 and 1024 characters.', $englishBody);
    }

    public function testLegalDocumentsRenderPreInstallWithBackToSetupLink(): void
    {
        $termsDe = $this->controller('de')->legalDocument(new Request('GET', 'de/agb'), 'de', 'terms');
        self::assertSame(200, $termsDe->status);
        $termsBody = $this->body($termsDe);
        self::assertStringContainsString('Zurück zur Einrichtung', $termsBody);
        self::assertStringNotContainsString('de%2Fanmelden', $termsBody);

        $privacyEn = $this->controller('en')->legalDocument(new Request('GET', 'en/privacy'), 'en', 'privacy');
        self::assertSame(200, $privacyEn->status);
        $privacyBody = $this->body($privacyEn);
        self::assertStringContainsString('Back to setup', $privacyBody);
        self::assertStringNotContainsString('en%2Flogin', $privacyBody);
    }

    public function testDatabaseConnectionErrorRendersLocalizedFormWithAllSubmittedValues(): void
    {
        $csrf = str_repeat('a', 64);
        $input = $this->input();
        $controller = new SetupController(new SetupService($this->directory), new View(dirname(__DIR__, 3) . '/source/templates', 'de'));
        $response = $controller->install(new Request(
            'POST',
            'installer',
            cookies: ['tracking_setup_csrf' => $csrf],
            form: ['csrf_token' => $csrf] + $input,
            scriptPath: '/tracking-test/index.php',
        ));

        self::assertSame(422, $response->status);
        $body = $this->body($response);
        self::assertStringContainsString('data-form-error', $body);
        self::assertStringContainsString('<p data-form-error', $body);
        self::assertStringNotContainsString('data-form-back', $body);
        self::assertStringNotContainsString('data-history-back', $body);
        self::assertStringContainsString('<form id="setup-form"', $body);
        self::assertStringContainsString('Die Datenbank ist nicht erreichbar.', $body);
        self::assertStringContainsString('name="database_host" value="127.0.0.1"', $body);
        self::assertStringContainsString('name="database_password" type="password" value="database-password"', $body);
        self::assertStringContainsString('name="operator_password" type="password" value="operator-password"', $body);
        self::assertStringContainsString('name="terms_accepted" value="1" checked required', $body);
        self::assertStringContainsString('name="privacy_accepted" value="1" checked required', $body);
        self::assertStringContainsString('id="drop_existing_tables" name="drop_existing_tables" value="1">', $body);
        self::assertStringNotContainsString('id="drop_existing_tables" name="drop_existing_tables" value="1" checked', $body);
        $checkedInput = $input;
        $checkedInput['drop_existing_tables'] = '1';
        $checkedResponse = $controller->install(new Request(
            'POST',
            'installer',
            cookies: ['tracking_setup_csrf' => $csrf],
            form: ['csrf_token' => $csrf] + $checkedInput,
            scriptPath: '/tracking-test/index.php',
        ));
        self::assertSame(422, $checkedResponse->status);
        self::assertStringContainsString('id="drop_existing_tables" name="drop_existing_tables" value="1" checked', $this->body($checkedResponse));
        self::assertArrayHasKey('Set-Cookie', $response->headers);
        self::assertStringNotContainsString('SQLSTATE', $body);
    }

    public function testEnglishConfigurationErrorUsesEnglishMessageAndPreservesSelectedEnvironment(): void
    {
        $csrf = str_repeat('b', 64);
        $input = $this->input();
        $input['environment'] = 'production';
        $input['base_url'] = 'not-a-url';
        $controller = new SetupController(new SetupService($this->directory), new View(dirname(__DIR__, 3) . '/source/templates', 'en'));
        $response = $controller->install(new Request(
            'POST',
            'installer',
            cookies: ['tracking_setup_csrf' => $csrf],
            form: ['csrf_token' => $csrf] + $input,
            scriptPath: '/tracking-test/index.php',
            secureTransport: true,
        ));

        self::assertSame(422, $response->status);
        $body = $this->body($response);
        self::assertStringContainsString('The base URL is invalid.', $body);
        self::assertStringContainsString('value="production" selected', $body);
        self::assertStringNotContainsString('value="development" selected', $body);
        self::assertStringContainsString('name="operator_password" type="password" value="operator-password"', $body);
    }

    public function testInvalidOperatorReturnsFieldMessageAndRetainsPasswordValues(): void
    {
        $csrf = str_repeat('c', 64);
        $input = $this->input();
        $input['operator_email'] = 'invalid-email';
        $input['operator_password_repeat'] = 'different-password';
        $response = $this->controller('de')->install(new Request(
            'POST',
            'installer',
            cookies: ['tracking_setup_csrf' => $csrf],
            form: ['csrf_token' => $csrf] + $input,
            scriptPath: '/tracking-test/index.php',
        ));

        self::assertSame(422, $response->status);
        $body = $this->body($response);
        self::assertStringContainsString('Die Betreiber-E-Mail-Adresse ist ungültig.', $body);
        self::assertStringContainsString('value="invalid-email"', $body);
        self::assertStringContainsString('name="operator_password_repeat" type="password" value="different-password"', $body);
    }

    public function testCsrfFailureReturnsFormAndRetainsSubmittedValues(): void
    {
        $cookieToken = str_repeat('d', 64);
        $input = $this->input();
        $response = $this->controller('de')->install(new Request(
            'POST',
            'installer',
            cookies: ['tracking_setup_csrf' => $cookieToken],
            form: ['csrf_token' => str_repeat('e', 64)] + $input,
            scriptPath: '/tracking-test/index.php',
        ));

        self::assertSame(403, $response->status);
        $body = $this->body($response);
        self::assertStringContainsString('Die Sicherheitsprüfung ist fehlgeschlagen.', $body);
        self::assertStringContainsString('name="database_password" type="password" value="database-password"', $body);
        self::assertStringContainsString('name="operator_password" type="password" value="operator-password"', $body);
        $setCookie = $response->headers['Set-Cookie'] ?? '';
        self::assertStringContainsString('tracking_setup_csrf=' . $cookieToken, is_array($setCookie) ? implode('; ', $setCookie) : $setCookie);
    }

    public function testProductionOverHttpPassesTransportAndBaseUrlValidation(): void
    {
        $csrf = str_repeat('f', 64);
        $input = $this->input();
        $input['environment'] = 'production';
        $input['base_url'] = 'http://server.lan:8080/tracking-test/';
        $input['operator_password_repeat'] = 'does-not-match';
        $response = $this->controller('de')->install(new Request(
            'POST',
            'installer',
            cookies: ['tracking_setup_csrf' => $csrf],
            form: ['csrf_token' => $csrf] + $input,
            scriptPath: '/tracking-test/index.php',
            secureTransport: false,
        ));

        self::assertSame(422, $response->status);
        $body = $this->body($response);
        self::assertStringContainsString('value="http://server.lan:8080/tracking-test/"', $body);
        self::assertStringContainsString('value="production" selected', $body);
        self::assertStringContainsString('name="operator_password" type="password" value="operator-password"', $body);
    }

    public function testConfigurationAndOperatorValidationUseWhitelistedFieldReasons(): void
    {
        /** @var list<callable(array<string, string>): array{0: array<string, string>, 1: string}> $cases */
        $cases = [
            static function (array $input): array {
                $input['database_port'] = 'not-a-port';
                return [$input, 'setup_config_database_port'];
            },
            static function (array $input): array {
                $input['base_url'] = 'not-a-url';
                return [$input, 'setup_config_base_url'];
            },
            static function (array $input): array {
                $input['operator_email'] = 'invalid-email';
                return [$input, 'setup_operator_email'];
            },
            static function (array $input): array {
                $input['operator_password'] = '1234567';
                $input['operator_password_repeat'] = '1234567';
                return [$input, 'setup_operator_password'];
            },
            static function (array $input): array {
                $input['operator_password'] = "\xFF";
                $input['operator_password_repeat'] = "\xFF";
                return [$input, 'setup_operator_password'];
            },
            static function (array $input): array {
                $input['operator_password_repeat'] = 'different-password';
                return [$input, 'setup_operator_password_confirmation'];
            },
            static function (array $input): array {
                $input['locale'] = 'fr';
                return [$input, 'setup_config_locale'];
            },
            static function (array $input): array {
                $input['terms_accepted'] = '';
                return [$input, 'setup_legal_consent'];
            },
            static function (array $input): array {
                $input['privacy_accepted'] = '';
                return [$input, 'setup_legal_consent'];
            },
            static function (array $input): array {
                $input['terms_version'] = 'old';
                return [$input, 'setup_legal_version'];
            },
        ];

        foreach ($cases as $case) {
            [$input, $expected] = $case($this->input());
            try {
                (new SetupService($this->directory))->install($input);
                self::fail('Expected setup validation to fail.');
            } catch (HttpException $error) {
                self::assertSame(422, $error->status);
                self::assertSame($expected, $error->error);
            }
        }
    }

    /** @return array<string, string> */
    private function input(): array
    {
        return [
            'environment' => 'development', 'base_url' => 'http://127.0.0.1/tracking-test/', 'locale' => 'de',
            'database_host' => '127.0.0.1', 'database_port' => '1', 'database_name' => 'tracking_platform_test',
            'database_user' => 'database-user', 'database_password' => 'database-password', 'table_prefix' => 'tp_',
            'operator_email' => 'operator@example.invalid', 'operator_password' => 'operator-password',
            'operator_password_repeat' => 'operator-password', 'mail_from' => 'noreply@example.invalid',
            'terms_accepted' => '1', 'privacy_accepted' => '1', 'terms_version' => 'v1', 'privacy_version' => 'v1',
        ];
    }

    private function controller(string $locale): SetupController
    {
        return new SetupController(new SetupService($this->directory), new View(dirname(__DIR__, 3) . '/source/templates', $locale));
    }

    private function body(\TrackingPlatform\Shared\Http\Response $response): string
    {
        self::assertIsString($response->body);

        return $response->body;
    }
}
