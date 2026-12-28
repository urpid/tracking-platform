<?php

declare(strict_types=1);

namespace TrackingPlatform\Users;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use PDO;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Database\TransactionRunner;
use TrackingPlatform\Shared\Time\Clock;

final class OperatorService
{
    private readonly string $usersTable;
    private readonly string $rolesTable;

    public function __construct(
        private readonly PDO $pdo,
        TableNameResolver $tables,
        private readonly AccessPolicy $access,
        private readonly Clock $clock,
        private readonly TransactionRunner $transactions = new TransactionRunner(),
    ) {
        $this->usersTable = $tables->resolve('users');
        $this->rolesTable = $tables->resolve('user_roles');
    }

    public function grant(int $actorUserId, int $targetUserId): void
    {
        if (!$this->access->canManageUsers($actorUserId)) {
            throw new OperatorException('forbidden');
        }

        $this->transactions->run($this->pdo, function () use ($actorUserId, $targetUserId): void {
            $this->lockOperatorRoles();
            $userIds = array_unique([$actorUserId, $targetUserId]);
            sort($userIds, SORT_NUMERIC);
            foreach ($userIds as $userId) {
                $this->lockUser($userId);
            }
            if (!$this->activeUser($actorUserId) || !$this->isActiveOperator($actorUserId)) {
                throw new OperatorException('forbidden');
            }
            if (!$this->activeUser($targetUserId)) {
                throw new OperatorException('target_inactive');
            }
            $role = $this->activeRole($targetUserId);
            if ($role !== null) {
                return;
            }
            $statement = $this->pdo->prepare(
                'INSERT INTO ' . $this->rolesTable . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at)'
                . ' VALUES (:user_id, :role_key, :granted_by, :granted_at, NULL)',
            );
            $statement->execute([
                'user_id' => $targetUserId,
                'role_key' => 'operator',
                'granted_by' => $actorUserId,
                'granted_at' => $this->formatDate($this->now()),
            ]);
        });
    }

    public function revoke(int $actorUserId, int $targetUserId): void
    {
        if (!$this->access->canManageUsers($actorUserId)) {
            throw new OperatorException('forbidden');
        }

        $this->transactions->run($this->pdo, function () use ($actorUserId, $targetUserId): void {
            $this->lockOperatorRoles();
            $userIds = array_unique([$actorUserId, $targetUserId]);
            sort($userIds, SORT_NUMERIC);
            foreach ($userIds as $userId) {
                $this->lockUser($userId);
            }
            if (!$this->activeUser($actorUserId) || !$this->isActiveOperator($actorUserId)) {
                throw new OperatorException('forbidden');
            }
            $role = $this->activeRole($targetUserId);
            if ($role === null) {
                throw new OperatorException('target_not_operator');
            }
            if ($this->activeUser($targetUserId) && $this->activeOperatorCount() < 2) {
                throw new OperatorException('last_operator');
            }
            $statement = $this->pdo->prepare('UPDATE ' . $this->rolesTable . ' SET revoked_at = :revoked_at WHERE id = :id AND revoked_at IS NULL');
            $statement->execute(['revoked_at' => $this->formatDate($this->now()), 'id' => $role]);
            if ($statement->rowCount() !== 1) {
                throw new OperatorException('role_changed');
            }
        });
    }

    /** @return list<OperatorUserRecord> */
    public function listUsers(int $actorUserId): array
    {
        if (!$this->access->canManageUsers($actorUserId)) {
            throw new OperatorException('forbidden');
        }
        $statement = $this->pdo->query(
            'SELECT u.id, u.public_id, u.email, u.status, MAX(CASE WHEN r.id IS NOT NULL AND r.revoked_at IS NULL THEN 1 ELSE 0 END) AS is_operator'
            . ' FROM ' . $this->usersTable . ' u LEFT JOIN ' . $this->rolesTable . ' r ON r.user_id = u.id AND r.role_key = \'operator\''
            . ' GROUP BY u.id, u.public_id, u.email, u.status ORDER BY u.email ASC',
        );
        if ($statement === false) {
            throw new OperatorException('user_list');
        }
        $users = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row) || (!is_int($row['id'] ?? null) && !is_string($row['id'] ?? null)) || !is_string($row['public_id'] ?? null) || !is_string($row['email'] ?? null) || !is_string($row['status'] ?? null) || (!is_int($row['is_operator'] ?? null) && !is_string($row['is_operator'] ?? null))) {
                throw new OperatorException('user_list');
            }
            $users[] = new OperatorUserRecord((int) $row['id'], $row['public_id'], $row['email'], $row['status'], (int) $row['is_operator'] === 1);
        }
        return $users;
    }

    private function lockUser(int $userId): void
    {
        $statement = $this->pdo->prepare('SELECT id FROM ' . $this->usersTable . ' WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $userId]);
        if ($statement->fetchColumn() === false) {
            throw new OperatorException('user_not_found');
        }
    }

    private function activeUser(int $userId): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM ' . $this->usersTable . ' WHERE id = :id AND status = :status AND suspended_at IS NULL LIMIT 1');
        $statement->execute(['id' => $userId, 'status' => 'active']);
        return $statement->fetchColumn() !== false;
    }

    private function isActiveOperator(int $userId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM ' . $this->rolesTable . ' r INNER JOIN ' . $this->usersTable . ' u ON u.id = r.user_id'
            . ' WHERE r.user_id = :user_id AND r.role_key = :role AND r.revoked_at IS NULL'
            . ' AND u.status = :status AND u.suspended_at IS NULL LIMIT 1',
        );
        $statement->execute(['user_id' => $userId, 'role' => 'operator', 'status' => 'active']);

        return $statement->fetchColumn() !== false;
    }

    private function activeRole(int $userId): ?int
    {
        $statement = $this->pdo->prepare(
            'SELECT id FROM ' . $this->rolesTable . ' WHERE user_id = :user_id AND role_key = :role_key AND revoked_at IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE',
        );
        $statement->execute(['user_id' => $userId, 'role_key' => 'operator']);
        $value = $statement->fetchColumn();
        return $value === false ? null : (int) $value;
    }

    private function activeOperatorCount(): int
    {
        $statement = $this->pdo->query(
            'SELECT COUNT(DISTINCT r.user_id) FROM ' . $this->rolesTable . ' r INNER JOIN ' . $this->usersTable . ' u ON u.id = r.user_id'
            . " WHERE r.role_key = 'operator' AND r.revoked_at IS NULL AND u.status = 'active' AND u.suspended_at IS NULL",
        );
        if ($statement === false) {
            throw new OperatorException('operator_count');
        }
        return (int) $statement->fetchColumn();
    }

    private function lockOperatorRoles(): void
    {
        $statement = $this->pdo->query(
            'SELECT id FROM ' . $this->rolesTable
            . " WHERE role_key = 'operator' AND revoked_at IS NULL ORDER BY id ASC FOR UPDATE",
        );
        if ($statement === false) {
            throw new OperatorException('operator_lock');
        }
        $statement->fetchAll();
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }

    private function formatDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
