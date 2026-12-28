<?php

declare(strict_types=1);

namespace TrackingPlatform\Commands;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use TrackingPlatform\ApnData\ApnDataDescriptor;
use TrackingPlatform\ApnData\PdoApnDataRepository;
use DateTimeZone;
use PDO;
use PDOStatement;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Database\TransactionRunner;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Json\CanonicalJson;

final class PdoCommandRepository
{
    private readonly string $commandsTable;
    private readonly string $devicesTable;
    private readonly string $hardwareTable;
    private readonly string $firmwareStateTable;
    private readonly string $rateLimitsTable;
    private readonly string $firmwareAssignmentsTable;
    private readonly string $apnAssignmentsTable;

    public function __construct(private readonly PDO $pdo, private readonly TableNameResolver $tables, private readonly PublicIdGenerator $publicIds = new PublicIdGenerator(), private readonly TransactionRunner $transactions = new TransactionRunner(), private readonly CommandTimeoutPolicy $timeouts = new CommandTimeoutPolicy(), private readonly CanonicalJson $canonicalJson = new CanonicalJson(true))
    {
        $this->commandsTable = $tables->resolve('device_commands');
        $this->devicesTable = $tables->resolve('devices');
        $this->hardwareTable = $tables->resolve('device_hardware_state');
        $this->firmwareStateTable = $tables->resolve('device_firmware_state');
        $this->rateLimitsTable = $tables->resolve('rate_limit_buckets');
        $this->firmwareAssignmentsTable = $tables->resolve('firmware_update_assignments');
        $this->apnAssignmentsTable = $tables->resolve('apn_data_assignments');
    }

    public function transaction(callable $operation): mixed
    {
        return $this->transactions->run($this->pdo, $operation);
    }

    /** @return array<string, mixed>|null */
    public function lockDevice(int $deviceId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->devicesTable . ' WHERE id = :id LIMIT 1 FOR UPDATE');
        $statement->execute(['id' => $deviceId]);
        return $this->fetchAssoc($statement);
    }

    /** @return array<string, mixed>|null */
    public function openCommand(int $deviceId, int $commandId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->commandsTable . ' WHERE id = :id AND device_id = :device LIMIT 1 FOR UPDATE');
        $statement->execute(['id' => $commandId, 'device' => $deviceId]);
        return $this->fetchAssoc($statement);
    }

    /** @return array<string, mixed>|null */
    public function commandByPublicId(int $deviceId, string $publicId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->commandsTable . ' WHERE device_id = :device AND public_id = :public_id LIMIT 1 FOR UPDATE');
        $statement->execute(['device' => $deviceId, 'public_id' => $publicId]);
        return $this->fetchAssoc($statement);
    }

    /** @param array<string, mixed> $payload */
    public function createCommand(int $deviceId, ?int $createdByUserId, string $type, array $payload, DateTimeImmutable $now): CommandDelivery
    {
        $publicId = $this->publicIds->generate('cmd_');
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->commandsTable
            . ' (public_id, device_id, created_by_user_id, command_type, command_payload, status, created_at, delivered_at, completed_at, timeout_at, result_success, result_code, result_payload, result_validation_status, result_validation_errors, result_received_at, result_payload_hash, updated_at)'
            . ' VALUES (:public_id, :device, :created_by, :type, :payload, :status, :created_at, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, :updated_at)',
        );
        $date = $this->formatDate($now);
        $statement->execute([
            'public_id' => $publicId,
            'device' => $deviceId,
            'created_by' => $createdByUserId,
            'type' => $type,
            'payload' => $json,
            'status' => 'pending',
            'created_at' => $date,
            'updated_at' => $date,
        ]);
        $commandId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('UPDATE ' . $this->devicesTable . ' SET open_command_id = :command, updated_at = :updated_at WHERE id = :device')->execute([
            'command' => $commandId,
            'updated_at' => $date,
            'device' => $deviceId,
        ]);
        return new CommandDelivery($publicId, $type, $payload, $commandId);
    }

    public function markDelivered(int $commandId, DateTimeImmutable $now, ?string $commandType = null): void
    {
        $timeoutSeconds = $commandType === null ? null : $this->timeouts->secondsFor($commandType);
        $timeoutAt = $timeoutSeconds === null ? null : $this->formatDate($now->modify('+' . $timeoutSeconds . ' seconds'));
        $statement = $this->pdo->prepare('UPDATE ' . $this->commandsTable . ' SET status = :status, delivered_at = COALESCE(delivered_at, :delivered_at), timeout_at = COALESCE(timeout_at, :timeout_at), updated_at = :updated_at WHERE id = :id AND status = :pending');
        $date = $this->formatDate($now);
        $statement->execute(['status' => 'delivered', 'delivered_at' => $date, 'timeout_at' => $timeoutAt, 'updated_at' => $date, 'id' => $commandId, 'pending' => 'pending']);
        if ($commandType === 'apn_data_update') {
            $this->pdo->prepare('UPDATE ' . $this->apnAssignmentsTable . ' SET status = :status, delivered_at = COALESCE(delivered_at, :delivered), updated_at = :updated WHERE command_id = :command AND status = :created')->execute(['status' => 'delivered', 'delivered' => $date, 'updated' => $date, 'command' => $commandId, 'created' => 'command_created']);
        }
        if ($commandType === 'firmware_update') {
            $this->pdo->prepare('UPDATE ' . $this->firmwareAssignmentsTable . ' SET status = :status, delivered_at = COALESCE(delivered_at, :delivered_at), updated_at = :updated_at WHERE command_id = :command AND status IN (\'pending\', \'command_created\')')->execute(['status' => 'delivered', 'delivered_at' => $date, 'updated_at' => $date, 'command' => $commandId]);
        }
    }

    public function recordPollContact(int $deviceId, DateTimeImmutable $now): void
    {
        $query = $this->pdo->prepare('UPDATE ' . $this->devicesTable . ' SET last_contact_at=:contact WHERE id=:device');
        $query->execute(['contact' => $this->formatDate($now), 'device' => $deviceId]);
    }

    public function storeResult(int $deviceId, int $commandId, bool $success, ?string $error, ?string $resultJson, string $resultHash, DateTimeImmutable $now, string $validationStatus = 'valid', ?string $validationErrors = null): string
    {
        $command = $this->openCommand($deviceId, $commandId);
        if ($command === null) {
            throw new CommandException('command_not_found');
        }
        $status = $success ? 'successful' : 'failed';
        $existingStatus = $command['status'] ?? null;
        if (is_string($existingStatus) && in_array($existingStatus, ['successful', 'failed', 'timed_out'], true)) {
            $existingSuccess = $command['result_success'] ?? null;
            $existingSuccess = $existingSuccess === true || $existingSuccess === 1 || $existingSuccess === '1';
            if (($command['result_payload_hash'] ?? null) === $resultHash && $existingSuccess === $success && ($command['result_code'] ?? null) === $error) {
                return 'duplicate';
            }
            // Draft installations may contain hashes from the pre-JCS serializer.
            // Compare their stored raw payload without mutating the historical row.
            if ($existingSuccess === $success && ($command['result_code'] ?? null) === $error && $this->storedPayloadMatchesHash($command['result_payload'] ?? null, $resultHash)) {
                return 'duplicate';
            }
            throw new CommandException('result_conflict');
        }
        $date = $this->formatDate($now);
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->commandsTable . ' SET result_success = :success, result_code = :error, result_payload = :payload, result_validation_status = :validation, result_validation_errors = :validation_errors, result_received_at = :received, result_payload_hash = :hash, status = :status, completed_at = :completed, updated_at = :updated WHERE id = :id AND device_id = :device',
        );
        $statement->execute([
            'success' => $success ? 1 : 0,
            'error' => $error,
            'payload' => $resultJson,
            'validation' => $validationStatus,
            'validation_errors' => $validationErrors,
            'received' => $date,
            'hash' => $resultHash,
            'status' => $status,
            'completed' => $date,
            'updated' => $date,
            'id' => $commandId,
            'device' => $deviceId,
        ]);
        $this->pdo->prepare('UPDATE ' . $this->devicesTable . ' SET open_command_id = NULL, updated_at = :updated WHERE id = :device AND open_command_id = :command')->execute(['updated' => $date, 'device' => $deviceId, 'command' => $commandId]);
        return 'stored';
    }

    private function storedPayloadMatchesHash(mixed $payload, string $expectedHash): bool
    {
        if ($payload === null) {
            return hash_equals(hash('sha256', '', true), $expectedHash);
        }
        if (!is_string($payload)) {
            return false;
        }
        try {
            return hash_equals(hash('sha256', $this->canonicalJson->encode($this->canonicalJson->decode($payload)), true), $expectedHash);
        } catch (\Throwable) {
            return false;
        }
    }

    public function consumeResultRateLimit(string $scopeHash, DateTimeImmutable $now): ?int
    {
        return $this->consumeCommandBudget($scopeHash, $now, 'command_results_device', 10, 60);
    }

    public function consumePollRateLimit(string $scopeHash, DateTimeImmutable $now): ?int
    {
        return $this->consumeCommandBudget($scopeHash, $now, 'command_poll_device', 4, 30);
    }

    private function consumeCommandBudget(string $scopeHash, DateTimeImmutable $now, string $class, int $initialCapacity, int $refillSeconds): ?int
    {
        $date = $this->formatDate($now);
        $insert = $this->pdo->prepare('INSERT INTO ' . $this->rateLimitsTable . ' (bucket_class, scope_hash, token_balance, capacity, refill_per_second, last_refilled_at, updated_at) VALUES (:class, :scope, :initial, :capacity, :refill, :last, :updated) ON DUPLICATE KEY UPDATE bucket_class = VALUES(bucket_class)');
        $insert->execute(['class' => $class, 'scope' => $scopeHash, 'initial' => $initialCapacity, 'capacity' => $initialCapacity, 'refill' => 1 / $refillSeconds, 'last' => $date, 'updated' => $date]);
        $select = $this->pdo->prepare('SELECT token_balance, capacity, refill_per_second, last_refilled_at FROM ' . $this->rateLimitsTable . ' WHERE bucket_class = :class AND scope_hash = :scope FOR UPDATE');
        $select->execute(['class' => $class, 'scope' => $scopeHash]);
        $row = $this->fetchAssoc($select);
        if ($row === null) {
            throw new CommandException('command_rate_limit');
        }
        $last = $this->date($row['last_refilled_at'] ?? null);
        $date = $this->formatDate($now < $last ? $last : $now);
        $capacity = $this->number($row['capacity'] ?? null, (float) $initialCapacity);
        $elapsed = max(0.0, $now->getTimestamp() - $last->getTimestamp() + ((int) $now->format('v') - (int) $last->format('v')) / 1000);
        $balance = min($capacity, $this->number($row['token_balance'] ?? null, 0.0) + $elapsed / $refillSeconds);
        if ($balance < 1) {
            return max(1, (int) ceil((1 - $balance) * $refillSeconds));
        }
        $update = $this->pdo->prepare('UPDATE ' . $this->rateLimitsTable . ' SET token_balance = :balance, last_refilled_at = :last, updated_at = :updated WHERE bucket_class = :class AND scope_hash = :scope');
        $update->execute(['balance' => $balance - 1, 'last' => $date, 'updated' => $date, 'class' => $class, 'scope' => $scopeHash]);
        return null;
    }

    public function markTimedOut(int $deviceId, int $commandId, DateTimeImmutable $now): void
    {
        $date = $this->formatDate($now);
        $this->pdo->prepare('UPDATE ' . $this->commandsTable . ' SET status = :status, completed_at = :completed, updated_at = :updated WHERE id = :id AND device_id = :device AND status IN (\'pending\', \'delivered\')')->execute(['status' => 'timed_out', 'completed' => $date, 'updated' => $date, 'id' => $commandId, 'device' => $deviceId]);
        $this->pdo->prepare('UPDATE ' . $this->devicesTable . ' SET open_command_id = NULL, updated_at = :updated WHERE id = :device AND open_command_id = :command')->execute(['updated' => $date, 'device' => $deviceId, 'command' => $commandId]);
        $this->pdo->prepare('UPDATE ' . $this->apnAssignmentsTable . ' SET status = :status, failure_code = :failure, completed_at = :completed, updated_at = :updated WHERE device_id = :device AND command_id = :command AND status IN (\'command_created\', \'delivered\', \'downloading\')')->execute(['status' => 'failed', 'failure' => 'command_timeout', 'completed' => $date, 'updated' => $date, 'device' => $deviceId, 'command' => $commandId]);
        $this->pdo->prepare('UPDATE ' . $this->firmwareAssignmentsTable . ' SET status = :status, failure_code = :failure, completed_at = :completed, updated_at = :updated WHERE device_id = :device AND command_id = :command AND status IN (\'pending\', \'command_created\', \'delivered\', \'downloading\', \'installing\')')->execute(['status' => 'failed', 'failure' => 'command_timeout', 'completed' => $date, 'updated' => $date, 'device' => $deviceId, 'command' => $commandId]);
    }

    /** @return array<string, mixed>|null */
    public function hardwareState(int $deviceId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->hardwareTable . ' WHERE device_id = :device LIMIT 1');
        $statement->execute(['device' => $deviceId]);
        return $this->fetchAssoc($statement);
    }

    public function firmwareStateUpdatedAt(int $deviceId): ?string
    {
        $statement = $this->pdo->prepare('SELECT updated_at FROM ' . $this->firmwareStateTable . ' WHERE device_id = :device LIMIT 1');
        $statement->execute(['device' => $deviceId]);
        $value = $statement->fetchColumn();

        return $value === false ? null : (is_string($value) ? $value : throw new CommandException('command_date'));
    }

    /** @param array<string, mixed> $result */
    public function applyHardwareReport(int $deviceId, array $result, DateTimeImmutable $now): void
    {
        $date = $this->formatDate($now);
        $values = [
            'hardware_instance' => $result['hardware_instance'] ?? null,
            'board_target' => $result['board'] ?? null,
            'board_revision' => $result['board_revision'] ?? null,
            'mcu' => $result['mcu'] ?? null,
            'mcu_revision' => $result['mcu_revision'] ?? null,
            'flash_bytes' => $result['flash_bytes'] ?? null,
            'psram_bytes' => $result['psram_bytes'] ?? null,
            'modem' => $result['modem'] ?? null,
            'modem_firmware' => $result['modem_firmware'] ?? null,
            'firmware_version' => $result['firmware_version'] ?? null,
            'firmware_build' => $result['firmware_build'] ?? null,
            'history_evidence_json' => isset($result['history_evidence']) ? json_encode($result['history_evidence'], JSON_THROW_ON_ERROR) : null,
        ];
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->hardwareTable . ' (device_id, hardware_instance, board_target, board_revision, mcu, mcu_revision, flash_bytes, psram_bytes, modem, modem_firmware, firmware_version, firmware_build, history_evidence_json, reported_at, updated_at)'
            . ' VALUES (:device, :hardware_instance, :board_target, :board_revision, :mcu, :mcu_revision, :flash_bytes, :psram_bytes, :modem, :modem_firmware, :firmware_version, :firmware_build, :history_evidence_json, :reported_at, :updated_at)'
            . ' ON DUPLICATE KEY UPDATE hardware_instance = VALUES(hardware_instance), board_target = VALUES(board_target), board_revision = VALUES(board_revision), mcu = VALUES(mcu), mcu_revision = VALUES(mcu_revision), flash_bytes = VALUES(flash_bytes), psram_bytes = VALUES(psram_bytes), modem = VALUES(modem), modem_firmware = VALUES(modem_firmware), firmware_version = VALUES(firmware_version), firmware_build = VALUES(firmware_build), history_evidence_json = COALESCE(VALUES(history_evidence_json), history_evidence_json), reported_at = VALUES(reported_at), updated_at = VALUES(updated_at)',
        );
        $statement->execute(['device' => $deviceId, ...$values, 'reported_at' => $date, 'updated_at' => $date]);
        $this->storeApnDescriptor($deviceId, isset($result['apn_data']) ? ApnDataDescriptor::parse($result['apn_data']) : null, $now);
    }

    public function storeApnDescriptor(int $deviceId, ?ApnDataDescriptor $descriptor, DateTimeImmutable $now): void
    {
        (new PdoApnDataRepository($this->pdo, $this->tables))->storeDescriptor($deviceId, $descriptor, $now);
    }

    /** @return array<string, mixed>|null */
    private function fetchAssoc(PDOStatement $statement): ?array
    {
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function formatDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    private function date(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new CommandException('command_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new CommandException('command_date');
        }
        return $date;
    }

    private function number(mixed $value, float $default): float
    {
        if ($value === null) {
            return $default;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }
        throw new CommandException('command_rate_limit');
    }
}
