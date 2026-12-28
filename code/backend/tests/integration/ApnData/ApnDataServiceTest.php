<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\ApnData;

use DateTimeImmutable;
use TrackingPlatform\ApnData\ApnDataDescriptor;
use TrackingPlatform\ApnData\ApnDataException;
use TrackingPlatform\ApnData\ApnDataService;
use TrackingPlatform\ApnData\PdoApnDataRepository;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Commands\CommandException;
use TrackingPlatform\Commands\CommandService;
use TrackingPlatform\Commands\CommandTimeoutPolicy;
use TrackingPlatform\Commands\PdoCommandRepository;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Http\UrlGenerator;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class ApnDataServiceTest extends DatabaseTestCase
{
    private FrozenClock $clock;
    private PdoAccountStore $accounts;
    private PdoApnDataRepository $repository;
    private CommandService $commands;
    private DeviceService $devices;
    private ApnDataService $service;
    private string $directory;
    private int $operator;
    private int $owner;
    private int $device;

    protected function setUp(): void
    {
        parent::setUp();
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-10-23T12:00:00.000Z'));
        $this->accounts = new PdoAccountStore($this->pdo, $this->tables);
        $passwords = new PasswordService(str_repeat('p', 32), false);
        $access = new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables));
        $deviceRepository = new PdoDeviceRepository($this->pdo, $this->tables);
        $this->devices = new DeviceService($deviceRepository, $access, $this->accounts, new DeviceDeletionService($deviceRepository), new LimitsConfig(10, 100), $this->clock);
        $this->repository = new PdoApnDataRepository($this->pdo, $this->tables);
        $this->commands = new CommandService(new PdoCommandRepository($this->pdo, $this->tables), $this->clock);
        $this->directory = sys_get_temp_dir() . '/tracking-apn-data-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
        $this->service = new ApnDataService($this->repository, $this->commands, $access, new ProtectedFileStore($this->directory), $this->clock, new UrlGenerator('https://example.test/tracker'));
        $this->operator = $this->user('operator');
        $this->owner = $this->user('owner');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at) VALUES (?, ?, ?, ?)')->execute([$this->operator, 'operator', $this->operator, $this->clock->now()->format('Y-m-d H:i:s.v')]);
        $this->device = $this->devices->create($this->owner, $this->owner, 'APN tracker')->id;
        $this->report($this->descriptor());
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            foreach (glob($this->directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    public function testRemovalIsConfirmedByTheEmbeddedDescriptorAndAllowsRetryOfTheReply(): void
    {
        $installed = $this->descriptor(str_repeat('a', 64));
        $this->report($installed);
        $remove = $this->service->remove($this->owner, $this->device);
        self::assertSame(['id' => $remove->id, 'type' => 'apn_data_remove'], $this->commands->forPoll($this->device, false));
        self::assertSame('package', $this->repository->descriptor($this->device)?->source);
        $this->commands->receiveResult($this->device, $remove->id, true, null, $installed);
        self::assertSame('invalid_apn_data_result', $this->service->snapshot($this->owner, $this->device)['removal']['error']);
        self::assertSame('package', $this->repository->descriptor($this->device)?->source);
        $remove = $this->service->remove($this->owner, $this->device);
        $embedded = $this->descriptor();
        self::assertSame('stored', $this->commands->receiveResult($this->device, $remove->id, true, null, $embedded));
        self::assertSame('duplicate', $this->commands->receiveResult($this->device, $remove->id, true, null, $embedded));
        self::assertSame('embedded', $this->repository->descriptor($this->device)?->source);
        self::assertSame('successful', $this->service->snapshot($this->owner, $this->device)['removal']['status']);
    }

    public function testPublishAssignDeliverDownloadCompleteAndDuplicatePreserveExactPackage(): void
    {
        $bytes = $this->package();
        $release = $this->service->upload($this->operator, 'seed.gtap', $bytes, 'Release 👋');
        self::assertSame('draft', $release->status);
        self::assertStringStartsWith('apr_', $release->publicId);
        self::assertSame([], $this->service->snapshot($this->owner, $this->device)['releases']);
        $this->service->changeStatus($this->operator, $release->publicId, 'published');
        self::assertCount(1, $this->service->snapshot($this->owner, $this->device)['releases']);
        $command = $this->service->assign($this->owner, $this->device, $release->publicId, 'any_network');
        self::assertSame('apn_data_update', $command->type);
        self::assertSame(hash('sha256', $bytes), $command->payload['sha256']);
        self::assertSame('any_network', $command->payload['update_policy']);
        self::assertSame($command->id, (new PdoCommandRepository($this->pdo, $this->tables))->transaction(fn() => $this->commands->forIngest($this->device, false))['id']);
        $assignment = $this->repository->assignment($this->device, $command->id, true);
        self::assertNotNull($assignment);
        self::assertStringStartsWith('apa_', $assignment->publicId);
        self::assertSame('delivered', $assignment->status);
        self::assertSame($bytes, $this->service->download($this->device, $assignment->publicId));
        self::assertSame('downloading', $this->repository->assignment($this->device, $command->id, true)->status);
        $result = $this->descriptor(hash('sha256', $bytes));
        self::assertSame('stored', $this->service->receiveResult($this->device, $command->id, true, null, $result));
        $finished = $this->repository->assignment($this->device, $command->id, true);
        self::assertSame('successful', $finished->status);
        self::assertSame(hash('sha256', $bytes), $this->repository->descriptor($this->device)->packageSha256);
        $this->clock->advance('PT3S');
        self::assertSame($bytes, $this->service->download($this->device, $assignment->publicId));
        $again = $this->repository->assignment($this->device, $command->id, true);
        self::assertEquals($finished, $again);
        self::assertSame('duplicate', $this->service->receiveResult($this->device, $command->id, true, null, array_reverse($result, true)));
        $this->expectException(CommandException::class);
        $this->expectExceptionMessage('result_conflict');
        $this->service->receiveResult($this->device, $command->id, false, 'different', []);
    }

    public function testDuplicateAndInvalidUploadsPreserveExistingProtectedFile(): void
    {
        $bytes = $this->package();
        $release = $this->service->upload($this->operator, 'first.gtap', $bytes);
        foreach ([['again.gtap', $bytes, 'apn_duplicate'], ['bad.gtap', 'bad', 'apn_package_transport']] as [$name, $data, $reason]) {
            try {
                $this->service->upload($this->operator, $name, $data);
                self::fail('Invalid or duplicate upload accepted');
            } catch (ApnDataException $error) {
                self::assertSame($reason, $error->reason);
            }
        }
        self::assertSame($bytes, (new ProtectedFileStore($this->directory))->read($release->storageKey));
        self::assertCount(1, glob($this->directory . '/*'));
    }

    public function testActorPermissionsCompatibilityAndSingleCommandAreEnforced(): void
    {
        try {
            $this->service->upload($this->owner, 'bad.gtap', 'bad');
            self::fail('Owner uploaded an operator package');
        } catch (ApnDataException $error) {
            self::assertSame('forbidden', $error->reason);
        }
        $release = $this->service->upload($this->operator, 'seed.gtap', $this->package());
        $this->service->changeStatus($this->operator, $release->publicId, 'published');
        try {
            $this->service->assign($this->operator, $this->device, $release->publicId, 'wifi_only');
            self::fail('Unshared operator managed foreign device');
        } catch (ApnDataException $error) {
            self::assertSame('forbidden', $error->reason);
        }
        $other = $this->service->upload($this->operator, 'other.gtap', $this->package(str_repeat('e', 64)));
        $this->service->changeStatus($this->operator, $other->publicId, 'published');
        self::assertCount(2, $this->service->catalog($this->operator));
        self::assertCount(1, $this->service->snapshot($this->owner, $this->device)['releases']);
        try {
            $this->service->assign($this->owner, $this->device, $other->publicId, 'wifi_only');
            self::fail('Incompatible package assigned');
        } catch (ApnDataException $error) {
            self::assertSame('apn_package_incompatible', $error->reason);
        }
        $this->service->assign($this->owner, $this->device, $release->publicId, 'wifi_only');
        $this->expectException(CommandException::class);
        $this->expectExceptionMessage('command_open');
        $this->service->assign($this->owner, $this->device, $release->publicId, 'wifi_only');
    }

    public function testMalformedAndMissingHardwareDescriptorsPreserveThenClearState(): void
    {
        $before = $this->repository->descriptor($this->device);
        $malformed = $this->descriptor();
        $malformed['package_sha256'] = 'not-null-for-embedded';
        $command = $this->report($malformed);
        self::assertEquals($before, $this->repository->descriptor($this->device));
        $query = $this->pdo->prepare('SELECT result_validation_status, result_validation_errors, result_payload FROM ' . $this->tables->resolve('device_commands') . ' WHERE public_id = ?');
        $query->execute([$command]);
        $row = $query->fetch(\PDO::FETCH_ASSOC);
        self::assertSame('invalid', $row['result_validation_status']);
        self::assertStringContainsString('invalid_hardware_result', $row['result_validation_errors']);
        self::assertStringContainsString('not-null-for-embedded', $row['result_payload']);
        $this->report(null);
        self::assertNull($this->repository->descriptor($this->device));
        self::assertSame([], $this->service->snapshot($this->owner, $this->device)['releases']);
        $this->report($this->descriptor());
        $this->report(null, false);
        self::assertNull($this->repository->descriptor($this->device));
    }

    public function testIncorrectWholePackageHashNeverConfirmsCarrierOnlyUpdate(): void
    {
        $release = $this->service->upload($this->operator, 'carrier.gtap', $this->package(carrier: 2));
        $this->service->changeStatus($this->operator, $release->publicId, 'published');
        $command = $this->service->assign($this->owner, $this->device, $release->publicId, 'wifi_only');
        $old = $this->repository->descriptor($this->device);
        $result = $this->descriptor(str_repeat('0', 64));
        $result['carrier_version'] = 2;
        self::assertSame('stored', $this->service->receiveResult($this->device, $command->id, true, null, $result));
        self::assertEquals($old, $this->repository->descriptor($this->device));
        $assignment = $this->repository->assignment($this->device, $command->id, true);
        self::assertSame('failed', $assignment->status);
        self::assertSame('invalid_result', $assignment->failureCode);
    }

    public function testWithdrawalCorruptionForeignDeviceAndRetryStates(): void
    {
        $release = $this->service->upload($this->operator, 'seed.gtap', $this->package());
        $this->service->changeStatus($this->operator, $release->publicId, 'published');
        $command = $this->service->assign($this->owner, $this->device, $release->publicId, 'wifi_only');
        $assignment = $this->repository->assignment($this->device, $command->id, true);
        $this->service->changeStatus($this->operator, $release->publicId, 'withdrawn');
        try {
            $this->service->download($this->device, $assignment->publicId);
            self::fail('Unstarted withdrawn download allowed');
        } catch (ApnDataException $error) {
            self::assertSame('apn_download_unavailable', $error->reason);
        }
        $this->service->changeStatus($this->operator, $release->publicId, 'published');
        (new ProtectedFileStore($this->directory))->write($release->storageKey, 'damaged');
        try {
            $this->service->download($this->device, $assignment->publicId);
            self::fail('Damaged download allowed');
        } catch (ApnDataException $error) {
            self::assertSame('apn_download_failed', $error->reason);
        }
        self::assertNull($this->repository->assignment($this->device, $command->id, true)->downloadStartedAt);
        (new ProtectedFileStore($this->directory))->write($release->storageKey, $this->package());
        self::assertSame($this->package(), $this->service->download($this->device, $assignment->publicId));
        $this->service->changeStatus($this->operator, $release->publicId, 'withdrawn');
        self::assertSame($this->package(), $this->service->download($this->device, $assignment->publicId));
        $foreign = $this->devices->create($this->owner, $this->owner, 'Other tracker')->id;
        $this->expectException(ApnDataException::class);
        $this->expectExceptionMessage('apn_download_unavailable');
        $this->service->download($foreign, $assignment->publicId);
    }

    public function testTimeoutUsesFirmwareConfigurationAndClosesAssignment(): void
    {
        $policy = new CommandTimeoutPolicy(['firmware_update' => 7]);
        self::assertSame(7, $policy->secondsFor('apn_data_update'));
        $commands = new CommandService(new PdoCommandRepository($this->pdo, $this->tables, timeouts: $policy), $this->clock);
        $release = $this->service->upload($this->operator, 'seed.gtap', $this->package());
        $this->service->changeStatus($this->operator, $release->publicId, 'published');
        $command = $this->service->assign($this->owner, $this->device, $release->publicId, 'wifi_only');
        $this->repository->transaction(fn() => $commands->forIngest($this->device, false));
        $this->clock->advance('PT8S');
        $this->repository->transaction(fn() => $commands->forIngest($this->device, false));
        $assignment = $this->repository->assignment($this->device, $command->id, true);
        self::assertSame('failed', $assignment->status);
        self::assertSame('command_timeout', $assignment->failureCode);
    }

    public function testDeletingDeviceRemovesApnStateAndAssignmentsButKeepsCatalog(): void
    {
        $release = $this->service->upload($this->operator, 'seed.gtap', $this->package());
        $this->service->changeStatus($this->operator, $release->publicId, 'published');
        $this->service->assign($this->owner, $this->device, $release->publicId, 'wifi_only');
        $this->repository->transaction(fn() => (new PdoDeviceRepository($this->pdo, $this->tables))->deleteAggregate($this->device));
        self::assertNull($this->repository->descriptor($this->device));
        self::assertSame([], $this->repository->assignments($this->device));
        self::assertNotNull($this->repository->release($release->publicId));
    }

    public function testDeletingFormerOperatorDetachesCatalogActorsWithoutDeletingDevice(): void
    {
        $release = $this->service->upload($this->operator, 'seed.gtap', $this->package());
        $this->service->changeStatus($this->operator, $release->publicId, 'published');
        $this->repository->transaction(fn() => $this->accounts->deleteUserAggregate($this->operator));
        $query = $this->pdo->query('SELECT created_by_user_id, published_by_user_id FROM ' . $this->tables->resolve('apn_data_releases'));
        self::assertSame(['created_by_user_id' => null, 'published_by_user_id' => null], $query->fetch(\PDO::FETCH_ASSOC));
        self::assertNotNull($this->repository->descriptor($this->device));
        $this->repository->transaction(fn() => $this->accounts->deleteUserAggregate($this->owner));
        self::assertNull($this->repository->descriptor($this->device));
        self::assertNotNull($this->repository->release($release->publicId));
    }

    public function testDownloadHttpAuthenticationHeadAndSuccessfulResultDispatch(): void
    {
        [$router, $sessions] = $this->httpRouter();
        $token = (new \TrackingPlatform\Shared\Security\TokenService())->generate('dvt_');
        $this->devices->importToken($this->owner, $this->device, $token);
        $bytes = $this->package();
        $release = $this->service->upload($this->operator, 'http.gtap', $bytes);
        $this->service->changeStatus($this->operator, $release->publicId, 'published');
        $command = $this->service->assign($this->owner, $this->device, $release->publicId, 'wifi_only');
        $assignment = $this->repository->assignment($this->device, $command->id, true);
        $route = 'api/v1/apn-data/' . $assignment->publicId . '/download';
        foreach ([['GET', [], 401], ['HEAD', ['authorization' => 'Bearer ' . $token], 405]] as [$method, $headers, $status]) {
            try {
                $router->dispatch(new \TrackingPlatform\Shared\Http\Request($method, $route, $headers));
                self::fail('Missing authorization or HEAD accepted');
            } catch (\TrackingPlatform\Shared\Http\HttpException $error) {
                self::assertSame($status, $error->status);
                self::assertSame($status === 401 ? '60' : 'GET', $error->headers[$status === 401 ? 'Retry-After' : 'Allow']);
            }
        }
        self::assertNull($this->repository->assignment($this->device, $command->id, true)->downloadStartedAt);
        $response = $router->dispatch(new \TrackingPlatform\Shared\Http\Request('GET', $route, ['authorization' => 'bEaReR ' . $token]));
        self::assertSame(200, $response->status);
        self::assertSame($bytes, $response->body);
        self::assertSame((string) strlen($bytes), $response->headers['Content-Length']);
        $body = json_encode(['success' => true, 'result' => $this->descriptor(hash('sha256', $bytes))], JSON_THROW_ON_ERROR);
        $resultRoute = 'api/v1/commands/' . $command->id . '/result';
        $response = $router->dispatch(new \TrackingPlatform\Shared\Http\Request('POST', $resultRoute, ['authorization' => 'Bearer ' . $token, 'content-type' => 'application/json'], rawBody: $body));
        self::assertSame(200, $response->status);
        self::assertSame('successful', $this->repository->assignment($this->device, $command->id, true)->status);
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('users') . ' SET status = ?, suspended_at = ? WHERE id = ?')->execute(['suspended', $this->clock->now()->format('Y-m-d H:i:s.v'), $this->owner]);
        try {
            $router->dispatch(new \TrackingPlatform\Shared\Http\Request('GET', $route, ['authorization' => 'Bearer ' . $token]));
            self::fail('Suspended account downloaded package');
        } catch (\TrackingPlatform\Shared\Http\HttpException $error) {
            self::assertSame(403, $error->status);
            self::assertSame('account_suspended', $error->error);
            self::assertSame('900', $error->headers['Retry-After']);
        }
    }

    public function testGermanEnglishPagesAndCsrfGuardForCatalogAndAssignment(): void
    {
        [$router, $sessions] = $this->httpRouter();
        $operator = $sessions->create($this->operator);
        $owner = $sessions->create($this->owner);
        $device = (new PdoDeviceRepository($this->pdo, $this->tables))->findById($this->device);
        $csrf = new \TrackingPlatform\Auth\CsrfService();
        $release = $this->service->upload($this->operator, 'browser.gtap', $this->package());
        $this->service->changeStatus($this->operator, $release->publicId, 'published');
        foreach (['de' => ['geraete', 'Datenupdate zuweisen'], 'en' => ['devices', 'Assign data update']] as $locale => [$deviceBase, $title]) {
            $base = $locale . '/apn-data';
            $anonymous = $router->dispatch(new \TrackingPlatform\Shared\Http\Request('GET', $base));
            self::assertSame(303, $anonymous->status);
            $page = $router->dispatch(new \TrackingPlatform\Shared\Http\Request('GET', $base, cookies: ['tracking_session' => $operator->token]));
            self::assertSame(200, $page->status);
            self::assertStringContainsString('browser.gtap', $page->body);
            self::assertStringContainsString($locale === 'de' ? 'APN-Datenpakete' : 'APN data packages', $page->body);
            self::assertStringContainsString('route=' . rawurlencode($locale . '/apn-data'), $page->body);
            self::assertStringNotContainsString('apn_data.', $page->body);
            $foreign = $router->dispatch(new \TrackingPlatform\Shared\Http\Request('GET', $base, cookies: ['tracking_session' => $owner->token]));
            self::assertSame(403, $foreign->status);
            $deviceRoute = $locale . '/' . $deviceBase . '/' . $device->publicId . '/apn-data';
            $page = $router->dispatch(new \TrackingPlatform\Shared\Http\Request('GET', $deviceRoute, cookies: ['tracking_session' => $owner->token]));
            self::assertSame(200, $page->status);
            self::assertStringContainsString($title, $page->body);
            self::assertStringContainsString('value="wifi_only"', $page->body);
            try {
                $router->dispatch(new \TrackingPlatform\Shared\Http\Request('POST', $deviceRoute, form: ['release_public_id' => $release->publicId, 'update_policy' => 'wifi_only'], cookies: ['tracking_session' => $owner->token]));
                self::fail('Assignment without CSRF accepted');
            } catch (\TrackingPlatform\Shared\Http\HttpException $error) {
                self::assertSame(403, $error->status);
                self::assertSame('csrf', $error->error);
            }
            // Route-specific closure captures must retain upload vs status.
            $status = $router->dispatch(new \TrackingPlatform\Shared\Http\Request('POST', $base . '/status', form: ['csrf_token' => $csrf->issue($operator->token), 'release_public_id' => $release->publicId, 'status' => 'withdrawn'], cookies: ['tracking_session' => $operator->token]));
            self::assertSame(303, $status->status);
            $upload = $router->dispatch(new \TrackingPlatform\Shared\Http\Request('POST', $base . '/upload', form: ['csrf_token' => $csrf->issue($operator->token)], cookies: ['tracking_session' => $operator->token]));
            self::assertSame(422, $upload->status);
            self::assertStringContainsString($locale === 'de' ? 'Die APN-Datei konnte nicht gelesen werden.' : 'The APN file could not be read.', $upload->body);
            $this->service->changeStatus($this->operator, $release->publicId, 'published');
        }
    }

    /** @return array{\TrackingPlatform\Shared\Http\Router, \TrackingPlatform\Auth\SessionService} */
    private function httpRouter(): array
    {
        $access = new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables));
        $tokens = new \TrackingPlatform\Shared\Security\TokenService();
        $sessionConfig = new \TrackingPlatform\Shared\Config\SessionConfig('tracking_session', true, true, 'Lax', 43200, 2592000);
        $sessions = new \TrackingPlatform\Auth\SessionService(new \TrackingPlatform\Auth\PdoSessionStore($this->pdo, $this->tables), $this->clock, $sessionConfig, $tokens, str_repeat('k', 32), userStatus: $this->accounts);
        $positions = new \TrackingPlatform\Positions\PdoPositionRepository($this->pdo, $this->tables);
        $router = new \TrackingPlatform\Shared\Http\Router();
        (new \TrackingPlatform\ApnData\ApnDataController($this->service, $this->devices, $access, $positions, $sessions, new \TrackingPlatform\Auth\CsrfService(), $sessionConfig, dirname(__DIR__, 3) . '/source/templates', $tokens))->registerRoutes($router);
        $firmware = new \TrackingPlatform\Firmware\FirmwareService(new \TrackingPlatform\Firmware\PdoFirmwareRepository($this->pdo, $this->tables), $this->commands, $access, new ProtectedFileStore($this->directory), $this->clock, new UrlGenerator('https://example.test/tracker'));
        (new \TrackingPlatform\Commands\CommandController(
            $this->commands,
            $firmware,
            $positions,
            new PdoDeviceRepository($this->pdo, $this->tables),
            $tokens,
            apnData: $this->service,
        ))->registerRoutes($router);
        return [$router, $sessions];
    }

    public function testReadGrantCannotAssignAndDeletedManagerActorDoesNotBlockDeviceHistory(): void
    {
        $manager = $this->user('manager');
        $grant = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_access_grants') . ' (owner_user_id, grantee_user_id, scope_kind, device_id, permission, created_at) VALUES (?, ?, ?, NULL, ?, ?)');
        $grant->execute([$this->owner, $manager, 'account', 'read', $this->clock->now()->format('Y-m-d H:i:s.v')]);
        $release = $this->service->upload($this->operator, 'shared.gtap', $this->package());
        $this->service->changeStatus($this->operator, $release->publicId, 'published');
        $read = $this->service->snapshot($manager, $this->device);
        self::assertNotNull($read['state']);
        self::assertFalse($read['manage']);
        self::assertSame([], $read['releases']);
        try {
            $this->service->assign($manager, $this->device, $release->publicId, 'wifi_only');
            self::fail('Read grant assigned an update');
        } catch (ApnDataException $error) {
            self::assertSame('forbidden', $error->reason);
        }
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('device_access_grants') . ' SET permission = ? WHERE grantee_user_id = ?')->execute(['manage', $manager]);
        $command = $this->service->assign($manager, $this->device, $release->publicId, 'wifi_only');
        $this->repository->transaction(fn() => $this->accounts->deleteUserAggregate($manager));
        self::assertNotNull($this->repository->assignment($this->device, $command->id, true));
        $actor = $this->pdo->query('SELECT initiated_by_user_id FROM ' . $this->tables->resolve('apn_data_assignments'))->fetchColumn();
        self::assertNull($actor);
        self::assertNotNull($this->repository->descriptor($this->device));
    }

    public function testPhpDiscardedMultipartBodyReportsUploadFailureWithoutMutation(): void
    {
        [$router, $sessions] = $this->httpRouter();
        $session = $sessions->create($this->operator);
        foreach (['de', 'en'] as $locale) {
            $response = $router->dispatch(new \TrackingPlatform\Shared\Http\Request('POST', $locale . '/apn-data/upload', ['content-type' => 'multipart/form-data; boundary=synthetic', 'content-length' => '8388609'], cookies: ['tracking_session' => $session->token]));
            self::assertSame(422, $response->status);
            self::assertStringContainsString($locale === 'de' ? 'Uploadgrenzen des Servers' : 'server upload limits', $response->body);
        }
        self::assertSame([], $this->service->catalog($this->operator));
    }

    public function testRealMultipartUploadStoresOnlyCompleteFileAndProtectsServerBytes(): void
    {
        $backend = dirname(__DIR__, 3);
        $driver = $this->directory . '/http-router.php';
        $bootstrap = <<<'PHP'
<?php
if (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== '/index.php') { return false; }
require __BACKEND__ . '/source/vendor/autoload.php';
use TrackingPlatform\Auth\{AccessPolicy,PdoAccessRepository,PdoAccountStore,PasswordService,SessionService,PdoSessionStore,CsrfService};
use TrackingPlatform\ApnData\{ApnDataService,PdoApnDataRepository,ApnDataController};
use TrackingPlatform\Commands\{CommandService,PdoCommandRepository};
use TrackingPlatform\Devices\{DeviceService,PdoDeviceRepository,DeviceDeletionService};
use TrackingPlatform\Positions\PdoPositionRepository;
use TrackingPlatform\Shared\Database\{PdoConnectionFactory,TableNameResolver};
use TrackingPlatform\Shared\Config\{LimitsConfig,SessionConfig};
use TrackingPlatform\Shared\Http\{Router,Request,Response,HttpException,UrlGenerator};
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\Time\SystemClock;
$config = require __BACKEND__ . '/tests/fixtures/config/database.php';
$pdo = (new PdoConnectionFactory())->connect($config['dsn'],$config['user'],$config['password']);
unset($config);
$tables = new TableNameResolver(__PREFIX__);
$clock = new SystemClock();
$access = new AccessPolicy(new PdoAccessRepository($pdo,$tables));
$accounts = new PdoAccountStore($pdo,$tables);
$commands = new CommandService(new PdoCommandRepository($pdo,$tables),$clock);
$devicesRepository = new PdoDeviceRepository($pdo,$tables);
$devices = new DeviceService($devicesRepository,$access,$accounts,new DeviceDeletionService($devicesRepository),new LimitsConfig(10,100),$clock);
$sessionConfig = new SessionConfig('tracking_session',false,true,'Lax',43200,2592000);
$sessions = new SessionService(new PdoSessionStore($pdo,$tables),$clock,$sessionConfig,new \TrackingPlatform\Shared\Security\TokenService(),str_repeat('k',32),userStatus:$accounts);
$service = new ApnDataService(new PdoApnDataRepository($pdo,$tables),$commands,$access,new ProtectedFileStore(__STORAGE__),$clock,new UrlGenerator('https://example.test/tracker'));
$router = new Router();
(new ApnDataController($service,$devices,$access,new PdoPositionRepository($pdo,$tables),$sessions,new CsrfService(),$sessionConfig,__BACKEND__ . '/source/templates'))->registerRoutes($router);
$request = Request::fromGlobals();
try { $response = $router->dispatch($request); }
catch (HttpException $error) { $response = Response::json(['success'=>false,'error'=>$error->error],$error->status); }
$response->send($request->method === 'HEAD');
PHP;
        // The bootstrap contains only paths/prefixes; credentials stay in the existing private fixture.
        $bootstrap = str_replace(['__BACKEND__', '__PREFIX__', '__STORAGE__'], [var_export($backend, true), var_export($this->tables->prefix(), true), var_export($this->directory, true)], $bootstrap);
        file_put_contents($driver, $bootstrap);
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($address);
        $server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', $address, '-t', $this->directory, $driver], [0 => ['pipe', 'r'], 1 => ['file', $this->directory . '/http.log', 'a'], 2 => ['file', $this->directory . '/http.log', 'a']], $pipes);
        self::assertIsResource($server);
        fclose($pipes[0]);
        try {
            $ready = false;
            for ($attempt = 0; $attempt < 100; ++$attempt) {
                $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
                if (is_resource($connection)) {
                    fclose($connection);
                    $ready = true;
                    break;
                }
                usleep(20000);
            }
            self::assertTrue($ready);
            $clock = new \TrackingPlatform\Shared\Time\SystemClock();
            $sessions = new \TrackingPlatform\Auth\SessionService(new \TrackingPlatform\Auth\PdoSessionStore($this->pdo, $this->tables), $clock, new \TrackingPlatform\Shared\Config\SessionConfig('tracking_session', false, true, 'Lax', 43200, 2592000), new \TrackingPlatform\Shared\Security\TokenService(), str_repeat('k', 32), userStatus: $this->accounts);
            $session = $sessions->create($this->operator);
            $csrf = (new \TrackingPlatform\Auth\CsrfService())->issue($session->token);
            $boundary = 'tracking' . bin2hex(random_bytes(12));
            $body = '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"csrf_token\"\r\n\r\n" . $csrf
                . "\r\n--" . $boundary . "\r\nContent-Disposition: form-data; name=\"package\"; filename=\"network.gtap\"\r\nContent-Type: application/octet-stream\r\n\r\n" . $this->package();
            foreach ([false, true] as $complete) {
                $requestBody = $body . ($complete ? "\r\n--" . $boundary . "--\r\n" : '');
                $context = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Cookie: tracking_session=' . $session->token . "\r\nContent-Type: multipart/form-data; boundary=" . $boundary, 'content' => $requestBody, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30]]);
                $response = file_get_contents('http://' . $address . '/index.php?route=de/apn-data/upload', false, $context);
                $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
                self::assertIsString($response);
                self::assertIsArray($headers);
                self::assertStringContainsString($complete ? '303' : '422', $headers[0]);
                self::assertCount($complete ? 1 : 0, $this->service->catalog($this->operator));
                if (!$complete) {
                    self::assertStringContainsString('Die APN-Datei konnte nicht gelesen werden.', $response);
                }
            }
            $release = $this->service->catalog($this->operator)[0];
            self::assertSame($this->package(), (new ProtectedFileStore($this->directory))->read($release->storageKey));
            $context = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30]]);
            self::assertSame('', file_get_contents('http://' . $address . '/' . $release->storageKey, false, $context));
            $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
            self::assertStringContainsString('404', $headers[0]);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    public function testUnicodeReleaseNotesUseCharacterRatherThanUtf16OrByteLimits(): void
    {
        $notes = str_repeat('😀', 65535);
        $release = $this->service->upload($this->operator, 'unicode.gtap', $this->package(), $notes);
        self::assertSame($notes, $this->repository->release($release->publicId)->notes);
        try {
            $this->service->upload($this->operator, 'too-long.gtap', $this->package(), $notes . '😀');
            self::fail('Oversized release notes accepted');
        } catch (ApnDataException $error) {
            self::assertSame('apn_notes', $error->reason);
        }
        $view = new \TrackingPlatform\Shared\View\View(dirname(__DIR__, 3) . '/source/templates');
        $html = $view->render('apn-data/catalog', ['csrf' => 'synthetic', 'base' => 'de/apn-data', 'releases' => []]);
        self::assertStringNotContainsString('maxlength=', $html);
    }

    private function user(string $name): int
    {
        $user = $this->accounts->createPendingUser($name . '@example.test', 'synthetic unused hash', 'de', $this->clock->now());
        return $this->accounts->activateUser($user->id, $this->clock->now())->id;
    }

    /** @param array<string, mixed>|null $descriptor */
    private function report(?array $descriptor, bool $present = true): string
    {
        $command = $this->commands->createManual($this->device, $this->owner, 'report_hardware', []);
        $this->commands->receiveResult($this->device, $command->id, true, null, ['board' => 'h707', ...($present ? ['apn_data' => $descriptor] : [])]);
        return $command->id;
    }

    /** @return array<string, mixed> */
    private function descriptor(?string $package = null): array
    {
        $parsed = (new \TrackingPlatform\ApnData\GtapParser())->parse($this->package());
        return ['logic_sha256' => $parsed->logicSha256, 'provider_schema' => $parsed->providerSchema, 'source' => $package === null ? 'embedded' : 'package', 'package_sha256' => $package, 'dataset_sha256' => $parsed->datasetSha256, 'apn_version' => $parsed->apnVersion, 'carrier_version' => $parsed->carrierVersion];
    }

    private function package(string $logic = '', int $carrier = 1): string
    {
        $xml = str_repeat('a', 64);
        $config = str_repeat('b', 64);
        $carrierHash = str_repeat('c', 64);
        $schema = 4784128;
        $fingerprint = json_encode(['external_xml_sha256' => $xml, 'provider_config_sha256' => $config, 'rows' => [], 'schema' => $schema], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $sources = [];
        foreach (['data/apns-full-conf.xml' => $xml, 'data/provider-config.xml' => $config, 'data/carrier_list.textpb' => $carrierHash] as $path => $hash) {
            $sources[] = ['local_path' => $path, 'source_url' => 'http://source.lan/' . $path, 'revision' => str_repeat('a', 40), 'bytes' => 0, 'sha256' => $hash];
        }
        $payload = pack('V', 0);
        $manifest = ['format_version' => 1, 'data_format' => 'aosp-provider-v1', 'license' => 'Apache-2.0', 'logic_sha256' => $logic === '' ? str_repeat('d', 64) : $logic, 'provider_schema' => $schema, 'carrier_version' => $carrier, 'apn_version' => 8, 'apn_xml_sha256' => $xml, 'provider_config_sha256' => $config, 'carrier_sha256' => $carrierHash, 'apn_dataset_sha256' => hash('sha256', $fingerprint), 'payload_sha256' => hash('sha256', $payload), 'payload_size' => 4, 'counts' => ['carrier_rows' => 0, 'apn_rows' => 0, 'mcc_rows' => 0, 'mnc_exceptions' => 0, 'string_bytes' => 0, 'apn_bytes' => 0], 'sources' => $sources];
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $body = pack('a4CCvVV', 'GTAP', 1, 0, 0, strlen($json), strlen($payload)) . $json . $payload;
        return $body . hash('sha256', $body, true);
    }
}
