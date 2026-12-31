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

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOStatement;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Database\TransactionRunner;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Security\RateLimiter;
use TrackingPlatform\Users\UserRecord;

final class PdoAccountStore implements AccountStore
{
    private readonly string $usersTable;
    private readonly string $consentsTable;
    private readonly string $verificationTokensTable;
    private readonly string $emailChangeTokensTable;
    private readonly string $resetTokensTable;
    private readonly string $rolesTable;
    private readonly string $rateLimitsTable;
    private readonly TableNameResolver $tables;
    private readonly ?Closure $disposableDomainChecker;
    private readonly RateLimiter $rateLimiter;

    public function __construct(
        private readonly PDO $pdo,
        TableNameResolver $tables,
        private readonly PublicIdGenerator $publicIds = new PublicIdGenerator(),
        private readonly TransactionRunner $transactions = new TransactionRunner(),
        ?callable $disposableDomainChecker = null,
    ) {
        $this->tables = $tables;
        $this->usersTable = $tables->resolve('users');
        $this->consentsTable = $tables->resolve('user_legal_consents');
        $this->verificationTokensTable = $tables->resolve('user_email_verification_tokens');
        $this->emailChangeTokensTable = $tables->resolve('user_email_change_tokens');
        $this->resetTokensTable = $tables->resolve('user_password_reset_tokens');
        $this->rolesTable = $tables->resolve('user_roles');
        $this->rateLimitsTable = $tables->resolve('rate_limit_buckets');
        $this->rateLimiter = new RateLimiter($pdo, $tables);
        $this->disposableDomainChecker = $disposableDomainChecker === null ? null : Closure::fromCallable($disposableDomainChecker);
    }

    public function transaction(callable $operation): mixed
    {
        return $this->transactions->run($this->pdo, $operation);
    }

    public function findUserByEmail(string $email): ?UserRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->usersTable . ' WHERE email = :email LIMIT 1');
        $statement->execute(['email' => $email]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->user($row);
    }

    public function findUserById(int $userId): ?UserRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->usersTable . ' WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $userId]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->user($row);
    }

    public function lockUserForUpdate(int $userId): ?UserRecord
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->usersTable . ' WHERE id = :id LIMIT 1 FOR UPDATE');
        $statement->execute(['id' => $userId]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->user($row);
    }

    public function deleteExpiredPendingUsers(DateTimeImmutable $before, int $limit): int
    {
        if ($limit < 1 || $limit > 1000) {
            throw new AuthException('cleanup_limit');
        }
        $statement = $this->pdo->query(
            'SELECT id FROM ' . $this->usersTable
            . ' WHERE status IN (\'pending_verification\', \'suspended\') AND email_verified_at IS NULL AND created_at <= '
            . $this->pdo->quote($this->formatDate($before))
            . ' ORDER BY id ASC LIMIT ' . $limit . ' FOR UPDATE',
        );
        if ($statement === false) {
            throw new AuthException('cleanup_failed');
        }
        $userIds = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $value) {
            if (is_int($value) || (is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1)) {
                $userIds[] = (int) $value;
            }
        }
        foreach ($userIds as $userId) {
            $this->deleteUserAggregate($userId);
        }

        return count($userIds);
    }

    public function deleteExpiredPendingUserByEmail(string $email, DateTimeImmutable $before): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT id FROM ' . $this->usersTable
            . ' WHERE email = :email AND email_verified_at IS NULL AND status IN (\'pending_verification\', \'suspended\')'
            . ' AND created_at <= :before LIMIT 1 FOR UPDATE',
        );
        $statement->execute(['email' => $email, 'before' => $this->formatDate($before)]);
        $value = $statement->fetchColumn();
        if ($value === false) {
            return false;
        }
        $userId = is_int($value) ? $value : (is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1 ? (int) $value : null);
        if ($userId === null) {
            throw new AuthException('cleanup_user');
        }
        $this->deleteUserAggregate($userId);

        return true;
    }

    public function lockOperatorRoles(): void
    {
        $statement = $this->pdo->query(
            'SELECT id FROM ' . $this->rolesTable
            . ' WHERE role_key = \'operator\' AND revoked_at IS NULL ORDER BY id ASC FOR UPDATE',
        );
        if ($statement === false) {
            throw new AuthException('operator_lock');
        }
        $statement->fetchAll();
    }

    public function isActiveOperator(int $userId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM ' . $this->rolesTable . ' r INNER JOIN ' . $this->usersTable . ' u ON u.id = r.user_id'
            . ' WHERE r.user_id = :user_id AND r.role_key = :role AND r.revoked_at IS NULL'
            . ' AND u.status = :status AND u.suspended_at IS NULL LIMIT 1',
        );
        $statement->execute(['user_id' => $userId, 'role' => 'operator', 'status' => 'active']);

        return $statement->fetchColumn() !== false;
    }

    public function setPreferredLocale(int $userId, string $locale, DateTimeImmutable $changedAt): UserRecord
    {
        $statement = $this->pdo->prepare('UPDATE ' . $this->usersTable . ' SET preferred_locale = :locale, updated_at = :updated_at WHERE id = :id');
        $statement->execute(['locale' => $locale, 'updated_at' => $this->formatDate($changedAt), 'id' => $userId]);
        $user = $this->findUserById($userId);
        if ($user === null) {
            throw new AuthException('user_not_found');
        }

        return $user;
    }

    public function findActiveUserByEmail(string $email): ?UserRecord
    {
        $email = mb_strtolower(trim($email), 'UTF-8');
        $statement = $this->pdo->prepare(
            'SELECT * FROM ' . $this->usersTable . ' WHERE email = :email AND status = :status'
            . ' AND email_verified_at IS NOT NULL AND suspended_at IS NULL LIMIT 1',
        );
        $statement->execute(['email' => $email, 'status' => 'active']);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->user($row);
    }

    /** @return list<UserRecord> */
    public function manageableOwners(int $actorUserId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT u.* FROM ' . $this->usersTable . ' u'
            . ' WHERE u.status = :status AND u.email_verified_at IS NOT NULL AND u.suspended_at IS NULL'
            . ' AND (u.id = :actor OR EXISTS (SELECT 1 FROM ' . $this->tables->resolve('device_access_grants') . ' g'
            . ' WHERE g.owner_user_id = u.id AND g.grantee_user_id = :grantee AND g.scope_kind = :scope'
            . ' AND g.device_id IS NULL AND g.permission = :permission AND g.revoked_at IS NULL))'
            . ' ORDER BY u.email ASC',
        );
        $statement->execute([
            'status' => 'active',
            'actor' => $actorUserId,
            'grantee' => $actorUserId,
            'scope' => 'account',
            'permission' => 'manage',
        ]);
        $users = [];
        while (($row = $this->fetchAssoc($statement)) !== null) {
            $users[] = $this->user($row);
        }

        return $users;
    }

    public function isOperator(int $userId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM ' . $this->rolesTable . ' r INNER JOIN ' . $this->usersTable . ' u ON u.id = r.user_id'
            . ' WHERE r.user_id = :user_id AND r.role_key = :role AND r.revoked_at IS NULL'
            . ' AND u.status = :status AND u.suspended_at IS NULL LIMIT 1',
        );
        $statement->execute(['user_id' => $userId, 'role' => 'operator', 'status' => 'active']);

        return $statement->fetchColumn() !== false;
    }

    public function isSessionUserUsable(int $userId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM ' . $this->usersTable . ' WHERE id = :id AND status = :status AND email_verified_at IS NOT NULL AND suspended_at IS NULL LIMIT 1',
        );
        $statement->execute(['id' => $userId, 'status' => 'active']);

        return $statement->fetchColumn() !== false;
    }

    public function isSessionUserPendingVerification(int $userId): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM ' . $this->usersTable . ' WHERE id = :id AND status = :status AND email_verified_at IS NULL AND suspended_at IS NULL LIMIT 1',
        );
        $statement->execute(['id' => $userId, 'status' => 'pending_verification']);

        return $statement->fetchColumn() !== false;
    }

    public function createPendingUser(string $email, string $passwordHash, string $locale, DateTimeImmutable $now): UserRecord
    {
        $formatted = $this->formatDate($now);
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->usersTable
            . ' (public_id, email, password_hash, status, email_verified_at, login_failed_count, login_failed_window_at, login_locked_until, password_changed_at, preferred_locale, suspended_at, suspended_by_user_id, suspension_reason, created_at, updated_at)'
            . ' VALUES (:public_id, :email, :password_hash, :status, NULL, 0, NULL, NULL, NULL, :preferred_locale, NULL, NULL, NULL, :created_at, :updated_at)',
        );
        $statement->execute([
            'public_id' => $this->publicIds->generate('usr_'),
            'email' => $email,
            'password_hash' => $passwordHash,
            'status' => 'pending_verification',
            'preferred_locale' => $locale,
            'created_at' => $formatted,
            'updated_at' => $formatted,
        ]);
        $user = $this->findUserById((int) $this->pdo->lastInsertId());
        if ($user === null) {
            throw new AuthException('user_create');
        }

        return $user;
    }

    public function addLegalConsent(int $userId, string $kind, string $version, string $source, DateTimeImmutable $acceptedAt): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->consentsTable . ' (user_id, consent_kind, version, accepted_at, source)'
            . ' VALUES (:user_id, :consent_kind, :version, :accepted_at, :source)',
        );
        $statement->execute([
            'user_id' => $userId,
            'consent_kind' => $kind,
            'version' => $version,
            'accepted_at' => $this->formatDate($acceptedAt),
            'source' => $source,
        ]);
    }

    public function hasCurrentLegalConsents(int $userId, string $termsVersion, string $privacyVersion): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(DISTINCT consent_kind) FROM ' . $this->consentsTable
            . ' WHERE user_id = :user_id AND ((consent_kind = :terms_kind AND BINARY version = BINARY :terms_version)'
            . ' OR (consent_kind = :privacy_kind AND BINARY version = BINARY :privacy_version))',
        );
        $statement->execute([
            'user_id' => $userId,
            'terms_kind' => 'terms',
            'terms_version' => $termsVersion,
            'privacy_kind' => 'privacy',
            'privacy_version' => $privacyVersion,
        ]);

        return (int) $statement->fetchColumn() === 2;
    }

    public function saveActionToken(string $kind, int $userId, string $tokenHash, ?string $newEmail, DateTimeImmutable $createdAt, DateTimeImmutable $expiresAt): void
    {
        $table = $this->actionTable($kind);
        if ($kind === 'email_change') {
            $statement = $this->pdo->prepare(
                'INSERT INTO ' . $table . ' (user_id, new_email, token_hash, created_at, expires_at, used_at)'
                . ' VALUES (:user_id, :new_email, :token_hash, :created_at, :expires_at, NULL)',
            );
            $statement->execute([
                'user_id' => $userId,
                'new_email' => $newEmail,
                'token_hash' => $tokenHash,
                'created_at' => $this->formatDate($createdAt),
                'expires_at' => $this->formatDate($expiresAt),
            ]);
            return;
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $table . ' (user_id, token_hash, created_at, expires_at, used_at)'
            . ' VALUES (:user_id, :token_hash, :created_at, :expires_at, NULL)',
        );
        $statement->execute([
            'user_id' => $userId,
            'token_hash' => $tokenHash,
            'created_at' => $this->formatDate($createdAt),
            'expires_at' => $this->formatDate($expiresAt),
        ]);
    }

    public function invalidateOpenActionTokens(string $kind, int $userId, DateTimeImmutable $at): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->actionTable($kind) . ' SET invalidated_at = :invalidated_at WHERE user_id = :user_id AND used_at IS NULL AND invalidated_at IS NULL',
        );
        $statement->execute(['invalidated_at' => $this->formatDate($at), 'user_id' => $userId]);
    }

    public function latestOpenActionTokenCreatedAt(string $kind, int $userId): ?DateTimeImmutable
    {
        $statement = $this->pdo->prepare(
            'SELECT created_at FROM ' . $this->actionTable($kind) . ' WHERE user_id = :user_id AND used_at IS NULL AND invalidated_at IS NULL ORDER BY created_at DESC LIMIT 1',
        );
        $statement->execute(['user_id' => $userId]);
        $value = $statement->fetchColumn();
        return $value === false || $value === null ? null : $this->parseDate($value);
    }

    public function findActionTokenUserId(string $kind, string $tokenHash): ?int
    {
        $statement = $this->pdo->prepare('SELECT user_id FROM ' . $this->actionTable($kind) . ' WHERE token_hash = :token_hash LIMIT 1');
        $statement->execute(['token_hash' => $tokenHash]);
        $row = $this->fetchAssoc($statement);

        return $row === null ? null : $this->intField($row, 'user_id');
    }

    public function consumeActionToken(string $kind, string $tokenHash, DateTimeImmutable $now): ?ActionToken
    {
        $table = $this->actionTable($kind);
        $statement = $this->pdo->prepare(
            'SELECT id, user_id, ' . ($kind === 'email_change' ? 'new_email, ' : 'NULL AS new_email, ')
            . 'created_at, expires_at FROM ' . $table
            . ' WHERE token_hash = :token_hash AND used_at IS NULL AND invalidated_at IS NULL AND expires_at > :now LIMIT 1 FOR UPDATE',
        );
        $statement->execute(['token_hash' => $tokenHash, 'now' => $this->formatDate($now)]);
        $row = $this->fetchAssoc($statement);
        if ($row === null) {
            return null;
        }

        $usedAt = $this->pdo->prepare('UPDATE ' . $table . ' SET used_at = :used_at WHERE id = :id AND used_at IS NULL');
        $usedAt->execute(['used_at' => $this->formatDate($now), 'id' => $this->intField($row, 'id')]);
        if ($usedAt->rowCount() !== 1) {
            return null;
        }

        return new ActionToken(
            $this->intField($row, 'id'),
            $this->intField($row, 'user_id'),
            $kind,
            $row['new_email'] === null ? null : $this->stringField($row, 'new_email'),
            $this->parseDate($this->stringField($row, 'created_at')),
            $this->parseDate($this->stringField($row, 'expires_at')),
        );
    }

    public function activateUser(int $userId, DateTimeImmutable $verifiedAt): UserRecord
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->usersTable . ' SET status = :status, email_verified_at = :verified_at, updated_at = :updated_at'
            . ' WHERE id = :id AND status = :pending_status AND suspended_at IS NULL',
        );
        $date = $this->formatDate($verifiedAt);
        $statement->execute(['status' => 'active', 'pending_status' => 'pending_verification', 'verified_at' => $date, 'updated_at' => $date, 'id' => $userId]);
        $user = $this->findUserById($userId);
        if ($user === null) {
            throw new AuthException('user_not_found');
        }
        if (!$user->isActive() || !$user->isVerified()) {
            throw new AuthException('forbidden');
        }

        return $user;
    }

    public function replaceEmail(int $userId, string $email, DateTimeImmutable $changedAt): UserRecord
    {
        $statement = $this->pdo->prepare('UPDATE ' . $this->usersTable . ' SET email = :email, updated_at = :updated_at WHERE id = :id');
        try {
            $statement->execute(['email' => $email, 'updated_at' => $this->formatDate($changedAt), 'id' => $userId]);
        } catch (\PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new AuthException('email_unavailable');
            }
            throw $exception;
        }
        $user = $this->findUserById($userId);
        if ($user === null) {
            throw new AuthException('user_not_found');
        }

        return $user;
    }

    public function updatePassword(int $userId, string $passwordHash, DateTimeImmutable $changedAt): UserRecord
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->usersTable . ' SET password_hash = :password_hash, password_changed_at = :changed_at, updated_at = :updated_at WHERE id = :id',
        );
        $date = $this->formatDate($changedAt);
        $statement->execute(['password_hash' => $passwordHash, 'changed_at' => $date, 'updated_at' => $date, 'id' => $userId]);
        $user = $this->findUserById($userId);
        if ($user === null) {
            throw new AuthException('user_not_found');
        }

        return $user;
    }

    public function resetLoginFailures(int $userId): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->usersTable . ' SET login_failed_count = 0, login_failed_window_at = NULL, login_locked_until = NULL WHERE id = :id',
        );
        $statement->execute(['id' => $userId]);
    }

    public function recordLoginFailure(int $userId, DateTimeImmutable $windowStartedAt, int $failedCount, ?DateTimeImmutable $lockedUntil): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->usersTable . ' SET login_failed_count = :failed_count, login_failed_window_at = :window_at, login_locked_until = :locked_until WHERE id = :id',
        );
        $statement->execute([
            'id' => $userId,
            'failed_count' => $failedCount,
            'window_at' => $this->formatDate($windowStartedAt),
            'locked_until' => $lockedUntil === null ? null : $this->formatDate($lockedUntil),
        ]);
    }

    public function suspendUser(int $userId, int $actorUserId, string $reason, DateTimeImmutable $at): UserRecord
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->usersTable . ' SET status = :status, suspended_at = :suspended_at, suspended_by_user_id = :actor, suspension_reason = :reason, updated_at = :updated_at WHERE id = :id',
        );
        $date = $this->formatDate($at);
        $statement->execute([
            'status' => 'suspended',
            'suspended_at' => $date,
            'actor' => $actorUserId,
            'reason' => $reason,
            'updated_at' => $date,
            'id' => $userId,
        ]);
        $user = $this->findUserById($userId);
        if ($user === null) {
            throw new AuthException('user_not_found');
        }

        return $user;
    }

    public function unsuspendUser(int $userId, DateTimeImmutable $at): UserRecord
    {
        $statement = $this->pdo->prepare(
            'UPDATE ' . $this->usersTable . ' SET status = CASE WHEN email_verified_at IS NULL THEN :pending_status ELSE :status END,'
            . ' suspended_at = NULL, suspended_by_user_id = NULL, suspension_reason = NULL, updated_at = :updated_at WHERE id = :id',
        );
        $statement->execute(['pending_status' => 'pending_verification', 'status' => 'active', 'updated_at' => $this->formatDate($at), 'id' => $userId]);
        $user = $this->findUserById($userId);
        if ($user === null) {
            throw new AuthException('user_not_found');
        }

        return $user;
    }

    public function deleteUserAggregate(int $userId): void
    {
        $deviceIds = $this->ownedDeviceIds($userId);
        if ($deviceIds !== []) {
            $placeholders = implode(',', array_fill(0, count($deviceIds), '?'));
            $this->setDeviceReferencesNull($deviceIds, $placeholders);
            $this->deleteByDeviceIds('device_access_grants', $deviceIds, $placeholders);
            $this->deleteWhere('track_positions', 'track_id IN (SELECT id FROM ' . $this->tables->resolve('tracks') . ' WHERE device_id IN (' . $placeholders . '))', $deviceIds);
            $this->deleteWhere('activity_positions', 'activity_id IN (SELECT id FROM ' . $this->tables->resolve('activities') . ' WHERE device_id IN (' . $placeholders . '))', $deviceIds);
            $this->pdo->prepare('UPDATE ' . $this->tables->resolve('tracks') . ' SET superseded_by_track_id = NULL WHERE device_id IN (' . $placeholders . ')')->execute($deviceIds);
            foreach (['position_conflicts', 'device_share_links', 'device_telemetry_module_overrides', 'device_hardware_state', 'device_firmware_state', 'device_apn_data_state', 'apn_data_assignments', 'firmware_update_assignments', 'motion_events', 'track_adjustments', 'tracks', 'activities', 'positions'] as $table) {
                $this->deleteByDeviceIds($table, $deviceIds, $placeholders);
            }
            $deviceTokens = $this->tables->resolve('device_tokens');
            $this->pdo->prepare('UPDATE ' . $deviceTokens . ' SET replaced_by_token_id = NULL WHERE device_id IN (' . $placeholders . ')')->execute($deviceIds);
            $this->deleteByDeviceIds('device_tokens', $deviceIds, $placeholders);
            $this->deleteByDeviceIds('device_commands', $deviceIds, $placeholders);
            $this->deleteWhere('devices', 'id IN (' . $placeholders . ')', $deviceIds);
        }

        $this->deleteWhere('device_types', 'owner_user_id = ?', [$userId]);
        $this->deleteWhere('device_access_grants', 'owner_user_id = ? OR grantee_user_id = ?', [$userId, $userId]);
        $this->deleteWhere('user_email_verification_tokens', 'user_id = ?', [$userId]);
        $this->deleteWhere('user_email_change_tokens', 'user_id = ?', [$userId]);
        $this->deleteWhere('user_password_reset_tokens', 'user_id = ?', [$userId]);
        $this->deleteWhere('user_legal_consents', 'user_id = ?', [$userId]);
        $this->deleteWhere('user_sessions', 'user_id = ?', [$userId]);
        $this->deleteWhere('user_roles', 'user_id = ?', [$userId]);
        $this->pdo->prepare('UPDATE ' . $this->rolesTable . ' SET granted_by_user_id = NULL WHERE granted_by_user_id = :id')->execute(['id' => $userId]);
        $this->pdo->prepare('UPDATE ' . $this->usersTable . ' SET suspended_by_user_id = NULL WHERE suspended_by_user_id = :id')->execute(['id' => $userId]);
        foreach ([
            ['device_access_grants', 'revoked_by_user_id'],
            ['device_commands', 'created_by_user_id'],
            ['activities', 'created_by_user_id'],
            ['track_adjustments', 'performed_by_user_id'],
            ['apn_data_assignments', 'initiated_by_user_id'],
            ['apn_data_releases', 'created_by_user_id'],
            ['apn_data_releases', 'published_by_user_id'],
            ['apn_data_releases', 'withdrawn_by_user_id'],
            ['firmware_update_assignments', 'initiated_by_user_id'],
            ['firmware_releases', 'created_by_user_id'],
            ['firmware_releases', 'published_by_user_id'],
            ['firmware_releases', 'withdrawn_by_user_id'],
        ] as [$table, $column]) {
            $this->pdo->prepare('UPDATE ' . $this->tables->resolve($table) . ' SET ' . $column . ' = NULL WHERE ' . $column . ' = :id')->execute(['id' => $userId]);
        }
        $this->deleteWhere('users', 'id = ?', [$userId]);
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

    public function consumeRegistrationRateLimit(string $remoteAddress, DateTimeImmutable $now): ?int
    {
        try {
            $result = $this->transaction(function () use ($remoteAddress, $now): ?int {
                $global = $this->rateLimiter->consumeSlidingWindow('registrations_global', $this->slidingScope('global'), 100, 3600, $now);
                $ip = $this->rateLimiter->consumeSlidingWindow('registrations_ip', $this->slidingScope($remoteAddress), 5, 3600, $now);
                $retryAfter = max(
                    $ip['allowed'] ? 0 : $ip['retry_after'],
                    $global['allowed'] ? 0 : $global['retry_after'],
                );
                if ($retryAfter > 0) {
                    throw new AuthException('rate_limit', $retryAfter);
                }

                return null;
            });
            if ($result !== null && !is_int($result)) {
                throw new AuthException('rate_limit_field');
            }

            return $result;
        } catch (AuthException $exception) {
            if ($exception->reason === 'rate_limit' && $exception->retryAfter !== null) {
                return $exception->retryAfter;
            }
            throw $exception;
        }
    }

    public function consumePasswordResetRateLimit(string $email, string $remoteAddress, DateTimeImmutable $now): ?int
    {
        $result = $this->rateLimiter->consumeSlidingWindow('password_resets', $this->slidingScope($email . "\0" . $remoteAddress), 3, 3600, $now);
        return $result['allowed'] ? null : $result['retry_after'];
    }

    private function slidingScope(string $value): string
    {
        return hash('sha256', $value, true);
    }

    public function checkAndRecordLogin(string $email, string $remoteAddress, DateTimeImmutable $now): bool
    {
        try {
            $this->transaction(function () use ($email, $remoteAddress, $now): void {
                $ipScope = hash('sha256', $remoteAddress, true);
                $emailIpScope = hash('sha256', $email . "\0" . $remoteAddress, true);
                if (!$this->consumeBucket('login_attempts_ip', $ipScope, 30, 30 / 60, $now)
                    || !$this->consumeBucket('login_attempts_email_ip', $emailIpScope, 30, 30 / 60, $now)) {
                    throw new AuthException('rate_limit');
                }
            });
        } catch (AuthException $exception) {
            if ($exception->reason === 'rate_limit') {
                return false;
            }
            throw $exception;
        }

        return true;
    }

    public function isDisposableEmailDomain(string $domain): bool
    {
        return $this->disposableDomainChecker !== null && (bool) ($this->disposableDomainChecker)($domain);
    }

    /** @return list<int> */
    private function ownedDeviceIds(int $userId): array
    {
        $table = $this->tables->resolve('devices');
        $statement = $this->pdo->prepare('SELECT id FROM ' . $table . ' WHERE owner_user_id = :owner');
        $statement->execute(['owner' => $userId]);
        $ids = [];
        while (($id = $statement->fetchColumn()) !== false) {
            $ids[] = (int) $id;
        }

        return $ids;
    }

    /** @param list<int> $deviceIds */
    private function deleteByDeviceIds(string $logicalTable, array $deviceIds, string $placeholders): void
    {
        $this->deleteWhere($logicalTable, 'device_id IN (' . $placeholders . ')', $deviceIds);
    }

    /** @param list<int> $deviceIds */
    private function setDeviceReferencesNull(array $deviceIds, string $placeholders): void
    {
        $table = $this->tables->resolve('devices');
        $statement = $this->pdo->prepare('UPDATE ' . $table . ' SET open_command_id = NULL, last_valid_position_id = NULL WHERE id IN (' . $placeholders . ')');
        $statement->execute($deviceIds);
    }

    /** @param list<mixed> $parameters */
    private function deleteWhere(string $logicalTable, string $where, array $parameters): void
    {
        $statement = $this->pdo->prepare('DELETE FROM ' . $this->tables->resolve($logicalTable) . ' WHERE ' . $where);
        $statement->execute($parameters);
    }

    private function consumeBucket(string $bucketClass, string $scopeHash, int $capacity, float $refillPerSecond, DateTimeImmutable $now): bool
    {
        $nowText = $this->formatDate($now);
        $insert = $this->pdo->prepare(
            'INSERT INTO ' . $this->rateLimitsTable . ' (bucket_class, scope_hash, token_balance, capacity, refill_per_second, last_refilled_at, updated_at)'
            . ' VALUES (:bucket_class, :scope_hash, :token_balance, :capacity, :refill_per_second, :last_refilled_at, :updated_at)'
            . ' ON DUPLICATE KEY UPDATE bucket_class = VALUES(bucket_class)',
        );
        $insert->execute([
            'bucket_class' => $bucketClass,
            'scope_hash' => $scopeHash,
            'token_balance' => $capacity,
            'capacity' => $capacity,
            'refill_per_second' => $refillPerSecond,
            'last_refilled_at' => $nowText,
            'updated_at' => $nowText,
        ]);
        $select = $this->pdo->prepare(
            'SELECT token_balance, capacity, refill_per_second, last_refilled_at FROM ' . $this->rateLimitsTable
            . ' WHERE bucket_class = :bucket_class AND scope_hash = :scope_hash FOR UPDATE',
        );
        $select->execute(['bucket_class' => $bucketClass, 'scope_hash' => $scopeHash]);
        $row = $this->fetchAssoc($select);
        if ($row === null) {
            throw new AuthException('rate_limit_field');
        }

        $last = $this->parseDate($this->stringField($row, 'last_refilled_at'));
        $nowText = $this->formatDate($now < $last ? $last : $now);
        $elapsed = max(0.0, $this->secondsBetween($last, $now));
        $current = min($this->floatField($row, 'capacity'), $this->floatField($row, 'token_balance') + $elapsed * $this->floatField($row, 'refill_per_second'));
        if ($current < 1.0) {
            return false;
        }
        $update = $this->pdo->prepare(
            'UPDATE ' . $this->rateLimitsTable . ' SET token_balance = :token_balance, last_refilled_at = :last_refilled_at, updated_at = :updated_at'
            . ' WHERE bucket_class = :bucket_class AND scope_hash = :scope_hash',
        );
        $update->execute([
            'token_balance' => $current - 1.0,
            'last_refilled_at' => $nowText,
            'updated_at' => $nowText,
            'bucket_class' => $bucketClass,
            'scope_hash' => $scopeHash,
        ]);

        return true;
    }

    private function actionTable(string $kind): string
    {
        return match ($kind) {
            'email_verification' => $this->verificationTokensTable,
            'email_change' => $this->emailChangeTokensTable,
            'password_reset' => $this->resetTokensTable,
            default => throw new AuthException('action_token_kind'),
        };
    }

    /** @param array<string, mixed> $row */
    private function user(array $row): UserRecord
    {
        return new UserRecord(
            $this->intField($row, 'id'),
            $this->stringField($row, 'public_id'),
            $this->stringField($row, 'email'),
            $this->stringField($row, 'password_hash'),
            $this->stringField($row, 'status'),
            $this->nullableDate($row['email_verified_at']),
            $this->intField($row, 'login_failed_count'),
            $this->nullableDate($row['login_failed_window_at']),
            $this->nullableDate($row['login_locked_until']),
            $this->nullableDate($row['password_changed_at']),
            $this->stringField($row, 'preferred_locale'),
            $this->nullableDate($row['suspended_at']),
            $row['suspended_by_user_id'] === null ? null : $this->intField($row, 'suspended_by_user_id'),
            $row['suspension_reason'] === null ? null : $this->stringField($row, 'suspension_reason'),
            $this->parseDate($this->stringField($row, 'created_at')),
            $this->parseDate($this->stringField($row, 'updated_at')),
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
        throw new AuthException('account_field');
    }

    /** @param array<string, mixed> $row */
    private function stringField(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new AuthException('account_field');
        }

        return $value;
    }

    /** @param array<string, mixed> $row */
    private function floatField(array $row, string $key): float
    {
        $value = $row[$key] ?? null;
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }
        throw new AuthException('rate_limit_field');
    }

    private function formatDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    private function nullableDate(mixed $value): ?DateTimeImmutable
    {
        return $value === null ? null : $this->parseDate($value);
    }

    private function parseDate(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new AuthException('account_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new AuthException('account_date');
        }

        return $date;
    }

    private function secondsBetween(DateTimeImmutable $start, DateTimeImmutable $end): float
    {
        return $end->getTimestamp() - $start->getTimestamp() + ((int) $end->format('v') - (int) $start->format('v')) / 1000;
    }
}
