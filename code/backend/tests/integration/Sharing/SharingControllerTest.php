<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Sharing;

use DateTimeImmutable;
use DateTimeZone;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\NativeMailer;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PdoSessionStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Shared\Config\LegalConfig;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Config\MailConfig;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationRunner;
use TrackingPlatform\Shared\Database\NullSchemaPreflight;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SchemaMigrationsRepository;
use TrackingPlatform\Shared\Database\SqlScriptParser;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Http\UrlGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Sharing\PdoSharingRepository;
use TrackingPlatform\Sharing\SharingController;
use TrackingPlatform\Sharing\SharingService;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class SharingControllerTest extends DatabaseTestCase
{
    private FrozenClock $clock;
    private PasswordService $passwords;
    private PdoAccountStore $accounts;
    private SessionConfig $sessionConfig;
    private Router $router;
    private SharingService $sharing;
    private DeviceService $devices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-12-24 12:00:00.000', new DateTimeZone('UTC')));
        $this->passwords = new PasswordService(str_repeat('p', 32), false);
        $this->accounts = new PdoAccountStore($this->pdo, $this->tables);
        $this->sessionConfig = new SessionConfig('sharing_test', false, true, 'Lax', 43200, 2592000);

        $access = new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables));
        $tokens = new TokenService();
        $sessions = new SessionService(new PdoSessionStore($this->pdo, $this->tables), $this->clock, $this->sessionConfig, $tokens, str_repeat('s', 32), userStatus: $this->accounts);
        $accounts = new \TrackingPlatform\Auth\AccountService(
            $this->accounts,
            $this->passwords,
            $sessions,
            $access,
            $this->clock,
            $tokens,
            new NativeMailer(new MailConfig('mail', 'noreply@example.invalid', 'Tracking Platform')),
            new LegalConfig('v1', 'v1'),
            'http://127.0.0.1/TrackingPlatform/',
        );
        $deviceRepository = new PdoDeviceRepository($this->pdo, $this->tables);
        $this->devices = new DeviceService(
            $deviceRepository,
            $access,
            $this->accounts,
            new DeviceDeletionService($deviceRepository),
            new LimitsConfig(10, 100),
            $this->clock,
        );
        $this->sharing = new SharingService(new PdoSharingRepository($this->pdo, $this->tables), $access, $this->clock);
        $controller = new SharingController(
            $this->sharing,
            $this->devices,
            $this->accounts,
            $sessions,
            new CsrfService(),
            $this->sessionConfig,
            dirname(__DIR__, 3) . '/source/templates',
            new UrlGenerator('http://127.0.0.1/TrackingPlatform/'),
        );
        $this->router = new Router();
        $controller->registerRoutes($this->router);
    }

    public function testCurrentSharesShowsAccountGrantsFirstSortedByDeviceNameAndOnlyActive(): void
    {
        $owner = $this->user('shares-owner@example.test');
        $grantee = $this->user('shares-grantee@example.test');
        $zebra = $this->devices->create($owner, $owner, 'Zebra');
        $alpha = $this->devices->create($owner, $owner, 'Alpha');
        $this->sharing->grant($owner, $owner, $grantee, 'account', null, 'read');
        $this->sharing->grant($owner, $owner, $grantee, 'device', $zebra->id, 'manage');
        $revoked = $this->sharing->grant($owner, $owner, $grantee, 'device', $alpha->id, 'read');
        $this->sharing->revokeGrant($owner, $revoked->id);
        $active = $this->sharing->grant($owner, $owner, $grantee, 'device', $alpha->id, 'manage');
        $this->sharing->createAnonymousLink($owner, $zebra->id, 'Family');
        $revokedLink = $this->sharing->createAnonymousLink($owner, $alpha->id, 'Old link');
        $this->sharing->revokeAnonymousLink($owner, $revokedLink['link']->id);

        $response = $this->router->dispatch(new Request('GET', 'de/freigaben', cookies: ['sharing_test' => $this->sessionToken($owner)]));

        self::assertSame(200, $response->status);
        self::assertStringContainsString('Übersicht der Freigaben für dieses Konto.', $response->body);
        self::assertStringContainsString('Aktuelle Freigaben', $response->body);
        self::assertStringNotContainsString('Gerät auswählen', $response->body);
        self::assertStringNotContainsString('id="sharing-device"', $response->body);
        $accountPosition = strpos($response->body, '>Konto<');
        $alphaPosition = strpos($response->body, '>Alpha<');
        $zebraPosition = strpos($response->body, '>Zebra<');
        self::assertNotFalse($accountPosition);
        self::assertNotFalse($alphaPosition);
        self::assertNotFalse($zebraPosition);
        self::assertLessThan($alphaPosition, $accountPosition);
        self::assertLessThan($zebraPosition, $alphaPosition);
        self::assertStringContainsString('Family (shr_', $response->body);
        self::assertStringNotContainsString('Old link', $response->body);
        self::assertStringContainsString('name="grant_id" value="' . $active->id . '"', $response->body);
        self::assertStringNotContainsString('name="grant_id" value="' . $revoked->id . '"', $response->body);
    }

    public function testAddViewShowsScopeDropdownWithAccountFirstAndAllDevices(): void
    {
        $owner = $this->user('shares-add-owner@example.test');
        $this->devices->create($owner, $owner, 'Zebra');
        $this->devices->create($owner, $owner, 'Alpha');

        $response = $this->router->dispatch(new Request('GET', 'de/freigaben', query: ['view' => 'add'], cookies: ['sharing_test' => $this->sessionToken($owner)]));

        self::assertSame(200, $response->status);
        self::assertStringContainsString('Freigabe hinzufügen', $response->body);
        self::assertStringContainsString('Gesamtes Konto', $response->body);
        $accountPosition = strpos($response->body, 'Gesamtes Konto');
        $alphaPosition = strpos($response->body, '>Alpha<');
        self::assertNotFalse($accountPosition);
        self::assertNotFalse($alphaPosition);
        self::assertLessThan($alphaPosition, $accountPosition);
        self::assertStringContainsString('Registrierte Benutzer', $response->body);
        self::assertStringContainsString('Anonyme Links', $response->body);
    }

    public function testAddViewWithoutDevicesShowsAccountOnlyAndNoLinkForm(): void
    {
        $owner = $this->user('shares-no-devices-owner@example.test');

        $response = $this->router->dispatch(new Request('GET', 'de/freigaben', query: ['view' => 'add'], cookies: ['sharing_test' => $this->sessionToken($owner)]));

        self::assertSame(200, $response->status);
        self::assertMatchesRegularExpression('/<select id="scope_kind" name="scope_kind">.*?<option value="account">Gesamtes Konto<\/option>.*?<\/select>/s', $response->body);
        self::assertSame(1, preg_match('/<select id="scope_kind" name="scope_kind">(.*?)<\/select>/s', $response->body, $scopeMatches));
        self::assertSame(1, substr_count($scopeMatches[1] ?? '', '<option'));
        self::assertStringContainsString('Für anonyme Links wird mindestens ein Gerät benötigt.', $response->body);
        self::assertStringNotContainsString('name="name"', $response->body);

        $current = $this->router->dispatch(new Request('GET', 'de/freigaben', cookies: ['sharing_test' => $this->sessionToken($owner)]));
        self::assertSame(200, $current->status);
        self::assertStringContainsString('Keine aktiven Freigaben.', $current->body);
    }

    public function testGrantCreatesDeviceScopeFromFormField(): void
    {
        $owner = $this->user('shares-create-owner@example.test');
        $grantee = $this->user('shares-create-grantee@example.test');
        $first = $this->devices->create($owner, $owner, 'First');
        $second = $this->devices->create($owner, $owner, 'Second');

        $response = $this->dispatchPost('de/freigaben/registriert', $owner, [
            'action' => 'create',
            'grantee_email' => 'shares-create-grantee@example.test',
            'scope_kind' => $second->publicId,
            'permission' => 'manage',
        ]);

        self::assertSame(303, $response->status);
        $grants = $this->sharing->listGrantsForDevice($owner, $second->id);
        self::assertCount(1, $grants);
        self::assertSame('device', $grants[0]->scopeKind);
        self::assertSame($second->id, $grants[0]->deviceId);
        self::assertSame('manage', $grants[0]->permission);
        self::assertSame([], $this->sharing->listGrantsForDevice($owner, $first->id));
    }

    public function testGrantCreatesAccountScope(): void
    {
        $owner = $this->user('shares-account-owner@example.test');
        $grantee = $this->user('shares-account-grantee@example.test');
        $this->devices->create($owner, $owner, 'Tracker');

        $response = $this->dispatchPost('de/freigaben/registriert', $owner, [
            'action' => 'create',
            'grantee_email' => 'shares-account-grantee@example.test',
            'scope_kind' => 'account',
            'permission' => 'read',
        ]);

        self::assertSame(303, $response->status);
        $grants = $this->sharing->listGrantsForDevice($owner, $this->devices->list($owner)[0]->id);
        self::assertCount(1, $grants);
        self::assertSame('account', $grants[0]->scopeKind);
        self::assertNull($grants[0]->deviceId);
    }

    public function testEditChangesOnlyPermission(): void
    {
        $owner = $this->user('shares-edit-owner@example.test');
        $grantee = $this->user('shares-edit-grantee@example.test');
        $device = $this->devices->create($owner, $owner, 'Tracker');
        $grant = $this->sharing->grant($owner, $owner, $grantee, 'device', $device->id, 'read');

        $response = $this->dispatchPost('de/freigaben/registriert', $owner, [
            'action' => 'edit',
            'grant_id' => (string) $grant->id,
            'permission' => 'manage',
        ]);

        self::assertSame(303, $response->status);
        $grants = $this->sharing->listGrantsForDevice($owner, $device->id);
        self::assertCount(1, $grants);
        self::assertSame('manage', $grants[0]->permission);
        self::assertSame('device', $grants[0]->scopeKind);
        self::assertSame($device->id, $grants[0]->deviceId);
    }

    public function testEditIgnoresTamperedScopeKindAndKeepsStoredScope(): void
    {
        $owner = $this->user('shares-tamper-owner@example.test');
        $grantee = $this->user('shares-tamper-grantee@example.test');
        $device = $this->devices->create($owner, $owner, 'Tracker');
        $grant = $this->sharing->grant($owner, $owner, $grantee, 'device', $device->id, 'read');

        $response = $this->dispatchPost('de/freigaben/registriert', $owner, [
            'action' => 'edit',
            'grant_id' => (string) $grant->id,
            'scope_kind' => 'account',
            'permission' => 'manage',
        ]);

        self::assertSame(303, $response->status);
        $grants = $this->sharing->listGrantsForDevice($owner, $device->id);
        self::assertCount(1, $grants);
        self::assertSame('device', $grants[0]->scopeKind);
        self::assertSame($device->id, $grants[0]->deviceId);
        self::assertSame('manage', $grants[0]->permission);
    }

    public function testRevokeGrantByGrantIdOnly(): void
    {
        $owner = $this->user('shares-revoke-owner@example.test');
        $grantee = $this->user('shares-revoke-grantee@example.test');
        $second = $this->devices->create($owner, $owner, 'Second');
        $grant = $this->sharing->grant($owner, $owner, $grantee, 'device', $second->id, 'read');

        $response = $this->dispatchPost('de/freigaben/registriert', $owner, [
            'action' => 'revoke',
            'grant_id' => (string) $grant->id,
        ]);

        self::assertSame(303, $response->status);
        $grants = $this->sharing->listGrantsForDevice($owner, $second->id);
        self::assertCount(1, $grants);
        self::assertNotNull($grants[0]->revokedAt);
    }

    public function testDuplicateActiveGrantIsRejectedAndRecreationAfterRevokeWorks(): void
    {
        $owner = $this->user('shares-duplicate-owner@example.test');
        $grantee = $this->user('shares-duplicate-grantee@example.test');
        $device = $this->devices->create($owner, $owner, 'Tracker');
        $form = [
            'action' => 'create',
            'grantee_email' => 'shares-duplicate-grantee@example.test',
            'scope_kind' => $device->publicId,
        ];

        self::assertSame(303, $this->dispatchPost('de/freigaben/registriert', $owner, $form + ['permission' => 'read'])->status);
        self::assertSame(422, $this->dispatchPost('de/freigaben/registriert', $owner, $form + ['permission' => 'manage'])->status);

        $grants = $this->sharing->listGrantsForDevice($owner, $device->id);
        self::assertCount(1, $grants);
        self::assertSame('read', $grants[0]->permission);
        self::assertNull($grants[0]->revokedAt);

        self::assertSame(303, $this->dispatchPost('de/freigaben/registriert', $owner, [
            'action' => 'revoke',
            'grant_id' => (string) $grants[0]->id,
        ])->status);
        self::assertSame(303, $this->dispatchPost('de/freigaben/registriert', $owner, $form + ['permission' => 'manage'])->status);

        $grants = $this->sharing->listGrantsForDevice($owner, $device->id);
        self::assertCount(2, $grants);
        $active = array_values(array_filter($grants, static fn($grant) => $grant->revokedAt === null));
        self::assertCount(1, $active);
        self::assertSame('manage', $active[0]->permission);
    }

    public function testCreateLinkUsesDeviceFromFormField(): void
    {
        $owner = $this->user('shares-link-owner@example.test');
        $device = $this->devices->create($owner, $owner, 'Tracker');

        $response = $this->dispatchPost('de/freigaben/anonym', $owner, [
            'device' => $device->publicId,
            'name' => 'Family',
        ]);

        self::assertSame(200, $response->status);
        self::assertStringContainsString('Freigabelink erstellt', $response->body);
        $links = $this->sharing->listAnonymousLinks($owner, $device->id);
        self::assertCount(1, $links);
        self::assertSame('Family', $links[0]->name);
    }

    public function testCurrentViewShowsAndControlsAccountGrantWithoutDevices(): void
    {
        $owner = $this->user('shares-account-only-owner@example.test');
        $grantee = $this->user('shares-account-only-grantee@example.test');
        $grant = $this->sharing->grant($owner, $owner, $grantee, 'account', null, 'read');

        $response = $this->router->dispatch(new Request('GET', 'de/freigaben', cookies: ['sharing_test' => $this->sessionToken($owner)]));

        self::assertSame(200, $response->status);
        self::assertStringNotContainsString('Keine aktiven Freigaben.', $response->body);
        self::assertStringContainsString('>Konto<', $response->body);
        self::assertStringContainsString('shares-account-only-grantee@example.test', $response->body);
        self::assertStringContainsString('name="grant_id" value="' . $grant->id . '"', $response->body);
        self::assertStringContainsString('name="action" value="edit"', $response->body);
        self::assertStringContainsString('name="action" value="revoke"', $response->body);
    }

    public function testLegacyDeviceRouteIsGone(): void
    {
        $owner = $this->user('shares-legacy-owner@example.test');
        $device = $this->devices->create($owner, $owner, 'Tracker');

        try {
            $this->router->dispatch(new Request('GET', 'de/geraete/' . $device->publicId . '/freigaben', cookies: ['sharing_test' => $this->sessionToken($owner)]));
            self::fail('Expected HttpException for removed legacy route.');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->status);
        }
    }

    private function dispatchPost(string $route, int $userId, array $form): \TrackingPlatform\Shared\Http\Response
    {
        $token = $this->sessionToken($userId);
        return $this->router->dispatch(new Request(
            'POST',
            $route,
            form: array_merge(['csrf_token' => (new CsrfService())->issue($token)], $form),
            cookies: ['sharing_test' => $token],
        ));
    }

    private function user(string $email): int
    {
        $now = $this->clock->now();
        $user = $this->accounts->createPendingUser($email, $this->passwords->hash('owner password 12'), 'de', $now);
        return $this->accounts->activateUser($user->id, $now)->id;
    }

    private function sessionToken(int $userId): string
    {
        $sessions = new SessionService(new PdoSessionStore($this->pdo, $this->tables), $this->clock, $this->sessionConfig, new TokenService(), str_repeat('s', 32), userStatus: $this->accounts);
        return $sessions->create($userId)->token;
    }

    private function migrate(): void
    {
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $store = new ProtectedFileStore($directory);
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader($store));
        (new MigrationRunner($this->pdo, $catalog, $this->tables, new SchemaMigrationsRepository($this->tables), new SqlScriptParser(), new NullSchemaPreflight()))->apply();
    }
}
