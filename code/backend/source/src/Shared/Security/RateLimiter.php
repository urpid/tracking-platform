<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Security;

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

final class RateLimiter
{
    private readonly string $table;
    private readonly string $slidingEventsTable;

    public function __construct(private readonly PDO $pdo, TableNameResolver $tables)
    {
        $this->table = $tables->resolve('rate_limit_buckets');
        $this->slidingEventsTable = $tables->resolve('rate_limit_events');
    }

    /** @return array{allowed: bool, retry_after: int} */
    public function consume(string $bucketClass, string $scopeHash, int $capacity, float $refillPerSecond, DateTimeImmutable $now): array
    {
        if (strlen($scopeHash) !== 32 || $capacity < 1 || !is_finite($refillPerSecond) || $refillPerSecond <= 0
            || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $bucketClass) !== 1) {
            throw new \InvalidArgumentException('Invalid rate limit configuration.');
        }
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $timestamp = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
            $insert = $this->pdo->prepare('INSERT INTO ' . $this->table
                . ' (bucket_class,scope_hash,token_balance,capacity,refill_per_second,last_refilled_at,updated_at) VALUES (?,?,?,?,?,?,?)'
                . ' ON DUPLICATE KEY UPDATE bucket_class=VALUES(bucket_class)');
            $insert->execute([$bucketClass, $scopeHash, $capacity, $capacity, $refillPerSecond, $timestamp, $timestamp]);
            $select = $this->pdo->prepare('SELECT token_balance,capacity,refill_per_second,last_refilled_at FROM ' . $this->table . ' WHERE bucket_class=? AND scope_hash=? FOR UPDATE');
            $select->execute([$bucketClass, $scopeHash]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || !is_string($row['last_refilled_at'] ?? null)) {
                throw new \RuntimeException('Invalid rate limit state.');
            }
            $last = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $row['last_refilled_at'], new DateTimeZone('UTC'));
            if ($last === false) {
                throw new \RuntimeException('Invalid rate limit timestamp.');
            }
            $elapsed = max(0.0, $now->getTimestamp() - $last->getTimestamp() + ((int) $now->format('v') - (int) $last->format('v')) / 1000);
            $available = min(
                (float) $capacity,
                $this->number($row['capacity'] ?? null),
                $this->number($row['token_balance'] ?? null) + $elapsed * $this->number($row['refill_per_second'] ?? null),
            );
            $allowed = $available >= 1.0;
            $remaining = $allowed ? $available - 1.0 : $available;
            $update = $this->pdo->prepare('UPDATE ' . $this->table
                . ' SET token_balance=?,capacity=?,refill_per_second=?,last_refilled_at=?,updated_at=? WHERE bucket_class=? AND scope_hash=?');
            $timestamp = $now < $last ? $row['last_refilled_at'] : $timestamp;
            $update->execute([$remaining, $capacity, $refillPerSecond, $timestamp, $timestamp, $bucketClass, $scopeHash]);
            if ($ownsTransaction) {
                $this->pdo->commit();
            }

            return ['allowed' => $allowed, 'retry_after' => $allowed ? 0 : max(1, (int) ceil((1.0 - $remaining) / $refillPerSecond))];
        } catch (\Throwable $error) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    /** @return array{allowed: bool, retry_after: int} */
    public function consumeSlidingWindow(string $bucketClass, string $scopeHash, int $limit, int $windowSeconds, DateTimeImmutable $now): array
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $bucketClass) !== 1 || strlen($scopeHash) !== 32 || $limit < 1 || $limit > 100 || $windowSeconds < 1) {
            throw new \InvalidArgumentException('Invalid sliding rate limit configuration.');
        }

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $current = $now->setTimezone(new DateTimeZone('UTC'));
            $timestamp = $current->format('Y-m-d H:i:s.v');
            $lock = $this->pdo->prepare(
                'INSERT INTO ' . $this->table . ' (bucket_class, scope_hash, token_balance, capacity, refill_per_second, last_refilled_at, updated_at)'
                . ' VALUES (?, ?, 0, 1, 1, ?, ?) ON DUPLICATE KEY UPDATE bucket_class = VALUES(bucket_class)',
            );
            $lock->execute([$bucketClass, $scopeHash, $timestamp, $timestamp]);
            $selectLock = $this->pdo->prepare('SELECT bucket_class FROM ' . $this->table . ' WHERE bucket_class = ? AND scope_hash = ? FOR UPDATE');
            $selectLock->execute([$bucketClass, $scopeHash]);
            if ($selectLock->fetchColumn() === false) {
                throw new \RuntimeException('Sliding rate limit scope lock could not be acquired.');
            }

            $cutoff = $current->modify('-' . $windowSeconds . ' seconds');
            $events = $this->pdo->prepare(
                'SELECT id, occurred_at FROM ' . $this->slidingEventsTable
                // Our first snapshot is taken after acquiring the scope row. A locking range read
                // would also lock the gap shared by unrelated, still-empty event ranges.
                . ' WHERE bucket_class = ? AND scope_hash = ? ORDER BY occurred_at ASC, id ASC LIMIT 101'
                . ($ownsTransaction ? '' : ' FOR UPDATE'),
            );
            $events->execute([$bucketClass, $scopeHash]);
            $rows = $events->fetchAll(PDO::FETCH_ASSOC);
            if (!is_array($rows)) {
                throw new \RuntimeException('Sliding rate limit event state is invalid.');
            }
            $cutoffText = $cutoff->format('Y-m-d H:i:s.v');
            $expiredIds = [];
            $activeEvents = [];
            foreach ($rows as $row) {
                if (!is_array($row) || !is_string($row['occurred_at'] ?? null) || (!is_int($row['id'] ?? null) && !is_string($row['id'] ?? null))) {
                    throw new \RuntimeException('Sliding rate limit event state is invalid.');
                }
                if ($row['occurred_at'] <= $cutoffText) {
                    $expiredIds[] = (int) $row['id'];
                } else {
                    $activeEvents[] = $row;
                }
            }
            if ($expiredIds !== []) {
                $delete = $this->pdo->prepare('DELETE FROM ' . $this->slidingEventsTable . ' WHERE id = ? AND bucket_class = ? AND scope_hash = ?');
                foreach ($expiredIds as $expiredId) {
                    $delete->execute([$expiredId, $bucketClass, $scopeHash]);
                }
            }
            $currentCount = count($activeEvents);
            if ($currentCount < $limit) {
                $insert = $this->pdo->prepare('INSERT INTO ' . $this->slidingEventsTable . ' (bucket_class, scope_hash, occurred_at) VALUES (?, ?, ?)');
                $insert->execute([$bucketClass, $scopeHash, $timestamp]);
                if ($ownsTransaction) {
                    $this->pdo->commit();
                }

                return ['allowed' => true, 'retry_after' => 0];
            }

            $oldestValue = $activeEvents[0]['occurred_at'] ?? null;
            if (!is_string($oldestValue)) {
                throw new \RuntimeException('Sliding rate limit event state is invalid.');
            }
            $oldestAt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $oldestValue, new DateTimeZone('UTC'));
            if ($oldestAt === false) {
                throw new \RuntimeException('Sliding rate limit event timestamp is invalid.');
            }
            if ($ownsTransaction) {
                $this->pdo->commit();
            }

            return [
                'allowed' => false,
                'retry_after' => max(1, (int) ceil((float) $oldestAt->format('U.u') + $windowSeconds - (float) $current->format('U.u'))),
            ];
        } catch (\Throwable $error) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    private function number(mixed $value): float
    {
        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)) {
            throw new \RuntimeException('Invalid rate limit number.');
        }
        $number = (float) $value;
        if (!is_finite($number) || $number < 0) {
            throw new \RuntimeException('Invalid rate limit number.');
        }

        return $number;
    }
}
