<?php

declare(strict_types=1);

namespace TrackingPlatform\Devices;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOStatement;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Database\TransactionRunner;
use TrackingPlatform\Shared\Id\PublicIdGenerator;

final class PdoDeviceRepository
{
    private readonly string $devicesTable;
    private readonly string $usersTable;
    private readonly string $deviceTypesTable;
    private readonly string $tokensTable;
    private readonly string $grantsTable;
    private readonly TableNameResolver $tables;

    public function __construct(
        private readonly PDO $pdo,
        TableNameResolver $tables,
        private readonly TransactionRunner $transactions = new TransactionRunner(),
        private readonly PublicIdGenerator $publicIds = new PublicIdGenerator(),
    ) {
        $this->tables = $tables;
        $this->devicesTable = $tables->resolve('devices');
        $this->usersTable = $tables->resolve('users');
        $this->deviceTypesTable = $tables->resolve('device_types');
        $this->tokensTable = $tables->resolve('device_tokens');
        $this->grantsTable = $tables->resolve('device_access_grants');
    }

    public function transaction(callable $operation): mixed
    {
        return $this->transactions->run($this->pdo, $operation);
    }

    public function countOwnedDevicesForUpdate(int $ownerUserId): int
    {
        $statement = $this->pdo->prepare('SELECT id, status, suspended_at FROM ' . $this->usersTable . ' WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $ownerUserId]);
        $owner = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($owner)) {
            throw new DeviceException('owner_not_found');
        }
        if (($owner['status'] ?? null) !== 'active' || ($owner['suspended_at'] ?? null) !== null) {
            throw new DeviceException('owner_inactive');
        }

        $count = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->devicesTable . ' WHERE owner_user_id = :owner');
        $count->execute(['owner' => $ownerUserId]);

        return (int) $count->fetchColumn();
    }

    public function deviceTypeBelongsToOwner(int $deviceTypeId, int $ownerUserId): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM ' . $this->deviceTypesTable . ' WHERE id = :id AND owner_user_id = :owner LIMIT 1');
        $statement->execute(['id' => $deviceTypeId, 'owner' => $ownerUserId]);

        return $statement->fetchColumn() !== false;
    }

    public function insert(int $ownerUserId, ?int $deviceTypeId, string $name, ?string $description, DateTimeImmutable $now): DeviceRecord
    {
        $date = $this->formatDate($now);
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->devicesTable
            . ' (public_id, owner_user_id, device_type_id, name, description, last_contact_at, last_valid_position_id, open_command_id, created_at, updated_at)'
            . ' VALUES (:public_id, :owner, :device_type, :name, :description, NULL, NULL, NULL, :created_at, :updated_at)',
        );
        $statement->execute([
            'public_id' => $this->publicIds->generate('dev_'),
            'owner' => $ownerUserId,
            'device_type' => $deviceTypeId,
            'name' => $name,
            'description' => $description,
            'created_at' => $date,
            'updated_at' => $date,
        ]);

        $device = $this->findById((int) $this->pdo->lastInsertId());
        if ($device === null) {
            throw new DeviceException('device_create');
        }

        return $device;
    }

    public function findById(int $deviceId): ?DeviceRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT d.*, owner.email AS owner_email, device_type.name AS device_type_name FROM ' . $this->devicesTable . ' d'
            . ' INNER JOIN ' . $this->usersTable . ' owner ON owner.id = d.owner_user_id'
            . ' LEFT JOIN ' . $this->deviceTypesTable . ' device_type ON device_type.id = d.device_type_id'
            . ' WHERE d.id = :id LIMIT 1',
        );
        $statement->execute(['id' => $deviceId]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->record($row);
    }

    public function findByPublicId(string $publicId): ?DeviceRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT d.*, owner.email AS owner_email, device_type.name AS device_type_name FROM ' . $this->devicesTable . ' d'
            . ' INNER JOIN ' . $this->usersTable . ' owner ON owner.id = d.owner_user_id'
            . ' LEFT JOIN ' . $this->deviceTypesTable . ' device_type ON device_type.id = d.device_type_id'
            . ' WHERE d.public_id = :public_id LIMIT 1',
        );
        $statement->execute(['public_id' => $publicId]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->record($row);
    }

    /** @return list<DeviceRecord> */
    public function listAccessible(int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT DISTINCT d.*, owner.email AS owner_email, device_type.name AS device_type_name FROM ' . $this->devicesTable . ' d'
            . ' INNER JOIN ' . $this->usersTable . ' owner ON owner.id = d.owner_user_id AND owner.status = :owner_status AND owner.suspended_at IS NULL'
            . ' LEFT JOIN ' . $this->deviceTypesTable . ' device_type ON device_type.id = d.device_type_id'
            . ' LEFT JOIN ' . $this->grantsTable . ' g ON g.owner_user_id = d.owner_user_id AND g.grantee_user_id = :grantee AND g.revoked_at IS NULL'
            . ' AND ((g.scope_kind = :account_scope AND g.device_id IS NULL) OR (g.scope_kind = :device_scope AND g.device_id = d.id))'
            . ' WHERE d.owner_user_id = :owner OR g.id IS NOT NULL ORDER BY d.name ASC, d.public_id ASC',
        );
        $statement->execute([
            'owner_status' => 'active',
            'grantee' => $userId,
            'account_scope' => 'account',
            'device_scope' => 'device',
            'owner' => $userId,
        ]);
        $devices = [];
        while (($row = $this->fetchAssoc($statement)) !== null) {
            $devices[] = $this->record($row);
        }
        return $devices;
    }

    public function lockById(int $deviceId): ?DeviceRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->devicesTable . ' WHERE id = :id LIMIT 1 FOR UPDATE');
        $statement->execute(['id' => $deviceId]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->record($row);
    }

    public function update(int $deviceId, ?int $deviceTypeId, string $name, ?string $description, DateTimeImmutable $now): DeviceRecord
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->devicesTable . ' SET device_type_id = :device_type, name = :name, description = :description, updated_at = :updated_at WHERE id = :id',
        );
        $statement->execute([
            'device_type' => $deviceTypeId,
            'name' => $name,
            'description' => $description,
            'updated_at' => $this->formatDate($now),
            'id' => $deviceId,
        ]);
        $device = $this->findById($deviceId);
        if ($device === null) {
            throw new DeviceException('device_not_found');
        }

        return $device;
    }

    /** @return array<string, mixed>|null */
    public function activeToken(int $deviceId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, generation_no, token_prefix, token_hash FROM ' . $this->tokensTable
            . ' WHERE device_id = :device AND status = :status ORDER BY generation_no DESC LIMIT 1',
        );
        $statement->execute(['device' => $deviceId, 'status' => 'active']);
        $row = $this->fetchAssoc($statement);

        return $row;
    }

    /** @return array<string, mixed>|null */
    public function tokenByHash(string $tokenHash): ?array
    {
        $statement = $this->pdo->prepare('SELECT id, device_id, status FROM ' . $this->tokensTable . ' WHERE token_hash = :hash LIMIT 1');
        $statement->execute(['hash' => $tokenHash]);

        return $this->fetchAssoc($statement);
    }

    public function nextTokenGenerationForUpdate(int $deviceId): int
    {
        $statement = $this->pdo->prepare('SELECT COALESCE(MAX(generation_no), 0) FROM ' . $this->tokensTable . ' WHERE device_id = :device FOR UPDATE');
        $statement->execute(['device' => $deviceId]);

        return (int) $statement->fetchColumn() + 1;
    }

    public function insertToken(int $deviceId, int $generation, string $prefix, string $hash, DateTimeImmutable $now): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->tokensTable
            . ' (device_id, generation_no, token_prefix, token_hash, status, created_at, last_used_at, revoked_at, revocation_reason, replaced_by_token_id)'
            . ' VALUES (:device, :generation, :prefix, :hash, :status, :created_at, NULL, NULL, NULL, NULL)',
        );
        $statement->execute([
            'device' => $deviceId,
            'generation' => $generation,
            'prefix' => $prefix,
            'hash' => $hash,
            'status' => 'active',
            'created_at' => $this->formatDate($now),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function revokeToken(int $tokenId, ?int $replacementId, string $reason, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->tokensTable
            . ' SET status = :status, revoked_at = :revoked_at, revocation_reason = :reason, replaced_by_token_id = :replacement'
            . ' WHERE id = :id AND status = :active_status',
        );
        $statement->execute([
            'status' => 'revoked',
            'revoked_at' => $this->formatDate($now),
            'reason' => $reason,
            'replacement' => $replacementId,
            'id' => $tokenId,
            'active_status' => 'active',
        ]);
        if ($statement->rowCount() !== 1) {
            throw new DeviceException('token_not_active');
        }
    }

    public function deleteAggregate(int $deviceId): bool
    {
        $locked = $this->lockById($deviceId);
        if ($locked === null) {
            return false;
        }
        $this->deleteWhere('devices', 'id = ?', [$deviceId], true);

        return true;
    }

    /** @param list<mixed> $parameters */
    private function deleteWhere(string $logicalTable, string $where, array $parameters, bool $deviceRoot = false): void
    {
        $table = $this->tables->resolve($logicalTable);
        if (!$deviceRoot) {
            $this->pdo->prepare('DELETE FROM ' . $table . ' WHERE ' . $where)->execute($parameters);
            return;
        }

        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('devices') . ' SET open_command_id = NULL, last_valid_position_id = NULL WHERE id = ?')->execute($parameters);
        $this->deleteWhere('device_access_grants', 'scope_kind = ? AND device_id = ?', ['device', ...$parameters]);
        $this->deleteWhere('device_share_links', 'device_id = ?', $parameters);
        $this->deleteWhere('device_telemetry_module_overrides', 'device_id = ?', $parameters);
        $this->deleteWhere('device_debug_configuration', 'device_id = ?', $parameters);
        $this->deleteWhere('device_track_configuration', 'device_id = ?', $parameters);
        $this->deleteWhere('device_hardware_state', 'device_id = ?', $parameters);
        $this->deleteWhere('device_firmware_state', 'device_id = ?', $parameters);
        $this->deleteWhere('device_apn_data_state', 'device_id = ?', $parameters);
        $this->deleteWhere('apn_data_assignments', 'device_id = ?', $parameters);
        $this->deleteWhere('firmware_update_assignments', 'device_id = ?', $parameters);
        $this->deleteWhere('motion_events', 'device_id = ?', $parameters);
        $this->deleteWhere('track_adjustments', 'device_id = ?', $parameters);
        $this->deleteWhere('activity_positions', 'activity_id IN (SELECT id FROM ' . $this->tables->resolve('activities') . ' WHERE device_id = ?)', $parameters);
        $this->deleteWhere('track_positions', 'track_id IN (SELECT id FROM ' . $this->tables->resolve('tracks') . ' WHERE device_id = ?)', $parameters);
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('tracks') . ' SET superseded_by_track_id = NULL WHERE device_id = ?')->execute($parameters);
        $this->deleteWhere('position_conflicts', 'device_id = ?', $parameters);
        $this->deleteWhere('tracks', 'device_id = ?', $parameters);
        $this->deleteWhere('activities', 'device_id = ?', $parameters);
        $this->deleteWhere('positions', 'device_id = ?', $parameters);
        $this->pdo->prepare('UPDATE ' . $this->tokensTable . ' SET replaced_by_token_id = NULL WHERE device_id = ?')->execute($parameters);
        $this->deleteWhere('device_tokens', 'device_id = ?', $parameters);
        $this->deleteWhere('device_commands', 'device_id = ?', $parameters);
        $this->pdo->prepare('DELETE FROM ' . $table . ' WHERE ' . $where)->execute($parameters);
    }

    /** @param array<string, mixed> $row */
    private function record(array $row): DeviceRecord
    {
        return new DeviceRecord(
            $this->intField($row, 'id'),
            $this->stringField($row, 'public_id'),
            $this->intField($row, 'owner_user_id'),
            $row['device_type_id'] === null ? null : $this->intField($row, 'device_type_id'),
            $this->stringField($row, 'name'),
            $row['description'] === null ? null : $this->stringField($row, 'description'),
            $this->nullableDate($row['last_contact_at']),
            $row['last_valid_position_id'] === null ? null : $this->intField($row, 'last_valid_position_id'),
            $row['open_command_id'] === null ? null : $this->intField($row, 'open_command_id'),
            $this->parseDate($this->stringField($row, 'created_at')),
            $this->parseDate($this->stringField($row, 'updated_at')),
            !array_key_exists('owner_email', $row) || $row['owner_email'] === null ? null : $this->stringField($row, 'owner_email'),
            !array_key_exists('device_type_name', $row) || $row['device_type_name'] === null ? null : $this->stringField($row, 'device_type_name'),
            !array_key_exists('last_boot_report', $row) || $row['last_boot_report'] === null ? null : $this->stringField($row, 'last_boot_report'),
            !array_key_exists('last_boot_report_at', $row) || $row['last_boot_report_at'] === null ? null : $this->nullableDate($row['last_boot_report_at']),
        );
    }

    /**
     * Stores the one-shot boot report delivered by the firmware with the first
     * command poll after a reboot. Does not touch last_contact_at or
     * updated_at: the poll's own contact bookkeeping remains authoritative.
     */
    public function recordBootReport(int $deviceId, string $bootReportJson, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->devicesTable . ' SET last_boot_report = :report, last_boot_report_at = :at WHERE id = :id',
        );
        $statement->execute(['report' => $bootReportJson, 'at' => $this->formatDate($now), 'id' => $deviceId]);
    }

    /** @return array<string, mixed>|null */
    private function fetchAssoc(PDOStatement $statement): ?array
    {
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $result = [];
        foreach ($row as $key => $value) {
            if (!is_string($key)) {
                return null;
            }
            $result[$key] = $value;
        }

        return $result;
    }

    /** @param array<string, mixed> $row */
    private function intField(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1) {
            return (int) $value;
        }
        throw new DeviceException('device_field');
    }

    /** @param array<string, mixed> $row */
    private function stringField(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new DeviceException('device_field');
        }

        return $value;
    }

    private function nullableDate(mixed $value): ?DateTimeImmutable
    {
        return $value === null ? null : $this->parseDate($value);
    }

    private function parseDate(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new DeviceException('device_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new DeviceException('device_date');
        }

        return $date;
    }

    private function formatDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
