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

use PDO;
use TrackingPlatform\Shared\Database\TableNameResolver;

final class PdoAccessRepository implements AccessRepository
{
    private readonly string $usersTable;
    private readonly string $rolesTable;
    private readonly string $grantsTable;

    public function __construct(private readonly PDO $pdo, TableNameResolver $tables)
    {
        $this->usersTable = $tables->resolve('users');
        $this->rolesTable = $tables->resolve('user_roles');
        $this->grantsTable = $tables->resolve('device_access_grants');
    }

    public function isActiveUser(int $userId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM ' . $this->usersTable . ' WHERE id = :id AND status = :status AND suspended_at IS NULL LIMIT 1',
        );
        $statement->execute(['id' => $userId, 'status' => 'active']);

        return $statement->fetchColumn() !== false;
    }

    public function isActiveOperator(int $userId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM ' . $this->rolesTable . ' r INNER JOIN ' . $this->usersTable . ' u ON u.id = r.user_id'
            . ' WHERE r.user_id = :id AND r.role_key = :role AND r.revoked_at IS NULL'
            . ' AND u.status = :status AND u.suspended_at IS NULL LIMIT 1',
        );
        $statement->execute(['id' => $userId, 'role' => 'operator', 'status' => 'active']);

        return $statement->fetchColumn() !== false;
    }

    /** @return list<string> */
    public function effectiveDevicePermissions(int $granteeUserId, int $ownerUserId, int $deviceId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT permission FROM ' . $this->grantsTable
            . ' WHERE grantee_user_id = :grantee AND owner_user_id = :owner AND revoked_at IS NULL'
            . ' AND ((scope_kind = :account_scope AND device_id IS NULL) OR (scope_kind = :device_scope AND device_id = :device))',
        );
        $statement->execute([
            'grantee' => $granteeUserId,
            'owner' => $ownerUserId,
            'account_scope' => 'account',
            'device_scope' => 'device',
            'device' => $deviceId,
        ]);

        $permissions = [];
        while (($permission = $statement->fetchColumn()) !== false) {
            if (is_string($permission) && in_array($permission, ['read', 'manage'], true)) {
                $permissions[] = $permission;
            }
        }

        return array_values(array_unique($permissions));
    }

    public function canManageAccount(int $granteeUserId, int $ownerUserId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM ' . $this->grantsTable
            . ' WHERE grantee_user_id = :grantee AND owner_user_id = :owner'
            . ' AND scope_kind = :scope_kind AND device_id IS NULL AND permission = :permission'
            . ' AND revoked_at IS NULL LIMIT 1',
        );
        $statement->execute([
            'grantee' => $granteeUserId,
            'owner' => $ownerUserId,
            'scope_kind' => 'account',
            'permission' => 'manage',
        ]);

        return $statement->fetchColumn() !== false;
    }

    public function countActiveOperators(): int
    {
        $statement = $this->pdo->query(
            'SELECT COUNT(DISTINCT r.user_id) FROM ' . $this->rolesTable . ' r INNER JOIN ' . $this->usersTable . ' u ON u.id = r.user_id'
            . ' WHERE r.role_key = ' . $this->pdo->quote('operator') . ' AND r.revoked_at IS NULL'
            . ' AND u.status = ' . $this->pdo->quote('active') . ' AND u.suspended_at IS NULL',
        );
        if ($statement === false) {
            throw new AuthException('operator_count');
        }

        return (int) $statement->fetchColumn();
    }
}
