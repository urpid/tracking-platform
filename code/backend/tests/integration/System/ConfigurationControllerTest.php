<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\System;

use DateTimeImmutable;
use DateTimeZone;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\AccountService;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\NativeMailer;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PdoSessionStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Shared\Config\RuntimeConfigLoader;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Legal\LegalDocumentLoader;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\System\ConfigurationController;
use TrackingPlatform\System\ConfigurationService;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class ConfigurationControllerTest extends DatabaseTestCase
{
    private FrozenClock $clock;
    private PasswordService $passwords;
    private TokenService $tokens;
    private PdoAccountStore $accounts;
    private SessionConfig $sessionConfig;
    private string $configDirectory;
    private Router $router;

    protected function setUp(): void
    {
        parent::setUp();
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-12-23 12:00:00.000', new DateTimeZone('UTC')));
        $this->passwords = new PasswordService(str_repeat('a', 32), false);
        $this->tokens = new TokenService();
        $this->accounts = new PdoAccountStore($this->pdo, $this->tables);
        $this->sessionConfig = new SessionConfig('configuration_test', false, true, 'Lax', 43200, 2592000);

        $this->configDirectory = sys_get_temp_dir() . '/tracking-platform-configuration-http-' . bin2hex(random_bytes(8));
        mkdir($this->configDirectory, 0700, true);
        (new ProtectedFileStore($this->configDirectory))->write('runtime.php', $this->validSource());

        $access = new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables));
        $sessions = new SessionService(new PdoSessionStore($this->pdo, $this->tables), $this->clock, $this->sessionConfig, $this->tokens, str_repeat('s', 32), userStatus: $this->accounts);
        $accounts = new AccountService($this->accounts, $this->passwords, $sessions, $access, $this->clock, $this->tokens, new NativeMailer(new \TrackingPlatform\Shared\Config\MailConfig('mail', 'noreply@example.invalid', 'Tracking Platform')), new \TrackingPlatform\Shared\Config\LegalConfig('v1', 'v1'), 'http://127.0.0.1/TrackingPlatform/');
        $controller = new ConfigurationController(
            new ConfigurationService($this->configDirectory, $access),
            $accounts,
            $sessions,
            new CsrfService(),
            $this->sessionConfig,
            dirname(__DIR__, 3) . '/source/templates',
        );
        $this->router = new Router();
        $controller->registerRoutes($this->router);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->configDirectory)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->configDirectory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                /** @var \SplFileInfo $file */
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->configDirectory);
        }
        parent::tearDown();
    }

    public function testOperatorSeesCurrentValuesInDaysAndCanSaveNewOnes(): void
    {
        $operator = $this->operatorUser();
        $token = $this->sessionToken($operator);

        $page = $this->router->dispatch(new Request('GET', 'de/system/einstellungen', cookies: ['configuration_test' => $token]));
        self::assertSame(200, $page->status);
        self::assertStringContainsString('value="0.5"', $page->body);
        self::assertStringContainsString('value="30"', $page->body);
        self::assertStringContainsString('value="90"', $page->body);
        self::assertStringContainsString('value="noreply@example.invalid"', $page->body);

        $response = $this->router->dispatch(new Request(
            'POST',
            'de/system/einstellungen',
            form: [
                'csrf_token' => (new CsrfService())->issue($token),
                'idle_days' => '1.5',
                'absolute_days' => '45',
                'from_address' => 'operator@example.invalid',
                'from_name' => 'Tracking Platform',
                'cleanup_retention_days' => '120',
            ],
            cookies: ['configuration_test' => $token],
        ));
        self::assertSame(303, $response->status);

        $config = (new RuntimeConfigLoader())->load($this->configDirectory . '/runtime.php');
        self::assertSame(129600, $config->session->idleTimeoutSeconds);
        self::assertSame(3888000, $config->session->absoluteTimeoutSeconds);
        self::assertSame('operator@example.invalid', $config->mail->fromAddress);
        self::assertSame(120, $config->limits->cleanupRetentionDays);
    }

    public function testInvalidSubmissionRenders422AndLeavesTheFileUntouched(): void
    {
        $operator = $this->operatorUser();
        $token = $this->sessionToken($operator);
        $before = file_get_contents($this->configDirectory . '/runtime.php');

        $response = $this->router->dispatch(new Request(
            'POST',
            'de/system/einstellungen',
            form: [
                'csrf_token' => (new CsrfService())->issue($token),
                'idle_days' => '0.5',
                'absolute_days' => '30',
                'from_address' => 'noreply@example.invalid',
                'from_name' => 'Tracking Platform',
                'cleanup_retention_days' => '4000',
            ],
            cookies: ['configuration_test' => $token],
        ));

        self::assertSame(422, $response->status);
        self::assertSame($before, file_get_contents($this->configDirectory . '/runtime.php'));
    }

    public function testInvalidRetentionSubmissionRenders422AndLeavesTheFileUntouched(): void
    {
        $operator = $this->operatorUser();
        $token = $this->sessionToken($operator);
        $before = file_get_contents($this->configDirectory . '/runtime.php');

        $response = $this->router->dispatch(new Request(
            'POST',
            'de/system/einstellungen',
            form: [
                'csrf_token' => (new CsrfService())->issue($token),
                'idle_days' => '31',
                'absolute_days' => '30',
                'from_address' => 'noreply@example.invalid',
                'from_name' => 'Tracking Platform',
            ],
            cookies: ['configuration_test' => $token],
        ));

        self::assertSame(422, $response->status);
        self::assertSame($before, file_get_contents($this->configDirectory . '/runtime.php'));
    }

    public function testShowRedirectsGuestsToLogin(): void
    {
        $response = $this->router->dispatch(new Request('GET', 'de/system/einstellungen'));
        self::assertSame(303, $response->status);
        self::assertStringContainsString('de%2Fanmelden', $response->headers['Location'] ?? '');
    }

    public function testSmallIdleTimeoutSurvivesDisplayRoundTrip(): void
    {
        $operator = $this->operatorUser();
        $token = $this->sessionToken($operator);
        $store = new ProtectedFileStore($this->configDirectory);
        $store->write('runtime.php', str_replace("'idle_timeout_seconds' => 43200", "'idle_timeout_seconds' => 300", $store->read('runtime.php')));

        $page = $this->router->dispatch(new Request('GET', 'de/system/einstellungen', cookies: ['configuration_test' => $token]));
        self::assertSame(200, $page->status);
        self::assertStringContainsString('value="0.003472"', $page->body);

        $response = $this->router->dispatch(new Request(
            'POST',
            'de/system/einstellungen',
            form: [
                'csrf_token' => (new CsrfService())->issue($token),
                'idle_days' => '0.003472',
                'absolute_days' => '30',
                'from_address' => 'noreply@example.invalid',
                'from_name' => 'Tracking Platform',
            ],
            cookies: ['configuration_test' => $token],
        ));
        self::assertSame(303, $response->status);
        self::assertSame(300, (new RuntimeConfigLoader())->load($this->configDirectory . '/runtime.php')->session->idleTimeoutSeconds);
    }

    public function testNonOperatorPostIsForbidden(): void
    {
        $user = $this->user('configuration-plain-post');
        $token = $this->sessionToken($user);

        $response = $this->router->dispatch(new Request(
            'POST',
            'de/system/einstellungen',
            form: [
                'csrf_token' => (new CsrfService())->issue($token),
                'idle_days' => '1',
                'absolute_days' => '30',
                'from_address' => 'noreply@example.invalid',
                'from_name' => 'Tracking Platform',
            ],
            cookies: ['configuration_test' => $token],
        ));
        self::assertSame(403, $response->status);
    }

    public function testCorruptConfigurationRenders500OnShowAndSave(): void
    {
        $operator = $this->operatorUser();
        $token = $this->sessionToken($operator);
        $store = new ProtectedFileStore($this->configDirectory);
        $store->write('runtime.php', str_replace("'table_prefix' => 'tp_',", '', $store->read('runtime.php')));

        $page = $this->router->dispatch(new Request('GET', 'de/system/einstellungen', cookies: ['configuration_test' => $token]));
        self::assertSame(500, $page->status);

        $response = $this->router->dispatch(new Request(
            'POST',
            'de/system/einstellungen',
            form: [
                'csrf_token' => (new CsrfService())->issue($token),
                'idle_days' => '1',
                'absolute_days' => '30',
                'from_address' => 'noreply@example.invalid',
                'from_name' => 'Tracking Platform',
            ],
            cookies: ['configuration_test' => $token],
        ));
        self::assertSame(500, $response->status);
    }

    public function testMissingCsrfIsRejected(): void
    {
        $operator = $this->operatorUser();
        $token = $this->sessionToken($operator);

        try {
            $this->router->dispatch(new Request(
                'POST',
                'de/system/einstellungen',
                form: [
                    'idle_days' => '1',
                    'absolute_days' => '30',
                    'from_address' => 'noreply@example.invalid',
                    'from_name' => 'Tracking Platform',
                ],
                cookies: ['configuration_test' => $token],
            ));
            self::fail('Expected HttpException for missing CSRF token.');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
        }
    }

    public function testNonOperatorIsForbidden(): void
    {
        $user = $this->user('configuration-plain');
        $token = $this->sessionToken($user);

        $response = $this->router->dispatch(new Request('GET', 'de/system/einstellungen', cookies: ['configuration_test' => $token]));
        self::assertSame(403, $response->status);
    }

    public function testOperatorCanSaveLegalDocumentsBumpVersionAndToggleImprint(): void
    {
        $operator = $this->operatorUser();
        $token = $this->sessionToken($operator);
        $now = $this->clock->now();
        $this->accounts->addLegalConsent($operator, 'terms', 'v1', 'browser', $now);
        $this->accounts->addLegalConsent($operator, 'privacy', 'v1', 'browser', $now);
        self::assertTrue($this->accounts->hasCurrentLegalConsents($operator, 'v1', 'v1'));

        $page = $this->router->dispatch(new Request('GET', 'de/system/einstellungen', cookies: ['configuration_test' => $token]));
        self::assertSame(200, $page->status);
        self::assertStringContainsString('name="form_section" value="legal"', $page->body);
        self::assertSame(6, substr_count($page->body, '<details class="legal-doc-details">'));
        self::assertStringNotContainsString('<details class="legal-doc-details" open', $page->body);
        self::assertStringContainsString('name="terms_de"', $page->body);
        self::assertStringContainsString('name="privacy_en"', $page->body);
        self::assertStringContainsString('name="imprint_de"', $page->body);

        $invalid = $this->router->dispatch(new Request(
            'POST',
            'de/system/einstellungen',
            form: [
                'csrf_token' => (new CsrfService())->issue($token),
                'form_section' => 'legal',
                'terms_version' => '../invalid',
                'privacy_version' => 'v1',
                'terms_de' => '## AGB',
                'terms_en' => '## Terms',
                'privacy_de' => '## Datenschutz',
                'privacy_en' => '## Privacy',
                'imprint_de' => '',
                'imprint_en' => '',
            ],
            cookies: ['configuration_test' => $token],
        ));
        self::assertSame(422, $invalid->status);
        self::assertSame(6, substr_count($invalid->body, '<details class="legal-doc-details" open>'));
        self::assertStringContainsString('value="../invalid"', $invalid->body);

        $saved = $this->router->dispatch(new Request(
            'POST',
            'de/system/einstellungen',
            form: [
                'csrf_token' => (new CsrfService())->issue($token),
                'form_section' => 'legal',
                'terms_version' => 'v2',
                'privacy_version' => 'v2',
                'terms_de' => "## AGB v2\n\nNeuer Text",
                'terms_en' => "## Terms v2\n\nNew text",
                'privacy_de' => "## Datenschutz v2\n\nNeuer Text",
                'privacy_en' => "## Privacy v2\n\nNew text",
                'imprint_de' => "Max Beispiel\nMusterweg 1\n12345 Stadt",
                'imprint_en' => '',
            ],
            cookies: ['configuration_test' => $token],
        ));
        self::assertSame(303, $saved->status);
        self::assertStringContainsString('saved=legal', (string) ($saved->headers['Location'] ?? ''));

        $config = (new RuntimeConfigLoader())->load($this->configDirectory . '/runtime.php');
        self::assertSame('v2', $config->legal->termsVersion);
        self::assertSame('v2', $config->legal->privacyVersion);
        self::assertFalse($this->accounts->hasCurrentLegalConsents($operator, $config->legal->termsVersion, $config->legal->privacyVersion));
        self::assertTrue(LegalDocumentLoader::hasImprint($this->configDirectory));
        self::assertSame("## AGB v2\n\nNeuer Text", LegalDocumentLoader::readEditableMarkdown($this->configDirectory, 'de', 'terms', 'v2'));

        $noticePage = $this->router->dispatch(new Request('GET', 'de/system/einstellungen', query: ['saved' => 'legal'], cookies: ['configuration_test' => $token]));
        self::assertSame(200, $noticePage->status);
        self::assertStringContainsString('Rechtstexte gespeichert.', $noticePage->body);
        self::assertStringContainsString('de%2Fimpressum', $noticePage->body);
    }

    private function operatorUser(): int
    {
        $userId = $this->user('configuration-operator');
        $date = $this->clock->now()->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, ?, ?, ?, NULL)')->execute([$userId, 'operator', $userId, $date]);

        return $userId;
    }

    private function user(string $prefix): int
    {
        $now = $this->clock->now();
        $pending = $this->accounts->createPendingUser($prefix . '-' . bin2hex(random_bytes(4)) . '@example.test', $this->passwords->hash('configuration password 12'), 'de', $now);

        return $this->accounts->activateUser($pending->id, $now)->id;
    }

    private function sessionToken(int $userId): string
    {
        $sessions = new SessionService(new PdoSessionStore($this->pdo, $this->tables), $this->clock, $this->sessionConfig, $this->tokens, str_repeat('s', 32), userStatus: $this->accounts);

        return $sessions->create($userId)->token;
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
