<?php

declare(strict_types=1);

namespace TrackingPlatform\Auth;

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

final class PdoSessionStore implements SessionStore
{
    private readonly string $table;

    public function __construct(
        private readonly PDO $pdo,
        TableNameResolver $tables,
    ) {
        $this->table = $tables->resolve('user_sessions');
    }

    public function createSession(int $userId, string $tokenHash, DateTimeImmutable $createdAt, DateTimeImmutable $idleExpiresAt, DateTimeImmutable $absoluteExpiresAt): SessionRecord
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->table . ' (user_id, token_hash, created_at, last_used_at, idle_expires_at, absolute_expires_at, revoked_at, revocation_reason)'
            . ' VALUES (:user_id, :token_hash, :created_at, :last_used_at, :idle_expires_at, :absolute_expires_at, NULL, NULL)',
        );
        $statement->execute([
            'user_id' => $userId,
            'token_hash' => $tokenHash,
            'created_at' => $this->formatDate($createdAt),
            'last_used_at' => $this->formatDate($createdAt),
            'idle_expires_at' => $this->formatDate($idleExpiresAt),
            'absolute_expires_at' => $this->formatDate($absoluteExpiresAt),
        ]);

        $id = (int) $this->pdo->lastInsertId();
        $record = $this->findById($id);
        if ($record === null) {
            throw new AuthException('session_create');
        }

        return $record;
    }

    public function findByTokenHash(string $tokenHash): ?SessionRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->table . ' WHERE token_hash = :token_hash LIMIT 1');
        $statement->execute(['token_hash' => $tokenHash]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->record($row);
    }

    public function touchSession(int $sessionId, DateTimeImmutable $lastUsedAt, DateTimeImmutable $idleExpiresAt): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->table . ' SET last_used_at = :last_used_at, idle_expires_at = :idle_expires_at'
            . ' WHERE id = :id AND revoked_at IS NULL AND last_used_at <= :activity_at',
        );
        $statement->execute([
            'id' => $sessionId,
            'last_used_at' => $this->formatDate($lastUsedAt),
            'idle_expires_at' => $this->formatDate($idleExpiresAt),
            'activity_at' => $this->formatDate($lastUsedAt),
        ]);
    }

    public function revokeSession(int $sessionId, string $reason, DateTimeImmutable $at): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->table . ' SET revoked_at = COALESCE(revoked_at, :revoked_at), revocation_reason = COALESCE(revocation_reason, :reason) WHERE id = :id',
        );
        $statement->execute([
            'id' => $sessionId,
            'revoked_at' => $this->formatDate($at),
            'reason' => $reason,
        ]);
    }

    public function revokeOtherSessions(int $userId, int $exceptSessionId, string $reason, DateTimeImmutable $at): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->table . ' SET revoked_at = :revoked_at, revocation_reason = :reason'
            . ' WHERE user_id = :user_id AND id <> :except_id AND revoked_at IS NULL',
        );
        $statement->execute([
            'user_id' => $userId,
            'except_id' => $exceptSessionId,
            'revoked_at' => $this->formatDate($at),
            'reason' => $reason,
        ]);
    }

    public function revokeAllSessions(int $userId, string $reason, DateTimeImmutable $at): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->table . ' SET revoked_at = :revoked_at, revocation_reason = :reason'
            . ' WHERE user_id = :user_id AND revoked_at IS NULL',
        );
        $statement->execute([
            'user_id' => $userId,
            'revoked_at' => $this->formatDate($at),
            'reason' => $reason,
        ]);
    }

    private function findById(int $id): ?SessionRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->table . ' WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $id]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->record($row);
    }

    /** @param array<string, mixed> $row */
    private function record(array $row): SessionRecord
    {
        return new SessionRecord(
            $this->intField($row, 'id'),
            $this->intField($row, 'user_id'),
            $this->stringField($row, 'token_hash'),
            $this->parseDate($this->stringField($row, 'created_at')),
            $this->parseDate($this->stringField($row, 'last_used_at')),
            $this->parseDate($this->stringField($row, 'idle_expires_at')),
            $this->parseDate($this->stringField($row, 'absolute_expires_at')),
            $row['revoked_at'] === null ? null : $this->parseDate($this->stringField($row, 'revoked_at')),
            $row['revocation_reason'] === null ? null : $this->stringField($row, 'revocation_reason'),
        );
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
        throw new AuthException('session_field');
    }

    /** @param array<string, mixed> $row */
    private function stringField(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new AuthException('session_field');
        }

        return $value;
    }

    private function formatDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    private function parseDate(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new AuthException('session_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new AuthException('session_date');
        }

        return $date;
    }
}
