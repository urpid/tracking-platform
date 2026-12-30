<?php

declare(strict_types=1);

namespace TrackingPlatform\BackendTests\Integration\Auth;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\AccountService;
use TrackingPlatform\Auth\AuthController;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\Mailer;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PdoSessionStore;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Shared\Config\ApplicationConfig;
use TrackingPlatform\Shared\Config\LegalConfig;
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
use TrackingPlatform\Shared\Security\RateLimiter;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class AuthControllerHttpTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $store = new ProtectedFileStore($directory);
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader($store));
        (new MigrationRunner(
            $this->pdo,
            $catalog,
            $this->tables,
            new SchemaMigrationsRepository($this->tables),
            new SqlScriptParser(),
            new NullSchemaPreflight(),
        ))->apply();
    }

    public function testOnlyTheLoginPageIsIndexableAndCarriesTheProductDescription(): void
    {
        $router = $this->router();
        foreach (['de/anmelden', 'en/login', 'de/registrieren', 'en/forgot-password'] as $route) {
            $response = $router->dispatch(new Request('GET', $route));
            self::assertSame(200, $response->status);
            self::assertIsString($response->body);
            $login = in_array($route, ['de/anmelden', 'en/login'], true);
            self::assertSame($login, str_contains($response->body, '<meta name="description" content="JustWeird Tracking Platform">'));
            self::assertStringContainsString('<meta name="robots" content="' . ($login ? 'index' : 'noindex') . ', nofollow">', $response->body);
            self::assertStringNotContainsString('JustWeird Tracking Platform', explode('</head>', $response->body)[1]);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function emailConfirmationSessions(): iterable
    {
        yield 'signed out' => ['none'];
        yield 'own session' => ['own'];
        yield 'another account' => ['foreign'];
    }

    #[DataProvider('emailConfirmationSessions')]
    public function testEmailChangeUsesExplicitCsrfProtectedConfirmationAndRevokesOnlyTargetSessions(string $sessionKind): void
    {
        $userId = $this->activeUser('old-email-http@example.test');
        $first = $this->sessionFor($userId);
        $second = $this->sessionFor($userId);
        $foreign = $this->sessionFor($this->activeUser('foreign-email-http@example.test'));
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $token = (new TokenService())->generate('ect_');
        $now = $this->time('2026-10-15 12:00:00.000');
        $accounts->saveActionToken('email_change', $userId, hash('sha256', $token, true), 'new-email-http@example.test', $now, $now->modify('+1 hour'));
        $route = 'en/confirm-email-change';
        $router = $this->router();
        if ($sessionKind === 'none') {
            $form = $this->preloginFields($route);
            $cookies = ['tracking_form_csrf' => $form['cookie']];
            $csrf = $form['csrf'];
        } else {
            $sessionToken = $sessionKind === 'own' ? $first['token'] : $foreign['token'];
            $cookies = ['tracking_session' => $sessionToken];
            $csrf = (new CsrfService())->issue($sessionToken);
        }
        $get = $router->dispatch(new Request('GET', $route, cookies: $cookies));
        self::assertSame(200, $get->status);
        self::assertStringNotContainsString($token, $get->body);
        self::assertSame('old-email-http@example.test', $accounts->findUserById($userId)?->email);
        $invalidCsrf = $router->dispatch(new Request('POST', $route, cookies: $cookies, form: ['token' => $token]));
        self::assertSame(403, $invalidCsrf->status);
        self::assertSame('old-email-http@example.test', $accounts->findUserById($userId)?->email);
        self::assertNull($this->sessionRevokedAt($first['id']));

        $confirmed = $router->dispatch(new Request('POST', $route, cookies: $cookies, form: ['token' => $token, 'csrf_token' => $csrf]));
        self::assertSame(303, $confirmed->status);
        self::assertSame('new-email-http@example.test', $accounts->findUserById($userId)?->email);
        self::assertStringContainsString('email_changed', (string) ($confirmed->headers['Location'] ?? ''));
        if ($sessionKind === 'own') {
            self::assertNull($this->sessionRevokedAt($first['id']));
        } else {
            self::assertNotNull($this->sessionRevokedAt($first['id']));
        }
        self::assertNotNull($this->sessionRevokedAt($second['id']));
        self::assertNull($this->sessionRevokedAt($foreign['id']));
        self::assertSame(200, $router->dispatch(new Request('POST', $route, cookies: $cookies, form: ['token' => $token, 'csrf_token' => $csrf]))->status);
        $notice = $router->dispatch(new Request('GET', 'en/login', query: ['email_changed' => '1']));
        self::assertStringContainsString('Email address changed.', $notice->body);
    }

    public function testTestEnvironmentHonorsConfiguredSessionHttpOnlyFlag(): void
    {
        $this->activeUser('cookie-config@example.test');
        $fields = $this->preloginFields('en/login');
        $router = $this->router(sessionConfiguration: new SessionConfig('tracking_session', false, false, 'Lax', 43200, 2592000));
        $response = $router->dispatch(new Request('POST', 'en/login', cookies: ['tracking_form_csrf' => $fields['cookie']], form: [
            'csrf_token' => $fields['csrf'], 'email' => 'cookie-config@example.test', 'password' => 'a password with 12 chars',
        ]));
        self::assertSame(303, $response->status);
        $found = false;
        foreach ((array) ($response->headers['Set-Cookie'] ?? []) as $cookie) {
            if (is_string($cookie) && str_starts_with($cookie, 'tracking_session=')) {
                $found = true;
                self::assertStringNotContainsString('; HttpOnly', $cookie);
                self::assertStringNotContainsString('; Secure', $cookie);
            }
        }
        self::assertTrue($found);
    }

    public function testLoginRedirectsByLegalConsentAndMaintenance(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->time('2026-10-15 12:00:00.000');

        $missingConsent = $this->activeUser('login-no-consent@example.test');
        $outdatedConsent = $this->activeUser('login-old-consent@example.test');
        $accounts->addLegalConsent($outdatedConsent, 'terms', 'old-terms', 'browser', $now);
        $accounts->addLegalConsent($outdatedConsent, 'privacy', 'old-privacy', 'browser', $now);
        $currentConsent = $this->activeUser('login-current-consent@example.test');
        $accounts->addLegalConsent($currentConsent, 'terms', 'terms-v1', 'browser', $now);
        $accounts->addLegalConsent($currentConsent, 'privacy', 'privacy-v1', 'browser', $now);
        self::assertGreaterThan(0, $missingConsent);

        $normalRouter = $this->router();
        $maintenanceRouter = $this->router(maintenance: true);

        $cases = [
            [$normalRouter, 'de/anmelden', 'login-no-consent@example.test', 'index.php?route=de%2Fkonto'],
            [$normalRouter, 'en/login', 'login-no-consent@example.test', 'index.php?route=en%2Faccount'],
            [$normalRouter, 'de/anmelden', 'login-old-consent@example.test', 'index.php?route=de%2Fkonto'],
            [$normalRouter, 'de/anmelden', 'login-current-consent@example.test', 'index.php?route=de%2Fgeraete'],
            [$normalRouter, 'en/login', 'login-current-consent@example.test', 'index.php?route=en%2Fdevices'],
            [$maintenanceRouter, 'de/anmelden', 'login-current-consent@example.test', 'index.php?route=de%2Fkonto'],
        ];

        foreach ($cases as [$router, $route, $email, $expectedLocation]) {
            $fields = $this->preloginFields($route);
            $response = $router->dispatch(new Request(
                'POST',
                $route,
                cookies: ['tracking_form_csrf' => $fields['cookie']],
                form: [
                    'csrf_token' => $fields['csrf'],
                    'email' => $email,
                    'password' => 'a password with 12 chars',
                ],
            ));
            self::assertSame(303, $response->status, $route . ' / ' . $email);
            self::assertSame($expectedLocation, $response->headers['Location'] ?? null, $route . ' / ' . $email);
        }
    }

    public function testLoginDisplaysTranslatedCompletionNotices(): void
    {
        $router = $this->router();
        foreach ([
            'registered' => ['Konto angelegt.', 'Account created.'],
            'verified' => ['E-Mail-Adresse bestätigt.', 'Email address verified.'],
            'verification_requested' => ['Falls eine unbestätigte Registrierung vorliegt', 'If an unverified registration exists'],
            'reset_requested' => ['Falls ein passendes Konto existiert', 'If a matching account exists'],
            'password_changed' => ['Passwort geändert.', 'Password changed.'],
            'email_changed' => ['E-Mail-Adresse geändert.', 'Email address changed.'],
            'deleted' => ['Das Konto wurde gelöscht.', 'The account has been deleted.'],
        ] as $flag => [$german, $english]) {
            foreach (['de/anmelden' => $german, 'en/login' => $english] as $route => $message) {
                $response = $router->dispatch(new Request('GET', $route, query: [$flag => '1']));
                self::assertSame(200, $response->status);
                self::assertStringContainsString($message, $response->body);
            }
        }
    }

    public function testRegistrationPageSetsFormCookieAndUsesServerVersions(): void
    {
        $response = $this->router()->dispatch(new Request('GET', 'de/registrieren', query: ['route' => 'de/registrieren']));

        self::assertSame(200, $response->status);
        self::assertStringContainsString('name="terms_version" value="terms-v1"', $response->body);
        self::assertStringContainsString('name="privacy_version" value="privacy-v1"', $response->body);
        self::assertStringContainsString('de%2Fagb', $response->body);
        self::assertStringContainsString('de%2Fdatenschutz', $response->body);
        self::assertStringContainsString('AGB</a>, Version terms-v1', $response->body);
        self::assertStringContainsString('gelesen, Version privacy-v1', $response->body);
        $enResponse = $this->router()->dispatch(new Request('GET', 'en/register', query: ['route' => 'en/register']));
        self::assertSame(200, $enResponse->status);
        self::assertStringContainsString('en%2Fterms', $enResponse->body);
        self::assertStringContainsString('en%2Fprivacy', $enResponse->body);
        foreach ([
            'de/agb' => ['terms-v1', 'en%2Fterms'],
            'en/terms' => ['terms-v1', 'de%2Fagb'],
            'de/datenschutz' => ['privacy-v1', 'en%2Fprivacy'],
            'en/privacy' => ['privacy-v1', 'de%2Fdatenschutz'],
        ] as $legalRoute => [$version, $switchTarget]) {
            $legalPage = $this->router()->dispatch(new Request('GET', $legalRoute, query: ['route' => $legalRoute]));
            self::assertSame(200, $legalPage->status, $legalRoute);
            self::assertStringContainsString($version, $legalPage->body);
            self::assertStringContainsString($switchTarget, $legalPage->body);
        }
        self::assertStringContainsString('site-footer-links', $response->body);
        self::assertStringContainsString('de%2Fdatenschutz', $response->body);
        self::assertStringContainsString('de%2Fagb', $response->body);
        self::assertStringNotContainsString('de%2Fimpressum', $response->body);
        self::assertSame(404, $this->router()->dispatch(new Request('GET', 'de/impressum', query: ['route' => 'de/impressum']))->status);
        self::assertSame(404, $this->router()->dispatch(new Request('GET', 'en/imprint', query: ['route' => 'en/imprint']))->status);
        $cookies = implode(';', (array) $response->headers['Set-Cookie']);
        self::assertStringContainsString('tracking_form_csrf=', $cookies);
        self::assertStringContainsString('Path=/tracking/', $cookies);
        self::assertStringContainsString('HttpOnly', $cookies);
        self::assertStringContainsString('SameSite=Lax', $cookies);
        self::assertStringContainsString('Secure', $cookies);
    }

    public function testLogoutGetDoesNotRevokeButPostRequiresCsrfAndRevokes(): void
    {
        $userId = $this->activeUser('logout-http@example.test');
        $session = $this->sessionFor($userId);
        $router = $this->router();
        $cookies = ['tracking_session' => $session['token']];
        $get = $router->dispatch(new Request('GET', 'de/abmelden', query: ['route' => 'de/abmelden'], cookies: $cookies));
        self::assertSame(200, $get->status);
        self::assertNull($this->sessionRevokedAt($session['id']));

        $withoutCsrf = $router->dispatch(new Request('POST', 'de/abmelden', query: ['route' => 'de/abmelden'], cookies: $cookies, form: []));
        self::assertSame(403, $withoutCsrf->status);
        self::assertNull($this->sessionRevokedAt($session['id']));

        $post = $router->dispatch(new Request('POST', 'de/abmelden', query: ['route' => 'de/abmelden'], cookies: $cookies, form: ['csrf_token' => (new CsrfService())->issue($session['token'])]));
        self::assertSame(303, $post->status);
        self::assertNotNull($this->sessionRevokedAt($session['id']));
    }

    public function testLoginUsesOneGenericResponseForUnknownWrongPendingAndSuspendedAccounts(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $active = $this->activeUser('login-active@example.test');
        $pending = $accounts->createPendingUser('login-pending@example.test', $this->passwordHash('pending password 12'), 'de', $this->time('2026-10-15 12:00:00.000'))->email;
        $suspended = $this->activeUser('login-suspended@example.test');
        $accounts->suspendUser($suspended, $suspended, 'test', $this->time('2026-10-15 12:00:00.000'));
        $form = $this->preloginFields('de/anmelden');
        $router = $this->router();
        $cases = [
            ['unknown-login@example.test', 'wrong password 12', '192.0.2.41'],
            ['login-active@example.test', 'wrong password 12', '192.0.2.42'],
            [$pending, 'pending password 12', '192.0.2.43'],
            ['login-suspended@example.test', 'a password with 12 chars', '192.0.2.44'],
        ];
        foreach ($cases as [$email, $password, $remoteAddress]) {
            $response = $router->dispatch(new Request(
                'POST',
                'de/anmelden',
                query: ['route' => 'de/anmelden'],
                cookies: ['tracking_form_csrf' => $form['cookie']],
                remoteAddress: $remoteAddress,
                form: ['csrf_token' => $form['csrf'], 'form_issued_at' => $form['issued'], 'email' => $email, 'password' => $password],
            ));
            self::assertSame(200, $response->status);
            self::assertStringContainsString('E-Mail-Adresse oder Passwort sind nicht korrekt.', $response->body);
        }
        self::assertGreaterThan(0, $active);
    }

    public function testCurrentPasswordChangeKeepsCurrentSessionAndRevokesOtherSessions(): void
    {
        $userId = $this->activeUser('password-change-http@example.test');
        $current = $this->sessionFor($userId);
        $other = $this->sessionFor($userId);
        $response = $this->router()->dispatch(new Request(
            'POST',
            'de/konto',
            query: ['route' => 'de/konto'],
            cookies: ['tracking_session' => $current['token']],
            form: [
                'csrf_token' => (new CsrfService())->issue($current['token']),
                'action' => 'password_change',
                'current_password' => 'a password with 12 chars',
                'password' => 'replacement password 12',
                'password_confirmation' => 'replacement password 12',
            ],
        ));
        self::assertSame(303, $response->status);
        self::assertNull($this->sessionRevokedAt($current['id']));
        self::assertNotNull($this->sessionRevokedAt($other['id']));
    }

    public function testLegalVersionChangeValidatesVersionsAndKeepsNecessaryAccountRouteAvailable(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $userId = $this->activeUser('legal-version-http@example.test');
        $now = $this->time('2026-10-15 12:00:00.000');
        $accounts->addLegalConsent($userId, 'terms', 'old-terms', 'test', $now);
        $accounts->addLegalConsent($userId, 'privacy', 'old-privacy', 'test', $now);
        $session = $this->sessionFor($userId);
        $csrf = (new CsrfService())->issue($session['token']);
        $router = $this->router();

        $old = $router->dispatch(new Request('POST', 'de/konto', query: ['route' => 'de/konto'], cookies: ['tracking_session' => $session['token']], form: ['csrf_token' => $csrf, 'action' => 'legal_accept', 'terms_version' => 'old-terms', 'privacy_version' => 'old-privacy', 'terms_accepted' => '1', 'privacy_accepted' => '1']));
        self::assertSame(200, $old->status);
        self::assertStringContainsString('aktuell veröffentlichten Rechtstexte', $old->body);

        $current = $router->dispatch(new Request('POST', 'de/konto', query: ['route' => 'de/konto'], cookies: ['tracking_session' => $session['token']], form: ['csrf_token' => $csrf, 'action' => 'legal_accept', 'terms_version' => 'terms-v1', 'privacy_version' => 'privacy-v1', 'terms_accepted' => '1', 'privacy_accepted' => '1']));
        self::assertSame(303, $current->status);
        self::assertTrue($accounts->hasCurrentLegalConsents($userId, 'terms-v1', 'privacy-v1'));
    }

    public function testFragmentResetGetIsSecretFreeAndPostRequiresCsrfWithoutConsumingToken(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $userId = $this->activeUser('fragment-reset-http@example.test');
        $token = 'rst_' . str_repeat('a', 43);
        $now = $this->time('2026-10-15 12:00:00.000');
        $accounts->saveActionToken('password_reset', $userId, hash('sha256', $token, true), null, $now, $now->modify('+30 minutes'));
        $router = $this->router();
        $get = $router->dispatch(new Request('GET', 'de/passwort-zuruecksetzen', query: ['route' => 'de/passwort-zuruecksetzen']));
        self::assertSame(200, $get->status);
        self::assertStringNotContainsString($token, $get->body);
        $form = $this->preloginFields('de/passwort-zuruecksetzen');
        $post = $router->dispatch(new Request('POST', 'de/passwort-zuruecksetzen', query: ['route' => 'de/passwort-zuruecksetzen'], cookies: ['tracking_form_csrf' => $form['cookie']], form: ['csrf_token' => 'invalid', 'form_issued_at' => $form['issued'], 'token' => $token, 'password' => 'replacement password 12', 'password_confirmation' => 'replacement password 12']));
        self::assertSame(403, $post->status);
        $statement = $this->pdo->prepare('SELECT used_at, invalidated_at FROM ' . $this->tables->resolve('user_password_reset_tokens') . ' WHERE user_id = ?');
        $statement->execute([$userId]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertNull($row['used_at']);
        self::assertNull($row['invalidated_at']);
    }

    public function testRegistrationRejectsMissingFormCsrfAndDoesNotCreateUser(): void
    {
        $response = $this->router()->dispatch(new Request(
            'POST',
            'de/registrieren',
            query: ['route' => 'de/registrieren'],
            form: [
                'csrf_token' => 'invalid',
                'form_issued_at' => '0.invalid',
                'email' => 'person@example.test',
                'password' => 'a password with 12 chars',
                'password_confirmation' => 'a password with 12 chars',
                'terms_version' => 'terms-v1',
                'privacy_version' => 'privacy-v1',
                'terms_accepted' => '1',
                'privacy_accepted' => '1',
            ],
        ));

        self::assertSame(403, $response->status);
        self::assertStringContainsString('Sicherheitsprüfung', $response->body);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('users'))->fetchColumn());
    }

    public function testLoginRejectsInvalidCsrfWith403AndSetsNoSessionCookie(): void
    {
        $this->activeUser('login-csrf@example.test');
        foreach (['de/anmelden' => 'Sicherheitsprüfung', 'en/login' => 'security check'] as $route => $message) {
            $response = $this->router()->dispatch(new Request(
                'POST',
                $route,
                query: ['route' => $route],
                form: [
                    'email' => 'login-csrf@example.test',
                    'password' => 'a password with 12 chars',
                ],
            ));
            self::assertSame(403, $response->status, $route);
            self::assertStringContainsString('role="alert"', $response->body);
            self::assertStringContainsString($message, $response->body);
            $cookies = implode(';', (array) ($response->headers['Set-Cookie'] ?? []));
            self::assertStringNotContainsString('tracking_session=', $cookies);
        }
    }

    public function testRegistrationRateLimitReturns429RetryAfterAndRollsBackBothScopes(): void
    {
        $now = $this->time('2026-10-15 12:00:00.000');
        $limiter = new RateLimiter($this->pdo, $this->tables);
        $ipScope = hash('sha256', '192.0.2.50', true);
        for ($index = 0; $index < 5; ++$index) {
            self::assertTrue($limiter->consumeSlidingWindow('registrations_ip', $ipScope, 5, 3600, $now)['allowed']);
        }
        $form = $this->preloginFields('de/registrieren');
        $response = $this->router()->dispatch(new Request(
            'POST',
            'de/registrieren',
            query: ['route' => 'de/registrieren'],
            cookies: ['tracking_form_csrf' => $form['cookie']],
            remoteAddress: '192.0.2.50',
            form: [
                'csrf_token' => $form['csrf'],
                'form_issued_at' => $form['issued'],
                'email' => 'rate-limited@example.test',
                'password' => 'a password with 12 chars',
                'password_confirmation' => 'a password with 12 chars',
                'terms_version' => 'terms-v1',
                'privacy_version' => 'privacy-v1',
                'terms_accepted' => '1',
                'privacy_accepted' => '1',
                'website' => '',
            ],
        ));

        self::assertSame(429, $response->status);
        self::assertSame('3600', $response->headers['Retry-After'] ?? null);
        self::assertStringContainsString('Bitte versuchen Sie es später erneut.', (string) $response->body);
        self::assertSame(5, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('rate_limit_events') . ' WHERE bucket_class = \'registrations_ip\' AND scope_hash = ' . $this->pdo->quote($ipScope))->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('rate_limit_events') . ' WHERE bucket_class = \'registrations_global\'')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('users'))->fetchColumn());
    }

    public function testPasswordResetRateLimitReturns429RetryAfterWithoutRevealingAccountState(): void
    {
        $now = $this->time('2026-10-15 12:00:00.000');
        $limiter = new RateLimiter($this->pdo, $this->tables);
        $scope = hash('sha256', "unknown@example.test\0" . '192.0.2.51', true);
        $eventTime = $now->modify('-3599 seconds');
        for ($index = 0; $index < 3; ++$index) {
            self::assertTrue($limiter->consumeSlidingWindow('password_resets', $scope, 3, 3600, $eventTime)['allowed']);
        }
        $form = $this->preloginFields('de/passwort-vergessen');
        $response = $this->router()->dispatch(new Request(
            'POST',
            'de/passwort-vergessen',
            query: ['route' => 'de/passwort-vergessen'],
            cookies: ['tracking_form_csrf' => $form['cookie']],
            remoteAddress: '192.0.2.51',
            form: ['csrf_token' => $form['csrf'], 'form_issued_at' => $form['issued'], 'email' => 'unknown@example.test'],
        ));

        self::assertSame(429, $response->status);
        self::assertSame('1', $response->headers['Retry-After'] ?? null);
        self::assertStringContainsString('Bitte versuchen Sie es später erneut.', (string) $response->body);
        self::assertSame(3, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('rate_limit_events') . ' WHERE bucket_class = \'password_resets\' AND scope_hash = ' . $this->pdo->quote($scope))->fetchColumn());
    }

    public function testRegistrationUsesPostRedirectGetAndDoesNotPutActionTokenInHtml(): void
    {
        $get = $this->router(null, $this->time('2026-10-15 11:59:56.000'))->dispatch(new Request('GET', 'de/registrieren', query: ['route' => 'de/registrieren']));
        $cookies = (array) $get->headers['Set-Cookie'];
        $cookie = '';
        foreach ($cookies as $setCookie) {
            if (str_starts_with($setCookie, 'tracking_form_csrf=')) {
                preg_match('/^tracking_form_csrf=([^;]+)/', $setCookie, $match);
                $cookie = urldecode($match[1] ?? '');
            }
        }
        preg_match('/name="form_issued_at" value="([^"]+)"/', $get->body, $issued);
        preg_match('/name="csrf_token" value="([^"]+)"/', $get->body, $csrf);
        $mailer = $this->mailer();
        $router = $this->router($mailer);
        $response = $router->dispatch(new Request(
            'POST',
            'de/registrieren',
            cookies: ['tracking_form_csrf' => $cookie],
            form: [
                'csrf_token' => $csrf[1],
                'form_issued_at' => $issued[1],
                'email' => 'person@example.test',
                'password' => 'a password with 12 chars',
                'password_confirmation' => 'a password with 12 chars',
                'terms_version' => 'terms-v1',
                'privacy_version' => 'privacy-v1',
                'terms_accepted' => '1',
                'privacy_accepted' => '1',
                'website' => '',
            ],
        ));

        self::assertSame(303, $response->status);
        self::assertStringNotContainsString('emv_', (string) $response->body);
        self::assertCount(1, $mailer->messages);
        self::assertStringContainsString('#emv_', $mailer->messages[0]['body']);
    }

    public function testKnownFormCookieCannotForgeAnOldFormTimestamp(): void
    {
        $get = $this->router()->dispatch(new Request('GET', 'de/registrieren', query: ['route' => 'de/registrieren']));
        $cookies = (array) $get->headers['Set-Cookie'];
        $cookie = '';
        foreach ($cookies as $setCookie) {
            if (str_starts_with($setCookie, 'tracking_form_csrf=')) {
                preg_match('/^tracking_form_csrf=([^;]+)/', $setCookie, $match);
                $cookie = urldecode($match[1] ?? '');
            }
        }
        preg_match('/name="csrf_token" value="([^"]+)"/', $get->body, $csrf);
        $timestamp = '0';
        $forgedSignature = rtrim(strtr(base64_encode(hash_hmac('sha256', 'TrackingPlatform:form:v1:' . $timestamp, $cookie, true)), '+/', '-_'), '=');
        $response = $this->router()->dispatch(new Request(
            'POST',
            'de/registrieren',
            cookies: ['tracking_form_csrf' => $cookie],
            form: [
                'csrf_token' => $csrf[1],
                'form_issued_at' => $timestamp . '.' . $forgedSignature,
                'email' => 'old-form@example.test',
                'password' => 'a password with 12 chars',
                'password_confirmation' => 'a password with 12 chars',
                'terms_version' => 'terms-v1',
                'privacy_version' => 'privacy-v1',
                'terms_accepted' => '1',
                'privacy_accepted' => '1',
                'website' => '',
            ],
        ));

        self::assertSame(200, $response->status);
        self::assertStringContainsString('Bitte warten Sie kurz', $response->body);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('users'))->fetchColumn());
    }

    public function testRegistrationAcceptsServerSignedFormOnlyAfterThreeSeconds(): void
    {
        $form = $this->preloginFields('de/registrieren', $this->time('2026-10-15 11:59:58.000'));
        $mailer = $this->mailer();
        $request = new Request('POST', 'de/registrieren', cookies: ['tracking_form_csrf' => $form['cookie']], form: [
            'csrf_token' => $form['csrf'], 'form_issued_at' => $form['issued'],
            'email' => 'timed-form@example.test', 'password' => 'a password with 12 chars',
            'password_confirmation' => 'a password with 12 chars', 'terms_version' => 'terms-v1',
            'privacy_version' => 'privacy-v1', 'terms_accepted' => '1', 'privacy_accepted' => '1', 'website' => '',
        ]);
        $early = $this->router($mailer)->dispatch($request);
        self::assertSame(200, $early->status);
        self::assertStringContainsString('zu schnell', (string) $early->body);
        self::assertCount(0, $mailer->messages);

        $ready = $this->router($mailer, $this->time('2026-10-15 12:00:01.000'))->dispatch($request);
        self::assertSame(303, $ready->status);
        self::assertCount(1, $mailer->messages);
    }

    public function testFragmentActionPageDoesNotReceiveOrRenderASecretOnInitialGet(): void
    {
        $response = $this->router()->dispatch(new Request('GET', 'de/email-bestaetigen', query: ['route' => 'de/email-bestaetigen']));

        self::assertSame(200, $response->status);
        self::assertStringContainsString('data-fragment-token', $response->body);
        self::assertStringNotContainsString('emv_', $response->body);
    }

    public function testRegistrationMailFailureKeepsLocalizedFormAndRollsBackAccount(): void
    {
        foreach (['de/registrieren' => 'Die Nachricht konnte nicht versendet werden.', 'en/register' => 'The message could not be sent.'] as $route => $message) {
            $mailer = $this->mailer();
            $mailer->fail = true;
            $form = $this->preloginFields($route);
            $response = $this->router($mailer)->dispatch(new Request('POST', $route, cookies: ['tracking_form_csrf' => $form['cookie']], form: [
                'csrf_token' => $form['csrf'], 'form_issued_at' => $form['issued'],
                'email' => 'failed-registration@example.test', 'password' => 'a password with 12 chars',
                'password_confirmation' => 'a password with 12 chars', 'terms_version' => 'terms-v1',
                'privacy_version' => 'privacy-v1', 'terms_accepted' => '1', 'privacy_accepted' => '1', 'website' => '',
            ]));
            self::assertSame(200, $response->status);
            self::assertStringContainsString('role="alert"', $response->body);
            self::assertStringContainsString($message, $response->body);
            self::assertStringContainsString('value="failed-registration@example.test"', $response->body);
            self::assertStringNotContainsString('Controlled test mail failure.', $response->body);
            self::assertCount(0, $mailer->messages);
            foreach (['users', 'user_legal_consents', 'user_email_verification_tokens'] as $table) {
                self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve($table))->fetchColumn());
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function verificationResendRoutes(): iterable
    {
        yield 'German' => ['de/bestaetigungslink-anfordern', 'de/anmelden'];
        yield 'English' => ['en/resend-verification', 'en/login'];
    }

    #[DataProvider('verificationResendRoutes')]
    public function testVerificationResendRequiresCsrfKeepsResponsesGenericAndEnforcesFiveMinutes(string $route, string $loginRoute): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $created = $this->time('2026-10-15 11:54:00.000');
        $pending = $accounts->createPendingUser('pending-resend@example.test', $this->passwordHash('a password with 12 chars'), 'de', $created);
        $oldToken = (new TokenService())->generate('emv_');
        $oldHash = hash('sha256', $oldToken, true);
        $accounts->saveActionToken('email_verification', $pending->id, $oldHash, null, $created, $created->modify('+1 hour'));
        $tokenTable = $this->tables->resolve('user_email_verification_tokens');
        $mailer = $this->mailer();
        $router = $this->router($mailer);
        $fields = $this->preloginFields($route);
        $cookies = ['tracking_form_csrf' => $fields['cookie']];
        $get = $router->dispatch(new Request('GET', $route, cookies: $cookies));
        self::assertSame(200, $get->status);
        self::assertStringContainsString('de%2Fbestaetigungslink-anfordern', $get->body);
        self::assertStringContainsString('en%2Fresend-verification', $get->body);
        self::assertStringNotContainsString($oldToken, $get->body);
        self::assertCount(0, $mailer->messages);
        $badCsrf = $router->dispatch(new Request('POST', $route, cookies: $cookies, form: ['email' => $pending->email]));
        self::assertSame(403, $badCsrf->status);
        self::assertStringContainsString('role="alert"', $badCsrf->body);
        self::assertCount(0, $mailer->messages);
        $invalidEmail = $router->dispatch(new Request('POST', $route, cookies: $cookies, form: ['csrf_token' => $fields['csrf'], 'email' => 'broken"address']));
        self::assertSame(200, $invalidEmail->status);
        self::assertStringContainsString('value="broken&quot;address"', $invalidEmail->body);
        self::assertStringContainsString('role="alert"', $invalidEmail->body);
        self::assertCount(0, $mailer->messages);

        $form = ['csrf_token' => $fields['csrf'], 'email' => $pending->email];
        $sent = $router->dispatch(new Request('POST', $route, cookies: $cookies, form: $form));
        self::assertSame(303, $sent->status);
        self::assertStringContainsString('verification_requested=1', (string) $sent->headers['Location']);
        self::assertCount(1, $mailer->messages);
        self::assertSame($pending->email, $mailer->messages[0]['recipient']);
        self::assertSame('pending_verification', $accounts->findUserById($pending->id)?->status);
        $query = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $tokenTable . ' WHERE token_hash=? AND invalidated_at IS NOT NULL');
        $query->execute([$oldHash]);
        self::assertSame(1, (int) $query->fetchColumn());
        self::assertSame(1, preg_match('/#(emv_[A-Za-z0-9_-]+)(?:\r?\n|\z)/', $mailer->messages[0]['body'], $match));
        $newHash = hash('sha256', $match[1], true);
        $lifetime = $this->pdo->prepare('SELECT TIMESTAMPDIFF(SECOND,created_at,expires_at) FROM ' . $tokenTable . ' WHERE token_hash=?');
        $lifetime->execute([$newHash]);
        self::assertSame(AccountService::ACTION_TOKEN_TTL_MINUTES * 60, (int) $lifetime->fetchColumn());

        $this->activeUser('active-resend@example.test');
        foreach ([$pending->email, 'unknown-resend@example.test', 'active-resend@example.test'] as $email) {
            $response = $router->dispatch(new Request('POST', $route, cookies: $cookies, form: ['csrf_token' => $fields['csrf'], 'email' => $email]));
            self::assertSame($sent->status, $response->status);
            self::assertSame($sent->body, $response->body);
            self::assertSame($sent->headers['Location'], $response->headers['Location']);
            self::assertCount(1, $mailer->messages);
        }
        $early = $this->router($mailer, $this->time('2026-10-15 12:04:59.999'))->dispatch(new Request('POST', $route, cookies: $cookies, form: $form));
        self::assertSame(303, $early->status);
        self::assertCount(1, $mailer->messages);
        $ready = $this->router($mailer, $this->time('2026-10-15 12:05:00.000'))->dispatch(new Request('POST', $route, cookies: $cookies, form: $form));
        self::assertSame(303, $ready->status);
        self::assertCount(2, $mailer->messages);
        $query->execute([$newHash]);
        self::assertSame(1, (int) $query->fetchColumn());
        $login = $router->dispatch(new Request('GET', $loginRoute));
        self::assertStringContainsString(rawurlencode($route), $login->body);
    }

    public function testVerificationResendMailFailureRollsBackTokenReplacementAndKeepsGenericResponse(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $created = $this->time('2026-10-15 11:54:00.000');
        $pending = $accounts->createPendingUser('failed-resend@example.test', $this->passwordHash('a password with 12 chars'), 'en', $created);
        $hash = hash('sha256', (new TokenService())->generate('emv_'), true);
        $accounts->saveActionToken('email_verification', $pending->id, $hash, null, $created, $created->modify('+1 hour'));
        $mailer = $this->mailer();
        $mailer->fail = true;
        $form = $this->preloginFields('en/resend-verification');
        $response = $this->router($mailer)->dispatch(new Request('POST', 'en/resend-verification', cookies: ['tracking_form_csrf' => $form['cookie']], form: [
            'csrf_token' => $form['csrf'], 'email' => $pending->email,
        ]));
        self::assertSame(303, $response->status);
        self::assertStringContainsString('verification_requested=1', (string) $response->headers['Location']);
        self::assertCount(0, $mailer->messages);
        $table = $this->tables->resolve('user_email_verification_tokens');
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn());
        $query = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE token_hash=? AND invalidated_at IS NULL AND used_at IS NULL');
        $query->execute([$hash]);
        self::assertSame(1, (int) $query->fetchColumn());
    }

    /** @return array{cookie: string, csrf: string, issued: string} */
    private function preloginFields(string $route, ?DateTimeImmutable $renderedAt = null): array
    {
        $response = $this->router(null, $renderedAt ?? $this->time('2026-10-15 11:59:56.000'))->dispatch(new Request('GET', $route, query: ['route' => $route]));
        $cookie = '';
        foreach ((array) ($response->headers['Set-Cookie'] ?? []) as $setCookie) {
            if (is_string($setCookie) && str_starts_with($setCookie, 'tracking_form_csrf=')) {
                preg_match('/^tracking_form_csrf=([^;]+)/', $setCookie, $match);
                $cookie = urldecode($match[1] ?? '');
            }
        }
        preg_match('/name="form_issued_at" value="([^"]+)"/', $response->body, $issued);
        preg_match('/name="csrf_token" value="([^"]+)"/', $response->body, $csrf);
        if ($cookie === '' || !is_string($issued[1] ?? null) || !is_string($csrf[1] ?? null)) {
            throw new \RuntimeException('The prelogin form fields could not be read.');
        }

        return ['cookie' => $cookie, 'csrf' => $csrf[1], 'issued' => $issued[1]];
    }

    private function passwordHash(string $password): string
    {
        return (new PasswordService(str_repeat('p', 32), false))->hash($password);
    }

    private function activeUser(string $email): int
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->time('2026-10-15 12:00:00.000');
        $user = $accounts->createPendingUser($email, $this->passwordHash('a password with 12 chars'), 'de', $now);

        return $accounts->activateUser($user->id, $now)->id;
    }

    /** @return array{token: string, id: int} */
    private function sessionFor(int $userId): array
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $service = new SessionService(
            new PdoSessionStore($this->pdo, $this->tables),
            new FrozenClock($this->time('2026-10-15 12:00:00.000')),
            new SessionConfig('tracking_session', true, true, 'Lax', 43200, 2592000),
            new TokenService(),
            str_repeat('k', 32),
            300,
            $accounts,
            '/tracking/',
        );
        $credentials = $service->create($userId);

        return ['token' => $credentials->token, 'id' => $credentials->session->id];
    }

    private function sessionRevokedAt(int $sessionId): mixed
    {
        $statement = $this->pdo->prepare('SELECT revoked_at FROM ' . $this->tables->resolve('user_sessions') . ' WHERE id = ?');
        $statement->execute([$sessionId]);

        return $statement->fetchColumn();
    }

    public function testConfiguredImprintAndVersionedTermsRenderSafelyWithFooterLinks(): void
    {
        $serverDirectory = sys_get_temp_dir() . '/tracking-auth-legal-' . bin2hex(random_bytes(8));
        $templatesSource = dirname(__DIR__, 3) . '/source/templates';
        $templatesTarget = $serverDirectory . '/templates';
        mkdir($serverDirectory . '/config', 0700, true);
        mkdir($templatesTarget, 0700, true);
        $copyIterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($templatesSource, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($copyIterator as $item) {
            /** @var \SplFileInfo $item */
            $relative = substr($item->getPathname(), strlen($templatesSource) + 1);
            $destination = $templatesTarget . '/' . $relative;
            $item->isDir() ? mkdir($destination, 0700, true) : copy($item->getPathname(), $destination);
        }
        try {
            LegalDocumentLoader::saveDocument($serverDirectory . '/config', 'de', 'imprint', "## Anbieter\n\nMax Beispiel\nMusterweg 2\n<script>alert(1)</script>");
            LegalDocumentLoader::saveDocument($serverDirectory . '/config', 'de', 'terms', "## Eigene AGB\n\nSpezialtext v1", 'terms-v1');

            $router = $this->router(templateDirectory: $templatesTarget);
            $imprintDe = $router->dispatch(new Request('GET', 'de/impressum', query: ['route' => 'de/impressum']));
            self::assertSame(200, $imprintDe->status);
            self::assertStringContainsString('en%2Fimprint', $imprintDe->body);
            self::assertStringContainsString('Max Beispiel<br>', $imprintDe->body);
            self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $imprintDe->body);
            self::assertStringNotContainsString('<script>alert(1)</script>', $imprintDe->body);
            self::assertStringContainsString('de%2Fimpressum', $imprintDe->body);
            self::assertStringContainsString('de%2Fdatenschutz', $imprintDe->body);
            self::assertStringContainsString('de%2Fagb', $imprintDe->body);

            $imprintEn = $router->dispatch(new Request('GET', 'en/imprint', query: ['route' => 'en/imprint']));
            self::assertSame(200, $imprintEn->status);
            self::assertStringContainsString('de%2Fimpressum', $imprintEn->body);
            self::assertStringContainsString('Max Beispiel<br>', $imprintEn->body);

            $termsDe = $router->dispatch(new Request('GET', 'de/agb', query: ['route' => 'de/agb']));
            self::assertSame(200, $termsDe->status);
            self::assertStringContainsString('Spezialtext v1', $termsDe->body);
        } finally {
            $removeIterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($serverDirectory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($removeIterator as $item) {
                /** @var \SplFileInfo $item */
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($serverDirectory);
        }
    }

    private function router(?RecordingHttpMailer $mailer = null, ?DateTimeImmutable $now = null, ?SessionConfig $sessionConfiguration = null, bool $maintenance = false, ?string $templateDirectory = null): Router
    {
        $clock = new FrozenClock($now ?? $this->time('2026-10-15 12:00:00.000'));
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $sessionConfiguration ??= new SessionConfig('tracking_session', true, true, 'Lax', 43200, 2592000);
        $sessions = new SessionService(
            new PdoSessionStore($this->pdo, $this->tables),
            $clock,
            $sessionConfiguration,
            new TokenService(),
            str_repeat('k', 32),
            300,
            $accounts,
        );
        $mailer ??= $this->mailer();
        $service = new AccountService(
            $accounts,
            new PasswordService(str_repeat('p', 32), false),
            $sessions,
            new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)),
            $clock,
            new TokenService(),
            $mailer,
            new LegalConfig('terms-v1', 'privacy-v1'),
            'https://example.test/tracking',
        );
        $controller = new AuthController(
            $service,
            $sessions,
            new CsrfService(),
            new TokenService(),
            str_repeat('f', 32),
            new ApplicationConfig('test', false, 'https://example.test/tracking', 'UTC', 'de', ['de', 'en']),
            new LegalConfig('terms-v1', 'privacy-v1'),
            $sessionConfiguration,
            $templateDirectory ?? dirname(__DIR__, 3) . '/source/templates',
            $clock,
            $maintenance,
        );
        $router = new Router();
        $controller->registerRoutes($router);
        return $router;
    }

    private function mailer(): RecordingHttpMailer
    {
        return new RecordingHttpMailer();
    }

    private function time(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}

final class RecordingHttpMailer implements Mailer
{
    /** @var list<array{recipient: string, subject: string, body: string, html: ?string}> */
    public array $messages = [];
    public bool $fail = false;

    public function send(string $recipient, string $subject, string $body, ?string $htmlBody = null): void
    {
        if ($this->fail) {
            throw new \RuntimeException('Controlled test mail failure.');
        }
        $this->messages[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body, 'html' => $htmlBody];
    }
}
