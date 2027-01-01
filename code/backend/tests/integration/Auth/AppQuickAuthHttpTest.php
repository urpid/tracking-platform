<?php

declare(strict_types=1);

namespace TrackingPlatform\BackendTests\Integration\Auth;

use DateTimeImmutable;
use DateTimeZone;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\AccountService;
use TrackingPlatform\Auth\AppQuickAuthController;
use TrackingPlatform\Auth\AppQuickAuthService;
use TrackingPlatform\Auth\AuthController;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\Mailer;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PdoSessionStore;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Shared\Config\ApplicationConfig;
use TrackingPlatform\Shared\Config\LegalConfig;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationRunner;
use TrackingPlatform\Shared\Database\NullSchemaPreflight;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SchemaMigrationsRepository;
use TrackingPlatform\Shared\Database\SqlScriptParser;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Legal\LegalDocumentLoader;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class AppQuickAuthHttpTest extends DatabaseTestCase
{
    private string $configDirectory;
    private FrozenClock $clock;
    private QuickAuthTestMailer $mailer;
    private TokenService $tokens;
    private PdoAccountStore $accountStore;
    private PdoSessionStore $sessionStore;
    private SessionService $sessions;
    private AccountService $accounts;
    private PdoDeviceRepository $devices;
    private Router $router;

    protected function setUp(): void
    {
        parent::setUp();
        $migrationsDir = dirname(__DIR__, 3) . '/source/database/migrations';
        $catalog = new MigrationCatalog($migrationsDir, new ProtectedMigrationSourceReader(new ProtectedFileStore($migrationsDir)));
        (new MigrationRunner(
            $this->pdo,
            $catalog,
            $this->tables,
            new SchemaMigrationsRepository($this->tables),
            new SqlScriptParser(),
            new NullSchemaPreflight(),
        ))->apply();

        $this->configDirectory = sys_get_temp_dir() . '/tp-quick-auth-' . bin2hex(random_bytes(8));
        mkdir($this->configDirectory, 0700, true);
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-12-31 14:30:00.000', new DateTimeZone('UTC')));
        $this->mailer = new QuickAuthTestMailer();
        $this->tokens = new TokenService();
        $this->accountStore = new PdoAccountStore(
            $this->pdo,
            $this->tables,
            disposableDomainChecker: static fn(string $domain): bool => $domain === 'trash.test',
        );
        $this->sessionStore = new PdoSessionStore($this->pdo, $this->tables);
        $passwords = new PasswordService(str_repeat('p', 32));
        $access = new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables));
        $appConfig = new ApplicationConfig('test', false, 'https://tracker.example.test', 'UTC', 'de', ['de', 'en']);
        $legalConfig = new LegalConfig('1.2', '2.1');
        $sessionConfig = new SessionConfig('tracking_session', true, true, 'Lax', 604800, 2592000);
        $limitsConfig = new LimitsConfig(devicesPerPrivateAccount: 2, positionsBatchMaxItems: 50);

        $this->sessions = new SessionService(
            $this->sessionStore,
            $this->clock,
            $sessionConfig,
            $this->tokens,
            str_repeat('a', 32),
            300,
            $this->accountStore,
            '/',
        );
        $this->accounts = new AccountService(
            $this->accountStore,
            $passwords,
            $this->sessions,
            $access,
            $this->clock,
            $this->tokens,
            $this->mailer,
            $legalConfig,
            $appConfig->baseUrl,
        );
        $this->devices = new PdoDeviceRepository($this->pdo, $this->tables);

        $this->router = new Router();
        (new AuthController(
            $this->accounts,
            $this->sessions,
            new CsrfService(),
            $this->tokens,
            str_repeat('f', 32),
            $appConfig,
            $legalConfig,
            $sessionConfig,
            dirname(__DIR__, 3) . '/source/templates',
            $this->clock,
        ))->registerRoutes($this->router);
        (new AppQuickAuthController(
            new AppQuickAuthService(
                $this->accountStore,
                $passwords,
                $this->sessions,
                $this->tokens,
                $this->mailer,
                $this->devices,
                $legalConfig,
                $limitsConfig,
                $this->clock,
                $appConfig->baseUrl,
            ),
            $this->sessions,
            $appConfig,
            $legalConfig,
            $sessionConfig,
            $this->configDirectory,
        ))->registerRoutes($this->router);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->configDirectory)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->configDirectory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $item) {
                if ($item->isDir()) {
                    rmdir($item->getPathname());
                } else {
                    unlink($item->getPathname());
                }
            }
            rmdir($this->configDirectory);
        }
        parent::tearDown();
    }

    public function testSetupInfoReturnsDynamicVersionsAndBackendUrls(): void
    {
        $de = $this->router->dispatch(new Request('GET', 'api/v1/app/setup-info', query: ['lang' => 'de']));
        self::assertSame(200, $de->status);
        $deData = $this->decodeJson($de->body);
        self::assertTrue($deData['success']);
        self::assertSame('de', $deData['locale']);
        self::assertSame('1.2', $deData['terms_version']);
        self::assertSame('2.1', $deData['privacy_version']);
        self::assertSame('https://tracker.example.test/index.php?route=de%2Fagb', $deData['terms_url']);
        self::assertSame('https://tracker.example.test/index.php?route=de%2Fdatenschutz', $deData['privacy_url']);
        self::assertNull($deData['imprint_url']);
        self::assertSame(8, $deData['min_password_length']);

        LegalDocumentLoader::saveDocument($this->configDirectory, 'en', 'imprint', 'Example Operator');
        $en = $this->router->dispatch(new Request('GET', 'api/v1/app/setup-info', query: ['lang' => 'en']));
        self::assertSame(200, $en->status);
        $enData = $this->decodeJson($en->body);
        self::assertSame('en', $enData['locale']);
        self::assertSame('https://tracker.example.test/index.php?route=en%2Fterms', $enData['terms_url']);
        self::assertSame('https://tracker.example.test/index.php?route=en%2Fprivacy', $enData['privacy_url']);
        self::assertSame('https://tracker.example.test/index.php?route=en%2Fimprint', $enData['imprint_url']);
    }

    public function testNewPendingAccountKeepsDormantSessionThenAutoLogsInAfterVerification(): void
    {
        $token = $this->tokens->generate('dvt_');
        $response = $this->postQuickAuth([
            'email' => 'Neu@Example.test',
            'password' => 'secret123',
            'accepted_legal' => true,
            'terms_version' => '1.2',
            'privacy_version' => '2.1',
            'locale' => 'de',
            'device_token' => $token,
            'device_name' => '',
        ]);

        self::assertSame(201, $response->status);
        $data = $this->decodeJson($response->body);
        self::assertTrue($data['success']);
        self::assertSame('pending_verification', $data['status']);
        self::assertSame('Device-20261231-1430', $data['device']['name']);
        self::assertStringStartsWith('dev_', $data['device']['id']);
        $sessionToken = $data['session']['cookie_value'];
        self::assertIsString($sessionToken);
        self::assertCount(1, $this->mailer->messages);

        // Before verification: protected auth fails, dormant session stays unrevoked, login page explains waiting.
        self::assertNull($this->sessions->authenticate($sessionToken));
        $sessionRow = $this->sessionStore->findByTokenHash($this->tokens->hash($sessionToken));
        self::assertNotNull($sessionRow);
        self::assertNull($sessionRow->revokedAt);

        $waitingPage = $this->router->dispatch(new Request('GET', 'de/anmelden', cookies: [
            'tracking_session' => $sessionToken,
        ]));
        self::assertSame(200, $waitingPage->status);
        self::assertStringContainsString('noch nicht bestätigt', $waitingPage->body);

        // After clicking the verification link, the existing session works immediately.
        $verifyToken = $this->extractVerificationToken($this->mailer->messages[0]['text']);
        $this->accounts->verifyEmail($verifyToken);

        self::assertNotNull($this->sessions->authenticate($sessionToken));
        $autoRedirect = $this->router->dispatch(new Request('GET', 'de/anmelden', cookies: [
            'tracking_session' => $sessionToken,
        ]));
        self::assertSame(303, $autoRedirect->status);
        self::assertSame('index.php?route=de%2Fgeraete', $autoRedirect->headers['Location']);
    }

    public function testReSubmittingSameUnverifiedEmailOverwritesAccountAndDoesNotTouchOtherEmails(): void
    {
        $firstToken = $this->tokens->generate('dvt_');
        $first = $this->postQuickAuth([
            'email' => 'typo@example.test',
            'password' => 'firstpass1',
            'accepted_legal' => true,
            'terms_version' => '1.2',
            'privacy_version' => '2.1',
            'locale' => 'de',
            'device_token' => $firstToken,
            'device_name' => 'First Device',
        ], '10.0.0.1');
        self::assertSame(201, $first->status);
        $firstSession = $this->decodeJson($first->body)['session']['cookie_value'];

        // A different email reusing the same device token must fail with 409 and leave first account untouched.
        $collision = $this->postQuickAuth([
            'email' => 'other@example.test',
            'password' => 'otherpass1',
            'accepted_legal' => true,
            'terms_version' => '1.2',
            'privacy_version' => '2.1',
            'locale' => 'de',
            'device_token' => $firstToken,
        ], '10.0.0.2');
        self::assertSame(409, $collision->status);
        self::assertSame('token_already_registered', $this->decodeJson($collision->body)['error']);
        self::assertNotNull($this->accountStore->findUserByEmail('typo@example.test'));

        // Same unverified email with new password and new device token cleanly overwrites the pending account.
        $secondToken = $this->tokens->generate('dvt_');
        $second = $this->postQuickAuth([
            'email' => 'typo@example.test',
            'password' => 'secondpass2',
            'accepted_legal' => true,
            'terms_version' => '1.2',
            'privacy_version' => '2.1',
            'locale' => 'de',
            'device_token' => $secondToken,
            'device_name' => 'Second Device',
        ], '10.0.0.3');
        self::assertSame(201, $second->status);
        $secondData = $this->decodeJson($second->body);
        self::assertSame('Second Device', $secondData['device']['name']);
        self::assertNull($this->devices->tokenByHash($this->tokens->hash($firstToken)));
        self::assertNotNull($this->devices->tokenByHash($this->tokens->hash($secondToken)));

        self::assertNull($this->sessionStore->findByTokenHash($this->tokens->hash($firstSession)));
        self::assertNull($this->sessions->authenticate($firstSession));
        self::assertFalse($this->sessions->isPendingVerificationSession($firstSession));

        $latestVerify = $this->extractVerificationToken($this->mailer->messages[count($this->mailer->messages) - 1]['text']);
        $this->accounts->verifyEmail($latestVerify);
        self::assertFalse($this->accounts->login('typo@example.test', 'firstpass1', '10.0.0.4')['success']);
        self::assertTrue($this->accounts->login('typo@example.test', 'secondpass2', '10.0.0.4')['success']);
    }

    public function testActiveAccountRejectsWrongPasswordAndLogsInWithCorrectPassword(): void
    {
        $firstToken = $this->tokens->generate('dvt_');
        $created = $this->postQuickAuth([
            'email' => 'active@example.test',
            'password' => 'correctpass1',
            'accepted_legal' => true,
            'terms_version' => '1.2',
            'privacy_version' => '2.1',
            'locale' => 'en',
            'device_token' => $firstToken,
            'device_name' => 'Phone 1',
        ]);
        self::assertSame(201, $created->status);
        $this->accounts->verifyEmail($this->extractVerificationToken($this->mailer->messages[0]['text']));

        $wrong = $this->postQuickAuth([
            'email' => 'active@example.test',
            'password' => 'wrongpass9',
            'accepted_legal' => true,
            'terms_version' => '1.2',
            'privacy_version' => '2.1',
            'locale' => 'en',
            'device_token' => $this->tokens->generate('dvt_'),
        ]);
        self::assertSame(401, $wrong->status);
        self::assertSame('invalid_credentials', $this->decodeJson($wrong->body)['error']);

        $secondToken = $this->tokens->generate('dvt_');
        $login = $this->postQuickAuth([
            'email' => 'active@example.test',
            'password' => 'correctpass1',
            'accepted_legal' => false,
            'terms_version' => '',
            'privacy_version' => '',
            'locale' => 'en',
            'device_token' => $secondToken,
            'device_name' => 'Phone 2',
        ]);
        self::assertSame(200, $login->status);
        $loginData = $this->decodeJson($login->body);
        self::assertSame('active', $loginData['status']);
        self::assertSame('Phone 2', $loginData['device']['name']);
        self::assertTrue($loginData['session']['httponly']);
        self::assertSame(604800, $loginData['session']['activity_max_age']);
        self::assertNotNull($this->sessions->authenticate($loginData['session']['cookie_value']));

        // Network-drop retry with the SAME device_token for the SAME active user succeeds idempotently (even at device_limit = 2).
        $retrySameToken = $this->postQuickAuth([
            'email' => 'active@example.test',
            'password' => 'correctpass1',
            'accepted_legal' => true,
            'terms_version' => '1.2',
            'privacy_version' => '2.1',
            'locale' => 'en',
            'device_token' => $secondToken,
            'device_name' => 'Phone 2 Retry',
        ]);
        self::assertSame(200, $retrySameToken->status);
        $retryData = $this->decodeJson($retrySameToken->body);
        self::assertSame($loginData['device']['id'], $retryData['device']['id']);
        self::assertSame('Phone 2', $retryData['device']['name']);

        // Another user trying to claim an active user's existing token gets 409 token_already_registered.
        $foreign = $this->postQuickAuth([
            'email' => 'foreign@example.test',
            'password' => 'foreignpass1',
            'accepted_legal' => true,
            'terms_version' => '1.2',
            'privacy_version' => '2.1',
            'locale' => 'en',
            'device_token' => $secondToken,
        ]);
        self::assertSame(409, $foreign->status);
        self::assertSame('token_already_registered', $this->decodeJson($foreign->body)['error']);

        // Third distinct device hits device_limit (configured to 2).
        $limit = $this->postQuickAuth([
            'email' => 'active@example.test',
            'password' => 'correctpass1',
            'accepted_legal' => true,
            'terms_version' => '1.2',
            'privacy_version' => '2.1',
            'locale' => 'en',
            'device_token' => $this->tokens->generate('dvt_'),
        ]);
        self::assertSame(422, $limit->status);
        self::assertSame('device_limit', $this->decodeJson($limit->body)['error']);
    }

    public function testValidationErrorsReturnExpectedStatuses(): void
    {
        $badJson = $this->router->dispatch(new Request('POST', 'api/v1/app/quick-auth', [], [], [], [], [], '127.0.0.1', '/index.php', '{invalid'));
        self::assertSame(400, $badJson->status);

        $noConsent = $this->postQuickAuth([
            'email' => 'noconsent@example.test',
            'password' => 'secret123',
            'accepted_legal' => false,
            'terms_version' => '1.2',
            'privacy_version' => '2.1',
            'locale' => 'de',
            'device_token' => $this->tokens->generate('dvt_'),
        ]);
        self::assertSame(422, $noConsent->status);
        $noConsentData = $this->decodeJson($noConsent->body);
        self::assertSame('legal_consent_required', $noConsentData['error']);
        self::assertSame('1.2', $noConsentData['terms_version']);
        self::assertSame('2.1', $noConsentData['privacy_version']);

        $shortPassword = $this->postQuickAuth([
            'email' => 'short@example.test',
            'password' => '1234567',
            'accepted_legal' => true,
            'terms_version' => '1.2',
            'privacy_version' => '2.1',
            'locale' => 'de',
            'device_token' => $this->tokens->generate('dvt_'),
        ]);
        self::assertSame(422, $shortPassword->status);
        self::assertSame('password_length', $this->decodeJson($shortPassword->body)['error']);

        $badToken = $this->postQuickAuth([
            'email' => 'badtok@example.test',
            'password' => 'secret123',
            'accepted_legal' => true,
            'terms_version' => '1.2',
            'privacy_version' => '2.1',
            'locale' => 'de',
            'device_token' => 'not_a_token',
        ]);
        self::assertSame(422, $badToken->status);
        self::assertSame('invalid_token', $this->decodeJson($badToken->body)['error']);

        $disposable = $this->postQuickAuth([
            'email' => 'user@trash.test',
            'password' => 'secret123',
            'accepted_legal' => true,
            'terms_version' => '1.2',
            'privacy_version' => '2.1',
            'locale' => 'de',
            'device_token' => $this->tokens->generate('dvt_'),
        ]);
        self::assertSame(422, $disposable->status);
        self::assertSame('disposable_email', $this->decodeJson($disposable->body)['error']);
    }

    /** @param array<string, mixed> $payload */
    private function postQuickAuth(array $payload, string $remoteAddress = '127.0.0.1'): \TrackingPlatform\Shared\Http\Response
    {
        return $this->router->dispatch(new Request(
            'POST',
            'api/v1/app/quick-auth',
            ['content-type' => 'application/json'],
            [],
            [],
            [],
            [],
            $remoteAddress,
            '/index.php',
            json_encode($payload, JSON_THROW_ON_ERROR),
        ));
    }

    /** @return array<string, mixed> */
    private function decodeJson(string $body): array
    {
        $decoded = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }

    private function extractVerificationToken(string $text): string
    {
        if (preg_match('/#(emv_[A-Za-z0-9_-]+)/', $text, $match) !== 1) {
            self::fail('Verification token not found in email body.');
        }

        return $match[1];
    }
}

final class QuickAuthTestMailer implements Mailer
{
    /** @var list<array{recipient: string, subject: string, text: string, html: ?string}> */
    public array $messages = [];

    public function send(string $recipient, string $subject, string $body, ?string $htmlBody = null): void
    {
        $this->messages[] = [
            'recipient' => $recipient,
            'subject' => $subject,
            'text' => $body,
            'html' => $htmlBody,
        ];
    }
}
