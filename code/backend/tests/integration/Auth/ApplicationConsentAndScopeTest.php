<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Auth;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Application;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\Mailer;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PdoSessionStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Sharing\PdoSharingRepository;
use TrackingPlatform\Sharing\SharingService;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationRunner;
use TrackingPlatform\Shared\Database\NullSchemaPreflight;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SchemaMigrationsRepository;
use TrackingPlatform\Shared\Database\SqlScriptParser;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;
use TrackingPlatform\DeviceTypes\PdoDeviceTypeRepository;
use TrackingPlatform\DeviceTypes\DeviceTypeService;
use TrackingPlatform\Tracking\PdoTrackRepository;
use TrackingPlatform\Tracking\TrackRecomputeConfiguration;

final class ApplicationConsentAndScopeTest extends DatabaseTestCase
{
    private string $serverDirectory;
    private Application $application;
    private FrozenClock $clock;
    private PasswordService $passwords;
    private ApplicationTestMailer $mailer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC')));
        $this->passwords = new PasswordService(str_repeat('a', 64));
        $this->migrate();
        $this->serverDirectory = sys_get_temp_dir() . '/tracking-application-auth-' . bin2hex(random_bytes(8));
        mkdir($this->serverDirectory . '/config', 0700, true);
        foreach (['storage', 'logs', 'firmware'] as $directory) {
            mkdir($this->serverDirectory . '/' . $directory, 0700, true);
        }
        symlink(dirname(__DIR__, 3) . '/source/templates', $this->serverDirectory . '/templates');
        symlink(dirname(__DIR__, 3) . '/source/database', $this->serverDirectory . '/database');
        $database = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($database) || !is_string($database['user'] ?? null) || !is_string($database['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $databaseStatement = $this->pdo->query('SELECT DATABASE()');
        self::assertNotFalse($databaseStatement);
        $databaseName = $databaseStatement->fetchColumn();
        if (!is_string($databaseName) || !str_ends_with($databaseName, '_test')) {
            throw new \RuntimeException('Integration tests require a dedicated database ending in _test.');
        }
        $runtime = [
            'app' => ['environment' => 'development', 'debug' => false, 'base_url' => 'https://example.test/tracking/', 'timezone' => 'UTC', 'locale_default' => 'de', 'locales_supported' => ['de', 'en']],
            'database' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => $databaseName, 'user' => $database['user'], 'password' => $database['password'], 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'table_prefix' => $this->tables->prefix()],
            'session' => ['cookie_name' => 'application_test_session', 'cookie_secure' => true, 'cookie_http_only' => true, 'cookie_same_site' => 'Lax', 'idle_timeout_seconds' => 43200, 'absolute_timeout_seconds' => 2592000],
            'security' => ['bcrypt_pepper' => str_repeat('a', 64)],
            'mail' => ['transport' => 'mail', 'from_address' => 'test@example.invalid', 'from_name' => 'Test'],
            'legal' => ['terms_version' => 'terms-v1', 'privacy_version' => 'privacy-v1'],
            'paths' => ['storage' => $this->serverDirectory . '/storage', 'logs' => $this->serverDirectory . '/logs', 'firmware' => $this->serverDirectory . '/firmware'],
            'logging' => ['minimum_level' => 'debug'],
            'limits' => ['devices_per_private_account' => 10, 'positions_batch_max_items' => 100, 'suspended_account_retry_seconds' => 900, 'positions_request_max_bytes' => 1000000, 'map_max_source_points' => 100000, 'command_timeout_seconds' => ['set_time' => 300, 'report_hardware' => 900, 'firmware_update' => 86400]],
        ];
        (new ProtectedFileStore($this->serverDirectory . '/config'))->write('runtime.php', "<?php\ndeclare(strict_types=1);\n\nreturn " . $this->renderConfig($runtime) . ";\n");
        $this->mailer = new ApplicationTestMailer();
        $this->application = new Application($this->serverDirectory, $this->mailer, $this->clock);
    }

    protected function tearDown(): void
    {
        if (isset($this->serverDirectory) && is_dir($this->serverDirectory)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->serverDirectory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo) {
                    continue;
                }
                if ($file->isLink() || !$file->isDir()) {
                    unlink($file->getPathname());
                } else {
                    rmdir($file->getPathname());
                }
            }
            rmdir($this->serverDirectory);
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{bool}> */
    public static function navigationRoles(): iterable
    {
        yield 'normal user' => [false];
        yield 'operator' => [true];
    }

    #[DataProvider('navigationRoles')]
    public function testAuthenticatedDevicePagesKeepNavigationAndActualOperatorRole(bool $operator): void
    {
        $owner = $this->user('consent-owner@example.test', true);
        if ($operator) {
            $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at) VALUES (?, \'operator\', ?, ?)')->execute([$owner, $owner, $this->clock->now()->format('Y-m-d H:i:s.v')]);
        }
        $device = (new PdoDeviceRepository($this->pdo, $this->tables))->insert($owner, null, 'Navigation test', null, $this->clock->now());
        $session = $this->session($owner);
        $actual = [];
        $expected = [];
        foreach (['de' => ['telemetrie', 'tracks', 'aktivitaeten'], 'en' => ['telemetry', 'tracks', 'activities']] as $locale => $pages) {
            foreach ($pages as $page) {
                $route = ($locale === 'de' ? 'de/geraete/' : 'en/devices/') . $device->publicId . '/' . $page;
                $response = $this->call(new Request('GET', $route, cookies: ['application_test_session' => $session['token']]));
                self::assertSame(200, $response->status);
                $body = $this->body($response);
                if (in_array($page, ['telemetry', 'telemetrie'], true)) {
                    self::assertMatchesRegularExpression('/data-refresh-endpoint="[^"]*&amp;lang=' . $locale . '"/', $body);
                }
                $actual[$route] = [
                    'navigation' => str_contains($body, '<nav class="site-nav"'),
                    'account' => str_contains($body, $locale === 'de' ? 'route=de%2Fkonto' : 'route=en%2Faccount'),
                    'sharing' => str_contains($body, $locale === 'de' ? 'route=de%2Ffreigaben' : 'route=en%2Fshares'),
                    'operator' => str_contains($body, $locale === 'de' ? 'route=de%2Fbenutzer' : 'route=en%2Fusers'),
                ];
                $expected[$route] = ['navigation' => true, 'account' => true, 'sharing' => true, 'operator' => $operator];
            }
            $removedMapRoute = ($locale === 'de' ? 'de/geraete/' : 'en/devices/') . $device->publicId . ($locale === 'de' ? '/karte' : '/map');
            $this->expectHttp(404, fn(): Response => $this->call(new Request('GET', $removedMapRoute, cookies: ['application_test_session' => $session['token']])));
        }
        self::assertSame($expected, $actual);
    }

    public function testMeasurementResponseProvidesTelemetryAndLastPositionForBothPages(): void
    {
        $owner = $this->user('measurement-owner@example.test', true);
        $devices = new PdoDeviceRepository($this->pdo, $this->tables);
        $device = $devices->insert($owner, null, 'Measurement tracker', null, $this->clock->now());
        $tokens = new TokenService();
        $token = $tokens->generate('dvt_');
        $devices->insertToken($device->id, 1, $tokens->prefix($token), $tokens->hash($token), $this->clock->now());
        $upload = $this->call(new Request('POST', 'api/v1/positions', ['authorization' => 'Bearer ' . $token, 'content-type' => 'application/json'], rawBody: '{"items":[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47.5,"longitude":12.5,"telemetry":{"tracker_voltage":3.4}}],"current_position":{"latitude":48.5,"longitude":11.5,"measured_at":"2026-10-15T12:00:01.234Z"}}'));
        self::assertSame(200, $upload->status);
        $session = $this->session($owner);
        $response = $this->call(new Request('GET', 'api/v1/web/devices/' . $device->publicId . '/telemetry', query: ['lang' => 'en'], cookies: ['application_test_session' => $session['token']]));
        self::assertSame(200, $response->status);
        $body = json_decode($this->body($response), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertTrue($body['success']);
        self::assertIsArray($body['position']);
        self::assertSame(48.5, $body['position']['latitude']);
        self::assertSame(11.5, $body['position']['longitude']);
        self::assertNull($body['position']['id']);
        self::assertSame('2026-10-15T12:00:01.234Z', $body['position']['measured_at']);
        self::assertIsArray($body['telemetry']);
        self::assertIsArray($body['telemetry'][0]);
        self::assertSame('tracker_voltage', $body['telemetry'][0]['key']);
        foreach (['de/geraete/' . $device->publicId, 'de/geraete/' . $device->publicId . '/telemetrie'] as $route) {
            $page = $this->call(new Request('GET', $route, cookies: ['application_test_session' => $session['token']]));
            self::assertSame(200, $page->status);
            self::assertStringContainsString('3,40 V', $this->body($page));
            if (str_ends_with($route, '/telemetrie')) {
                self::assertStringContainsString('data-telemetry-group="energy"', $this->body($page));
                self::assertStringContainsString('48.5, 11.5', $this->body($page));
            } else {
                self::assertStringNotContainsString('data-telemetry-group=', $this->body($page));
                self::assertStringNotContainsString('data-device-content', $this->body($page));
            }
        }
    }

    public function testLocalDomainListBlocksRegistrationAndEmailChangesWithoutSendingMail(): void
    {
        (new ProtectedFileStore($this->serverDirectory . '/config'))->write('disposable-domains.php', "blocked.invalid\n");
        $form = $this->call(new Request('GET', 'en/register'));
        preg_match('/name="csrf_token" value="([^"]+)"/', $this->body($form), $csrf);
        preg_match('/name="form_issued_at" value="([^"]+)"/', $this->body($form), $issuedAt);
        if (!is_string($csrf[1] ?? null) || !is_string($issuedAt[1] ?? null)) {
            throw new \RuntimeException('Registration form tokens are missing.');
        }
        $this->clock->advance('PT3S');
        $submitted = [
            'csrf_token' => $csrf[1], 'form_issued_at' => $issuedAt[1],
            'email' => 'new@blocked.invalid', 'password' => 'registration password 12',
            'password_confirmation' => 'registration password 12', 'terms_accepted' => '1',
            'privacy_accepted' => '1', 'terms_version' => 'terms-v1', 'privacy_version' => 'privacy-v1',
        ];
        $blocked = $this->call(new Request('POST', 'en/register', cookies: ['tracking_form_csrf' => $csrf[1]], form: $submitted));
        self::assertStringContainsString('This email domain is not accepted.', $this->body($blocked));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('users')));
        self::assertSame(0, $this->mailer->sent);

        $submitted['email'] = 'new@allowed.invalid';
        self::assertSame(303, $this->call(new Request('POST', 'en/register', cookies: ['tracking_form_csrf' => $csrf[1]], form: $submitted))->status);
        self::assertSame(1, $this->mailer->sent);

        $owner = $this->user('consent-owner@example.test', true);
        $session = $this->session($owner);
        $change = $this->call(new Request('POST', 'de/konto', cookies: ['application_test_session' => $session['token']], form: [
            'csrf_token' => $this->csrf($session['token']), 'action' => 'email_change',
            'current_password' => 'owner password 12', 'new_email' => 'changed@blocked.invalid',
        ]));
        self::assertStringContainsString('Diese E-Mail-Domain wird nicht akzeptiert.', $this->body($change));
        self::assertSame(1, $this->mailer->sent);
    }

    public function testTrackingBrowserPagesRejectForeignDevicesBeforeProcessingJobs(): void
    {
        [, , , $operator, $device] = $this->scopeFixture();
        $session = $this->session($operator);
        $now = $this->clock->now();
        (new PdoTrackRepository($this->pdo, $this->tables))->enqueueRange($device['id'], $now, $now->modify('+1 minute'), new TrackRecomputeConfiguration(), $now);
        foreach (['de/geraete/' => ['telemetrie', 'tracks', 'tracks/trp_missing'], 'en/devices/' => ['telemetry', 'tracks', 'tracks/trp_missing']] as $base => $paths) {
            foreach ($paths as $path) {
                $this->expectHttp(403, fn(): Response => $this->call(new Request('GET', $base . $device['public_id'] . '/' . $path, cookies: ['application_test_session' => $session['token']])));
            }
        }
        foreach (['de/geraete/' . $device['public_id'] . '/karte', 'en/devices/' . $device['public_id'] . '/map'] as $removedMapRoute) {
            $this->expectHttp(404, fn(): Response => $this->call(new Request('GET', $removedMapRoute, cookies: ['application_test_session' => $session['token']])));
        }
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . " WHERE state = 'pending'"));
    }

    public function testUploadsAndAuthenticatedReadsLeaveTrackWorkToCron(): void
    {
        $owner = $this->user('cron-owner@example.test', true);
        $devices = new PdoDeviceRepository($this->pdo, $this->tables);
        $device = $devices->insert($owner, null, 'Cron-only tracker', null, $this->clock->now());
        $tokens = new TokenService();
        $token = $tokens->generate('dvt_');
        $devices->insertToken($device->id, 1, $tokens->prefix($token), $tokens->hash($token), $this->clock->now());
        $headers = ['authorization' => 'Bearer ' . $token, 'content-type' => 'application/json'];
        $points = [];
        for ($i = 0; $i < 5; ++$i) {
            $points[] = ['timestamp' => $this->clock->now()->modify('+' . ($i * 10) . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47.5 + $i * 0.001, 'longitude' => 12.5];
        }
        self::assertSame(200, $this->call(new Request('POST', 'api/v1/positions', $headers, rawBody: json_encode(['current_position' => null, 'items' => $points], JSON_THROW_ON_ERROR)))->status);
        $jobs = function (): array {
            $statement = $this->pdo->query('SELECT * FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' ORDER BY id');
            self::assertNotFalse($statement);
            return $statement->fetchAll(PDO::FETCH_ASSOC);
        };
        $queued = $jobs();
        self::assertCount(1, $queued);
        self::assertIsArray($queued[0]);
        self::assertSame('pending', $queued[0]['state']);
        self::assertContains($queued[0]['attempt_count'], [0, '0']);
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracks')));

        // Run the worker explicitly to seed a published track. Further HTTP
        // requests must only read this version while new work is pending.
        $worker = new PdoTrackRepository($this->pdo, $this->tables);
        $processed = $worker->processNextBatch(500, $this->clock->now());
        for ($step = 0; $processed->state === 'pending' && $step < 20; ++$step) {
            $processed = $worker->processNextBatch(500, $this->clock->now());
        }
        self::assertSame('published', $processed->state);
        $visible = $worker->listPage($device->id)->tracks;
        self::assertCount(1, $visible);
        $track = $visible[0];
        $later = [['timestamp' => $this->clock->now()->modify('+1 minute')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47.506, 'longitude' => 12.5]];
        self::assertSame(200, $this->call(new Request('POST', 'api/v1/positions', $headers, rawBody: json_encode(['current_position' => null, 'items' => $later], JSON_THROW_ON_ERROR)))->status);
        $before = $jobs();
        self::assertIsArray($before[1]);
        self::assertSame('pending', $before[1]['state']);
        self::assertContains($before[1]['attempt_count'], [0, '0']);
        $session = $this->session($owner);
        $cookies = ['application_test_session' => $session['token']];
        foreach (['de/geraete/' => ['', '/tracks', '/tracks/' . $track->publicId, '/telemetrie'], 'en/devices/' => ['', '/tracks', '/tracks/' . $track->publicId, '/telemetry']] as $base => $suffixes) {
            foreach ($suffixes as $suffix) {
                $route = $base . $device->publicId . $suffix;
                self::assertSame(200, $this->call(new Request('GET', $route, cookies: $cookies))->status, $route);
                self::assertSame($before, $jobs(), $route . ' processed a track job');
            }
        }
        foreach (['de/geraete/' . $device->publicId . '/karte', 'en/devices/' . $device->publicId . '/map'] as $removedMapRoute) {
            $this->expectHttp(404, fn(): Response => $this->call(new Request('GET', $removedMapRoute, cookies: $cookies)));
            self::assertSame($before, $jobs(), $removedMapRoute . ' processed a track job');
        }
        foreach (['position', 'history', 'telemetry', 'tracks', 'tracks/' . $track->publicId, 'detail'] as $suffix) {
            $route = 'api/v1/web/devices/' . $device->publicId . '/' . $suffix;
            self::assertSame(200, $this->call(new Request('GET', $route, cookies: $cookies))->status, $route);
            self::assertSame($before, $jobs(), $route . ' processed a track job');
        }
        $unchanged = $worker->find($device->id, $track->publicId);
        self::assertNotNull($unchanged);
        self::assertSame($track->revision, $unchanged->revision);
        self::assertSame($track->endPositionId, $unchanged->endPositionId);
    }

    public function testReadOnlyRecipientCannotSubmitTrackAdjustments(): void
    {
        [, $reader, , , $device] = $this->scopeFixture();
        $session = $this->session($reader);
        foreach (['de/geraete/' => 'korrektur', 'en/devices/' => 'adjustment'] as $base => $action) {
            $response = $this->call(new Request('POST', $base . $device['public_id'] . '/tracks/trp_missing/' . $action, cookies: ['application_test_session' => $session['token']], form: ['csrf_token' => $this->csrf($session['token']), 'action' => 'invalidate', 'expected_revision' => '1']));
            self::assertSame(403, $response->status);
        }
    }

    public function testManualAdjustmentHttpCommitsAndRedirectsToTheVisibleResult(): void
    {
        [, , $manager, , $device] = $this->scopeFixture();
        $repository = new PdoDeviceRepository($this->pdo, $this->tables);
        $tokens = new TokenService();
        $token = $tokens->generate('dvt_');
        $repository->insertToken($device['id'], 1, $tokens->prefix($token), $tokens->hash($token), $this->clock->now());
        $items = [];
        for ($index = 0; $index < 5; ++$index) {
            $items[] = ['timestamp' => $this->clock->now()->modify('+' . ($index * 10) . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47.5 + $index * 0.001, 'longitude' => 12.5];
        }
        self::assertSame(200, $this->call(new Request('POST', 'api/v1/positions', ['authorization' => 'Bearer ' . $token, 'content-type' => 'application/json'], rawBody: json_encode(['current_position' => null, 'items' => $items], JSON_THROW_ON_ERROR)))->status);
        $worker = new PdoTrackRepository($this->pdo, $this->tables);
        $processed = $worker->processNextBatch(500, $this->clock->now());
        for ($step = 0; $processed->state === 'pending' && $step < 20; ++$step) {
            $processed = $worker->processNextBatch(500, $this->clock->now());
        }
        self::assertSame('published', $processed->state);
        $track = $worker->list($device['id'])[0];
        $members = $worker->positions($track->id);
        $session = $this->session($manager);
        $response = $this->call(new Request('POST', 'de/geraete/' . $device['public_id'] . '/tracks/' . $track->publicId . '/korrektur', cookies: ['application_test_session' => $session['token']], form: [
            'csrf_token' => $this->csrf($session['token']),
            'action' => 'split',
            'position_id' => (string) $members[2]->id,
            'expected_revision' => (string) $track->revision,
        ]));
        self::assertSame(303, $response->status);
        $location = $response->headers['Location'] ?? null;
        self::assertIsString($location);
        self::assertStringContainsString(rawurlencode('/tracks/trp_'), $location);
        self::assertCount(2, $worker->list($device['id']));
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . " WHERE work_kind='adjustment'")->fetchColumn());
    }

    public function testTrackBrowserAndLegacyAdjustmentRejectAChangedSelectionSynchronously(): void
    {
        [$owner, , $manager, , $device] = $this->scopeFixture();
        $repository = new PdoDeviceRepository($this->pdo, $this->tables);
        $tokens = new TokenService();
        $token = $tokens->generate('dvt_');
        $repository->insertToken($device['id'], 1, $tokens->prefix($token), $tokens->hash($token), $this->clock->now());
        $items = [];
        for ($index = 0; $index < 5; ++$index) {
            $items[] = ['timestamp' => $this->clock->now()->modify('+' . ($index * 10) . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47.5 + $index * 0.001, 'longitude' => 12.5];
        }
        self::assertSame(200, $this->call(new Request('POST', 'api/v1/positions', ['authorization' => 'Bearer ' . $token, 'content-type' => 'application/json'], rawBody: json_encode(['current_position' => null, 'items' => $items], JSON_THROW_ON_ERROR)))->status);
        $worker = new PdoTrackRepository($this->pdo, $this->tables);
        $automatic = $worker->processNextBatch(500, $this->clock->now());
        for ($step = 0; $automatic->state === 'pending' && $step < 20; ++$step) {
            $automatic = $worker->processNextBatch(500, $this->clock->now());
        }
        self::assertSame('published', $automatic->state);
        $original = $worker->list($device['id'])[0];
        $members = $worker->positions($original->id);
        $worker->applyAdjustment($original->id, $device['id'], $manager, 'split', ['position_id' => $members[2]->id], $this->clock->now(), $original->revision);
        $tracks = $worker->list($device['id']);
        self::assertCount(2, $tracks);
        [$target, $source] = $tracks;
        $session = $this->session($manager);
        $cookies = ['application_test_session' => $session['token']];
        $route = 'en/devices/' . $device['public_id'] . '/tracks/' . $target->publicId;
        $page = $this->call(new Request('GET', $route, cookies: $cookies));
        self::assertSame(200, $page->status);
        self::assertStringContainsString('data-track-browser', $this->body($page));
        $renderedSource = $source->publicId . ':' . $source->revision;
        self::assertStringContainsString('data-track-merge', $this->body($page));

        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('tracks') . ' SET revision = revision + 1 WHERE id = ?')->execute([$source->id]);
        $auditCount = $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('track_adjustments'));
        $response = $this->call(new Request('POST', $route . '/adjustment', cookies: $cookies, form: [
            'csrf_token' => $this->csrf($session['token']),
            'action' => 'merge',
            'expected_revision' => (string) $target->revision,
            'track_sources_json' => json_encode([$renderedSource], JSON_THROW_ON_ERROR),
        ]));
        self::assertSame(422, $response->status);
        self::assertEquals($target, $worker->find($device['id'], $target->publicId));
        self::assertSame($auditCount, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('track_adjustments')));

        $legacy = $this->call(new Request('POST', $route . '/adjustment', cookies: $cookies, form: [
            'csrf_token' => $this->csrf($session['token']),
            'action' => 'merge',
            'expected_revision' => (string) $target->revision,
            'track_ids' => [$source->publicId],
        ]));
        self::assertSame(422, $legacy->status);
        $malformed = $this->call(new Request('POST', $route . '/adjustment', cookies: $cookies, form: [
            'csrf_token' => $this->csrf($session['token']),
            'action' => 'merge',
            'expected_revision' => (string) $target->revision,
            'track_sources_json' => '[',
        ]));
        self::assertSame(422, $malformed->status);
        $fallback = $this->call(new Request('POST', $route . '/adjustment', cookies: $cookies, form: [
            'csrf_token' => $this->csrf($session['token']),
            'action' => 'merge',
            'expected_revision' => (string) $target->revision,
            'track_sources_json' => '[]',
            'track_sources' => [$source->publicId . ':' . ($source->revision + 1)],
        ]));
        self::assertSame(303, $fallback->status);
        self::assertCount(1, $worker->list($device['id']));
    }

    public function testTrackBrowserDoesNotLoadAllMergeSourcesIntoThePage(): void
    {
        [, , $manager, , $device] = $this->scopeFixture();
        $date = $this->clock->now()->format('Y-m-d H:i:s.v');
        $insert = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('tracks') . " (public_id, device_id, status, detection_method, algorithm_version, revision, manually_edited, created_at, updated_at) VALUES (?, ?, 'confirmed', 'manual', 'manual-v1', 1, 1, ?, ?)");
        for ($index = 0; $index < 102; ++$index) {
            $insert->execute([sprintf('trp_source_%03d', $index), $device['id'], $date, $date]);
        }
        $session = $this->session($manager);
        $response = $this->call(new Request('GET', 'en/devices/' . $device['public_id'] . '/tracks/trp_source_000', cookies: ['application_test_session' => $session['token']]));
        self::assertSame(200, $response->status);
        $body = $this->body($response);
        self::assertStringContainsString('src="assets/map-view.js?v=2"', $body);
        self::assertStringContainsString('src="assets/track-browser.js?v=5"', $body);
        self::assertStringContainsString('data-track-browser', $body);
        self::assertStringNotContainsString('trp_source_101', $body);
        self::assertStringNotContainsString('name="track_sources[]"', $body);
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs')));
    }

    public function testTrackNavigationUsesScopedChronologicalNeighborsWithoutProcessingJobs(): void
    {
        [$owner, $reader, $manager, $operator, $device] = $this->scopeFixture();
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $now = $this->clock->now();
        $tracks->enqueueRange($device['id'], $now, $now->modify('+1 minute'), new TrackRecomputeConfiguration(), $now);
        $jobId = $this->scalar('SELECT MIN(id) FROM ' . $this->tables->resolve('tracking_recompute_jobs'));
        $otherDevice = (new PdoDeviceRepository($this->pdo, $this->tables))->insert($operator, null, 'Foreign device', null, $now);
        $insert = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('tracks') . ' (public_id, device_id, start_at, end_at, status, detection_method, algorithm_version, revision, manually_edited, created_at, updated_at, build_job_id) VALUES (?, ?, ?, ?, ?, \'manual\', \'manual-v1\', 1, 1, ?, ?, ?)');
        foreach ([
            ['trp_null_old', null, 'confirmed', null],
            ['trp_null_new', null, 'provisional', null],
            ['trp_old', '2026-10-15 09:00:00.000', 'confirmed', null],
            ['trp_middle_a', '2026-10-15 10:00:00.000', 'confirmed', null],
            ['trp_middle_b', '2026-10-15 10:00:00.000', 'provisional', null],
            ['trp_invalid', '2026-10-15 10:01:00.000', 'invalid', null],
            ['trp_superseded', '2026-10-15 10:02:00.000', 'superseded', null],
            ['trp_building', '2026-10-15 10:03:00.000', 'confirmed', $jobId],
            ['trp_latest', '2026-10-15 11:00:00.000', 'confirmed', null],
        ] as [$id, $date, $status, $build]) {
            $insert->execute([$id, $device['id'], $date, $date, $status, $now->format('Y-m-d H:i:s.v'), $now->format('Y-m-d H:i:s.v'), $build]);
        }
        $insert->execute(['trp_foreign', $otherDevice->id, '2026-10-15 10:04:00.000', '2026-10-15 10:04:00.000', 'confirmed', $now->format('Y-m-d H:i:s.v'), $now->format('Y-m-d H:i:s.v'), null]);
        $route = 'api/v1/web/devices/' . $device['public_id'] . '/track-neighbor';
        foreach ([$owner, $reader, $manager] as $userId) {
            $cookies = ['application_test_session' => $this->session($userId)['token']];
            foreach ([
                ['trp_latest', 'newer', null],
                ['trp_latest', 'older', 'trp_middle_b'],
                ['trp_middle_b', 'older', 'trp_middle_a'],
                ['trp_middle_a', 'newer', 'trp_middle_b'],
                ['trp_middle_a', 'older', 'trp_old'],
                ['trp_old', 'older', 'trp_null_new'],
                ['trp_null_new', 'newer', 'trp_old'],
                ['trp_null_new', 'older', 'trp_null_old'],
                ['trp_null_old', 'newer', 'trp_null_new'],
                ['trp_null_old', 'older', null],
                ['trp_invalid', 'newer', 'trp_latest'],
                ['trp_superseded', 'older', 'trp_middle_b'],
            ] as [$anchor, $direction, $expected]) {
                $response = $this->call(new Request('GET', $route, query: ['anchor' => $anchor, 'direction' => $direction], cookies: $cookies));
                self::assertSame(200, $response->status);
                $payload = json_decode($this->body($response), true, 512, JSON_THROW_ON_ERROR);
                self::assertIsArray($payload);
                self::assertTrue($payload['success']);
                if ($expected === null) {
                    self::assertNull($payload['track']);
                } else {
                    self::assertIsArray($payload['track']);
                    self::assertSame($expected, $payload['track']['id']);
                }
            }
        }
        $cookies = ['application_test_session' => $this->session($reader)['token']];
        foreach ([[], ['anchor' => []], ['anchor' => 'trp_old'], ['anchor' => 'trp_old', 'direction' => []], ['anchor' => 'trp_old', 'direction' => 'sideways']] as $query) {
            $this->expectHttp(422, fn(): Response => $this->call(new Request('GET', $route, query: $query, cookies: $cookies)));
        }
        foreach (['trp_missing', 'trp_foreign', 'trp_building'] as $anchor) {
            $this->expectHttp(404, fn(): Response => $this->call(new Request('GET', $route, query: ['anchor' => $anchor, 'direction' => 'newer'], cookies: $cookies)));
        }
        $this->expectHttp(401, fn(): Response => $this->call(new Request('GET', $route, query: ['anchor' => 'trp_old', 'direction' => 'newer'])));
        $operatorCookies = ['application_test_session' => $this->session($operator)['token']];
        $this->expectHttp(403, fn(): Response => $this->call(new Request('GET', $route, query: ['anchor' => 'trp_old', 'direction' => 'newer'], cookies: $operatorCookies)));
        $this->expectHttp(403, fn(): Response => $this->call(new Request('GET', 'api/v1/web/devices/' . $otherDevice->publicId . '/track-neighbor', query: ['anchor' => 'trp_foreign', 'direction' => 'newer'], cookies: $cookies)));
        // A new arrival cannot shift a cursor back onto the currently displayed row.
        $insert->execute(['trp_arrival', $device['id'], '2026-10-15 12:00:00.000', '2026-10-15 12:00:00.000', 'confirmed', $now->format('Y-m-d H:i:s.v'), $now->format('Y-m-d H:i:s.v'), null]);
        self::assertSame('trp_arrival', $tracks->adjacent($device['id'], 'trp_latest', 'newer')?->publicId);
        self::assertSame('trp_middle_b', $tracks->adjacent($device['id'], 'trp_latest', 'older')?->publicId);
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . " WHERE state = 'pending' AND attempt_count = 0"));
    }

    public function testTrackMapDeliversBoundedPointsAndOnlyMissingCoordinatesToAuthorizedReaders(): void
    {
        [$owner, $reader, $manager, $operator, $device] = $this->scopeFixture();
        $tokens = new TokenService();
        $token = $tokens->generate('dvt_');
        (new PdoDeviceRepository($this->pdo, $this->tables))->insertToken($device['id'], 1, $tokens->prefix($token), $tokens->hash($token), $this->clock->now());
        $ingest = new \TrackingPlatform\Positions\IngestService(new \TrackingPlatform\Positions\PdoPositionRepository($this->pdo, $this->tables));
        $points = [];
        for ($index = 0; $index < 501; ++$index) {
            $points[] = ['timestamp' => $this->clock->now()->modify('+' . $index . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $index * 0.001, 'longitude' => 12];
        }
        foreach (array_chunk($points, 100) as $batch) {
            self::assertSame(200, $ingest->ingest($token, self::positionBatch(json_encode($batch, JSON_THROW_ON_ERROR)), $this->clock->now())->status);
        }
        $trackPublicId = (new \TrackingPlatform\Shared\Id\PublicIdGenerator())->generate('trp_');
        $date = $this->clock->now()->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('tracks') . ' (public_id, device_id, start_position_id, end_position_id, start_at, end_at, status, detection_method, algorithm_version, revision, manually_edited, created_at, updated_at) SELECT ?, device_id, MIN(id), MAX(id), MIN(measured_at), MAX(measured_at), \'confirmed\', \'manual\', \'manual-v1\', 1, 1, ?, ? FROM ' . $this->tables->resolve('positions') . ' WHERE device_id = ? GROUP BY device_id')->execute([$trackPublicId, $date, $date, $device['id']]);
        $trackId = (int) $this->pdo->lastInsertId();
        $query = $this->pdo->query('SELECT id FROM ' . $this->tables->resolve('positions') . ' WHERE device_id = ' . $device['id'] . ' ORDER BY measured_at, id');
        self::assertNotFalse($query);
        $insert = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('track_positions') . ' (track_id, position_id, position_order) VALUES (?, ?, ?)');
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $order => $id) {
            $insert->execute([$trackId, $id, $order]);
        }
        $api = 'api/v1/web/devices/' . $device['public_id'] . '/tracks/' . $trackPublicId . '/map';
        foreach ([$owner, $reader, $manager] as $userId) {
            $session = $this->session($userId);
            $cookies = ['application_test_session' => $session['token']];
            foreach (['de' => 'geraete', 'en' => 'devices'] as $locale => $deviceRoute) {
                $route = $locale . '/' . $deviceRoute . '/' . $device['public_id'] . '/tracks/' . $trackPublicId;
                $page = $this->call(new Request('GET', $route, cookies: $cookies));
                self::assertSame(200, $page->status);
                self::assertStringContainsString('data-track-browser', $this->body($page));
                self::assertStringContainsString('data-can-manage="' . ($userId === $reader ? 'false' : 'true') . '"', $this->body($page));
            }
            $headers = ['content-type' => 'application/json', 'x-csrf-token' => $this->csrf($session['token'])];
            $known = [];
            foreach ([500, 501] as $target) {
                $body = json_encode(['revision' => 1, 'target' => $target, 'known_ids' => $known], JSON_THROW_ON_ERROR);
                $response = $this->call(new Request('POST', $api, $headers, cookies: $cookies, rawBody: $body));
                self::assertSame(200, $response->status, $this->body($response));
                $map = json_decode($this->body($response), true, 64, JSON_THROW_ON_ERROR);
                self::assertTrue($map['success']);
                self::assertSame(501, $map['source_count']);
                self::assertSame('confirmed', $map['track']['status']);
                self::assertSame($userId !== $reader, $map['can_manage']);
                self::assertCount($target, $map['order']);
                self::assertSame(array_values(array_diff($map['order'], $known)), array_column($map['points'], 'id'));
                if ($known === []) {
                    self::assertSame($points[0]['timestamp'], $map['points'][0]['measured_at']);
                    self::assertSame($points[500]['timestamp'], $map['points'][$target - 1]['measured_at']);
                }
                $known = $map['order'];
            }
        }
        $operatorSession = $this->session($operator);
        $this->expectHttp(403, fn(): Response => $this->call(new Request('GET', 'de/geraete/' . $device['public_id'] . '/tracks/' . $trackPublicId, cookies: ['application_test_session' => $operatorSession['token']])));
        $this->expectHttp(403, fn(): Response => $this->call(new Request(
            'POST',
            $api,
            ['content-type' => 'application/json', 'x-csrf-token' => $this->csrf($operatorSession['token'])],
            cookies: ['application_test_session' => $operatorSession['token']],
            rawBody: '{"revision":1,"target":500,"known_ids":[]}',
        )));
    }

    public function testUpdatingDescriptionsPreservesTheStringZeroForDevicesAndTypes(): void
    {
        $owner = $this->user('consent-owner@example.test', true);
        $session = $this->session($owner);
        $types = new DeviceTypeService(new PdoDeviceTypeRepository($this->pdo, $this->tables), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), $this->clock);
        $type = $types->create($owner, $owner, 'Type', 'Original');
        $devices = new PdoDeviceRepository($this->pdo, $this->tables);
        $device = $devices->insert($owner, null, 'Device', 'Original', $this->clock->now());
        $form = ['csrf_token' => $this->csrf($session['token']), 'name' => 'Updated', 'description' => '0', 'device_type_public_id' => ''];
        foreach (['en/devices/' . $device->publicId . '/edit', 'en/device-types/' . $type->publicId . '/edit'] as $route) {
            self::assertSame(303, $this->call(new Request('POST', $route, cookies: ['application_test_session' => $session['token']], form: $form))->status);
        }
        self::assertSame(['0', '0'], [$devices->findById($device->id)?->description, $types->find($owner, $type->publicId)->description]);
    }

    /** @return iterable<string,array{string,string}> */
    public static function malformedTextFields(): iterable
    {
        yield 'device name' => ['device_name', 'valid device name'];
        yield 'device description' => ['device_description', 'device description is invalid'];
        yield 'device type name' => ['device_type_name', 'valid device type name'];
        yield 'device type description' => ['device_type_description', 'device type description is invalid'];
        yield 'share name' => ['share_name', 'valid name for the share'];
    }

    #[DataProvider('malformedTextFields')]
    public function testMalformedUtf8FormTextIsRejectedBeforeDatabaseWrites(string $field, string $message): void
    {
        $owner = $this->user('text-validation@example.test', true);
        $session = $this->session($owner);
        $device = (new PdoDeviceRepository($this->pdo, $this->tables))->insert($owner, null, 'Unchanged', 'Original', $this->clock->now());
        $types = new DeviceTypeService(new PdoDeviceTypeRepository($this->pdo, $this->tables), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), $this->clock);
        $type = $types->create($owner, $owner, 'Unchanged type', 'Original');
        $route = match ($field) {
            'device_name' => 'en/devices/new',
            'device_description' => 'en/devices/' . $device->publicId . '/edit',
            'device_type_name' => 'en/device-types/new',
            'device_type_description' => 'en/device-types/' . $type->publicId . '/edit',
            default => 'en/shares/anonymous',
        };
        $form = ['csrf_token' => $this->csrf($session['token']), 'owner_email' => 'text-validation@example.test', 'name' => 'Updated', 'description' => 'Updated', 'device_type_public_id' => '', 'device' => $device->publicId];
        $form[str_ends_with($field, 'description') ? 'description' : 'name'] = "bad\xFFvalue";
        $response = $this->call(new Request('POST', $route, cookies: ['application_test_session' => $session['token']], form: $form));
        self::assertSame(422, $response->status);
        self::assertStringContainsString($message, $this->body($response));
        self::assertSame('Unchanged', $this->deviceName($device->id));
        self::assertSame('Unchanged type', $types->find($owner, $type->publicId)->name);
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('devices')));
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('device_types')));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('device_share_links')));
    }

    public function testConsentGateBlocksNormalDevicesAndApiButAllowsAccountSecurityAndLogout(): void
    {
        $owner = $this->user('consent-owner@example.test', false);
        $session = $this->session($owner);
        $cookies = ['application_test_session' => $session['token']];

        $devices = $this->call(new Request('GET', 'de/geraete', cookies: $cookies));
        self::assertSame(303, $devices->status);
        $location = $devices->headers['Location'] ?? '';
        self::assertIsString($location);
        self::assertStringContainsString('de%2Fkonto', $location);

        foreach (['de/freigaben' => 'de%2Fkonto', 'en/shares' => 'en%2Faccount'] as $route => $accountRoute) {
            $sharing = $this->call(new Request('GET', $route, cookies: $cookies));
            self::assertSame(303, $sharing->status);
            self::assertStringContainsString($accountRoute, $sharing->headers['Location'] ?? '');
        }
        $anonymousManagement = $this->call(new Request('GET', 'de/freigaben'));
        self::assertSame(303, $anonymousManagement->status);
        self::assertStringContainsString('de%2Fanmelden', $anonymousManagement->headers['Location'] ?? '');

        $api = $this->call(new Request('GET', 'api/v1/web/devices', cookies: $cookies));
        self::assertSame(403, $api->status);
        self::assertStringContainsString('legal_consent_required', $this->body($api));

        $account = $this->call(new Request('GET', 'de/konto', cookies: $cookies));
        self::assertSame(200, $account->status);
        foreach (['password_change', 'revoke_sessions', 'email_change', 'delete_account'] as $action) {
            self::assertStringContainsString('name="action" value="' . $action . '"', $this->body($account));
        }
        $changed = $this->call(new Request('POST', 'de/konto', cookies: $cookies, form: [
            'csrf_token' => $this->csrf($session['token']),
            'action' => 'password_change',
            'current_password' => 'owner password 12',
            'password' => 'replacement password 12',
            'password_confirmation' => 'replacement password 12',
        ]));
        self::assertSame(303, $changed->status, $this->body($changed));
        $logout = $this->call(new Request('POST', 'de/abmelden', cookies: $cookies, form: ['csrf_token' => $this->csrf($session['token'])]));
        self::assertSame(303, $logout->status);
    }

    public function testApplicationScopeRejectsUnauthorizedDeviceAccessAndWrites(): void
    {
        [$owner, $reader, $manager, $operator, $device] = $this->scopeFixture();
        $readerSession = $this->session($reader);
        $managerSession = $this->session($manager);
        $operatorSession = $this->session($operator);
        $managerCsrf = $this->csrf($managerSession['token']);

        $readerDetail = $this->call(new Request('GET', 'de/geraete/' . $device['public_id'], cookies: ['application_test_session' => $readerSession['token']]));
        self::assertSame(200, $readerDetail->status);
        $detailApi = 'api/v1/web/devices/' . $device['public_id'] . '/detail';
        self::assertSame(401, $this->call(new Request('GET', $detailApi))->status);
        self::assertSame(200, $this->call(new Request('GET', $detailApi, cookies: ['application_test_session' => $readerSession['token']]))->status);
        $this->expectHttp(403, fn(): Response => $this->application->handle(new Request('GET', 'de/geraete/' . $device['public_id'] . '/einstellungen', cookies: ['application_test_session' => $readerSession['token']])));
        self::assertSame(200, $this->call(new Request('GET', 'de/geraete/' . $device['public_id'] . '/einstellungen', cookies: ['application_test_session' => $managerSession['token']]))->status);
        (new PdoTrackRepository($this->pdo, $this->tables))->enqueueRange((int) $device['id'], $this->clock->now(), $this->clock->now()->modify('+1 minute'), new TrackRecomputeConfiguration(), $this->clock->now());
        $this->expectHttp(404, fn(): Response => $this->application->handle(new Request('GET', $detailApi, cookies: ['application_test_session' => $operatorSession['token']])));
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . " WHERE state = 'pending'"));

        $this->expectHttp(403, fn(): Response => $this->application->handle(new Request('POST', 'de/geraete/' . $device['public_id'] . '/bearbeiten', cookies: ['application_test_session' => $managerSession['token']], form: ['name' => 'No CSRF', 'description' => '', 'device_type_public_id' => ''])));
        self::assertSame('Owner device', $this->deviceName((int) $device['id']));

        $readerCsrf = $this->csrf($readerSession['token']);
        $readerUpdate = $this->call(new Request('POST', 'de/geraete/' . $device['public_id'] . '/bearbeiten', cookies: ['application_test_session' => $readerSession['token']], form: ['csrf_token' => $readerCsrf, 'name' => 'Reader write', 'description' => '', 'device_type_public_id' => '']));
        self::assertSame(422, $readerUpdate->status);
        self::assertSame('Owner device', $this->deviceName((int) $device['id']));

        $managerUpdate = $this->call(new Request('POST', 'de/geraete/' . $device['public_id'] . '/bearbeiten', cookies: ['application_test_session' => $managerSession['token']], form: ['csrf_token' => $managerCsrf, 'name' => 'Manager renamed', 'description' => '', 'device_type_public_id' => '']));
        self::assertSame(303, $managerUpdate->status);
        self::assertSame('Manager renamed', $this->deviceName((int) $device['id']));

        $deviceTypeCount = $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('device_types'));
        $deviceType = $this->call(new Request('POST', 'de/geraetetypen/neu', cookies: ['application_test_session' => $managerSession['token']], form: ['csrf_token' => $managerCsrf, 'name' => 'Forbidden device_type', 'description' => '', 'owner_email' => 'consent-owner@example.test']));
        self::assertSame(422, $deviceType->status);
        self::assertSame($deviceTypeCount, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('device_types')));

        $grant = $this->call(new Request('POST', 'de/freigaben/registriert', cookies: ['application_test_session' => $managerSession['token']], form: ['csrf_token' => $managerCsrf, 'action' => 'create', 'grantee_email' => 'consent-reader@example.test', 'scope_kind' => $device['public_id'], 'permission' => 'read']));
        self::assertSame(422, $grant->status);
        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('device_access_grants') . ' WHERE owner_user_id = ' . $owner));

        $this->expectHttp(404, fn(): Response => $this->application->handle(new Request('GET', 'de/geraete/' . $device['public_id'], cookies: ['application_test_session' => $operatorSession['token']])));
        $this->expectHttp(403, fn(): Response => $this->application->handle(new Request('POST', 'de/benutzer/rolle', cookies: ['application_test_session' => $operatorSession['token']], form: ['user_id' => (string) $reader, 'action' => 'grant'])));
    }

    public function testCentralSharingPageListsAllOwnedDevicesAccountWide(): void
    {
        [$owner, $reader, , , $first] = $this->scopeFixture();
        $repository = new PdoDeviceRepository($this->pdo, $this->tables);
        $second = $repository->insert($owner, null, 'Other device', null, $this->clock->now());
        $sharing = new SharingService(new PdoSharingRepository($this->pdo, $this->tables), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), $this->clock);
        $grant = $sharing->grant($owner, $owner, $reader, 'device', $second->id, 'read');
        $link = $sharing->createAnonymousLink($owner, $second->id, 'Other device link');
        $otherOwner = $this->user('consent-other-owner@example.test', true);
        $sharedDevice = $repository->insert($otherOwner, null, 'Granted but not owned', null, $this->clock->now());
        $sharing->grant($otherOwner, $otherOwner, $owner, 'device', $sharedDevice->id, 'read');
        $session = $this->session($owner);
        $cookies = ['application_test_session' => $session['token']];
        $csrf = $this->csrf($session['token']);

        $page = $this->call(new Request('GET', 'en/shares', cookies: $cookies));
        self::assertSame(200, $page->status);
        self::assertStringContainsString('consent-reader@example.test', $this->body($page), 'Account-wide and device grants remain visible.');
        self::assertStringContainsString('consent-manager@example.test', $this->body($page), 'Grants on every owned device remain visible.');
        self::assertStringContainsString('name="grant_id" value="' . $grant->id . '"', $this->body($page), 'The grant on the second owned device is listed account-wide.');
        self::assertStringNotContainsString($sharedDevice->publicId, $this->body($page), 'Devices granted to the owner but not owned are not listed.');

        $addPage = $this->call(new Request('GET', 'en/shares', query: ['view' => 'add'], cookies: $cookies));
        self::assertSame(200, $addPage->status);
        self::assertStringContainsString('value="' . $first['public_id'] . '"', $this->body($addPage));
        self::assertStringContainsString('value="' . $second->publicId . '"', $this->body($addPage));
        self::assertStringNotContainsString('value="' . $sharedDevice->publicId . '"', $this->body($addPage));

        $invalidAction = $this->call(new Request('POST', 'en/shares/registered', cookies: $cookies, form: [
            'csrf_token' => $csrf, 'action' => 'unexpected', 'grantee_email' => 'consent-reader@example.test', 'scope_kind' => 'account', 'permission' => 'read',
        ]));
        self::assertSame(422, $invalidAction->status);
        self::assertSame(3, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('device_access_grants') . ' WHERE owner_user_id = ' . $owner));

        $edit = $this->call(new Request('POST', 'en/shares/registered', cookies: $cookies, form: [
            'csrf_token' => $csrf, 'action' => 'edit', 'grant_id' => (string) $grant->id, 'permission' => 'manage',
        ]));
        self::assertSame(303, $edit->status);
        $stored = (new PdoSharingRepository($this->pdo, $this->tables))->findGrant($grant->id);
        self::assertNotNull($stored);
        self::assertSame('device', $stored->scopeKind);
        self::assertSame($second->id, $stored->deviceId);
        self::assertSame('manage', $stored->permission);
        self::assertNull($stored->revokedAt);

        $revokeLink = $this->call(new Request('POST', 'en/shares/anonymous/' . $link['link']->publicId . '/revoke', cookies: $cookies, form: ['csrf_token' => $csrf]));
        self::assertSame(303, $revokeLink->status);
        self::assertNotNull((new PdoSharingRepository($this->pdo, $this->tables))->findLinkById($link['link']->id)?->revokedAt);
    }

    public function testCentralSharingPageIgnoresDeviceQueryAndShowsEmptyStateWithoutOwnedDevices(): void
    {
        [$owner, , $manager, $operator, $device] = $this->scopeFixture();
        $firstByName = (new PdoDeviceRepository($this->pdo, $this->tables))->insert($owner, null, 'A First owned device', null, $this->clock->now());
        $session = $this->session($owner);
        $cookies = ['application_test_session' => $session['token']];
        $default = $this->call(new Request('GET', 'de/freigaben', cookies: $cookies));
        self::assertSame(200, $default->status);
        self::assertStringContainsString('Aktuelle Freigaben', $this->body($default));
        self::assertStringNotContainsString('id="sharing-device"', $this->body($default));

        foreach (['dev_does_not_exist', ['unexpected']] as $queryDevice) {
            $ignored = $this->call(new Request('GET', 'de/freigaben', query: ['device' => $queryDevice], cookies: $cookies));
            self::assertSame(200, $ignored->status, 'The device query parameter is ignored on the account-wide page.');
        }

        $addPage = $this->call(new Request('GET', 'de/freigaben', query: ['view' => 'add'], cookies: $cookies));
        self::assertSame(200, $addPage->status);
        self::assertStringContainsString('value="' . $firstByName->publicId . '"', $this->body($addPage));
        self::assertStringContainsString('value="' . $device['public_id'] . '"', $this->body($addPage));

        foreach ([$manager, $operator] as $userId) {
            $userSession = $this->session($userId);
            $userCookies = ['application_test_session' => $userSession['token']];
            $empty = $this->call(new Request('GET', 'de/freigaben', cookies: $userCookies));
            self::assertSame(200, $empty->status);
            self::assertStringNotContainsString('name="grantee_email"', $this->body($empty));
            self::assertStringNotContainsString('id="share_name"', $this->body($empty));

            $foreign = $this->call(new Request('GET', 'de/freigaben', query: ['device' => $device['public_id']], cookies: $userCookies));
            self::assertSame(200, $foreign->status, 'The device query parameter is ignored for users without owned devices.');
        }
    }

    public function testLegacyDeviceSharingRoutesAreGone(): void
    {
        [$owner, , $manager, , $device] = $this->scopeFixture();
        $ownerSession = $this->session($owner);
        $managerSession = $this->session($manager);
        $this->expectHttp(404, fn(): Response => $this->application->handle(new Request('GET', 'en/devices/' . $device['public_id'] . '/shares', cookies: ['application_test_session' => $ownerSession['token']])));
        $this->expectHttp(404, fn(): Response => $this->application->handle(new Request('GET', 'de/geraete/' . $device['public_id'] . '/freigaben', cookies: ['application_test_session' => $ownerSession['token']])));
        $this->expectHttp(404, fn(): Response => $this->application->handle(new Request('POST', 'en/devices/' . $device['public_id'] . '/shares/registered', cookies: ['application_test_session' => $managerSession['token']], form: ['csrf_token' => $this->csrf($managerSession['token']), 'action' => 'create'])));
    }

    public function testSharingMutationsReturnToCentralPageAndCreatedLinkHasAddBackAction(): void
    {
        [$owner, , , , $device] = $this->scopeFixture();
        $grantee = $this->user('central-share-grantee@example.test', true);
        $session = $this->session($owner);
        $cookies = ['application_test_session' => $session['token']];
        $csrf = $this->csrf($session['token']);
        $centralUrl = 'index.php?route=en%2Fshares&amp;view=add';

        $grantResponse = $this->call(new Request('POST', 'en/shares/registered', cookies: $cookies, form: [
            'csrf_token' => $csrf, 'action' => 'create', 'grantee_email' => 'central-share-grantee@example.test', 'scope_kind' => $device['public_id'], 'permission' => 'read',
        ]));
        self::assertSame(303, $grantResponse->status);
        self::assertStringContainsString('route=en%2Fshares', $grantResponse->headers['Location'] ?? '');
        self::assertStringNotContainsString('device=', $grantResponse->headers['Location'] ?? '');
        $grantId = (int) $this->scalar('SELECT id FROM ' . $this->tables->resolve('device_access_grants') . ' WHERE owner_user_id = ' . $owner . ' AND grantee_user_id = ' . $grantee . ' ORDER BY id DESC LIMIT 1');

        foreach ([['edit', 'manage'], ['revoke', 'manage']] as [$action, $permission]) {
            $result = $this->call(new Request('POST', 'en/shares/registered', cookies: $cookies, form: [
                'csrf_token' => $csrf, 'action' => $action, 'grant_id' => (string) $grantId, 'permission' => $permission,
            ]));
            self::assertSame(303, $result->status);
            self::assertStringContainsString('route=en%2Fshares', $result->headers['Location'] ?? '');
            self::assertStringNotContainsString('device=', $result->headers['Location'] ?? '');
        }

        $created = $this->call(new Request('POST', 'en/shares/anonymous', cookies: $cookies, form: ['csrf_token' => $csrf, 'device' => $device['public_id'], 'name' => 'Central return']));
        self::assertSame(200, $created->status);
        self::assertStringContainsString($centralUrl, $this->body($created));
        $linkPublicId = $this->pdo->query('SELECT public_id FROM ' . $this->tables->resolve('device_share_links') . ' WHERE device_id = ' . $device['id'] . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        self::assertIsString($linkPublicId);
        $revoke = $this->call(new Request('POST', 'en/shares/anonymous/' . $linkPublicId . '/revoke', cookies: $cookies, form: ['csrf_token' => $csrf]));
        self::assertSame(303, $revoke->status);
        self::assertStringContainsString('route=en%2Fshares', $revoke->headers['Location'] ?? '');
        self::assertStringNotContainsString('device=', $revoke->headers['Location'] ?? '');
    }

    public function testCreatedAnonymousLinksUseTheConfiguredAbsoluteBaseUrl(): void
    {
        $owner = $this->user('consent-owner@example.test', true);
        $device = (new PdoDeviceRepository($this->pdo, $this->tables))->insert($owner, null, 'Shared device', null, $this->clock->now());
        $session = $this->session($owner);
        foreach (['de' => 'de/freigaben/anonym', 'en' => 'en/shares/anonymous'] as $locale => $route) {
            $response = $this->call(new Request('POST', $route, cookies: ['application_test_session' => $session['token']], form: [
                'csrf_token' => $this->csrf($session['token']), 'device' => $device->publicId, 'name' => 'Family',
            ]));
            self::assertSame(200, $response->status);
            $body = $this->body($response);
            preg_match('/id="share-link" href="([^"]+)"/', $body, $match);
            if (!is_string($match[1] ?? null)) {
                self::fail('The share link is missing.');
            }
            $url = html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
            self::assertStringStartsWith('https://example.test/tracking/index.php?route=', $url);
            self::assertMatchesRegularExpression('/#shr_[A-Za-z0-9_-]{43}$/D', $url);
            self::assertStringContainsString('>' . $match[1] . '</a>', $body);
            self::assertStringContainsString($locale === 'de' ? 'weitergeben' : 'forward', $body);
        }
    }

    public function testOperatorCsrfStays403AndDatabaseFailureIsNotConvertedTo422(): void
    {
        [$owner, , , $operator] = $this->scopeFixture();
        $operatorSession = $this->session($operator);
        $cookies = ['application_test_session' => $operatorSession['token']];

        $this->expectHttp(403, fn(): Response => $this->application->handle(new Request('POST', 'de/benutzer/loeschen', cookies: $cookies, form: [
            'user_id' => (string) $owner,
            'current_password' => 'other password 12',
        ])));

        $date = $this->clock->now()->format('Y-m-d H:i:s.v');
        $commands = $this->tables->resolve('device_commands');
        $devices = $this->tables->resolve('devices');
        $deviceId = (int) $this->scalar('SELECT id FROM ' . $devices . ' WHERE owner_user_id = ' . $owner . ' LIMIT 1');
        $this->pdo->prepare('INSERT INTO ' . $commands . ' (public_id, device_id, created_by_user_id, command_type, command_payload, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            'cmd_internal_failure', $deviceId, $operator, 'set_time', '{}', 'failed', $date, $date,
        ]);
        $this->installTrigger('device_commands', 'DELETE');

        $this->expectException(\PDOException::class);
        $this->application->handle(new Request('POST', 'de/benutzer/loeschen', cookies: $cookies, form: [
            'csrf_token' => $this->csrf($operatorSession['token']),
            'user_id' => (string) $owner,
            'current_password' => 'other password 12',
        ]));
    }

    public function testMalformedTelemetryJsonStays422AndStorageFailureIsNotConvertedTo422(): void
    {
        [, , $manager] = $this->scopeFixture();
        $managerSession = $this->session($manager);
        $deviceStatement = $this->pdo->query('SELECT id, public_id FROM ' . $this->tables->resolve('devices') . ' LIMIT 1');
        self::assertNotFalse($deviceStatement);
        $device = $deviceStatement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($device);
        self::assertIsString($device['public_id'] ?? null);
        $deviceIdValue = $device['id'] ?? null;
        self::assertTrue(is_int($deviceIdValue) || (is_string($deviceIdValue) && ctype_digit($deviceIdValue)));
        $deviceId = is_int($deviceIdValue) ? $deviceIdValue : (int) $deviceIdValue;
        $devicePublicId = $device['public_id'];
        $route = 'de/geraete/' . $devicePublicId . '/telemetrie/einstellungen';
        $cookies = ['application_test_session' => $managerSession['token']];
        $form = [
            'csrf_token' => $this->csrf($managerSession['token']),
            'modules' => [
                ['key' => 'gnss_fix', 'enabled' => '1', 'settings_json' => '{'],
                ['key' => 'signal_dbm', 'enabled' => '1', 'settings_json' => '{}'],
                ['key' => 'tracker_voltage', 'enabled' => '1', 'settings_json' => '{}'],
            ],
        ];

        try {
            $this->application->handle(new Request('POST', $route, cookies: $cookies, form: $form));
            self::fail('Malformed telemetry JSON must be rejected.');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame('invalid_telemetry_settings', $exception->error);
        }

        $form['modules'][0]['settings_json'] = '{"unsupported":true}';
        try {
            $this->application->handle(new Request('POST', $route, cookies: $cookies, form: $form));
            self::fail('Unsupported module settings must be rejected.');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame('invalid_telemetry_settings', $exception->error);
        }

        $form['modules'][0]['settings_json'] = '{}';
        unset($form['modules'][1]['enabled']);
        $response = $this->application->handle(new Request('POST', $route, cookies: $cookies, form: $form));
        self::assertSame(303, $response->status);
        $stored = $this->pdo->prepare('SELECT module_key, enabled FROM ' . $this->tables->resolve('device_telemetry_module_overrides') . ' WHERE device_id = :device ORDER BY module_key');
        $stored->execute(['device' => $deviceId]);
        self::assertSame([
            ['module_key' => 'gnss_fix', 'enabled' => 1],
            ['module_key' => 'signal_dbm', 'enabled' => 0],
            ['module_key' => 'tracker_voltage', 'enabled' => 1],
        ], $stored->fetchAll(PDO::FETCH_ASSOC));
        $delete = $this->pdo->prepare('DELETE FROM ' . $this->tables->resolve('device_telemetry_module_overrides') . ' WHERE device_id = :device');
        $delete->execute(['device' => $deviceId]);

        $this->installTrigger('device_telemetry_module_overrides', 'INSERT');
        $this->expectException(\PDOException::class);
        $this->application->handle(new Request('POST', $route, cookies: $cookies, form: $form));
    }

    /** @return array{0:int,1:int,2:int,3:int,4:array{id:int,public_id:string}} */
    private function scopeFixture(): array
    {
        $owner = $this->user('consent-owner@example.test', true);
        $reader = $this->user('consent-reader@example.test', true);
        $manager = $this->user('consent-manager@example.test', true);
        $operator = $this->user('consent-operator@example.test', true);
        $devices = new DeviceService(new PdoDeviceRepository($this->pdo, $this->tables), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), new PdoAccountStore($this->pdo, $this->tables), new DeviceDeletionService(new PdoDeviceRepository($this->pdo, $this->tables)), new \TrackingPlatform\Shared\Config\LimitsConfig(10, 100), $this->clock);
        $deviceRecord = $devices->create($owner, $owner, 'Owner device');
        $sharing = new SharingService(new PdoSharingRepository($this->pdo, $this->tables), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), $this->clock);
        $sharing->grant($owner, $owner, $reader, 'account', null, 'read');
        $sharing->grant($owner, $owner, $manager, 'device', $deviceRecord->id, 'manage');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, \'operator\', ?, ?, NULL)')->execute([$operator, $operator, $this->clock->now()->format('Y-m-d H:i:s.v')]);

        return [$owner, $reader, $manager, $operator, ['id' => $deviceRecord->id, 'public_id' => $deviceRecord->publicId]];
    }

    private function user(string $email, bool $currentConsent): int
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->clock->now();
        $user = $accounts->createPendingUser($email, $this->passwords->hash($email === 'consent-owner@example.test' ? 'owner password 12' : 'other password 12'), 'de', $now);
        $id = $accounts->activateUser($user->id, $now)->id;
        if ($currentConsent) {
            $accounts->addLegalConsent($id, 'terms', 'terms-v1', 'test', $now);
            $accounts->addLegalConsent($id, 'privacy', 'privacy-v1', 'test', $now);
        } else {
            $accounts->addLegalConsent($id, 'terms', 'old-terms', 'test', $now);
            $accounts->addLegalConsent($id, 'privacy', 'old-privacy', 'test', $now);
        }

        return $id;
    }

    /** @return array{token:string,id:int} */
    private function session(int $userId): array
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $service = new SessionService(new PdoSessionStore($this->pdo, $this->tables), $this->clock, new SessionConfig('application_test_session', true, true, 'Lax', 43200, 2592000), new TokenService(), str_repeat('k', 32), userStatus: $accounts, cookiePath: '/tracking/');
        $credentials = $service->create($userId);

        return ['token' => $credentials->token, 'id' => $credentials->session->id];
    }

    private function csrf(string $token): string
    {
        return (new CsrfService())->issue($token);
    }

    private function call(Request $request): Response
    {
        return $this->application->handle($request);
    }

    private function body(Response $response): string
    {
        return is_string($response->body) ? $response->body : '';
    }

    private function expectHttp(int $status, callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected HTTP exception ' . $status . '.');
        } catch (HttpException $exception) {
            self::assertSame($status, $exception->status);
        }
    }

    private function scalar(string $query): int
    {
        $statement = $this->pdo->query($query);
        self::assertNotFalse($statement);

        return (int) $statement->fetchColumn();
    }

    private function deviceName(int $deviceId): string
    {
        $statement = $this->pdo->prepare('SELECT name FROM ' . $this->tables->resolve('devices') . ' WHERE id = ?');
        $statement->execute([$deviceId]);
        $name = $statement->fetchColumn();
        self::assertIsString($name);

        return $name;
    }

    private function installTrigger(string $logicalTable, string $event): void
    {
        $trigger = $this->tables->prefix() . 'error_test_' . bin2hex(random_bytes(4));
        $table = $this->tables->resolve($logicalTable);
        $this->pdo->exec('CREATE TRIGGER `' . $trigger . '` BEFORE ' . $event . ' ON `' . $table . '` FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'synthetic test failure\'');
    }

    /** @param array<string|int, mixed> $value */
    private function renderConfig(array $value, int $indent = 0): string
    {
        $padding = str_repeat('    ', $indent);
        $childPadding = str_repeat('    ', $indent + 1);
        $parts = [];
        foreach ($value as $key => $item) {
            $keyText = is_int($key) ? '' : var_export($key, true) . ' => ';
            $parts[] = $childPadding . $keyText . (is_array($item) ? $this->renderConfig($item, $indent + 1) : var_export($item, true));
        }

        return '[' . ($parts === [] ? '' : "\n" . implode(",\n", $parts) . "\n" . $padding) . ']';
    }

    private function migrate(): void
    {
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $store = new ProtectedFileStore($directory);
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader($store));
        (new MigrationRunner($this->pdo, $catalog, $this->tables, new SchemaMigrationsRepository($this->tables), new SqlScriptParser(), new NullSchemaPreflight()))->apply();
    }
}

final class ApplicationTestMailer implements Mailer
{
    public int $sent = 0;

    public function send(string $recipient, string $subject, string $body, ?string $htmlBody = null): void
    {
        ++$this->sent;
    }
}
