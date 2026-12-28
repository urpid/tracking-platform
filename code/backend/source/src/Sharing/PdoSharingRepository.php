<?php

declare(strict_types=1);

namespace TrackingPlatform\Sharing;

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
use TrackingPlatform\Positions\PdoPositionReadRepository;
use TrackingPlatform\Shared\Id\PublicIdGenerator;

final class PdoSharingRepository
{
    private readonly string $grantsTable;
    private readonly string $linksTable;
    private readonly string $usersTable;
    private readonly string $devicesTable;
    private readonly PdoPositionReadRepository $positions;

    public function __construct(
        private readonly PDO $pdo,
        TableNameResolver $tables,
        private readonly TransactionRunner $transactions = new TransactionRunner(),
        private readonly PublicIdGenerator $publicIds = new PublicIdGenerator(),
    ) {
        $this->grantsTable = $tables->resolve('device_access_grants');
        $this->linksTable = $tables->resolve('device_share_links');
        $this->usersTable = $tables->resolve('users');
        $this->devicesTable = $tables->resolve('devices');
        $this->positions = new PdoPositionReadRepository($pdo, $tables);
    }

    public function transaction(callable $operation): mixed
    {
        return $this->transactions->run($this->pdo, $operation);
    }

    public function activeUser(int $userId): bool
    {
        $statement = $this->pdo->prepare('SELECT 1 FROM ' . $this->usersTable . ' WHERE id = :id AND status = :status AND suspended_at IS NULL LIMIT 1');
        $statement->execute(['id' => $userId, 'status' => 'active']);

        return $statement->fetchColumn() !== false;
    }

    public function lockUserForUpdate(int $userId): bool
    {
        $statement = $this->pdo->prepare('SELECT id FROM ' . $this->usersTable . ' WHERE id = :id LIMIT 1 FOR UPDATE');
        $statement->execute(['id' => $userId]);

        return $statement->fetchColumn() !== false;
    }

    public function lockDeviceOwner(int $deviceId): ?int
    {
        $statement = $this->pdo->prepare('SELECT owner_user_id FROM ' . $this->devicesTable . ' WHERE id = :id LIMIT 1 FOR UPDATE');
        $statement->execute(['id' => $deviceId]);
        $value = $statement->fetchColumn();

        return $value === false ? null : (int) $value;
    }

    public function deviceOwner(int $deviceId): ?int
    {
        $statement = $this->pdo->prepare('SELECT owner_user_id FROM ' . $this->devicesTable . ' WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $deviceId]);
        $value = $statement->fetchColumn();

        return $value === false ? null : (int) $value;
    }

    public function insertGrant(int $ownerUserId, int $granteeUserId, string $scopeKind, ?int $deviceId, string $permission, DateTimeImmutable $now): GrantRecord
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->grantsTable
            . ' (owner_user_id, grantee_user_id, scope_kind, device_id, permission, created_at, revoked_at, revoked_by_user_id)'
            . ' VALUES (:owner, :grantee, :scope_kind, :device, :permission, :created_at, NULL, NULL)',
        );
        $statement->execute([
            'owner' => $ownerUserId,
            'grantee' => $granteeUserId,
            'scope_kind' => $scopeKind,
            'device' => $deviceId,
            'permission' => $permission,
            'created_at' => $this->formatDate($now),
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $grant = $this->findGrant($id);
        if ($grant === null) {
            throw new SharingException('grant_create');
        }

        return $grant;
    }

    public function findGrant(int $grantId): ?GrantRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->grantsTable . ' WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $grantId]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->grant($row);
    }

    public function findActiveGrant(int $ownerUserId, int $granteeUserId, string $scopeKind, ?int $deviceId): ?GrantRecord
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM ' . $this->grantsTable
            . ' WHERE owner_user_id = :owner AND grantee_user_id = :grantee AND scope_kind = :scope AND device_id <=> :device AND revoked_at IS NULL LIMIT 1',
        );
        $statement->execute(['owner' => $ownerUserId, 'grantee' => $granteeUserId, 'scope' => $scopeKind, 'device' => $deviceId]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->grant($row);
    }

    public function lockGrant(int $grantId): ?GrantRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->grantsTable . ' WHERE id = :id LIMIT 1 FOR UPDATE');
        $statement->execute(['id' => $grantId]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->grant($row);
    }

    public function lockLink(int $linkId): ?AnonymousLinkRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->linksTable . ' WHERE id = :id LIMIT 1 FOR UPDATE');
        $statement->execute(['id' => $linkId]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->link($row);
    }

    public function revokeGrant(int $grantId, int $actorUserId, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->grantsTable . ' SET revoked_at = :revoked_at, revoked_by_user_id = :actor'
            . ' WHERE id = :id AND revoked_at IS NULL',
        );
        $statement->execute([
            'revoked_at' => $this->formatDate($now),
            'actor' => $actorUserId,
            'id' => $grantId,
        ]);
        if ($statement->rowCount() !== 1) {
            throw new SharingException('grant_not_active');
        }
    }

    public function updateGrant(int $grantId, string $scopeKind, ?int $deviceId, string $permission): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->grantsTable . ' SET scope_kind = :scope_kind, device_id = :device_id, permission = :permission'
            . ' WHERE id = :id AND revoked_at IS NULL',
        );
        $statement->execute([
            'scope_kind' => $scopeKind,
            'device_id' => $deviceId,
            'permission' => $permission,
            'id' => $grantId,
        ]);
        if ($statement->rowCount() !== 1) {
            $current = $this->findGrant($grantId);
            if ($current !== null && $current->revokedAt === null && $current->scopeKind === $scopeKind
                && $current->deviceId === $deviceId && $current->permission === $permission) {
                return;
            }
            throw new SharingException('grant_changed');
        }
    }

    public function insertLink(int $deviceId, string $name, string $prefix, string $hash, DateTimeImmutable $now): AnonymousLinkRecord
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->linksTable
            . ' (public_id, device_id, name, token_prefix, token_hash, created_at, last_used_at, revoked_at)'
            . ' VALUES (:public_id, :device, :name, :prefix, :hash, :created_at, NULL, NULL)',
        );
        $statement->execute([
            'public_id' => $this->publicIds->generate('shr_'),
            'device' => $deviceId,
            'name' => $name,
            'prefix' => $prefix,
            'hash' => $hash,
            'created_at' => $this->formatDate($now),
        ]);
        $link = $this->findLinkById((int) $this->pdo->lastInsertId());
        if ($link === null) {
            throw new SharingException('share_create');
        }

        return $link;
    }

    public function findLinkById(int $linkId): ?AnonymousLinkRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->linksTable . ' WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $linkId]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->link($row);
    }

    public function findLinkByPublicId(string $publicId): ?AnonymousLinkRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->linksTable . ' WHERE public_id = :public_id LIMIT 1');
        $statement->execute(['public_id' => $publicId]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->link($row);
    }

    public function revokeLink(int $linkId, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare('UPDATE ' . $this->linksTable . ' SET revoked_at = :revoked_at WHERE id = :id AND revoked_at IS NULL');
        $statement->execute(['revoked_at' => $this->formatDate($now), 'id' => $linkId]);
        if ($statement->rowCount() !== 1) {
            throw new SharingException('share_not_active');
        }
    }

    public function findPublicPosition(string $tokenHash, DateTimeImmutable $now): ?AnonymousPosition
    {
        $candidate = $this->pdo->prepare(
            'SELECT l.device_id, d.owner_user_id FROM ' . $this->linksTable . ' l'
            . ' INNER JOIN ' . $this->devicesTable . ' d ON d.id = l.device_id'
            . ' WHERE l.token_hash = :hash AND l.revoked_at IS NULL LIMIT 1',
        );
        $candidate->execute(['hash' => $tokenHash]);
        $candidateRow = $this->fetchAssoc($candidate);
        if ($candidateRow === null) {
            return null;
        }
        $ownerId = $this->intField($candidateRow, 'owner_user_id');
        $deviceId = $this->intField($candidateRow, 'device_id');
        return $this->transactions->run($this->pdo, function () use ($tokenHash, $now, $ownerId, $deviceId): ?AnonymousPosition {
            if (!$this->lockUserForUpdate($ownerId) || $this->lockDeviceOwner($deviceId) !== $ownerId) {
                return null;
            }
            $link = $this->pdo->prepare(
                'SELECT l.device_id FROM ' . $this->linksTable . ' l'
                . ' INNER JOIN ' . $this->devicesTable . ' d ON d.id = l.device_id'
                . ' INNER JOIN ' . $this->usersTable . ' u ON u.id = d.owner_user_id AND u.status = :user_status AND u.suspended_at IS NULL'
                . ' WHERE l.token_hash = :hash AND l.device_id = :device AND d.owner_user_id = :owner'
                . ' AND l.revoked_at IS NULL LIMIT 1 FOR UPDATE',
            );
            $link->execute(['hash' => $tokenHash, 'device' => $deviceId, 'owner' => $ownerId, 'user_status' => 'active']);
            $linkRow = $this->fetchAssoc($link);
            if ($linkRow === null) {
                return null;
            }
            $point = $this->positions->latestValid($this->intField($linkRow, 'device_id'));
            $used = $this->pdo->prepare('UPDATE ' . $this->linksTable . ' SET last_used_at = COALESCE(GREATEST(last_used_at, :last_used_at), :first_used_at) WHERE token_hash = :hash AND revoked_at IS NULL');
            $used->execute(['last_used_at' => $this->formatDate($now), 'first_used_at' => $this->formatDate($now), 'hash' => $tokenHash]);
            return $point === null ? null : new AnonymousPosition($point->latitude, $point->longitude, $point->measuredAt);
        });
    }

    /** @return list<GrantRecord> */
    public function grantsForOwner(int $ownerUserId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT g.*, u.email AS grantee_email FROM ' . $this->grantsTable . ' g'
            . ' INNER JOIN ' . $this->usersTable . ' u ON u.id = g.grantee_user_id'
            . ' WHERE g.owner_user_id = :owner ORDER BY g.id ASC',
        );
        $statement->execute(['owner' => $ownerUserId]);
        $grants = [];
        while (($row = $this->fetchAssoc($statement)) !== null) {
            $grants[] = $this->grant($row);
        }

        return $grants;
    }

    /** @return list<GrantRecord> */
    public function grantsForDevice(int $ownerUserId, int $deviceId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT g.*, u.email AS grantee_email FROM ' . $this->grantsTable . ' g'
            . ' INNER JOIN ' . $this->usersTable . ' u ON u.id = g.grantee_user_id'
            . ' WHERE g.owner_user_id = :owner AND ((g.scope_kind = \'account\' AND g.device_id IS NULL)'
            . ' OR (g.scope_kind = \'device\' AND g.device_id = :device)) ORDER BY g.id ASC',
        );
        $statement->execute(['owner' => $ownerUserId, 'device' => $deviceId]);
        $grants = [];
        while (($row = $this->fetchAssoc($statement)) !== null) {
            $grants[] = $this->grant($row);
        }

        return $grants;
    }

    /** @return list<AnonymousLinkRecord> */
    public function linksForDevice(int $deviceId): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->linksTable . ' WHERE device_id = :device ORDER BY id ASC');
        $statement->execute(['device' => $deviceId]);
        $links = [];
        while (($row = $this->fetchAssoc($statement)) !== null) {
            $links[] = $this->link($row);
        }

        return $links;
    }

    /** @param array<string, mixed> $row */
    private function grant(array $row): GrantRecord
    {
        return new GrantRecord(
            $this->intField($row, 'id'),
            $this->intField($row, 'owner_user_id'),
            $this->intField($row, 'grantee_user_id'),
            $this->stringField($row, 'scope_kind'),
            $row['device_id'] === null ? null : $this->intField($row, 'device_id'),
            $this->stringField($row, 'permission'),
            $this->parseDate($this->stringField($row, 'created_at')),
            $row['revoked_at'] === null ? null : $this->parseDate($this->stringField($row, 'revoked_at')),
            $row['revoked_by_user_id'] === null ? null : $this->intField($row, 'revoked_by_user_id'),
            !array_key_exists('grantee_email', $row) || $row['grantee_email'] === null ? null : $this->stringField($row, 'grantee_email'),
        );
    }

    /** @param array<string, mixed> $row */
    private function link(array $row): AnonymousLinkRecord
    {
        return new AnonymousLinkRecord(
            $this->intField($row, 'id'),
            $this->stringField($row, 'public_id'),
            $this->intField($row, 'device_id'),
            $this->stringField($row, 'name'),
            $this->stringField($row, 'token_prefix'),
            $this->parseDate($this->stringField($row, 'created_at')),
            $row['last_used_at'] === null ? null : $this->parseDate($this->stringField($row, 'last_used_at')),
            $row['revoked_at'] === null ? null : $this->parseDate($this->stringField($row, 'revoked_at')),
        );
    }

    /** @return array<string, mixed>|null */
    private function fetchAssoc(PDOStatement $statement): ?array
    {
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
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
        throw new SharingException('sharing_field');
    }

    /** @param array<string, mixed> $row */
    private function stringField(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new SharingException('sharing_field');
        }
        return $value;
    }


    private function parseDate(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new SharingException('sharing_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new SharingException('sharing_date');
        }
        return $date;
    }

    private function formatDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
