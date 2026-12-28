<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Commands;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Commands\CommandService;
use TrackingPlatform\Commands\CommandException;
use TrackingPlatform\Commands\PdoCommandRepository;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Devices\PdoOperationModeConfigurationRepository;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationRunner;
use TrackingPlatform\Shared\Database\NullSchemaPreflight;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SchemaMigrationsRepository;
use TrackingPlatform\Shared\Database\SqlScriptParser;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Database\PdoConnectionFactory;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;
use TrackingPlatform\Telemetry\PdoHardwareReadRepository;

final class CommandServiceTest extends DatabaseTestCase
{
    private FrozenClock $clock;
    private PasswordService $passwords;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC')));
        $this->passwords = new PasswordService(str_repeat('p', 32), false);
    }

    public function testTimeCommandIsCreatedOnceAndResultIsIdempotent(): void
    {
        $deviceId = $this->device();
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $service = new CommandService($repository, $this->clock);
        $first = $repository->transaction(fn() => $service->forIngest($deviceId, true));
        self::assertNotNull($first);
        self::assertIsArray($first);
        self::assertIsString($first['type'] ?? null);
        self::assertIsString($first['id'] ?? null);
        self::assertSame('set_time', $first['type']);
        $second = $repository->transaction(fn() => $service->forIngest($deviceId, true));
        self::assertNotNull($second);
        self::assertIsArray($second);
        self::assertSame($first['id'], $second['id']);

        self::assertSame('stored', $service->receiveResult($deviceId, $first['id'], true, null, []));
        self::assertSame('duplicate', $service->receiveResult($deviceId, $first['id'], true, null, []));
    }

    public function testOperationModeIsDeliveredWithoutPositionsAndConfirmedExactly(): void
    {
        $device = $this->device();
        $configuration = new PdoOperationModeConfigurationRepository($this->pdo, $this->tables);
        $configuration->saveDesired($device, 'debug', $this->clock->now());
        $service = new CommandService(new PdoCommandRepository($this->pdo, $this->tables), $this->clock, operationModes: $configuration);
        $command = $service->forPoll($device, false);
        self::assertIsArray($command);
        self::assertSame('set_operation_mode', $command['type']);
        self::assertSame('1', $command['operation_revision']);
        self::assertSame('debug', $command['operation_mode']);
        self::assertSame($command, $service->forPoll($device, false));
        self::assertNull($configuration->read($device)['applied_revision']);
        $result = ['operation_revision' => '1', 'operation_mode' => 'debug'];
        self::assertSame('stored', $service->receiveResult($device, $command['id'], true, null, $result));
        self::assertSame('duplicate', $service->receiveResult($device, $command['id'], true, null, $result));
        $state = $configuration->read($device);
        self::assertSame('1', $state['applied_revision']);
        self::assertSame('debug', $state['applied_operation_mode']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('positions'))->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs'))->fetchColumn());
        self::assertSame($this->clock->now()->format('Y-m-d H:i:s.v'), $this->pdo->query('SELECT last_contact_at FROM ' . $this->tables->resolve('devices') . ' WHERE id=' . $device)->fetchColumn());
    }

    public function testNewOperationModeWaitsForOpenCommandAndInvalidSuccessDoesNotApply(): void
    {
        $device = $this->device();
        $configuration = new PdoOperationModeConfigurationRepository($this->pdo, $this->tables);
        $configuration->saveDesired($device, 'debug', $this->clock->now());
        $service = new CommandService(new PdoCommandRepository($this->pdo, $this->tables), $this->clock, operationModes: $configuration);
        $first = $service->forPoll($device, false);
        self::assertIsArray($first);
        $configuration->saveDesired($device, 'debug_awake', $this->clock->now());
        self::assertSame($first, $service->forPoll($device, false));
        $service->receiveResult($device, $first['id'], true, null, ['operation_revision' => '1', 'operation_mode' => 'debug']);
        $second = $service->forPoll($device, false);
        self::assertIsArray($second);
        self::assertSame('2', $second['operation_revision']);
        self::assertSame('debug_awake', $second['operation_mode']);
        self::assertSame('1', $configuration->read($device)['applied_revision']);
        $service->receiveResult($device, $second['id'], true, null, ['operation_revision' => '2', 'operation_mode' => 'debug']);
        $state = $configuration->read($device);
        self::assertSame('invalid', $state['result_validation_status']);
        self::assertSame('1', $state['applied_revision']);
        self::assertNull($configuration->duePayload($device, $this->clock->now()));
        $this->clock->advance('PT300S');
        self::assertSame('2', $configuration->duePayload($device, $this->clock->now())['operation_revision']);
    }

    public function testOperationModeRevisionsKeepTheirFullUnsignedPrecision(): void
    {
        $device = $this->device();
        $configuration = new PdoOperationModeConfigurationRepository($this->pdo, $this->tables);
        $configuration->saveDesired($device, 'off', $this->clock->now());
        $this->pdo->exec('UPDATE ' . $this->tables->resolve('device_debug_configuration') . ' SET desired_revision=9223372036854775807');
        $configuration->saveDesired($device, 'debug_awake', $this->clock->now());
        $service = new CommandService(new PdoCommandRepository($this->pdo, $this->tables), $this->clock, operationModes: $configuration);
        $command = $service->forPoll($device, false);
        self::assertIsArray($command);
        self::assertSame('9223372036854775808', $command['operation_revision']);
        $service->receiveResult($device, $command['id'], true, null, ['operation_revision' => $command['operation_revision'], 'operation_mode' => 'debug_awake']);
        self::assertSame($command['operation_revision'], $configuration->read($device)['applied_revision']);
        $this->pdo->exec('UPDATE ' . $this->tables->resolve('device_debug_configuration') . ' SET desired_revision=18446744073709551615');
        $this->expectException(\TrackingPlatform\Devices\DeviceException::class);
        $configuration->saveDesired($device, 'off', $this->clock->now());
    }

    public function testHardwareReportIsScheduledOnlyWhenMissingAndStoredAfterResult(): void
    {
        $deviceId = $this->device();
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $service = new CommandService($repository, $this->clock);
        $command = $this->ingest($repository, $service, $deviceId);
        self::assertSame('report_hardware', $command['type']);
        self::assertIsString($command['id'] ?? null);
        $history = [
            'damage_observations' => '2', 'last_damage_medium' => 1, 'last_damage_block' => '7',
            'rotated_pending' => '3', 'last_rotated_medium' => 1, 'last_rotated_block' => '6',
            'rotation_uncertain' => '4', 'last_uncertain_medium' => 2,
            'last_uncertain_block' => '8', 'rotation_intent_count' => '0', 'rotation_intent_medium' => 0,
            'rotation_intent_block' => '0', 'error' => 'none',
        ];
        $service->receiveResult($deviceId, $command['id'], true, null, [
            'board' => 'h707', 'board_revision' => 'rev_1', 'firmware_version' => '0.1.0',
            'history_evidence' => $history,
        ]);
        $query = $this->pdo->query('SELECT 1 FROM ' . $this->tables->resolve('device_hardware_state') . ' WHERE device_id = ' . $deviceId);
        self::assertNotFalse($query);
        self::assertNotFalse($query->fetchColumn());
        $raw = $this->pdo->prepare('SELECT result_payload, result_validation_status FROM ' . $this->tables->resolve('device_commands') . ' WHERE public_id = ?');
        $raw->execute([$command['id']]);
        $stored = $raw->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($stored);
        self::assertSame('valid', $stored['result_validation_status']);
        self::assertSame(
            $history,
            json_decode((string) $stored['result_payload'], true, 512, JSON_THROW_ON_ERROR)['history_evidence'],
        );
        $hardwareState = $repository->hardwareState($deviceId);
        self::assertIsArray($hardwareState);
        self::assertSame(
            $history,
            json_decode((string) $hardwareState['history_evidence_json'], true, 32, JSON_THROW_ON_ERROR),
        );
        $readState = (new PdoHardwareReadRepository($this->pdo, $this->tables))->latest($deviceId);
        self::assertNotNull($readState);
        self::assertSame(
            $history,
            json_decode((string) $readState->values['history_evidence'], true, 32, JSON_THROW_ON_ERROR),
        );
        $repository->applyHardwareReport($deviceId, ['board' => 'h707'], $this->clock->now()->modify('+1 second'));
        $preserved = $repository->hardwareState($deviceId);
        self::assertIsArray($preserved);
        self::assertSame(
            $history,
            json_decode((string) $preserved['history_evidence_json'], true, 32, JSON_THROW_ON_ERROR),
        );
        $next = $repository->transaction(fn() => $service->forIngest($deviceId, false));
        self::assertNull($next);
    }

    public function testHardwareReportIsDueAfterTwentyFourHoursButNotBefore(): void
    {
        $deviceId = $this->device();
        $reportedAt = $this->clock->now()->modify('-23 hours -59 minutes')->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_hardware_state') . ' (device_id, reported_at, updated_at) VALUES (?, ?, ?)')->execute([$deviceId, $reportedAt, $reportedAt]);
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $service = new CommandService($repository, $this->clock);

        self::assertNull($repository->transaction(fn() => $service->forIngest($deviceId, false)));
        $this->clock->advance('PT2M');
        $command = $this->ingest($repository, $service, $deviceId);
        self::assertSame('report_hardware', $command['type']);
    }

    public function testHardwareReportIsDueAtNextContactAfterFirmwareStateUpdate(): void
    {
        $deviceId = $this->device();
        $hardwareDate = $this->clock->now()->format('Y-m-d H:i:s.v');
        $firmwareDate = $this->clock->now()->modify('+1 second')->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_hardware_state') . ' (device_id, reported_at, updated_at) VALUES (?, ?, ?)')->execute([$deviceId, $hardwareDate, $hardwareDate]);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_firmware_state') . ' (device_id, firmware_release_id, installed_version, board_target, board_revision, sha256, firmware_build, reported_at, rollback, updated_at) VALUES (?, NULL, ?, ?, NULL, ?, NULL, ?, 0, ?)')->execute([$deviceId, '0.6.0', 'h707', random_bytes(32), $firmwareDate, $firmwareDate]);
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $command = $this->ingest($repository, new CommandService($repository, $this->clock), $deviceId);

        self::assertSame('report_hardware', $command['type']);
    }

    public function testFirstDeliveryStartsTimeoutAndTimeoutClearsOpenCommand(): void
    {
        $deviceId = $this->device();
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $service = new CommandService($repository, $this->clock);
        $command = $repository->transaction(fn() => $service->forIngest($deviceId, true));
        self::assertIsArray($command);

        $statement = $this->pdo->prepare('SELECT id, status, timeout_at FROM ' . $this->tables->resolve('device_commands') . ' WHERE public_id = ?');
        $statement->execute([$command['id']]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('delivered', $row['status']);
        self::assertSame('2026-10-15 12:05:00.000', $row['timeout_at']);

        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('device_commands') . ' SET timeout_at = ? WHERE id = ?')->execute(['2026-10-15 11:59:59.000', $row['id']]);
        $next = $repository->transaction(fn() => $service->forIngest($deviceId, false));
        self::assertIsArray($next);
        self::assertSame('report_hardware', $next['type']);

        $check = $this->pdo->prepare('SELECT status FROM ' . $this->tables->resolve('device_commands') . ' WHERE id = ?');
        $check->execute([$row['id']]);
        self::assertSame('timed_out', $check->fetchColumn());
    }

    public function testFailedResultIsIdempotentAndDifferentResultConflicts(): void
    {
        $deviceId = $this->device();
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $service = new CommandService($repository, $this->clock);
        $command = $repository->transaction(fn() => $service->forIngest($deviceId, true));
        self::assertIsArray($command);
        self::assertIsString($command['id'] ?? null);
        $commandId = $command['id'];

        self::assertSame('stored', $service->receiveResult($deviceId, $commandId, false, 'set_time_failed', []));
        self::assertSame('duplicate', $service->receiveResult($deviceId, $commandId, false, 'set_time_failed', []));
        $this->expectException(CommandException::class);
        $this->expectExceptionMessage('result_conflict');
        $service->receiveResult($deviceId, $commandId, false, 'different_error', []);
    }

    public function testResultDoesNotDeadlockWithCommandRedelivery(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for the command concurrency test.');
        }
        $config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $deviceId = $this->device();
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $service = new CommandService($repository, $this->clock);
        $command = $repository->transaction(fn() => $service->forIngest($deviceId, true));
        self::assertIsArray($command);
        self::assertIsString($command['id'] ?? null);
        $resultFile = tempnam(sys_get_temp_dir(), 'tracking-command-concurrency-');
        self::assertIsString($resultFile);
        $this->pdo->beginTransaction();
        $repository->lockDevice($deviceId);
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->pdo->rollBack();
            unlink($resultFile);
            throw new \RuntimeException('Could not fork command result worker.');
        }
        if ($pid === 0) {
            try {
                $pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
                $receiver = new CommandService(new PdoCommandRepository($pdo, $this->tables), $this->clock);
                file_put_contents($resultFile, $receiver->receiveResult($deviceId, $command['id'], true, null, []));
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
                foreach ($query->fetchAll(\PDO::FETCH_COLUMN) as $sql) {
                    if (is_string($sql) && str_contains($sql, $this->tables->resolve('devices'))) {
                        $waiting = true;
                        break;
                    }
                }
                if (!$waiting) {
                    usleep(10000);
                }
            } while (!$waiting && microtime(true) < $deadline);
            self::assertTrue($waiting, 'The result must reach the held device lock.');
            self::assertSame($command, $service->forIngest($deviceId, true));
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
        self::assertSame('stored', $result);
        $check = $this->pdo->prepare('SELECT open_command_id FROM ' . $this->tables->resolve('devices') . ' WHERE id = ?');
        $check->execute([$deviceId]);
        self::assertNull($check->fetchColumn());
    }

    public function testDelayedCommandResultDoesNotCreateExtraRateBudget(): void
    {
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $now = $this->clock->now();
        $scope = str_repeat('d', 32);
        foreach ([$now->modify('+60 seconds'), $now, $now->modify('+60 seconds')] as $receivedAt) {
            self::assertNull($repository->transaction(fn() => $repository->consumeResultRateLimit($scope, $receivedAt)));
        }
        $bucket = $this->pdo->prepare('SELECT token_balance FROM ' . $this->tables->resolve('rate_limit_buckets') . ' WHERE bucket_class = ? AND scope_hash = ?');
        $bucket->execute(['command_results_device', $scope]);
        self::assertSame(7.0, (float) $bucket->fetchColumn());
    }

    public function testCommandResultRefillUsesMillisecondsAtTheMinuteBoundary(): void
    {
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $start = $this->clock->now()->modify('+900 milliseconds');
        $scope = str_repeat('m', 32);
        for ($index = 0; $index < 10; ++$index) {
            self::assertNull($repository->transaction(fn() => $repository->consumeResultRateLimit($scope, $start)));
        }
        self::assertSame(1, $repository->transaction(fn() => $repository->consumeResultRateLimit($scope, $start->modify('+59200 milliseconds'))));
        self::assertNull($repository->transaction(fn() => $repository->consumeResultRateLimit($scope, $start->modify('+60 seconds'))));
    }

    public function testCommandBurstDoesNotAccumulateRepeatedFractionalMilliseconds(): void
    {
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $start = $this->clock->now()->modify('+900 microseconds');
        $scope = str_repeat('f', 32);
        for ($index = 0; $index < 10; ++$index) {
            self::assertNull($repository->transaction(fn() => $repository->consumeResultRateLimit($scope, $start)));
        }
        self::assertSame(1, $repository->transaction(fn() => $repository->consumeResultRateLimit($scope, $start->modify('+59999 milliseconds'))));
        self::assertNull($repository->transaction(fn() => $repository->consumeResultRateLimit($scope, $start->modify('+60 seconds'))));
    }

    public function testCommandResultBucketAllowsTenRequestsAndRejectsTheEleventh(): void
    {
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $scope = str_repeat('r', 32);
        for ($index = 0; $index < 10; $index++) {
            self::assertNull($repository->transaction(fn() => $repository->consumeResultRateLimit($scope, $this->clock->now())));
        }
        $retry = $repository->transaction(fn() => $repository->consumeResultRateLimit($scope, $this->clock->now()));
        self::assertSame(60, $retry);
    }

    public function testInvalidHardwareResultIsStoredWithoutRefreshingHardwareState(): void
    {
        $deviceId = $this->device();
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $service = new CommandService($repository, $this->clock);
        $command = $repository->transaction(fn() => $service->forIngest($deviceId, false));
        self::assertIsArray($command);
        self::assertIsString($command['id'] ?? null);

        self::assertSame('stored', $service->receiveResult($deviceId, $command['id'], true, null, ['board' => 707]));
        $statement = $this->pdo->prepare('SELECT result_validation_status, result_validation_errors FROM ' . $this->tables->resolve('device_commands') . ' WHERE public_id = ?');
        $statement->execute([$command['id']]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('invalid', $row['result_validation_status']);
        self::assertSame('["invalid_hardware_result"]', $row['result_validation_errors']);
        $hardware = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('device_hardware_state') . ' WHERE device_id = ?');
        $hardware->execute([$deviceId]);
        self::assertSame(0, (int) $hardware->fetchColumn());
        self::assertSame('duplicate', $service->receiveResult($deviceId, $command['id'], true, null, ['board' => 707]));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function oversizedHardwareFields(): iterable
    {
        foreach (['hardware_instance' => 128, 'board' => 64, 'board_revision' => 64, 'mcu' => 128, 'modem' => 128, 'modem_firmware' => 255, 'firmware_version' => 64, 'firmware_build' => 255] as $key => $limit) {
            yield $key . ' longer than SQL column' => [[$key => str_repeat('ü', $limit + 1)]];
        }
        yield 'revision outside SQL range' => [['mcu_revision' => 2147483648]];
        $valid = [
            'damage_observations' => '0', 'last_damage_medium' => 0, 'last_damage_block' => '0',
            'rotated_pending' => '0', 'last_rotated_medium' => 0, 'last_rotated_block' => '0',
            'rotation_uncertain' => '0', 'last_uncertain_medium' => 0,
            'last_uncertain_block' => '0', 'rotation_intent_count' => '0', 'rotation_intent_medium' => 0,
            'rotation_intent_block' => '0', 'error' => 'none',
        ];
        yield 'history missing field' => [['history_evidence' => array_diff_key($valid, ['last_damage_block' => true])]];
        yield 'history extra field' => [['history_evidence' => [...$valid, 'extra' => '0']]];
        yield 'history uint64 overflow' => [['history_evidence' => [...$valid, 'rotated_pending' => '18446744073709551616']]];
        yield 'history leading zero' => [['history_evidence' => [...$valid, 'rotated_pending' => '01']]];
        yield 'history medium outside range' => [['history_evidence' => [...$valid, 'last_damage_medium' => 3]]];
        yield 'history zero counter with source' => [['history_evidence' => [...$valid, 'last_damage_medium' => 1]]];
        yield 'history nonzero counter without source' => [['history_evidence' => [...$valid, 'damage_observations' => '1']]];
        yield 'history nonzero counter with block but no medium' => [['history_evidence' => [...$valid, 'damage_observations' => '1', 'last_damage_block' => '1']]];
        yield 'history block outside firmware range' => [['history_evidence' => [...$valid, 'damage_observations' => '1', 'last_damage_medium' => 1, 'last_damage_block' => '35184372088832']]];
        yield 'history intent count outside segment capacity' => [['history_evidence' => [...$valid, 'rotation_intent_count' => '257', 'rotation_intent_medium' => 1, 'rotation_intent_block' => '1']]];
        yield 'history rotated count without source' => [['history_evidence' => [...$valid, 'rotated_pending' => '1']]];
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('oversizedHardwareFields')]
    public function testOversizedHardwareFieldsRetainRawResultWithoutUpdatingHardware(array $result): void
    {
        $deviceId = $this->device();
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $service = new CommandService($repository, $this->clock);
        $command = $this->ingest($repository, $service, $deviceId);
        self::assertIsString($command['id'] ?? null);
        $date = $this->clock->now()->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_hardware_state') . ' (device_id, board_target, reported_at, updated_at) VALUES (?, ?, ?, ?)')->execute([$deviceId, 'previous-board', $date, $date]);

        self::assertSame('stored', $service->receiveResult($deviceId, $command['id'], true, null, $result));
        $statement = $this->pdo->prepare('SELECT result_payload, result_validation_status FROM ' . $this->tables->resolve('device_commands') . ' WHERE public_id = ?');
        $statement->execute([$command['id']]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertIsString($row['result_payload']);
        self::assertSame($result, json_decode($row['result_payload'], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame('invalid', $row['result_validation_status']);
        $hardware = $this->pdo->query('SELECT board_target FROM ' . $this->tables->resolve('device_hardware_state'));
        self::assertNotFalse($hardware);
        self::assertSame('previous-board', $hardware->fetchColumn());
    }

    public function testHardwareFieldsAtTheirUnicodeAndNumericLimitsAreStored(): void
    {
        $deviceId = $this->device();
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $service = new CommandService($repository, $this->clock);
        $command = $this->ingest($repository, $service, $deviceId);
        self::assertIsString($command['id'] ?? null);
        $result = ['hardware_instance' => str_repeat('ü', 128), 'board' => str_repeat('ö', 64), 'board_revision' => str_repeat('ä', 64), 'mcu' => str_repeat('芯', 128), 'modem' => str_repeat('m', 128), 'modem_firmware' => str_repeat('é', 255), 'firmware_version' => str_repeat('v', 64), 'firmware_build' => str_repeat('😀', 255), 'mcu_revision' => 2147483647, 'flash_bytes' => 9007199254740991, 'psram_bytes' => 0];
        self::assertSame('stored', $service->receiveResult($deviceId, $command['id'], true, null, $result));
        $state = $repository->hardwareState($deviceId);
        self::assertNotNull($state);
        foreach ($result as $key => $value) {
            $stored = $state[$key === 'board' ? 'board_target' : $key];
            if (is_int($value)) {
                self::assertContains($stored, [$value, (string) $value]);
            } else {
                self::assertSame($value, $stored);
            }
        }
    }

    private function device(): int
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->clock->now();
        $user = $accounts->createPendingUser('command-' . bin2hex(random_bytes(4)) . '@example.test', $this->passwords->hash('owner password 12'), 'de', $now);
        $userId = $accounts->activateUser($user->id, $now)->id;
        $repository = new PdoDeviceRepository($this->pdo, $this->tables);
        $service = new DeviceService($repository, new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), $accounts, new DeviceDeletionService($repository), new LimitsConfig(10, 100), $this->clock);
        return $service->create($userId, $userId, 'Command tracker')->id;
    }

    /** @return array<string, mixed> */
    private function ingest(PdoCommandRepository $repository, CommandService $service, int $deviceId): array
    {
        $result = $repository->transaction(fn() => $service->forIngest($deviceId, false));
        if (!is_array($result)) {
            self::fail('Expected a command delivery.');
        }
        $normalized = [];
        foreach ($result as $key => $value) {
            if (!is_string($key)) {
                self::fail('Expected string command keys.');
            }
            $normalized[$key] = $value;
        }

        return $normalized;
    }

    private function migrate(): void
    {
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $store = new ProtectedFileStore($directory);
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader($store));
        (new MigrationRunner($this->pdo, $catalog, $this->tables, new SchemaMigrationsRepository($this->tables), new SqlScriptParser(), new NullSchemaPreflight()))->apply();
    }
}
