<?php

declare(strict_types=1);

namespace TrackingPlatform\DeviceTypes;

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

final class PdoDeviceTypeRepository
{
    private readonly string $deviceTypesTable;
    private readonly string $devicesTable;

    public function __construct(
        private readonly PDO $pdo,
        TableNameResolver $tables,
        private readonly TransactionRunner $transactions = new TransactionRunner(),
        private readonly PublicIdGenerator $publicIds = new PublicIdGenerator(),
    ) {
        $this->deviceTypesTable = $tables->resolve('device_types');
        $this->devicesTable = $tables->resolve('devices');
    }

    public function transaction(callable $operation): mixed
    {
        return $this->transactions->run($this->pdo, $operation);
    }

    /** @return list<DeviceTypeRecord> */
    public function listByOwner(int $ownerUserId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->deviceTypesTable . ' WHERE owner_user_id = :owner ORDER BY name ASC, public_id ASC');
        $statement->execute(['owner' => $ownerUserId]);
        $deviceTypes = [];
        while (($row = $this->fetchAssoc($statement)) !== null) {
            $deviceTypes[] = $this->record($row);
        }

        return $deviceTypes;
    }

    public function findByPublicId(string $publicId): ?DeviceTypeRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->deviceTypesTable . ' WHERE public_id = :public_id LIMIT 1');
        $statement->execute(['public_id' => $publicId]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->record($row);
    }

    public function lockById(int $deviceTypeId): ?DeviceTypeRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->deviceTypesTable . ' WHERE id = :id LIMIT 1 FOR UPDATE');
        $statement->execute(['id' => $deviceTypeId]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->record($row);
    }

    public function insert(int $ownerUserId, string $name, ?string $description, DateTimeImmutable $now): DeviceTypeRecord
    {
        $date = $this->formatDate($now);
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->deviceTypesTable . ' (public_id, owner_user_id, name, description, created_at, updated_at)'
            . ' VALUES (:public_id, :owner, :name, :description, :created_at, :updated_at)',
        );
        $statement->execute([
            'public_id' => $this->publicIds->generate('dty_'),
            'owner' => $ownerUserId,
            'name' => $name,
            'description' => $description,
            'created_at' => $date,
            'updated_at' => $date,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->deviceTypesTable . ' WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $this->fetchAssoc($statement);
        if ($row === null) {
            throw new DeviceTypeException('device_type_create');
        }

        return $this->record($row);
    }

    public function update(int $deviceTypeId, string $name, ?string $description, DateTimeImmutable $now): DeviceTypeRecord
    {
        $statement = $this->pdo->prepare('UPDATE ' . $this->deviceTypesTable . ' SET name = :name, description = :description, updated_at = :updated_at WHERE id = :id');
        $statement->execute(['name' => $name, 'description' => $description, 'updated_at' => $this->formatDate($now), 'id' => $deviceTypeId]);
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->deviceTypesTable . ' WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $deviceTypeId]);
        $row = $this->fetchAssoc($statement);
        if ($row === null) {
            throw new DeviceTypeException('device_type_not_found');
        }

        return $this->record($row);
    }

    public function delete(int $deviceTypeId): void
    {
        $deviceType = $this->pdo->prepare('SELECT id FROM ' . $this->deviceTypesTable . ' WHERE id = :id LIMIT 1 FOR UPDATE');
        $deviceType->execute(['id' => $deviceTypeId]);
        if ($deviceType->fetchColumn() === false) {
            throw new DeviceTypeException('device_type_not_found');
        }
        $assigned = $this->pdo->prepare('SELECT 1 FROM ' . $this->devicesTable . ' WHERE device_type_id = :device_type LIMIT 1');
        $assigned->execute(['device_type' => $deviceTypeId]);
        if ($assigned->fetchColumn() !== false) {
            throw new DeviceTypeException('device_type_in_use');
        }
        $statement = $this->pdo->prepare('DELETE FROM ' . $this->deviceTypesTable . ' WHERE id = :id');
        $statement->execute(['id' => $deviceTypeId]);
        if ($statement->rowCount() !== 1) {
            throw new DeviceTypeException('device_type_not_found');
        }
    }

    /** @return array<string, mixed>|null */
    private function fetchAssoc(PDOStatement $statement): ?array
    {
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $row */
    private function record(array $row): DeviceTypeRecord
    {
        return new DeviceTypeRecord(
            $this->intField($row, 'id'),
            $this->stringField($row, 'public_id'),
            $this->intField($row, 'owner_user_id'),
            $this->stringField($row, 'name'),
            $row['description'] === null ? null : $this->stringField($row, 'description'),
            $this->parseDate($this->stringField($row, 'created_at')),
            $this->parseDate($this->stringField($row, 'updated_at')),
        );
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
        throw new DeviceTypeException('device_type_field');
    }

    /** @param array<string, mixed> $row */
    private function stringField(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new DeviceTypeException('device_type_field');
        }

        return $value;
    }

    private function parseDate(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new DeviceTypeException('device_type_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new DeviceTypeException('device_type_date');
        }

        return $date;
    }

    private function formatDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
