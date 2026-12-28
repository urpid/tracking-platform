<?php

declare(strict_types=1);

namespace TrackingPlatform\Activities;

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

final class PdoActivityRepository
{
    private readonly string $activitiesTable;
    private readonly string $activityPositionsTable;
    private readonly string $positionsTable;

    public function __construct(private readonly PDO $pdo, TableNameResolver $tables)
    {
        $this->activitiesTable = $tables->resolve('activities');
        $this->activityPositionsTable = $tables->resolve('activity_positions');
        $this->positionsTable = $tables->resolve('positions');
    }

    public function listPage(int $deviceId, int $limit = 100, int $offset = 0): ActivityListPage
    {
        $this->assertPagination($limit, $offset, 100, 'activity_pagination');
        $statement = $this->pdo->prepare(
            'SELECT id, public_id, device_id, created_by_user_id, client_activity_id, activity_type, status, started_at, ended_at, created_at, updated_at FROM ' . $this->activitiesTable
            . ' WHERE device_id = :device ORDER BY COALESCE(started_at, created_at) DESC, id DESC LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset,
        );
        $statement->execute(['device' => $deviceId]);
        $activities = [];
        while (($row = $this->fetch($statement)) !== null) {
            $activities[] = $this->record($row);
        }
        $hasMore = count($activities) > $limit;

        return new ActivityListPage($hasMore ? array_slice($activities, 0, $limit) : $activities, $hasMore);
    }

    public function find(int $deviceId, string $publicId): ?ActivityRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT id, public_id, device_id, created_by_user_id, client_activity_id, activity_type, status, started_at, ended_at, created_at, updated_at FROM ' . $this->activitiesTable
            . ' WHERE device_id = :device AND public_id = :public_id LIMIT 1',
        );
        $statement->execute(['device' => $deviceId, 'public_id' => $publicId]);
        $row = $this->fetch($statement);

        return $row === null ? null : $this->record($row);
    }

    public function positionsPage(int $deviceId, int $activityId, int $limit = 500, int $offset = 0): ActivityPositionPage
    {
        $this->assertPagination($limit, $offset, 500, 'activity_position_pagination');
        $statement = $this->pdo->prepare(
            'SELECT p.id, p.measured_at, p.latitude, p.longitude, p.satellites, p.hdop, ap.created_at AS linked_at FROM ' . $this->activityPositionsTable . ' ap'
            . ' INNER JOIN ' . $this->activitiesTable . ' a ON a.id = ap.activity_id AND a.device_id = :device'
            . ' INNER JOIN ' . $this->positionsTable . ' p ON p.id = ap.position_id AND p.device_id = a.device_id'
            . ' WHERE ap.activity_id = :activity AND p.usable_position = 1'
            . ' ORDER BY p.measured_at ASC, p.id ASC LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset,
        );
        $statement->execute(['device' => $deviceId, 'activity' => $activityId]);
        $positions = [];
        while (($row = $this->fetch($statement)) !== null) {
            $positions[] = $this->position($row);
        }
        $hasMore = count($positions) > $limit;

        return new ActivityPositionPage($hasMore ? array_slice($positions, 0, $limit) : $positions, $hasMore);
    }

    /** @param array<string, mixed> $row */
    private function record(array $row): ActivityRecord
    {
        $status = $this->string($row['status'] ?? null, 'activity_field');
        ActivityStatus::assert($status);

        return new ActivityRecord(
            $this->int($row['id'] ?? null, 'activity_field'),
            $this->string($row['public_id'] ?? null, 'activity_field'),
            $this->int($row['device_id'] ?? null, 'activity_field'),
            $row['created_by_user_id'] === null ? null : $this->int($row['created_by_user_id'], 'activity_field'),
            $row['client_activity_id'] === null ? null : $this->string($row['client_activity_id'], 'activity_field'),
            $this->string($row['activity_type'] ?? null, 'activity_field'),
            $status,
            $row['started_at'] === null ? null : $this->date($row['started_at']),
            $row['ended_at'] === null ? null : $this->date($row['ended_at']),
            $this->date($row['created_at']),
            $this->date($row['updated_at']),
        );
    }

    /** @param array<string, mixed> $row */
    private function position(array $row): ActivityPosition
    {
        return new ActivityPosition(
            $this->int($row['id'] ?? null, 'activity_position_field'),
            $this->date($row['measured_at'] ?? null),
            $this->float($row['latitude'] ?? null, 'activity_position_field'),
            $this->float($row['longitude'] ?? null, 'activity_position_field'),
            $this->date($row['linked_at'] ?? null),
            $row['satellites'] === null ? null : $this->int($row['satellites'], 'activity_position_field'),
            $row['hdop'] === null ? null : $this->float($row['hdop'], 'activity_position_field'),
        );
    }

    private function assertPagination(int $limit, int $offset, int $maximum, string $reason): void
    {
        if ($limit < 1 || $limit > $maximum || $offset < 0) {
            throw new ActivityException($reason);
        }
    }

    /** @return array<string, mixed>|null */
    private function fetch(PDOStatement $statement): ?array
    {
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function int(mixed $value, string $reason): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1) {
            return (int) $value;
        }
        throw new ActivityException($reason);
    }

    private function string(mixed $value, string $reason): string
    {
        if (!is_string($value) || $value === '') {
            throw new ActivityException($reason);
        }

        return $value;
    }

    private function float(mixed $value, string $reason): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }
        throw new ActivityException($reason);
    }

    private function date(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new ActivityException('activity_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new ActivityException('activity_date');
        }

        return $date;
    }
}
