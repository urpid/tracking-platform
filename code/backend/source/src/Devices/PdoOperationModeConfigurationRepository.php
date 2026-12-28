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
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Database\TransactionRunner;

final class PdoOperationModeConfigurationRepository
{
    private readonly string $configurationTable;
    private readonly string $devicesTable;
    private readonly string $commandsTable;

    public function __construct(private readonly PDO $pdo, TableNameResolver $tables, private readonly TransactionRunner $transactions = new TransactionRunner())
    {
        $this->configurationTable = $tables->resolve('device_debug_configuration');
        $this->devicesTable = $tables->resolve('devices');
        $this->commandsTable = $tables->resolve('device_commands');
    }

    /** @return array<string, mixed> */
    public function read(int $deviceId): array
    {
        $query = $this->pdo->prepare('SELECT CAST(d.desired_revision AS CHAR) desired_revision, d.operation_mode, CAST(d.applied_revision AS CHAR) applied_revision, d.applied_operation_mode, d.applied_at, c.command_payload, c.status command_status, c.completed_at, c.result_code, c.result_validation_status FROM ' . $this->configurationTable . ' d LEFT JOIN ' . $this->commandsTable . ' c ON c.id=d.last_command_id WHERE d.device_id=?');
        $query->execute([$deviceId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['desired_revision' => '0', 'operation_mode' => 'off', 'applied_revision' => null, 'applied_operation_mode' => null, 'applied_at' => null];
        }
        return $row;
    }

    public function saveDesired(int $deviceId, string $mode, DateTimeImmutable $now): void
    {
        if (!self::validMode($mode)) {
            throw new DeviceException('operation_mode_invalid');
        }
        $this->transactions->run($this->pdo, function () use ($deviceId, $mode, $now): void {
            $lock = $this->pdo->prepare('SELECT id FROM ' . $this->devicesTable . ' WHERE id=? FOR UPDATE');
            $lock->execute([$deviceId]);
            if ($lock->fetchColumn() === false) {
                throw new DeviceException('device_not_found');
            }
            $date = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
            $insert = $this->pdo->prepare('INSERT INTO ' . $this->configurationTable . ' (device_id,updated_at) VALUES (?,?) ON DUPLICATE KEY UPDATE device_id=VALUES(device_id)');
            $insert->execute([$deviceId, $date]);
            // SQL increments uint64 exactly; PHP/JSON carry revisions as decimal strings.
            $update = $this->pdo->prepare('UPDATE ' . $this->configurationTable . ' SET desired_revision=desired_revision+1,operation_mode=?,updated_at=? WHERE device_id=? AND desired_revision<18446744073709551615');
            $update->execute([$mode, $date, $deviceId]);
            if ($update->rowCount() !== 1) {
                throw new DeviceException('operation_mode_revision_exhausted');
            }
        });
    }

    /** Caller holds the device lock.
     * @return array<string, mixed>|null
     */
    public function duePayload(int $deviceId, DateTimeImmutable $now): ?array
    {
        $state = $this->read($deviceId);
        if ($state['desired_revision'] === '0' || $state['desired_revision'] === $state['applied_revision']) {
            return null;
        }
        $previous = json_decode(is_string($state['command_payload'] ?? null) ? $state['command_payload'] : '{}', true, 8, JSON_THROW_ON_ERROR);
        if (is_array($previous) && ($previous['operation_revision'] ?? null) === $state['desired_revision'] && is_string($state['completed_at'] ?? null)) {
            $completed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $state['completed_at'], new DateTimeZone('UTC'));
            if ($completed !== false && $completed->modify('+300 seconds') > $now) {
                return null; // Failed/timed-out attempts do not monopolize the command slot.
            }
        }
        return ['operation_revision' => $state['desired_revision'], 'operation_mode' => $state['operation_mode']];
    }

    public function attempted(int $deviceId, int $commandId): void
    {
        $query = $this->pdo->prepare('UPDATE ' . $this->configurationTable . ' d JOIN ' . $this->commandsTable . ' c ON c.device_id=d.device_id AND c.id=? SET d.last_command_id=c.id WHERE d.device_id=?');
        $query->execute([$commandId, $deviceId]);
        if ($query->rowCount() !== 1) {
            throw new DeviceException('operation_mode_command_scope');
        }
    }

    /** Called in the command-result transaction after exact result validation.
     * @param array<string, mixed> $payload
     */
    public function applied(int $deviceId, array $payload, DateTimeImmutable $now): void
    {
        $query = $this->pdo->prepare('UPDATE ' . $this->configurationTable . ' SET applied_revision=CAST(? AS UNSIGNED),applied_operation_mode=?,applied_at=? WHERE device_id=? AND (applied_revision IS NULL OR applied_revision<=CAST(? AS UNSIGNED))');
        $query->execute([$payload['operation_revision'], $payload['operation_mode'], $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v'), $deviceId, $payload['operation_revision']]);
    }

    private static function validMode(string $mode): bool
    {
        return in_array($mode, ['off', 'heartbeat', 'debug', 'debug_awake'], true);
    }
}
