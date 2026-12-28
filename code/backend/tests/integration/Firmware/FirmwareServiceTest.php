<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Firmware;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Commands\CommandService;
use TrackingPlatform\Commands\PdoCommandRepository;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Firmware\FirmwareException;
use TrackingPlatform\Firmware\FirmwareReadService;
use TrackingPlatform\Firmware\FirmwareService;
use TrackingPlatform\Firmware\GtfwParser;
use TrackingPlatform\Firmware\PdoFirmwareReadRepository;
use TrackingPlatform\Firmware\PdoFirmwareRepository;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationRunner;
use TrackingPlatform\Shared\Database\NullSchemaPreflight;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SchemaMigrationsRepository;
use TrackingPlatform\Shared\Database\SqlScriptParser;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Database\PdoConnectionFactory;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Http\UrlGenerator;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class FirmwareServiceTest extends DatabaseTestCase
{
    private FrozenClock $clock;
    private PasswordService $passwords;
    private string $storageDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC')));
        $this->passwords = new PasswordService(str_repeat('p', 32), false);
        $this->storageDirectory = sys_get_temp_dir() . '/tracking-platform-firmware-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->storageDirectory, 0770, true));
    }

    protected function tearDown(): void
    {
        if (isset($this->storageDirectory)) {
            foreach (glob($this->storageDirectory . '/*') ?: [] as $file) {
                unlink($file);
            }
            @rmdir($this->storageDirectory);
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{?string}> */
    public static function duplicateReleaseRevisions(): iterable
    {
        yield 'all revisions' => [null];
        yield 'specific revision' => ['rev_1'];
    }

    #[DataProvider('duplicateReleaseRevisions')]
    public function testDuplicateUploadHasDomainErrorAndPreservesOriginalPackage(?string $revision): void
    {
        $operator = $this->user('firmware-duplicate@example.test');
        $this->insertOperator($operator);
        $service = $this->service();
        $bytes = $this->package('0.5.0', 'h707', $revision, 'original package');
        $release = $service->upload($operator, 'original.gtfw', $bytes);
        try {
            $service->upload($operator, 'duplicate.gtfw', $this->package('0.5.0', 'h707', $revision, 'changed package'));
            self::fail('Duplicate firmware release was accepted.');
        } catch (FirmwareException $exception) {
            self::assertSame('release_duplicate', $exception->reason);
        }
        self::assertCount(1, glob($this->storageDirectory . '/*') ?: []);
        self::assertSame($bytes, (new ProtectedFileStore($this->storageDirectory))->read($release->storageKey));
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('firmware_releases'))->fetchColumn());
        $service->upload($operator, 'other-board.gtfw', $this->package('0.5.0', 'h802', $revision, 'other board'));
        $service->upload($operator, 'other-revision.gtfw', $this->package('0.5.0', 'h707', 'rev_2', 'other revision'));
        $service->upload($operator, 'other-version.gtfw', $this->package('0.5.1', 'h707', $revision, 'other version'));
        self::assertCount(4, glob($this->storageDirectory . '/*') ?: []);
    }

    public function testUploadPublishAssignAndDownloadOriginalGtfwBytes(): void
    {
        $operator = $this->user('firmware-operator@example.test');
        $owner = $this->user('firmware-owner@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $bytes = $this->package('0.5.0', 'h707', 'rev_1', 'synthetic payload');
        $service = $this->service();

        $release = $service->upload($operator, 'test.gtfw', $bytes);
        $service->publish($operator, $release->publicId);
        $command = $service->assign($owner, $device, $release->publicId, 'wifi_only');
        self::assertSame('firmware_update', $command->type);
        self::assertIsString($command->payload['download_url'] ?? null);
        self::assertStringStartsWith('https://example.test/tracker/index.php?route=', $command->payload['download_url']);
        self::assertSame($bytes, $service->download($device, $this->assignmentPublicId($command->id))['bytes']);
    }

    public function testFactoryUploadAssignsOnlyVerifiedOtaApplicationWithItsOwnSizeAndHash(): void
    {
        $operator = $this->user('factory-operator@example.test');
        $owner = $this->user('factory-owner@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $payload = 'test application';
        $ota = $this->package('0.1.296', 'h707', 'rev_1', $payload);
        $manifest = (new GtfwParser())->parse($ota)->manifest;
        $table = '';
        foreach ([
            ['nvs', 1, 2, 0x9000, 0x5000, 0], ['otadata', 1, 0, 0xe000, 0x2000, 0],
            ['app0', 0, 16, 0x10000, 0x410000, 0], ['app1', 0, 17, 0x420000, 0x410000, 0],
            ['icu', 1, 64, 0x830000, 0x460000, 2], ['config', 1, 130, 0xc90000, 0x360000, 0],
            ['coredump', 1, 3, 0xff0000, 0x10000, 0],
        ] as [$label, $type, $subtype, $offset, $size, $flags]) {
            $table .= pack('vCCVVa16V', 0x50aa, $type, $subtype, $offset, $size, $label, $flags);
        }
        $table .= "\xeb\xeb" . str_repeat("\xff", 14) . md5($table, true);
        $factory = str_repeat('b', 24) . $table . str_repeat("\xff", 8192) . 'icu!';
        $manifest['bootloader_size'] = 24;
        $manifest['partitions_size'] = 256;
        $manifest['factory_sha256'] = hash('sha256', $factory);
        $json = json_encode($manifest, JSON_THROW_ON_ERROR);
        $bytes = pack('a4CCvVV', 'GTFW', 3, 1, 0, strlen($json), strlen($payload)) . $json . $payload . $factory;
        $service = $this->service();
        $release = $service->upload($operator, 'factory.gtfw', $bytes);
        $service->publish($operator, $release->publicId);
        $command = $service->assign($owner, $device, $release->publicId, 'wifi_only');
        $download = $service->download($device, $this->assignmentPublicId($command->id));
        self::assertSame($ota, $download['bytes']);
        self::assertSame(strlen($ota), $release->packageSizeBytes);
        self::assertSame(strlen($ota), $command->payload['size']);
        self::assertSame(hash('sha256', $ota), $command->payload['sha256']);
        self::assertSame(hash('sha256', $ota), $download['package_sha256']);
        self::assertSame(hash('sha256', $payload), $release->payloadSha256);
    }

    /** @return iterable<string, array{string}> */
    public static function oversizedUploadFields(): iterable
    {
        yield 'firmware version' => ['version'];
        yield 'build reference' => ['build_reference'];
        yield 'release notes' => ['release_notes'];
    }

    #[DataProvider('oversizedUploadFields')]
    public function testUploadHandlesOversizedMetadataBeforeSqlFailure(string $field): void
    {
        $operator = $this->user('firmware-operator-metadata@example.test');
        $this->insertOperator($operator);
        $version = $field === 'version' ? '1.0.0+' . str_repeat('a', 59) : '1.0.0';
        $reference = $field === 'build_reference' ? str_repeat('ü', 256) : null;
        $notes = $field === 'release_notes' ? str_repeat('ü', 65536) : null;

        $this->expectException(FirmwareException::class);
        $this->service()->upload($operator, 'metadata.gtfw', $this->package($version, 'h707', null, 'payload'), $reference, $notes);
    }

    public function testUploadStoresFullUnicodeMetadataAtTheAgreedLimits(): void
    {
        $operator = $this->user('firmware-operator-metadata-limits@example.test');
        $this->insertOperator($operator);
        $version = '1.0.0+' . str_repeat('a', 58);
        $reference = str_repeat('ü', 255);
        $notes = str_repeat('😀', 65535);
        $release = $this->service()->upload($operator, 'metadata.gtfw', $this->package($version, 'h707', null, 'payload'), $reference, $notes);

        self::assertSame($version, $release->version);
        self::assertSame($notes, $release->releaseNotes);
        $catalog = (new PdoFirmwareReadRepository($this->pdo, $this->tables))->listReleases();
        self::assertSame($reference, $catalog[0]->buildReference);
        self::assertSame($notes, $catalog[0]->releaseNotes);
    }

    /** @return iterable<string, array{string, int}> */
    public static function updateMetadataLimits(): iterable
    {
        yield 'revision' => ['board_revision', 64];
        yield 'build' => ['firmware_build', 255];
    }

    #[DataProvider('updateMetadataLimits')]
    public function testOversizedUpdateMetadataIsStoredWithoutChangingInstalledState(string $key, int $limit): void
    {
        $operator = $this->user('firmware-operator-result-bounds@example.test');
        $owner = $this->user('firmware-owner-result-bounds@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $service = $this->service();
        $payload = 'bounded-update-payload';
        $release = $service->upload($operator, 'bounds.gtfw', $this->package('0.7.1', 'h707', null, $payload));
        $service->publish($operator, $release->publicId);
        $valid = ['installed_version' => '0.7.1', 'board_target' => 'h707', 'board_revision' => 'rev_1', 'firmware_build' => 'build', 'sha256' => hash('sha256', $payload), 'rollback' => false];
        $valid[$key] = str_repeat('ü', $limit);
        $first = $service->assign($owner, $device, $release->publicId, 'wifi_only');
        self::assertSame('stored', $service->receiveUpdateResult($device, $first->id, true, null, $valid));
        $stateQuery = $this->pdo->prepare('SELECT * FROM ' . $this->tables->resolve('device_firmware_state') . ' WHERE device_id = ?');
        $stateQuery->execute([$device]);
        $before = $stateQuery->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($before);
        self::assertSame($valid[$key], $before[$key]);

        $command = $service->assign($owner, $device, $release->publicId, 'wifi_only');
        $invalid = $valid;
        $invalid[$key] .= 'ü';
        self::assertSame('stored', $service->receiveUpdateResult($device, $command->id, true, null, $invalid));
        $stateQuery->execute([$device]);
        self::assertSame($before, $stateQuery->fetch(PDO::FETCH_ASSOC));
        $resultQuery = $this->pdo->prepare('SELECT result_validation_status, result_payload FROM ' . $this->tables->resolve('device_commands') . ' WHERE public_id = ?');
        $resultQuery->execute([$command->id]);
        $stored = $resultQuery->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($stored);
        self::assertSame('invalid', $stored['result_validation_status']);
        self::assertIsString($stored['result_payload']);
        self::assertSame($invalid, json_decode($stored['result_payload'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function testWithdrawalBlocksAssignmentBeforeDownload(): void
    {
        $operator = $this->user('firmware-operator-2@example.test');
        $owner = $this->user('firmware-owner-2@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $service = $this->service();
        $release = $service->upload($operator, 'test.gtfw', $this->package('0.5.1', 'h707', null, 'payload'));
        $service->publish($operator, $release->publicId);
        $service->withdraw($operator, $release->publicId);

        $this->expectException(FirmwareException::class);
        $this->expectExceptionMessage('release_unavailable');
        $service->assign($owner, $device, $release->publicId, 'any_network');
    }

    public function testBoardAndRevisionMismatchAreRejectedBeforeAssignment(): void
    {
        $operator = $this->user('firmware-operator-board@example.test');
        $owner = $this->user('firmware-owner-board@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $service = $this->service();

        $wrongBoard = $service->upload($operator, 'wrong-board.gtfw', $this->package('0.6.0', 'h802', 'rev_1', 'wrong-board'));
        $service->publish($operator, $wrongBoard->publicId);
        try {
            $service->assign($owner, $device, $wrongBoard->publicId, 'wifi_only');
            self::fail('A board mismatch was accepted.');
        } catch (FirmwareException $exception) {
            self::assertSame('board_mismatch', $exception->reason);
        }

        $wrongRevision = $service->upload($operator, 'wrong-revision.gtfw', $this->package('0.6.1', 'h707', 'rev_2', 'wrong-revision'));
        $service->publish($operator, $wrongRevision->publicId);
        try {
            $service->assign($owner, $device, $wrongRevision->publicId, 'wifi_only');
            self::fail('A board revision mismatch was accepted.');
        } catch (FirmwareException $exception) {
            self::assertSame('board_revision_mismatch', $exception->reason);
        }
    }

    public function testCompatibleCatalogUsesExactBoardAndRevisionMatches(): void
    {
        $operator = $this->user('firmware-operator-catalog-case@example.test');
        $owner = $this->user('firmware-owner-catalog-case@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $service = $this->service();
        $release = $service->upload($operator, 'exact.gtfw', $this->package('0.6.2', 'h707', 'rev_1', 'exact-board'));
        $service->publish($operator, $release->publicId);
        $read = new PdoFirmwareReadRepository($this->pdo, $this->tables);
        self::assertCount(1, $read->compatiblePublishedReleases($device));
        foreach ([['H707', 'rev_1'], ['h707', 'REV_1'], ['h707 ', 'rev_1'], ['h707', 'rev_1 ']] as [$board, $revision]) {
            $this->pdo->prepare('UPDATE ' . $this->tables->resolve('device_hardware_state') . ' SET board_target = ?, board_revision = ? WHERE device_id = ?')->execute([$board, $revision, $device]);
            self::assertSame([], $read->compatiblePublishedReleases($device), 'The catalog must use the same exact comparison as assignment: ' . $board . '/' . $revision);
        }
    }

    public function testNewAssignmentDoesNotDeadlockWithPreviousResult(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for the firmware concurrency test.');
        }
        $config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $operator = $this->user('firmware-operator-concurrency@example.test');
        $owner = $this->user('firmware-owner-concurrency@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $service = $this->service();
        $release = $service->upload($operator, 'concurrent.gtfw', $this->package('0.7.0', 'h707', 'rev_1', 'concurrent-payload'));
        $service->publish($operator, $release->publicId);
        $command = $service->assign($owner, $device, $release->publicId, 'wifi_only');
        $resultFile = tempnam(sys_get_temp_dir(), 'tracking-firmware-concurrency-');
        self::assertIsString($resultFile);
        $this->pdo->beginTransaction();
        (new PdoFirmwareRepository($this->pdo, $this->tables))->lockDevice($device);
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->pdo->rollBack();
            unlink($resultFile);
            throw new \RuntimeException('Could not fork firmware assignment worker.');
        }
        if ($pid === 0) {
            try {
                $pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
                $concurrent = new FirmwareService(new PdoFirmwareRepository($pdo, $this->tables), new CommandService(new PdoCommandRepository($pdo, $this->tables), $this->clock), new AccessPolicy(new PdoAccessRepository($pdo, $this->tables)), new ProtectedFileStore($this->storageDirectory), $this->clock, new UrlGenerator('https://example.test/tracker'));
                $concurrent->assign($owner, $device, $release->publicId, 'wifi_only');
                file_put_contents($resultFile, 'assigned');
            } catch (\Throwable $error) {
                file_put_contents($resultFile, $error::class . ':' . $error->getMessage());
            }
            $deadline = microtime(true) + 30;
            while (!is_file($resultFile . '.release') && microtime(true) < $deadline) {
                usleep(1000);
            }
            exit(0);
        }
        try {
            $waiting = false;
            $deadline = microtime(true) + 15;
            do {
                $query = $this->pdo->query('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID()');
                self::assertNotFalse($query);
                foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $sql) {
                    if (is_string($sql) && str_contains($sql, $this->tables->resolve('devices')) && str_contains($sql, 'FOR UPDATE')) {
                        $waiting = true;
                        break;
                    }
                }
                if (!$waiting) {
                    usleep(10000);
                }
            } while (!$waiting && microtime(true) < $deadline);
            self::assertTrue($waiting, 'The assignment must reach the held device lock.');
            self::assertSame('stored', $service->receiveUpdateResult($device, $command->id, true, null, ['installed_version' => '0.7.0', 'board_target' => 'h707', 'board_revision' => 'rev_1', 'sha256' => hash('sha256', 'concurrent-payload'), 'rollback' => false]));
            $this->pdo->commit();
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            touch($resultFile . '.release');
            $status = 0;
            pcntl_waitpid($pid, $status);
            $result = file_get_contents($resultFile);
            unlink($resultFile);
            unlink($resultFile . '.release');
            $this->pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
        }
        self::assertSame('assigned', $result);
        $assignment = (new PdoFirmwareRepository($this->pdo, $this->tables))->findAssignmentByPublicId($this->assignmentPublicId($command->id));
        self::assertNotNull($assignment);
        self::assertSame('successful', $assignment->status);
    }

    public function testDowngradeHasNoVersionGateAndCarriesTheManualReconfigurationWarningOnFirmwarePage(): void
    {
        $operator = $this->user('firmware-operator-downgrade@example.test');
        $owner = $this->user('firmware-owner-downgrade@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $service = $this->service();
        $release = $service->upload($operator, 'downgrade.gtfw', $this->package('0.0.1', 'h707', 'rev_1', 'downgrade'));
        $service->publish($operator, $release->publicId);

        $command = $service->assign($owner, $device, $release->publicId, 'wifi_only');
        self::assertSame('0.0.1', $command->payload['version']);
        $template = (new \TrackingPlatform\Shared\View\View(dirname(__DIR__, 3) . '/source/templates', 'de'))->render('devices/updates', [
            'device' => (new PdoDeviceRepository($this->pdo, $this->tables))->findById($device),
            'status' => 'offline',
            'readings' => [],
            'telemetry_endpoint' => 'telemetry',
            'refresh_action' => 'refresh',
            'csrf' => 'csrf',
            'edit_action' => 'edit',
            'delete_action' => 'delete',
            'token_action' => 'token',
            'token_revoke_action' => 'revoke',
            'token_prefix' => '',
            'share_action' => 'shares',
            'device_types' => [],
            'snapshot' => ['hardware' => null, 'firmware' => null, 'assignments' => []],
            'compatible_releases' => [$release],
            'firmware_action' => 'firmware',
            'can_manage' => true,
            'is_owner' => true,
            'overview' => ['warnings' => [], 'voltage' => null, 'position' => null, 'warning_rank' => 0, 'warning_count' => 0],
        ]);
        self::assertStringContainsString('manuelle Neukonfiguration', $template);
    }

    public function testAuthorizedAssignmentRemainsValidAfterManagementGrantRevocation(): void
    {
        $operator = $this->user('firmware-operator-grant@example.test');
        $owner = $this->user('firmware-owner-grant@example.test');
        $manager = $this->user('firmware-manager-grant@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $date = $this->clock->now()->format('Y-m-d H:i:s.v');
        $grant = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_access_grants') . ' (owner_user_id, grantee_user_id, scope_kind, device_id, permission, created_at, revoked_at, revoked_by_user_id) VALUES (?, ?, \'device\', ?, \'manage\', ?, NULL, NULL)');
        $grant->execute([$owner, $manager, $device, $date]);
        $grantId = (int) $this->pdo->lastInsertId();
        $service = $this->service();
        $payload = 'grant-authorized-payload';
        $release = $service->upload($operator, 'grant-authorized.gtfw', $this->package('0.6.2', 'h707', 'rev_1', $payload));
        $service->publish($operator, $release->publicId);
        $command = $service->assign($manager, $device, $release->publicId, 'wifi_only');
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('device_access_grants') . ' SET revoked_at = ?, revoked_by_user_id = ? WHERE id = ?')->execute([$date, $owner, $grantId]);

        self::assertSame('stored', $service->receiveUpdateResult($device, $command->id, true, null, ['installed_version' => '0.6.2', 'board_target' => 'h707', 'board_revision' => 'rev_1', 'sha256' => hash('sha256', $payload), 'rollback' => false]));
        $assignment = $this->pdo->prepare('SELECT a.status FROM ' . $this->tables->resolve('firmware_update_assignments') . ' a INNER JOIN ' . $this->tables->resolve('device_commands') . ' c ON c.id = a.command_id WHERE c.public_id = ?');
        $assignment->execute([$command->id]);
        self::assertSame('successful', $assignment->fetchColumn());
    }

    public function testWithdrawalAfterDownloadStartedAllowsResultToFinish(): void
    {
        $operator = $this->user('firmware-operator-withdraw@example.test');
        $owner = $this->user('firmware-owner-withdraw@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $service = $this->service();
        $payload = 'withdraw-after-download-payload';
        $release = $service->upload($operator, 'withdraw-after-download.gtfw', $this->package('0.6.3', 'h707', 'rev_1', $payload));
        $service->publish($operator, $release->publicId);
        $command = $service->assign($owner, $device, $release->publicId, 'wifi_only');
        $assignmentId = $this->assignmentPublicId($command->id);
        self::assertSame($service->download($device, $assignmentId)['bytes'], $this->package('0.6.3', 'h707', 'rev_1', $payload));
        $service->withdraw($operator, $release->publicId);

        self::assertSame('stored', $service->receiveUpdateResult($device, $command->id, true, null, ['installed_version' => '0.6.3', 'board_target' => 'h707', 'board_revision' => 'rev_1', 'sha256' => hash('sha256', $payload), 'rollback' => false]));
        $assignment = $this->pdo->prepare('SELECT a.status FROM ' . $this->tables->resolve('firmware_update_assignments') . ' a INNER JOIN ' . $this->tables->resolve('device_commands') . ' c ON c.id = a.command_id WHERE c.public_id = ?');
        $assignment->execute([$command->id]);
        self::assertSame('successful', $assignment->fetchColumn());
    }

    /** @return iterable<string, array{bool, string|null, string}> */
    public static function completedAssignmentResults(): iterable
    {
        yield 'successful' => [true, null, 'successful'];
        yield 'failed' => [false, 'download_failed', 'failed'];
        yield 'rolled back' => [false, 'rollback', 'rolled_back'];
    }

    #[DataProvider('completedAssignmentResults')]
    public function testDownloadRetryDoesNotReopenCompletedAssignment(bool $success, ?string $error, string $status): void
    {
        $operator = $this->user('firmware-operator-retry@example.test');
        $owner = $this->user('firmware-owner-retry@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $service = $this->service();
        $payload = 'finished-download-payload';
        $bytes = $this->package('0.6.9', 'h707', 'rev_1', $payload);
        $release = $service->upload($operator, 'finished.gtfw', $bytes);
        $service->publish($operator, $release->publicId);
        $command = $service->assign($owner, $device, $release->publicId, 'wifi_only');
        $assignmentId = $this->assignmentPublicId($command->id);
        self::assertSame($bytes, $service->download($device, $assignmentId)['bytes']);
        self::assertSame('stored', $service->receiveUpdateResult($device, $command->id, $success, $error, ['installed_version' => '0.6.9', 'board_target' => 'h707', 'board_revision' => 'rev_1', 'sha256' => hash('sha256', $payload), 'rollback' => false]));
        $query = $this->pdo->prepare('SELECT status, completed_at, updated_at, download_started_at FROM ' . $this->tables->resolve('firmware_update_assignments') . ' WHERE public_id = ?');
        $query->execute([$assignmentId]);
        $before = $query->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($before);
        self::assertSame($status, $before['status']);
        $this->clock->advance('PT1M');
        self::assertSame($bytes, $service->download($device, $assignmentId)['bytes']);
        $query->execute([$assignmentId]);
        self::assertSame($before, $query->fetch(PDO::FETCH_ASSOC));
    }

    public function testFirmwareAssignmentBecomesDeliveredOnceAndRedeliveryPreservesProgress(): void
    {
        $operator = $this->user('firmware-operator-delivery@example.test');
        $owner = $this->user('firmware-owner-delivery@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $service = $this->service();
        $package = $this->package('0.6.4', 'h707', 'rev_1', 'delivery-payload');
        $release = $service->upload($operator, 'delivery.gtfw', $package);
        $service->publish($operator, $release->publicId);
        $command = $service->assign($owner, $device, $release->publicId, 'wifi_only');
        $assignmentId = $this->assignmentPublicId($command->id);
        $assignmentQuery = $this->pdo->prepare('SELECT status, delivered_at FROM ' . $this->tables->resolve('firmware_update_assignments') . ' WHERE public_id = ?');
        $assignmentQuery->execute([$assignmentId]);
        $before = $assignmentQuery->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($before);
        self::assertSame('command_created', $before['status']);
        self::assertNull($before['delivered_at']);

        $commandsRepository = new PdoCommandRepository($this->pdo, $this->tables);
        $commands = new CommandService($commandsRepository, $this->clock);
        try {
            $commandsRepository->transaction(function () use ($commands, $device): void {
                $commands->forIngest($device, false);
                throw new \RuntimeException('rollback delivery transaction');
            });
            self::fail('The delivery transaction unexpectedly committed.');
        } catch (\RuntimeException $exception) {
            self::assertSame('rollback delivery transaction', $exception->getMessage());
        }
        $assignmentQuery->execute([$assignmentId]);
        $rolledBackAssignment = $assignmentQuery->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($rolledBackAssignment);
        self::assertSame('command_created', $rolledBackAssignment['status']);
        self::assertNull($rolledBackAssignment['delivered_at']);
        $commandQuery = $this->pdo->prepare('SELECT status, delivered_at FROM ' . $this->tables->resolve('device_commands') . ' WHERE public_id = ?');
        $commandQuery->execute([$command->id]);
        $rolledBackCommand = $commandQuery->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($rolledBackCommand);
        self::assertSame('pending', $rolledBackCommand['status']);
        self::assertNull($rolledBackCommand['delivered_at']);

        $firstDelivery = $commandsRepository->transaction(fn() => $commands->forIngest($device, false));
        self::assertIsArray($firstDelivery);
        $assignmentQuery->execute([$assignmentId]);
        $delivered = $assignmentQuery->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($delivered);
        self::assertSame('delivered', $delivered['status']);
        self::assertIsString($delivered['delivered_at']);
        $deliveredAt = $delivered['delivered_at'];

        $this->clock->advance('PT10S');
        $redelivery = $commandsRepository->transaction(fn() => $commands->forIngest($device, false));
        self::assertIsArray($redelivery);
        $assignmentQuery->execute([$assignmentId]);
        $afterRedelivery = $assignmentQuery->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($afterRedelivery);
        self::assertSame('delivered', $afterRedelivery['status']);
        self::assertSame($deliveredAt, $afterRedelivery['delivered_at']);

        self::assertSame($package, $service->download($device, $assignmentId)['bytes']);
        $assignmentQuery->execute([$assignmentId]);
        $downloading = $assignmentQuery->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($downloading);
        self::assertSame('downloading', $downloading['status']);
        self::assertSame($deliveredAt, $downloading['delivered_at']);
        $this->clock->advance('PT10S');
        $commandsRepository->transaction(fn() => $commands->forIngest($device, false));
        $assignmentQuery->execute([$assignmentId]);
        $afterDownloadRedelivery = $assignmentQuery->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($afterDownloadRedelivery);
        self::assertSame('downloading', $afterDownloadRedelivery['status']);
        self::assertSame($deliveredAt, $afterDownloadRedelivery['delivered_at']);
    }

    public function testInvalidUpdateResultIsStoredAsFailedWithoutInstalledState(): void
    {
        $operator = $this->user('firmware-operator-3@example.test');
        $owner = $this->user('firmware-owner-3@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $service = $this->service();
        $payload = 'invalid-result-payload';
        $release = $service->upload($operator, 'test.gtfw', $this->package('0.5.2', 'h707', 'rev_1', $payload));
        $service->publish($operator, $release->publicId);
        $command = $service->assign($owner, $device, $release->publicId, 'wifi_only');

        $service->receiveUpdateResult($device, $command->id, true, null, ['installed_version' => '0.5.3', 'board_target' => 'h707', 'board_revision' => 'rev_1', 'sha256' => hash('sha256', $payload), 'rollback' => false]);

        $query = $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('device_firmware_state') . ' WHERE device_id = ' . $device);
        self::assertNotFalse($query);
        $state = $query->fetchColumn();
        self::assertSame(0, (int) $state);
    }

    public function testValidUpdateResultCompletesAssignmentAndIsIdempotent(): void
    {
        $operator = $this->user('firmware-operator-4@example.test');
        $owner = $this->user('firmware-owner-4@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $service = $this->service();
        $payload = 'valid-update-payload';
        $release = $service->upload($operator, 'test.gtfw', $this->package('0.5.3', 'h707', 'rev_1', $payload));
        $service->publish($operator, $release->publicId);
        $command = $service->assign($owner, $device, $release->publicId, 'wifi_only');
        $result = ['installed_version' => '0.5.3', 'board_target' => 'h707', 'board_revision' => 'rev_1', 'sha256' => hash('sha256', $payload), 'rollback' => false];

        self::assertSame('stored', $service->receiveUpdateResult($device, $command->id, true, null, $result));
        $stateQuery = $this->pdo->query('SELECT installed_version, reported_at FROM ' . $this->tables->resolve('device_firmware_state') . ' WHERE device_id = ' . $device);
        self::assertNotFalse($stateQuery);
        $state = $stateQuery->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($state);
        self::assertSame('0.5.3', $state['installed_version']);
        $reportedAt = $state['reported_at'];

        $this->clock->advance('PT1H');
        self::assertSame('duplicate', $service->receiveUpdateResult($device, $command->id, true, null, $result));
        $repeatQuery = $this->pdo->query('SELECT reported_at FROM ' . $this->tables->resolve('device_firmware_state') . ' WHERE device_id = ' . $device);
        self::assertNotFalse($repeatQuery);
        self::assertSame($reportedAt, $repeatQuery->fetchColumn());
        $assignmentQuery = $this->pdo->prepare('SELECT a.status FROM ' . $this->tables->resolve('firmware_update_assignments') . ' a INNER JOIN ' . $this->tables->resolve('device_commands') . ' c ON c.id = a.command_id WHERE c.public_id = ?');
        $assignmentQuery->execute([$command->id]);
        self::assertSame('successful', $assignmentQuery->fetchColumn());
    }

    public function testFirmwareCommandTimeoutFailsAssignmentAtomically(): void
    {
        $operator = $this->user('firmware-operator-5@example.test');
        $owner = $this->user('firmware-owner-5@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $service = $this->service();
        $payload = 'timeout-update-payload';
        $release = $service->upload($operator, 'test.gtfw', $this->package('0.5.4', 'h707', 'rev_1', $payload));
        $service->publish($operator, $release->publicId);
        $command = $service->assign($owner, $device, $release->publicId, 'wifi_only');
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('device_commands') . ' SET timeout_at = ? WHERE public_id = ?')->execute(['2026-10-15 11:59:59.000', $command->id]);

        $commands = new CommandService(new PdoCommandRepository($this->pdo, $this->tables), $this->clock);
        $commandsRepository = new PdoCommandRepository($this->pdo, $this->tables);
        $commandsRepository->transaction(fn() => $commands->forIngest($device, false));

        $assignmentQuery = $this->pdo->prepare('SELECT a.status, a.failure_code, c.status AS command_status FROM ' . $this->tables->resolve('firmware_update_assignments') . ' a INNER JOIN ' . $this->tables->resolve('device_commands') . ' c ON c.id = a.command_id WHERE c.public_id = ?');
        $assignmentQuery->execute([$command->id]);
        $row = $assignmentQuery->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('failed', $row['status']);
        self::assertSame('command_timeout', $row['failure_code']);
        self::assertSame('timed_out', $row['command_status']);
    }

    public function testRollbackErrorCompletesAssignmentAsRolledBackWithoutInstalledState(): void
    {
        $operator = $this->user('firmware-operator-6@example.test');
        $owner = $this->user('firmware-owner-6@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $this->insertHardware($device);
        $service = $this->service();
        $release = $service->upload($operator, 'test.gtfw', $this->package('0.5.5', 'h707', 'rev_1', 'rollback-payload'));
        $service->publish($operator, $release->publicId);
        $command = $service->assign($owner, $device, $release->publicId, 'wifi_only');

        self::assertSame('stored', $service->receiveUpdateResult($device, $command->id, false, 'rollback', []));
        $assignmentQuery = $this->pdo->prepare('SELECT a.status, a.failure_code FROM ' . $this->tables->resolve('firmware_update_assignments') . ' a INNER JOIN ' . $this->tables->resolve('device_commands') . ' c ON c.id = a.command_id WHERE c.public_id = ?');
        $assignmentQuery->execute([$command->id]);
        $assignment = $assignmentQuery->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($assignment);
        self::assertSame('rolled_back', $assignment['status']);
        self::assertSame('rollback', $assignment['failure_code']);
        $state = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('device_firmware_state') . ' WHERE device_id = ?');
        $state->execute([$device]);
        self::assertSame(0, (int) $state->fetchColumn());
    }

    public function testHardwareReportReadModelExposesLatestStatusWithoutCommandPayload(): void
    {
        $owner = $this->user('firmware-read-owner@example.test');
        $foreign = $this->user('firmware-read-foreign@example.test');
        $operator = $this->user('firmware-read-operator@example.test');
        $this->insertOperator($operator);
        $device = $this->device($owner);
        $deviceRecord = (new PdoDeviceRepository($this->pdo, $this->tables))->findById($device);
        self::assertNotNull($deviceRecord);
        $read = new FirmwareReadService(new PdoFirmwareReadRepository($this->pdo, $this->tables), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)));
        $commandsRepository = new PdoCommandRepository($this->pdo, $this->tables);
        $commands = new CommandService($commandsRepository, $this->clock);

        $snapshot = $read->snapshot($owner, $deviceRecord);
        self::assertNull($snapshot['hardware_report_command']);

        $pending = $commands->createManual($device, $owner, 'report_hardware', []);
        $snapshot = $read->snapshot($owner, $deviceRecord);
        self::assertIsArray($snapshot['hardware_report_command']);
        self::assertSame('pending', $snapshot['hardware_report_command']['status']);
        self::assertSame(['public_id', 'status', 'created_at', 'delivered_at', 'completed_at', 'result_received_at'], array_keys($snapshot['hardware_report_command']));

        $commandsRepository->transaction(fn() => $commands->forIngest($device, false));
        $snapshot = $read->snapshot($owner, $deviceRecord);
        self::assertIsArray($snapshot['hardware_report_command']);
        self::assertSame('delivered', $snapshot['hardware_report_command']['status']);
        self::assertArrayNotHasKey('command_payload', $snapshot['hardware_report_command']);

        self::assertSame('stored', $commands->receiveResult($device, $pending->id, false, 'hardware_report_failed', []));
        $snapshot = $read->snapshot($owner, $deviceRecord);
        self::assertIsArray($snapshot['hardware_report_command']);
        self::assertSame('failed', $snapshot['hardware_report_command']['status']);

        $timedOut = $commands->createManual($device, $owner, 'report_hardware', []);
        $date = $this->clock->now()->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('device_commands') . ' SET status = ?, completed_at = ?, updated_at = ? WHERE public_id = ?')->execute(['timed_out', $date, $date, $timedOut->id]);
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('devices') . ' SET open_command_id = NULL WHERE id = ?')->execute([$device]);
        $snapshot = $read->snapshot($owner, $deviceRecord);
        self::assertIsArray($snapshot['hardware_report_command']);
        self::assertSame('timed_out', $snapshot['hardware_report_command']['status']);

        $successful = $commands->createManual($device, $owner, 'report_hardware', []);
        self::assertSame('stored', $commands->receiveResult($device, $successful->id, true, null, ['board' => 'h707']));
        $snapshot = $read->snapshot($owner, $deviceRecord);
        self::assertIsArray($snapshot['hardware_report_command']);
        self::assertSame('successful', $snapshot['hardware_report_command']['status']);

        try {
            $read->snapshot($foreign, $deviceRecord);
            self::fail('A foreign user read the hardware report command.');
        } catch (FirmwareException $exception) {
            self::assertSame('forbidden', $exception->reason);
        }
        try {
            $read->snapshot($operator, $deviceRecord);
            self::fail('An operator read a foreign device hardware report command.');
        } catch (FirmwareException $exception) {
            self::assertSame('forbidden', $exception->reason);
        }
    }

    private function service(): FirmwareService
    {
        $commandRepository = new PdoCommandRepository($this->pdo, $this->tables);
        return new FirmwareService(
            new PdoFirmwareRepository($this->pdo, $this->tables),
            new CommandService($commandRepository, $this->clock),
            new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)),
            new ProtectedFileStore($this->storageDirectory),
            $this->clock,
            new UrlGenerator('https://example.test/tracker'),
        );
    }

    private function device(int $owner): int
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $repository = new PdoDeviceRepository($this->pdo, $this->tables);
        return (new DeviceService($repository, new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), $accounts, new DeviceDeletionService($repository), new LimitsConfig(10, 100), $this->clock))->create($owner, $owner, 'Firmware tracker')->id;
    }

    private function user(string $email): int
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->clock->now();
        $user = $accounts->createPendingUser($email, $this->passwords->hash('owner password 12'), 'de', $now);
        return $accounts->activateUser($user->id, $now)->id;
    }

    private function insertOperator(int $userId): void
    {
        $statement = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, ?, ?, ?, NULL)');
        $statement->execute([$userId, 'operator', $userId, $this->clock->now()->format('Y-m-d H:i:s.v')]);
    }

    private function insertHardware(int $deviceId): void
    {
        $statement = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_hardware_state') . ' (device_id, hardware_instance, board_target, board_revision, mcu, mcu_revision, flash_bytes, psram_bytes, modem, modem_firmware, firmware_version, firmware_build, reported_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $date = $this->clock->now()->format('Y-m-d H:i:s.v');
        $statement->execute([$deviceId, 'hw_test', 'h707', 'rev_1', 'esp32-s3', 1, 1, 1, 'test', 'test', '0.1.0', 'test', $date, $date]);
    }

    private function package(string $version, string $board, ?string $revision, string $payload): string
    {
        $manifest = json_encode(['format_version' => 3, 'icu_size' => 4, 'icu_sha256' => hash('sha256', 'icu!'), 'firmware_version' => $version, 'board_target' => $board, 'board_revision' => $revision, 'payload_size' => strlen($payload), 'payload_sha256' => hash('sha256', $payload)], JSON_THROW_ON_ERROR);
        return pack('a4CCvVV', 'GTFW', 3, 0, 0, strlen($manifest), strlen($payload)) . $manifest . $payload;
    }

    private function assignmentPublicId(string $commandPublicId): string
    {
        $statement = $this->pdo->prepare('SELECT a.public_id FROM ' . $this->tables->resolve('firmware_update_assignments') . ' a INNER JOIN ' . $this->tables->resolve('device_commands') . ' c ON c.id = a.command_id WHERE c.public_id = ?');
        $statement->execute([$commandPublicId]);
        $value = $statement->fetchColumn();
        self::assertIsString($value);
        return $value;
    }

    private function migrate(): void
    {
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $store = new ProtectedFileStore($directory);
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader($store));
        (new MigrationRunner($this->pdo, $catalog, $this->tables, new SchemaMigrationsRepository($this->tables), new SqlScriptParser(), new NullSchemaPreflight()))->apply();
    }
}
