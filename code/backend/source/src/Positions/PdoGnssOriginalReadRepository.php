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

use Generator;
use InvalidArgumentException;
use PDO;
use TrackingPlatform\Shared\Database\TableNameResolver;

final class PdoGnssOriginalReadRepository
{
    private readonly string $table;

    public function __construct(private readonly PDO $pdo, TableNameResolver $tables, private readonly int $pageSize = 16)
    {
        if ($pageSize < 1 || $pageSize > 16) {
            throw new InvalidArgumentException('GNSS source pages must contain one to sixteen records.');
        }
        $this->table = $tables->resolve('positions');
    }

    /** @return Generator<int, GnssOriginalRecord> */
    public function records(int $deviceId): Generator
    {
        if ($deviceId < 1) {
            throw new InvalidArgumentException('The GNSS source device must be positive.');
        }
        $frontier = $this->pdo->prepare('SELECT MAX(id) FROM ' . $this->table . ' WHERE device_id = :device');
        $frontier->execute(['device' => $deviceId]);
        $through = filter_var($frontier->fetchColumn(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($through === false) {
            return;
        }
        $lastId = 0;
        do {
            $statement = $this->pdo->prepare('SELECT id, measured_at, capture_uptime_ms, OCTET_LENGTH(raw_payload) AS wire_bytes,'
                . ' CASE WHEN OCTET_LENGTH(raw_payload) <= ' . GnssOriginalStream::MAX_WIRE_BYTES . ' THEN raw_payload ELSE NULL END AS wire'
                . ' FROM ' . $this->table . ' WHERE device_id = :device AND id <= :through AND id > :last_id'
                . " AND identity_kind = 'timestamp_uptime'"
                . " AND JSON_UNQUOTE(JSON_EXTRACT(raw_payload, '$.capture_profile')) = 'gnss-raw-v1'"
                . ' ORDER BY id ASC LIMIT ' . $this->pageSize);
            $statement->execute(['device' => $deviceId, 'through' => $through, 'last_id' => $lastId]);
            $count = 0;
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $id = filter_var($row['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $size = filter_var($row['wire_bytes'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                $uptimeValue = $row['capture_uptime_ms'];
                $uptime = is_int($uptimeValue) && $uptimeValue >= 0 ? (string) $uptimeValue : $uptimeValue;
                if ($id === false || $size === false || !is_string($row['measured_at']) ||
                    !is_string($uptime) || preg_match('/\A(?:0|[1-9][0-9]{0,19})\z/D', $uptime) !== 1 ||
                    ($row['wire'] !== null && !is_string($row['wire']))) {
                    throw new PositionReadException('gnss_source_row');
                }
                $lastId = $id;
                ++$count;
                yield new GnssOriginalRecord($id, $row['wire'], $size, $row['measured_at'], $uptime);
            }
            $statement->closeCursor();
        } while ($count === $this->pageSize);
    }
}
