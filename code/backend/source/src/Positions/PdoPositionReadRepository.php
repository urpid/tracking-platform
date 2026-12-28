<?php

declare(strict_types=1);

namespace TrackingPlatform\Positions;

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

final class PdoPositionReadRepository
{
    private readonly string $positionsTable;
    private readonly string $devicesTable;
    private readonly string $tracksTable;
    private readonly string $recomputeJobsTable;

    public function __construct(PDO $pdo, TableNameResolver $tables, private readonly int $maxMapSourcePoints = 100000)
    {
        if ($this->maxMapSourcePoints < 1) {
            throw new \InvalidArgumentException('The map source point limit must be positive.');
        }
        $this->pdo = $pdo;
        $this->positionsTable = $tables->resolve('positions');
        $this->devicesTable = $tables->resolve('devices');
        $this->tracksTable = $tables->resolve('tracks');
        $this->recomputeJobsTable = $tables->resolve('tracking_recompute_jobs');
    }

    private readonly PDO $pdo;

    public function latestValid(int $deviceId): PositionPoint|CurrentPosition|null
    {
        $query = $this->pdo->prepare("SELECT * FROM (
            (SELECT id, measured_at, latitude, longitude, satellites, hdop FROM {$this->positionsTable}
                WHERE device_id=? AND usable_position=1 AND measured_at IS NOT NULL ORDER BY measured_at DESC,id DESC LIMIT 1)
            UNION ALL
            SELECT NULL, current_measured_at, current_latitude, current_longitude, NULL, NULL FROM {$this->devicesTable}
                WHERE id=? AND current_measured_at IS NOT NULL
            ) candidates ORDER BY measured_at DESC,id DESC LIMIT 1");
        $query->execute([$deviceId, $deviceId]);
        $row = $this->fetch($query);
        if ($row === null || $row['id'] !== null) {
            return $row === null ? null : $this->point($row);
        }
        return new CurrentPosition($this->floatValue($row['latitude']), $this->floatValue($row['longitude']), $this->dateValue($row['measured_at']));
    }

    /** @return list<PositionPoint> */
    public function history(int $deviceId, DateTimeImmutable $from, DateTimeImmutable $to, int $limit = 1000, int $offset = 0): array
    {
        return $this->historyPage($deviceId, $from, $to, $limit, $offset)->points;
    }

    public function historyPage(int $deviceId, DateTimeImmutable $from, DateTimeImmutable $to, int $limit = 1000, int $offset = 0): PositionHistoryPage
    {
        if ($limit < 1 || $limit > 1000 || $offset < 0) {
            throw new PositionReadException('history_bounds');
        }
        $statement = $this->pdo->prepare('SELECT id, measured_at, latitude, longitude, satellites, hdop FROM ' . $this->positionsTable . ' WHERE device_id = :device AND usable_position = 1 AND measured_at IS NOT NULL AND measured_at >= :from AND measured_at <= :to ORDER BY measured_at ASC, id ASC LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset);
        $statement->execute(['device' => $deviceId, 'from' => $this->format($from), 'to' => $this->format($to)]);
        $points = [];
        while (($row = $this->fetch($statement)) !== null) {
            $points[] = $this->point($row);
        }
        $hasMore = count($points) > $limit;
        return new PositionHistoryPage($hasMore ? array_slice($points, 0, $limit) : $points, $hasMore);
    }

    public function historyAfter(
        int $deviceId,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        ?DateTimeImmutable $cursorMeasuredAt = null,
        ?int $cursorPositionId = null,
        int $limit = 500,
        ?int $sourcePositionId = null,
    ): PositionHistoryPage {
        if ($limit < 1 || $limit > 5000 || ($cursorMeasuredAt === null) !== ($cursorPositionId === null) || ($cursorPositionId !== null && $cursorPositionId < 1) || ($sourcePositionId !== null && $sourcePositionId < 0)) {
            throw new PositionReadException('history_bounds');
        }
        $cursor = '';
        $parameters = ['device' => $deviceId, 'from' => $this->format($from), 'to' => $this->format($to)];
        if ($sourcePositionId !== null) {
            $cursor .= ' AND id <= :source_id';
            $parameters['source_id'] = $sourcePositionId;
        }
        if ($cursorMeasuredAt !== null && $cursorPositionId !== null) {
            $cursor .= ' AND (measured_at > :cursor_measured_after OR (measured_at = :cursor_measured_equal AND id > :cursor_id))';
            $parameters['cursor_measured_after'] = $this->format($cursorMeasuredAt);
            $parameters['cursor_measured_equal'] = $this->format($cursorMeasuredAt);
            $parameters['cursor_id'] = $cursorPositionId;
        }
        $statement = $this->pdo->prepare('SELECT id, measured_at, latitude, longitude, satellites, hdop FROM ' . $this->positionsTable . ' WHERE device_id = :device AND usable_position = 1 AND measured_at IS NOT NULL AND measured_at >= :from AND measured_at <= :to' . $cursor . ' ORDER BY measured_at ASC, id ASC LIMIT ' . ($limit + 1));
        $statement->execute($parameters);
        $points = [];
        while (($row = $this->fetch($statement)) !== null) {
            $points[] = $this->point($row);
        }
        $hasMore = count($points) > $limit;
        return new PositionHistoryPage($hasMore ? array_slice($points, 0, $limit) : $points, $hasMore);
    }

    /** Returns usable positions before the cursor, newest first. */
    public function historyBefore(int $deviceId, DateTimeImmutable $cursorMeasuredAt, int $cursorPositionId, int $limit = 500, ?int $sourcePositionId = null): PositionHistoryPage
    {
        if ($limit < 1 || $limit > 5000 || $cursorPositionId < 1 || ($sourcePositionId !== null && $sourcePositionId < 0)) {
            throw new PositionReadException('history_bounds');
        }
        $parameters = ['device' => $deviceId, 'before' => $this->format($cursorMeasuredAt), 'equal_at' => $this->format($cursorMeasuredAt), 'cursor_id' => $cursorPositionId];
        $source = '';
        if ($sourcePositionId !== null) {
            $source = ' AND id <= :source_id';
            $parameters['source_id'] = $sourcePositionId;
        }
        $statement = $this->pdo->prepare('SELECT id, measured_at, latitude, longitude, satellites, hdop FROM ' . $this->positionsTable . ' WHERE device_id = :device AND usable_position = 1 AND measured_at IS NOT NULL AND (measured_at < :before OR (measured_at = :equal_at AND id < :cursor_id))' . $source . ' ORDER BY measured_at DESC, id DESC LIMIT ' . ($limit + 1));
        $statement->execute($parameters);
        $points = [];
        while (($row = $this->fetch($statement)) !== null) {
            $points[] = $this->point($row);
        }
        $hasMore = count($points) > $limit;
        return new PositionHistoryPage($hasMore ? array_slice($points, 0, $limit) : $points, $hasMore);
    }

    /** @param list<int> $mandatoryPositionIds */
    public function historyForMap(int $deviceId, DateTimeImmutable $from, DateTimeImmutable $to, int $target = 1000, array $mandatoryPositionIds = []): PositionHistoryPage
    {
        if ($target < 2 || $target > 10000) {
            throw new PositionReadException('history_target');
        }
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            try {
                $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $this->pdo->beginTransaction();
            } catch (\Throwable $exception) {
                throw new PositionReadException('history_snapshot');
            }
        }
        try {
            $boundaryRecords = $this->boundaryRecords($deviceId, $from, $to);
            $boundaryIds = array_map(static fn(array $boundary): int => $boundary['position_id'], $boundaryRecords);
            $mandatoryPositionIds = array_values(array_unique([...$mandatoryPositionIds, ...$boundaryIds]));
            $sourceCount = $this->historyCount($deviceId, $from, $to);
            if ($sourceCount > $this->maxMapSourcePoints) {
                throw new PositionReadException('history_range_too_large');
            }
            $source = fn(): iterable => $this->historyStream($deviceId, $from, $to);
            $points = (new PositionHistoryReducer())->reduceStream($source, $sourceCount, $target, $mandatoryPositionIds);
            $pointIds = array_fill_keys(array_map(static fn(PositionPoint $point): int => $point->id, $points), true);
            $boundaries = array_values(array_filter($boundaryRecords, static fn(array $boundary): bool => isset($pointIds[$boundary['position_id']])));
            $result = new PositionHistoryPage($points, false, $sourceCount > count($points), $sourceCount, $boundaries);
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
            return $result;
        } catch (\Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($exception instanceof PositionReadException) {
                throw $exception;
            }
            throw new PositionReadException('history_snapshot');
        }
    }

    /** @return list<array{position_id:int,track_id:int,role:'track_start'|'track_end'}> */
    private function boundaryRecords(int $deviceId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $fromSql = $this->format($from);
        $toSql = $this->format($to);
        if ($fromSql !== $toSql) {
            $statement = $this->pdo->prepare(
                'SELECT t.id, t.start_position_id, t.end_position_id, t.start_at, t.end_at FROM '
                . $this->tracksTable
                . ' t WHERE t.device_id = :device AND t.status NOT IN (\'superseded\', \'invalid\') AND '
                . $this->publishedTrackSql('t')
                . ' AND (t.start_at IS NULL OR t.start_at < :to_lt OR (t.start_at = :to_eq AND t.end_at = t.start_at))'
                . ' AND (t.end_at IS NULL OR t.end_at > :from_gt OR (t.end_at = :from_eq AND t.start_at = t.end_at))',
            );
            $statement->execute([
                'device' => $deviceId,
                'from_gt' => $fromSql,
                'from_eq' => $fromSql,
                'to_lt' => $toSql,
                'to_eq' => $toSql,
            ]);
        } else {
            $statement = $this->pdo->prepare(
                'SELECT t.id, t.start_position_id, t.end_position_id, t.start_at, t.end_at FROM '
                . $this->tracksTable
                . ' t WHERE t.device_id = :device AND t.status NOT IN (\'superseded\', \'invalid\') AND '
                . $this->publishedTrackSql('t')
                . ' AND (t.start_at IS NULL OR t.start_at <= :to) AND (t.end_at IS NULL OR t.end_at >= :from)',
            );
            $statement->execute(['device' => $deviceId, 'from' => $fromSql, 'to' => $toSql]);
        }

        /** @var array{key: array{0:int,1:string,2:int,3:int}, record: array{position_id:int,track_id:int,role:'track_start'}}|null $firstStart */
        $firstStart = null;
        /** @var array{key: array{0:int,1:string,2:int,3:int}, record: array{position_id:int,track_id:int,role:'track_end'}}|null $lastEnd */
        $lastEnd = null;
        while (($row = $this->fetch($statement)) !== null) {
            $trackId = $this->intValue($row['id'] ?? null);
            $startAt = is_string($row['start_at'] ?? null) ? $row['start_at'] : null;
            $endAt = is_string($row['end_at'] ?? null) ? $row['end_at'] : null;
            if (($row['start_position_id'] ?? null) !== null) {
                $positionId = $this->intValue($row['start_position_id']);
                $startKey = [$startAt === null ? 1 : 0, $startAt ?? '', $positionId, $trackId];
                if ($firstStart === null || $startKey < $firstStart['key']) {
                    $firstStart = [
                        'key' => $startKey,
                        'record' => ['position_id' => $positionId, 'track_id' => $trackId, 'role' => 'track_start'],
                    ];
                }
            }
            if (($row['end_position_id'] ?? null) !== null) {
                $positionId = $this->intValue($row['end_position_id']);
                $endKey = [$endAt === null ? 0 : 1, $endAt ?? '', $positionId, $trackId];
                if ($lastEnd === null || $endKey > $lastEnd['key']) {
                    $lastEnd = [
                        'key' => $endKey,
                        'record' => ['position_id' => $positionId, 'track_id' => $trackId, 'role' => 'track_end'],
                    ];
                }
            }
        }

        $boundaries = [];
        if ($firstStart !== null) {
            $boundaries[] = $firstStart['record'];
        }
        if ($lastEnd !== null) {
            $boundaries[] = $lastEnd['record'];
        }
        return $boundaries;
    }

    private function publishedTrackSql(string $alias): string
    {
        return '((' . $alias . '.build_job_id IS NULL AND (' . $alias . '.pending_supersede_job_id IS NULL OR NOT EXISTS (SELECT 1 FROM ' . $this->recomputeJobsTable . ' source_publication WHERE source_publication.id = ' . $alias . '.pending_supersede_job_id AND source_publication.device_id = ' . $alias . '.device_id AND source_publication.publication_ready = 1))) OR (' . $alias . '.build_job_id IS NOT NULL AND EXISTS (SELECT 1 FROM ' . $this->recomputeJobsTable . ' target_publication WHERE target_publication.id = ' . $alias . '.build_job_id AND target_publication.device_id = ' . $alias . '.device_id AND target_publication.publication_ready = 1 AND target_publication.publication_state_json IS NOT NULL AND CAST(JSON_UNQUOTE(JSON_EXTRACT(target_publication.publication_state_json, \'$.hidden_track_id\')) AS UNSIGNED) <> ' . $alias . '.id)))';
    }

    /** @return \Generator<int, PositionPoint> */
    private function historyStream(int $deviceId, DateTimeImmutable $from, DateTimeImmutable $to): \Generator
    {
        $cursorMeasuredAt = null;
        $cursorPositionId = null;
        do {
            $page = $this->historyAfter($deviceId, $from, $to, $cursorMeasuredAt, $cursorPositionId, 500);
            foreach ($page->points as $point) {
                yield $point;
            }
            if (!$page->hasMore || $page->points === []) {
                return;
            }
            $last = $page->points[count($page->points) - 1];
            $cursorMeasuredAt = $last->measuredAt;
            $cursorPositionId = $last->id;
        } while (true);
    }

    private function historyCount(int $deviceId, DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->positionsTable . ' WHERE device_id = :device AND usable_position = 1 AND measured_at IS NOT NULL AND measured_at >= :from AND measured_at <= :to');
        $statement->execute(['device' => $deviceId, 'from' => $this->format($from), 'to' => $this->format($to)]);
        $count = $statement->fetchColumn();
        if (is_int($count)) {
            return $count;
        }
        if (is_string($count) && preg_match('/^[0-9]+$/D', $count) === 1) {
            return (int) $count;
        }
        throw new PositionReadException('history_count');
    }

    /** @return array<string, mixed>|null */
    private function fetch(PDOStatement $statement): ?array
    {
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $row */
    private function point(array $row): PositionPoint
    {
        return new PositionPoint(
            $this->intValue($row['id'] ?? null),
            $this->dateValue($row['measured_at'] ?? null),
            $this->floatValue($row['latitude'] ?? null),
            $this->floatValue($row['longitude'] ?? null),
            $row['satellites'] === null ? null : $this->intValue($row['satellites']),
            $row['hdop'] === null ? null : $this->floatValue($row['hdop']),
        );
    }

    private function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1) {
            return (int) $value;
        }
        throw new PositionReadException('position_field');
    }

    private function floatValue(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }
        throw new PositionReadException('position_field');
    }

    private function dateValue(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new PositionReadException('position_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new PositionReadException('position_date');
        }
        return $date;
    }

    private function format(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
