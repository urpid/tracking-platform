<?php

declare(strict_types=1);

namespace TrackingPlatform\ApnData;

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

final class PdoApnDataRepository
{
    public function __construct(private readonly PDO $pdo, private readonly TableNameResolver $tables, private readonly TransactionRunner $transactions = new TransactionRunner(), private readonly PublicIdGenerator $ids = new PublicIdGenerator()) {}

    /**
     * @template T
     * @param callable(PDO): T $operation
     * @return T
     */
    public function transaction(callable $operation): mixed
    {
        return $this->transactions->run($this->pdo, $operation);
    }

    public function insertRelease(int $actor, GtapPackage $package, string $filename, string $storageKey, ?string $notes, DateTimeImmutable $now): ApnDataRelease
    {
        $sql = 'INSERT INTO ' . $this->tables->resolve('apn_data_releases')
            . ' (public_id, status, logic_sha256, provider_schema, apn_version, carrier_version, dataset_sha256, package_sha256, payload_sha256, package_size_bytes, payload_size_bytes, apn_rows, carrier_rows, manifest_json, original_filename, storage_key, release_notes, created_by_user_id, created_at, updated_at)'
            . ' VALUES (:public, \'draft\', :logic, :schema, :apn, :carrier, :dataset, :package, :payload, :size, :payload_size, :apn_rows, :carrier_rows, :manifest, :filename, :storage, :notes, :actor, :created, :updated)';
        $this->pdo->prepare($sql)->execute([
            'public' => $this->ids->generate('apr_'), 'logic' => hex2bin($package->logicSha256), 'schema' => $package->providerSchema,
            'apn' => $package->apnVersion, 'carrier' => $package->carrierVersion, 'dataset' => hex2bin($package->datasetSha256),
            'package' => hex2bin($package->packageSha256), 'payload' => hex2bin($package->payloadSha256), 'size' => strlen($package->bytes),
            'payload_size' => $package->payloadSize, 'apn_rows' => $package->apnRows, 'carrier_rows' => $package->carrierRows,
            'manifest' => $package->manifestJson, 'filename' => $filename, 'storage' => $storageKey, 'notes' => $notes, 'actor' => $actor,
            'created' => $this->date($now), 'updated' => $this->date($now),
        ]);
        return $this->release((int) $this->pdo->lastInsertId(), true) ?? throw new ApnDataException('apn_release_create');
    }

    public function release(int|string $id, bool $internal = false, bool $lock = false): ?ApnDataRelease
    {
        $query = $this->pdo->prepare('SELECT * FROM ' . $this->tables->resolve('apn_data_releases') . ' WHERE ' . ($internal ? 'id' : 'public_id') . ' = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute(['id' => $id]);
        $row = $this->row($query);
        return $row === null ? null : $this->releaseRecord($row);
    }

    /** @return list<ApnDataRelease> */
    public function releases(?int $deviceId = null): array
    {
        $query = $this->pdo->prepare('SELECT r.* FROM ' . $this->tables->resolve('apn_data_releases') . ' r'
            . ($deviceId === null ? '' : ' INNER JOIN ' . $this->tables->resolve('device_apn_data_state') . ' s ON r.logic_sha256 = s.logic_sha256 AND r.provider_schema = s.provider_schema WHERE s.device_id = :device AND r.status = \'published\'')
            . ' ORDER BY r.created_at DESC, r.id DESC');
        $query->execute($deviceId === null ? [] : ['device' => $deviceId]);
        $result = [];
        while (($row = $this->row($query)) !== null) {
            $result[] = $this->releaseRecord($row);
        }
        return $result;
    }

    public function changeStatus(int $id, int $actor, string $status, DateTimeImmutable $now): void
    {
        $column = $status === 'published' ? 'published' : 'withdrawn';
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('apn_data_releases') . ' SET status = :status, ' . $column . '_by_user_id = :actor, ' . $column . '_at = :at, updated_at = :updated WHERE id = :id')
            ->execute(['status' => $status, 'actor' => $actor, 'at' => $this->date($now), 'updated' => $this->date($now), 'id' => $id]);
    }

    public function deviceOwner(int $deviceId, bool $lock = false): ?int
    {
        $query = $this->pdo->prepare('SELECT owner_user_id FROM ' . $this->tables->resolve('devices') . ' WHERE id = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute(['id' => $deviceId]);
        $value = $query->fetchColumn();
        return $value === false ? null : (int) $value;
    }

    public function descriptor(int $deviceId): ?ApnDataDescriptor
    {
        $query = $this->pdo->prepare('SELECT * FROM ' . $this->tables->resolve('device_apn_data_state') . ' WHERE device_id = :device LIMIT 1');
        $query->execute(['device' => $deviceId]);
        $row = $this->row($query);
        return $row === null ? null : new ApnDataDescriptor(bin2hex($this->string($row, 'logic_sha256')), $this->integer($row, 'provider_schema'), $this->string($row, 'source'), $row['package_sha256'] === null ? null : bin2hex($this->string($row, 'package_sha256')), bin2hex($this->string($row, 'dataset_sha256')), $this->integer($row, 'apn_version'), $this->integer($row, 'carrier_version'));
    }

    public function storeDescriptor(int $deviceId, ?ApnDataDescriptor $descriptor, DateTimeImmutable $now): void
    {
        $table = $this->tables->resolve('device_apn_data_state');
        if ($descriptor === null) {
            $this->pdo->prepare('DELETE FROM ' . $table . ' WHERE device_id = :device')->execute(['device' => $deviceId]);
            return;
        }
        $this->pdo->prepare('INSERT INTO ' . $table . ' (device_id, logic_sha256, provider_schema, source, package_sha256, dataset_sha256, apn_version, carrier_version, reported_at) VALUES (:device, :logic, :schema, :source, :package, :dataset, :apn, :carrier, :reported)'
            . ' ON DUPLICATE KEY UPDATE logic_sha256 = VALUES(logic_sha256), provider_schema = VALUES(provider_schema), source = VALUES(source), package_sha256 = VALUES(package_sha256), dataset_sha256 = VALUES(dataset_sha256), apn_version = VALUES(apn_version), carrier_version = VALUES(carrier_version), reported_at = VALUES(reported_at)')
            ->execute(['device' => $deviceId, 'logic' => hex2bin($descriptor->logicSha256), 'schema' => $descriptor->providerSchema, 'source' => $descriptor->source, 'package' => $descriptor->packageSha256 === null ? null : hex2bin($descriptor->packageSha256), 'dataset' => hex2bin($descriptor->datasetSha256), 'apn' => $descriptor->apnVersion, 'carrier' => $descriptor->carrierVersion, 'reported' => $this->date($now)]);
    }

    /** @return array{status: string, error: ?string}|null */
    public function latestRemoval(int $deviceId): ?array
    {
        $query = $this->pdo->prepare("SELECT status, result_code, result_validation_status FROM " . $this->tables->resolve('device_commands') . " WHERE device_id=? AND command_type='apn_data_remove' ORDER BY id DESC LIMIT 1");
        $query->execute([$deviceId]);
        $row = $this->row($query);
        if ($row === null) {
            return null;
        }
        if ($row['result_validation_status'] === 'invalid') {
            return ['status' => 'failed', 'error' => 'invalid_apn_data_result'];
        }
        return ['status' => $this->string($row, 'status'), 'error' => $row['result_code'] === null ? null : $this->string($row, 'result_code')];
    }

    public function insertAssignment(string $publicId, int $deviceId, int $releaseId, int $actor, int $commandId, string $policy, DateTimeImmutable $now): void
    {
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('apn_data_assignments') . ' (public_id, device_id, apn_data_release_id, initiated_by_user_id, command_id, update_policy, status, created_at, updated_at) VALUES (:public, :device, :release, :actor, :command, :policy, \'command_created\', :created, :updated)')
            ->execute(['public' => $publicId, 'device' => $deviceId, 'release' => $releaseId, 'actor' => $actor, 'command' => $commandId, 'policy' => $policy, 'created' => $this->date($now), 'updated' => $this->date($now)]);
    }

    public function assignment(int $deviceId, string $publicId, bool $byCommand = false, bool $lock = false): ?ApnDataAssignment
    {
        $query = $this->pdo->prepare('SELECT a.* FROM ' . $this->tables->resolve('apn_data_assignments') . ' a'
            . ($byCommand ? ' INNER JOIN ' . $this->tables->resolve('device_commands') . ' c ON c.id = a.command_id AND c.device_id = a.device_id' : '')
            . ' WHERE a.device_id = :device AND ' . ($byCommand ? 'c.public_id' : 'a.public_id') . ' = :public LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute(['device' => $deviceId, 'public' => $publicId]);
        $row = $this->row($query);
        return $row === null ? null : $this->assignmentRecord($row);
    }

    /** @return list<ApnDataAssignment> */
    public function assignments(int $deviceId): array
    {
        $query = $this->pdo->prepare('SELECT * FROM ' . $this->tables->resolve('apn_data_assignments') . ' WHERE device_id = :device ORDER BY created_at DESC, id DESC');
        $query->execute(['device' => $deviceId]);
        $result = [];
        while (($row = $this->row($query)) !== null) {
            $result[] = $this->assignmentRecord($row);
        }
        return $result;
    }

    public function markDownloadStarted(int $assignmentId, DateTimeImmutable $now): void
    {
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('apn_data_assignments') . ' SET status = \'downloading\', download_started_at = COALESCE(download_started_at, :started), updated_at = :updated WHERE id = :id AND status IN (\'command_created\', \'delivered\', \'downloading\')')
            ->execute(['id' => $assignmentId, 'started' => $this->date($now), 'updated' => $this->date($now)]);
    }

    public function complete(int $assignmentId, bool $success, ?string $error, DateTimeImmutable $now): void
    {
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('apn_data_assignments') . ' SET status = :status, failure_code = :failure, completed_at = :completed, updated_at = :updated WHERE id = :id')
            ->execute(['id' => $assignmentId, 'status' => $success ? 'successful' : 'failed', 'failure' => $error, 'completed' => $this->date($now), 'updated' => $this->date($now)]);
    }

    /** @return array<string, mixed>|null */
    private function row(PDOStatement $query): ?array
    {
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $row */
    private function releaseRecord(array $row): ApnDataRelease
    {
        return new ApnDataRelease($this->integer($row, 'id'), $this->string($row, 'public_id'), $this->string($row, 'status'), bin2hex($this->string($row, 'logic_sha256')), $this->integer($row, 'provider_schema'), $this->integer($row, 'apn_version'), $this->integer($row, 'carrier_version'), bin2hex($this->string($row, 'dataset_sha256')), bin2hex($this->string($row, 'package_sha256')), $this->integer($row, 'package_size_bytes'), $this->string($row, 'original_filename'), $this->string($row, 'storage_key'), $row['release_notes'] === null ? null : $this->string($row, 'release_notes'));
    }

    /** @param array<string, mixed> $row */
    private function assignmentRecord(array $row): ApnDataAssignment
    {
        return new ApnDataAssignment($this->integer($row, 'id'), $this->string($row, 'public_id'), $this->integer($row, 'device_id'), $this->integer($row, 'apn_data_release_id'), $this->integer($row, 'command_id'), $this->string($row, 'status'), $this->string($row, 'update_policy'), $row['failure_code'] === null ? null : $this->string($row, 'failure_code'), $this->string($row, 'created_at'), $row['download_started_at'] === null ? null : $this->string($row, 'download_started_at'), $row['completed_at'] === null ? null : $this->string($row, 'completed_at'));
    }

    /** @param array<string, mixed> $row */
    private function string(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        return is_string($value) ? $value : throw new ApnDataException('apn_field');
    }

    /** @param array<string, mixed> $row */
    private function integer(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value) || (is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1)) {
            return (int) $value;
        }
        throw new ApnDataException('apn_field');
    }

    private function date(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
