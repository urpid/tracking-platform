<?php

declare(strict_types=1);

namespace TrackingPlatform\BackendTests\Integration\Auth;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PdoSessionStore;
use TrackingPlatform\Auth\AccountService;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\AuthException;
use TrackingPlatform\Auth\Mailer;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Auth\SessionCredentials;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Shared\Config\LegalConfig;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationRunner;
use TrackingPlatform\Shared\Database\NullSchemaPreflight;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SchemaMigrationsRepository;
use TrackingPlatform\Shared\Database\SqlScriptParser;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class AuthPdoStoreTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $store = new ProtectedFileStore($directory);
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader($store));
        (new MigrationRunner(
            $this->pdo,
            $catalog,
            $this->tables,
            new SchemaMigrationsRepository($this->tables),
            new SqlScriptParser(),
            new NullSchemaPreflight(),
        ))->apply();
    }

    public function testOwnerDeletionRemovesDeviceGrantsBeforeDevicesAndKeepsForeignDevices(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $passwords = new PasswordService(str_repeat('p', 32), false);
        $clock = new FrozenClock($this->time('2026-10-15 12:00:00.000'));
        $now = $clock->now();
        $owner = $accounts->activateUser($accounts->createPendingUser('delete-shared-owner@example.test', $passwords->hash('owner password 12'), 'de', $now)->id, $now);
        $foreign = $accounts->activateUser($accounts->createPendingUser('delete-shared-foreign@example.test', 'unused hash', 'de', $now)->id, $now);
        $third = $accounts->activateUser($accounts->createPendingUser('delete-shared-third@example.test', 'unused hash', 'de', $now)->id, $now);
        $devices = new \TrackingPlatform\Devices\PdoDeviceRepository($this->pdo, $this->tables);
        $ownedDevice = $devices->insert($owner->id, null, 'Owned', null, $now);
        $foreignDevice = $devices->insert($foreign->id, null, 'Foreign', null, $now);
        $grants = new \TrackingPlatform\Sharing\PdoSharingRepository($this->pdo, $this->tables);
        $outgoing = $grants->insertGrant($owner->id, $foreign->id, 'device', $ownedDevice->id, 'read', $now);
        $incoming = $grants->insertGrant($foreign->id, $owner->id, 'device', $foreignDevice->id, 'manage', $now);
        $unrelated = $grants->insertGrant($foreign->id, $third->id, 'device', $foreignDevice->id, 'read', $now);

        $this->accountService($accounts, $passwords, $clock)->deleteOwnAccount($owner->id, 'owner password 12');

        self::assertNull($accounts->findUserById($owner->id));
        self::assertNull($devices->findById($ownedDevice->id));
        self::assertNotNull($devices->findById($foreignDevice->id));
        self::assertNull($grants->findGrant($outgoing->id));
        self::assertNull($grants->findGrant($incoming->id));
        self::assertNotNull($grants->findGrant($unrelated->id));
    }

    public function testDelayedLoginAttemptDoesNotCreateExtraRateBudget(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->time('2026-10-15 12:00:00.000');
        foreach ([$now->modify('+10 seconds'), $now, $now->modify('+10 seconds')] as $receivedAt) {
            self::assertTrue($accounts->checkAndRecordLogin('delayed@example.test', '192.0.2.91', $receivedAt));
        }
        $buckets = $this->pdo->query('SELECT token_balance FROM ' . $this->tables->resolve('rate_limit_buckets') . ' ORDER BY bucket_class');
        self::assertNotFalse($buckets);
        $balances = [];
        foreach ($buckets->fetchAll(PDO::FETCH_COLUMN) as $value) {
            self::assertIsNumeric($value);
            $balances[] = (float) $value;
        }
        self::assertSame([27.0, 27.0], $balances);
    }

    public function testLoginBurstDoesNotAccumulateRepeatedFractionalMilliseconds(): void
    {
        $store = new PdoAccountStore($this->pdo, $this->tables);
        $now = new DateTimeImmutable('2026-10-15T12:00:00.000900Z');
        for ($index = 0; $index < 30; ++$index) {
            self::assertTrue($store->checkAndRecordLogin('fraction@example.test', '192.0.2.70', $now));
        }
        self::assertFalse($store->checkAndRecordLogin('fraction@example.test', '192.0.2.70', $now->modify('+1999 milliseconds')));
        self::assertTrue($store->checkAndRecordLogin('fraction@example.test', '192.0.2.70', $now->modify('+2 seconds')));
    }

    public function testPdoSessionStoreCreatesTouchesAndRevokesHashOnlySessions(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->time('2026-10-15 12:00:00.000');
        $user = $accounts->createPendingUser('session@example.test', 'hash', 'de', $now);
        $sessions = new PdoSessionStore($this->pdo, $this->tables);
        $service = new SessionService($sessions, new FrozenClock($now), new SessionConfig('tracking_session', true, true, 'Lax', 43200, 2592000), new TokenService(), str_repeat('k', 32), 300, $accounts);
        $credentials = $service->create($user->id);

        $stored = $sessions->findByTokenHash(hash('sha256', $credentials->token, true));
        self::assertNotNull($stored);
        self::assertNotSame($credentials->token, $stored->tokenHash);
        self::assertSame($user->id, $stored->userId);

        $sessions->touchSession($stored->id, $now->modify('+5 minutes'), $now->modify('+12 hours'));
        $touched = $sessions->findByTokenHash(hash('sha256', $credentials->token, true));
        self::assertNotNull($touched);
        self::assertEquals($now->modify('+5 minutes'), $touched->lastUsedAt);

        $sessions->revokeSession($touched->id, 'test', $now->modify('+6 minutes'));
        self::assertNotNull($sessions->findByTokenHash(hash('sha256', $credentials->token, true)));
        self::assertNotNull($sessions->findByTokenHash(hash('sha256', $credentials->token, true))->revokedAt);
    }

    public function testDelayedSessionTouchDoesNotUndoMoreRecentActivity(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->time('2026-10-15 12:00:00.000');
        $user = $accounts->createPendingUser('session-order@example.test', 'hash', 'de', $now);
        $sessions = new PdoSessionStore($this->pdo, $this->tables);
        $hash = hash('sha256', 'synthetic-session', true);
        $session = $sessions->createSession($user->id, $hash, $now, $now->modify('+12 hours'), $now->modify('+30 days'));

        $sessions->touchSession($session->id, $now->modify('+6 minutes'), $now->modify('+12 hours +6 minutes'));
        $sessions->touchSession($session->id, $now->modify('+5 minutes'), $now->modify('+12 hours +5 minutes'));
        $stored = $sessions->findByTokenHash($hash);
        self::assertNotNull($stored);
        self::assertEquals($now->modify('+6 minutes'), $stored->lastUsedAt);
        self::assertEquals($now->modify('+12 hours +6 minutes'), $stored->idleExpiresAt);
    }

    public function testUnsuspendingAnUnverifiedAccountPreservesVerificationRequirement(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->time('2026-10-15 12:00:00.000');
        $user = $accounts->createPendingUser('pending-unsuspend@example.test', 'hash', 'de', $now);
        $accounts->suspendUser($user->id, $user->id, 'test', $now);
        $restored = $accounts->unsuspendUser($user->id, $now);
        self::assertSame('pending_verification', $restored->status);
        self::assertNull($restored->emailVerifiedAt);
        self::assertFalse((new PdoAccessRepository($this->pdo, $this->tables))->isActiveUser($user->id));
        self::assertSame('active', $accounts->activateUser($user->id, $now)->status);
        $accounts->suspendUser($user->id, $user->id, 'test', $now);
        self::assertSame('active', $accounts->unsuspendUser($user->id, $now)->status);
    }

    public function testPdoAccountStoreConsumesAndInvalidatesActionTokensAndPersistsLegalHistory(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->time('2026-10-15 12:00:00.000');
        $user = $accounts->createPendingUser('account@example.test', 'hash', 'de', $now);
        $accounts->addLegalConsent($user->id, 'terms', 'v1', 'test', $now);
        $accounts->addLegalConsent($user->id, 'privacy', 'v1', 'test', $now);
        self::assertTrue($accounts->hasCurrentLegalConsents($user->id, 'v1', 'v1'));
        self::assertFalse($accounts->hasCurrentLegalConsents($user->id, 'V1', 'v1'));
        self::assertFalse($accounts->hasCurrentLegalConsents($user->id, 'v1', 'V1'));
        self::assertFalse($accounts->hasCurrentLegalConsents($user->id, 'v1 ', 'v1'));

        $token = 'emv_' . str_repeat('a', 43);
        $accounts->saveActionToken('email_verification', $user->id, hash('sha256', $token, true), null, $now, $now->modify('+1 hour'));
        $action = $accounts->transaction(fn() => $accounts->consumeActionToken('email_verification', hash('sha256', $token, true), $now->modify('+1 minute')));
        self::assertNotNull($action);
        self::assertNull($accounts->transaction(fn() => $accounts->consumeActionToken('email_verification', hash('sha256', $token, true), $now->modify('+2 minutes'))));

        $second = 'emv_' . str_repeat('b', 43);
        $accounts->saveActionToken('email_verification', $user->id, hash('sha256', $second, true), null, $now, $now->modify('+1 hour'));
        $accounts->invalidateOpenActionTokens('email_verification', $user->id, $now->modify('+3 minutes'));
        self::assertNull($accounts->transaction(fn() => $accounts->consumeActionToken('email_verification', hash('sha256', $second, true), $now->modify('+4 minutes'))));
    }

    public function testPdoAccountServiceRegistersVerifiesAndLogsIn(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $sessionStore = new PdoSessionStore($this->pdo, $this->tables);
        $clock = new FrozenClock($this->time('2026-10-15 12:00:00.000'));
        $mailer = new class implements Mailer {
            /** @var list<array{recipient: string, subject: string, body: string, html: ?string}> */
            public array $messages = [];

            public function send(string $recipient, string $subject, string $body, ?string $htmlBody = null): void
            {
                $this->messages[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body, 'html' => $htmlBody];
            }
        };
        $sessions = new SessionService($sessionStore, $clock, new SessionConfig('tracking_session', true, true, 'Lax', 43200, 2592000), new TokenService(), str_repeat('k', 32), 300, $accounts);
        $service = new AccountService(
            $accounts,
            new PasswordService(str_repeat('p', 32), false),
            $sessions,
            new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)),
            $clock,
            new TokenService(),
            $mailer,
            new LegalConfig('terms-v1', 'privacy-v1'),
            'https://example.test/tracking',
        );

        $registered = $service->register(
            'person@example.test',
            'a password with 12 chars',
            'a password with 12 chars',
            'terms-v1',
            'privacy-v1',
            'de',
            'registration',
            '192.0.2.30',
            $this->time('2026-10-15 11:59:56.000'),
        );
        self::assertSame('pending_verification', $registered['status']);
        preg_match('/#(emv_[A-Za-z0-9_-]{43})/', $mailer->messages[0]['body'], $match);
        $verificationToken = $match[1] ?? null;
        self::assertIsString($verificationToken);
        $verified = $service->verifyEmail($verificationToken);
        self::assertSame('active', $verified['status']);

        $login = $service->login('person@example.test', 'a password with 12 chars', '192.0.2.30');
        self::assertTrue($login['success']);
        $credentials = $login['session'] ?? null;
        self::assertInstanceOf(SessionCredentials::class, $credentials);
        self::assertNotNull($sessionStore->findByTokenHash(hash('sha256', $credentials->token, true)));
    }

    public function testPdoRegistrationRejectsDisposableDomainBeforeCreatingAccount(): void
    {
        $accounts = new PdoAccountStore(
            $this->pdo,
            $this->tables,
            disposableDomainChecker: static fn(string $domain): bool => $domain === 'mail.invalid',
        );
        $service = $this->accountService($accounts, new PasswordService(str_repeat('p', 32), false), new FrozenClock($this->time('2026-10-15 12:00:00.000')));

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('disposable_email');
        $service->register('person@mail.invalid', 'a password with 12 chars', 'a password with 12 chars', 'terms-v1', 'privacy-v1', 'de', 'registration', '192.0.2.31', $this->time('2026-10-15 11:59:56.000'));
    }

    public function testSuspensionBlocksOldVerificationResetAndEmailChangeActions(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $passwords = new PasswordService(str_repeat('p', 32), false);
        $clock = new FrozenClock($this->time('2026-10-15 12:00:00.000'));
        $service = $this->accountService($accounts, $passwords, $clock);
        $now = $clock->now();

        $pending = $accounts->createPendingUser('suspended-verify@example.test', $passwords->hash('account password 12'), 'de', $now);
        $verificationToken = 'emv_' . str_repeat('v', 43);
        $accounts->saveActionToken('email_verification', $pending->id, hash('sha256', $verificationToken, true), null, $now, $now->modify('+1 hour'));
        $accounts->suspendUser($pending->id, $pending->id, 'verification test', $now);
        try {
            $service->verifyEmail($verificationToken);
            self::fail('A verification token must not activate a suspended account.');
        } catch (AuthException $exception) {
            self::assertSame('forbidden', $exception->reason);
        }
        $suspended = $accounts->findUserById($pending->id);
        self::assertNotNull($suspended);
        self::assertSame('suspended', $suspended->status);
        self::assertNotNull($suspended->suspendedAt);

        $resetPending = $accounts->createPendingUser('suspended-reset@example.test', $passwords->hash('account password 12'), 'de', $now);
        $resetUser = $accounts->activateUser($resetPending->id, $now);
        $resetToken = 'rst_' . str_repeat('r', 43);
        $accounts->saveActionToken('password_reset', $resetUser->id, hash('sha256', $resetToken, true), null, $now, $now->modify('+1 hour'));
        $accounts->suspendUser($resetUser->id, $resetUser->id, 'reset test', $now);
        try {
            $service->resetPassword($resetToken, 'replacement password 12', 'replacement password 12');
            self::fail('A reset token must not change a suspended account.');
        } catch (AuthException $exception) {
            self::assertSame('forbidden', $exception->reason);
        }
        $resetAfter = $accounts->findUserById($resetUser->id);
        self::assertNotNull($resetAfter);
        self::assertSame($resetUser->passwordHash, $resetAfter->passwordHash);

        $emailPending = $accounts->createPendingUser('suspended-email@example.test', $passwords->hash('account password 12'), 'de', $now);
        $emailUser = $accounts->activateUser($emailPending->id, $now);
        $emailToken = 'ect_' . str_repeat('e', 43);
        $accounts->saveActionToken('email_change', $emailUser->id, hash('sha256', $emailToken, true), 'new-suspended-email@example.test', $now, $now->modify('+1 hour'));
        $accounts->suspendUser($emailUser->id, $emailUser->id, 'email test', $now);
        try {
            $service->confirmEmailChange($emailToken);
            self::fail('An email-change token must not change a suspended account.');
        } catch (AuthException $exception) {
            self::assertSame('forbidden', $exception->reason);
        }
        $emailAfter = $accounts->findUserById($emailUser->id);
        self::assertNotNull($emailAfter);
        self::assertSame('suspended-email@example.test', $emailAfter->email);
    }

    public function testPasswordResetInvalidatesAllOtherOpenResetTokens(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $passwords = new PasswordService(str_repeat('p', 32), false);
        $clock = new FrozenClock($this->time('2026-10-15 12:00:00.000'));
        $service = $this->accountService($accounts, $passwords, $clock);
        $user = $accounts->activateUser($accounts->createPendingUser('multi-reset@example.test', $passwords->hash('account password 12'), 'de', $clock->now())->id, $clock->now());
        $foreign = $accounts->activateUser($accounts->createPendingUser('multi-reset-foreign@example.test', $passwords->hash('foreign password 12'), 'de', $clock->now())->id, $clock->now());
        $firstToken = 'rst_' . str_repeat('a', 43);
        $secondToken = 'rst_' . str_repeat('b', 43);
        $emailToken = 'ect_' . str_repeat('c', 43);
        $foreignToken = 'rst_' . str_repeat('d', 43);
        $accounts->saveActionToken('password_reset', $user->id, hash('sha256', $firstToken, true), null, $clock->now(), $clock->now()->modify('+30 minutes'));
        $accounts->saveActionToken('password_reset', $user->id, hash('sha256', $secondToken, true), null, $clock->now(), $clock->now()->modify('+30 minutes'));
        $accounts->saveActionToken('email_change', $user->id, hash('sha256', $emailToken, true), 'unused@example.test', $clock->now(), $clock->now()->modify('+1 hour'));
        $accounts->saveActionToken('password_reset', $foreign->id, hash('sha256', $foreignToken, true), null, $clock->now(), $clock->now()->modify('+30 minutes'));

        $result = $service->resetPassword($firstToken, 'new password 123', 'new password 123');
        self::assertSame($user->id, $result['user_id']);
        self::assertNull($accounts->transaction(fn() => $accounts->consumeActionToken('password_reset', hash('sha256', $secondToken, true), $clock->now())));
        self::assertNull($accounts->transaction(fn() => $accounts->consumeActionToken('email_change', hash('sha256', $emailToken, true), $clock->now())));
        self::assertSame($foreign->id, $service->resetPassword($foreignToken, 'foreign replacement 12', 'foreign replacement 12')['user_id']);
        $invalidatedReset = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('user_password_reset_tokens') . ' WHERE user_id = ? AND invalidated_at IS NOT NULL');
        $invalidatedReset->execute([$user->id]);
        self::assertSame(1, (int) $invalidatedReset->fetchColumn());
        $invalidatedEmail = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('user_email_change_tokens') . ' WHERE user_id = ? AND invalidated_at IS NOT NULL');
        $invalidatedEmail->execute([$user->id]);
        self::assertSame(1, (int) $invalidatedEmail->fetchColumn());
        $foreignInvalidated = $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('user_email_change_tokens') . ' WHERE user_id = ' . $foreign->id . ' AND invalidated_at IS NOT NULL');
        self::assertNotFalse($foreignInvalidated);
        self::assertSame(0, (int) $foreignInvalidated->fetchColumn());
    }

    public function testPdoAccountStoreConvertsConcurrentEmailUniqueConflictToDomainError(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->time('2026-10-15 12:00:00.000');
        $first = $accounts->createPendingUser('email-race-first@example.test', 'hash', 'de', $now);
        $second = $accounts->createPendingUser('email-race-second@example.test', 'hash', 'de', $now);

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('email_unavailable');
        $accounts->replaceEmail($first->id, $second->email, $now);
    }

    public function testExpiredPendingAccountCleanupRemovesDependenciesAndAllowsReregistration(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $passwords = new PasswordService(str_repeat('p', 32), false);
        $clock = new FrozenClock($this->time('2026-10-15 12:00:00.000'));
        $service = $this->accountService($accounts, $passwords, $clock);
        $expiredAt = $clock->now()->modify('-24 hours');
        $expired = $accounts->createPendingUser('expired-registration@example.test', $passwords->hash('account password 12'), 'de', $expiredAt);
        $accounts->addLegalConsent($expired->id, 'terms', 'terms-v1', 'test', $expiredAt);
        $accounts->addLegalConsent($expired->id, 'privacy', 'privacy-v1', 'test', $expiredAt);
        $token = 'emv_' . str_repeat('x', 43);
        $accounts->saveActionToken('email_verification', $expired->id, hash('sha256', $token, true), null, $expiredAt, $expiredAt->modify('+1 hour'));

        $activePending = $accounts->createPendingUser('old-active@example.test', $passwords->hash('account password 12'), 'de', $expiredAt);
        $active = $accounts->activateUser($activePending->id, $expiredAt);

        $registered = $service->register(
            'expired-registration@example.test',
            'replacement password 12',
            'replacement password 12',
            'terms-v1',
            'privacy-v1',
            'de',
            'registration',
            '192.0.2.88',
            $clock->now()->modify('-4 seconds'),
        );

        $registeredId = $registered['user_id'] ?? null;
        self::assertIsInt($registeredId);
        self::assertNotSame($expired->id, $registeredId);
        self::assertNull($accounts->findUserById($expired->id));
        self::assertNotNull($accounts->findUserById($active->id));
        $oldTokens = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('user_email_verification_tokens') . ' WHERE user_id = ?');
        $oldTokens->execute([$expired->id]);
        self::assertSame(0, (int) $oldTokens->fetchColumn());
        $newTokens = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('user_email_verification_tokens') . ' WHERE user_id = ?');
        $newTokens->execute([$registeredId]);
        self::assertSame(1, (int) $newTokens->fetchColumn());
    }

    public function testPdoAccountDeletionRemovesOwnedDevicePositionAndTokenInForeignKeyOrder(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->time('2026-10-15 12:00:00.000');
        $user = $accounts->createPendingUser('delete@example.test', 'hash', 'de', $now);
        $devices = $this->tables->resolve('devices');
        $tokens = $this->tables->resolve('device_tokens');
        $positions = $this->tables->resolve('positions');
        $hardware = $this->tables->resolve('device_hardware_state');
        $this->pdo->prepare(
            'INSERT INTO ' . $devices . ' (public_id, owner_user_id, device_type_id, name, description, last_contact_at, last_valid_position_id, open_command_id, created_at, updated_at)'
            . ' VALUES (:public_id, :owner, NULL, :name, NULL, :last_contact, NULL, NULL, :created_at, :updated_at)',
        )->execute([
            'public_id' => 'dev_' . str_repeat('a', 22),
            'owner' => $user->id,
            'name' => 'Test device',
            'last_contact' => $now->format('Y-m-d H:i:s.v'),
            'created_at' => $now->format('Y-m-d H:i:s.v'),
            'updated_at' => $now->format('Y-m-d H:i:s.v'),
        ]);
        $deviceId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO ' . $hardware . ' (device_id, hardware_instance, board_target, reported_at, updated_at) VALUES (:device_id, :instance, :board, :reported_at, :updated_at)',
        )->execute([
            'device_id' => $deviceId,
            'instance' => 'hw_test',
            'board' => 'h707',
            'reported_at' => $now->format('Y-m-d H:i:s.v'),
            'updated_at' => $now->format('Y-m-d H:i:s.v'),
        ]);
        $this->pdo->prepare(
            'INSERT INTO ' . $tokens . ' (device_id, generation_no, token_prefix, token_hash, status, created_at)'
            . ' VALUES (:device_id, 1, :token_prefix, :token_hash, :status, :created_at)',
        )->execute([
            'device_id' => $deviceId,
            'token_prefix' => 'dvt_aaaaaaaa',
            'token_hash' => hash('sha256', 'device-token', true),
            'status' => 'active',
            'created_at' => $now->format('Y-m-d H:i:s.v'),
        ]);
        $tokenId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO ' . $positions . ' (device_id, device_token_id, identity_kind, recording_id, identity_hash, measured_at, sequence, received_at, latitude, longitude, raw_payload, payload_hash, ingest_request_hash, batch_index, validation_status, validation_errors, usable_position, created_at)'
            . ' VALUES (:device_id, :token_id, :identity_kind, NULL, :identity_hash, :measured_at, NULL, :received_at, 47.1, 11.1, :raw_payload, :payload_hash, :request_hash, 0, :validation_status, :validation_errors, 1, :created_at)',
        )->execute([
            'device_id' => $deviceId,
            'token_id' => $tokenId,
            'identity_kind' => 'measured_at',
            'identity_hash' => hash('sha256', 'identity', true),
            'measured_at' => $now->format('Y-m-d H:i:s.v'),
            'received_at' => $now->format('Y-m-d H:i:s.v'),
            'raw_payload' => '{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47.1,"longitude":11.1}',
            'payload_hash' => hash('sha256', 'payload', true),
            'request_hash' => hash('sha256', 'request', true),
            'validation_status' => 'valid_position',
            'validation_errors' => '[]',
            'created_at' => $now->format('Y-m-d H:i:s.v'),
        ]);
        $positionId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('UPDATE ' . $devices . ' SET last_valid_position_id = :position_id WHERE id = :id')->execute(['position_id' => $positionId, 'id' => $deviceId]);

        $accounts->deleteUserAggregate($user->id);

        $deviceCount = $this->pdo->query('SELECT COUNT(*) FROM ' . $devices . ' WHERE id = ' . $deviceId);
        $positionCount = $this->pdo->query('SELECT COUNT(*) FROM ' . $positions . ' WHERE id = ' . $positionId);
        $tokenCount = $this->pdo->query('SELECT COUNT(*) FROM ' . $tokens . ' WHERE id = ' . $tokenId);
        $hardwareCount = $this->pdo->query('SELECT COUNT(*) FROM ' . $hardware . ' WHERE device_id = ' . $deviceId);
        self::assertNotFalse($deviceCount);
        self::assertNotFalse($positionCount);
        self::assertNotFalse($tokenCount);
        self::assertNotFalse($hardwareCount);
        self::assertFalse((bool) $deviceCount->fetchColumn());
        self::assertFalse((bool) $positionCount->fetchColumn());
        self::assertFalse((bool) $tokenCount->fetchColumn());
        self::assertFalse((bool) $hardwareCount->fetchColumn());
        self::assertNull($accounts->findUserById($user->id));
    }

    public function testPdoAccountDeletionNullsActorReferencesOnForeignResourcesAndKeepsOtherOperator(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->time('2026-10-15 12:00:00.000');
        $deleted = $accounts->createPendingUser('actor-delete@example.test', 'hash', 'de', $now);
        $survivor = $accounts->createPendingUser('actor-survivor@example.test', 'hash', 'de', $now);
        $foreignOwner = $accounts->createPendingUser('actor-foreign-owner@example.test', 'hash', 'de', $now);
        $date = $now->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, ?, ?, ?, NULL), (?, ?, ?, ?, NULL)')->execute([$deleted->id, 'operator', $deleted->id, $date, $survivor->id, 'operator', $deleted->id, $date]);

        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('devices') . ' (public_id, owner_user_id, device_type_id, name, description, last_contact_at, last_valid_position_id, open_command_id, created_at, updated_at) VALUES (?, ?, NULL, ?, NULL, NULL, NULL, NULL, ?, ?)')->execute(['dev_actor_foreign', $foreignOwner->id, 'Foreign actor device', $date, $date]);
        $deviceId = (int) $this->pdo->lastInsertId();
        $packageHash = hash('sha256', 'actor-package', true);
        $payloadHash = hash('sha256', 'actor-payload', true);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('firmware_releases') . ' (public_id, version, status, board_target, board_revision, original_filename, storage_key, package_size_bytes, package_sha256, payload_size_bytes, payload_sha256, build_reference, release_notes, created_by_user_id, published_by_user_id, published_at, withdrawn_by_user_id, withdrawn_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, ?, ?, ?, ?, ?, ?, ?)')->execute(['fwr_actor_foreign', '0.1.0', 'withdrawn', 'h707', 'rev_1', 'actor.gtfw', 'fwr_actor_foreign.gtfw.php', 1, $packageHash, 1, $payloadHash, $deleted->id, $deleted->id, $date, $deleted->id, $date, $date, $date]);
        $releaseId = (int) $this->pdo->lastInsertId();
        $commandPayload = '{}';
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_commands') . ' (public_id, device_id, created_by_user_id, command_type, command_payload, status, created_at, delivered_at, completed_at, timeout_at, result_success, result_code, result_payload, result_validation_status, result_validation_errors, result_received_at, result_payload_hash, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, ?)')->execute(['cmd_actor_foreign', $deviceId, $deleted->id, 'firmware_update', $commandPayload, 'pending', $date, $date]);
        $commandId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('firmware_update_assignments') . ' (public_id, device_id, firmware_release_id, initiated_by_user_id, command_id, update_policy, status, observed_board_target, observed_board_revision, failure_code, created_at, queued_at, delivered_at, download_started_at, install_started_at, completed_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, NULL, NULL, NULL, NULL, ?)')->execute(['fua_actor_foreign', $deviceId, $releaseId, $deleted->id, $commandId, 'wifi_only', 'command_created', 'h707', 'rev_1', $date, $date, $date]);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('activities') . ' (public_id, device_id, created_by_user_id, client_activity_id, activity_type, status, started_at, ended_at, created_at, updated_at) VALUES (?, ?, ?, NULL, ?, ?, NULL, NULL, ?, ?)')->execute(['act_actor_foreign', $deviceId, $deleted->id, 'training', 'active', $date, $date]);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('track_adjustments') . ' (device_id, track_id, performed_by_user_id, action, created_at, details_json) VALUES (?, NULL, ?, ?, ?, ?)')->execute([$deviceId, $deleted->id, 'confirm', $date, '{}']);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_access_grants') . ' (owner_user_id, grantee_user_id, scope_kind, device_id, permission, created_at, revoked_at, revoked_by_user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([$foreignOwner->id, $survivor->id, 'device', $deviceId, 'read', $date, $date, $deleted->id]);

        $accounts->deleteUserAggregate($deleted->id);

        self::assertSame(1, $this->scalarInt('SELECT COUNT(*) FROM ' . $this->tables->resolve('user_roles') . ' WHERE user_id = ' . $survivor->id . ' AND revoked_at IS NULL'));
        self::assertNull($this->scalar('SELECT granted_by_user_id FROM ' . $this->tables->resolve('user_roles') . ' WHERE user_id = ' . $survivor->id));
        self::assertNull($this->scalar('SELECT created_by_user_id FROM ' . $this->tables->resolve('device_commands') . ' WHERE id = ' . $commandId));
        self::assertNull($this->scalar('SELECT initiated_by_user_id FROM ' . $this->tables->resolve('firmware_update_assignments') . ' WHERE command_id = ' . $commandId));
        self::assertNull($this->scalar('SELECT created_by_user_id FROM ' . $this->tables->resolve('activities') . ' WHERE public_id = \'act_actor_foreign\''));
        self::assertNull($this->scalar('SELECT performed_by_user_id FROM ' . $this->tables->resolve('track_adjustments') . ' WHERE device_id = ' . $deviceId));
        self::assertNull($this->scalar('SELECT revoked_by_user_id FROM ' . $this->tables->resolve('device_access_grants') . ' WHERE device_id = ' . $deviceId));
        self::assertNull($this->scalar('SELECT created_by_user_id FROM ' . $this->tables->resolve('firmware_releases') . ' WHERE id = ' . $releaseId));
        self::assertNull($this->scalar('SELECT published_by_user_id FROM ' . $this->tables->resolve('firmware_releases') . ' WHERE id = ' . $releaseId));
        self::assertNull($this->scalar('SELECT withdrawn_by_user_id FROM ' . $this->tables->resolve('firmware_releases') . ' WHERE id = ' . $releaseId));
        self::assertNotNull($accounts->findUserById($survivor->id));
        self::assertNull($accounts->findUserById($deleted->id));
    }

    public function testAccountDeletionDetachesForeignAttributionsWithoutRemovingOtherOwnerData(): void
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $passwords = new PasswordService(str_repeat('p', 32), false);
        $clock = new FrozenClock($this->time('2026-10-15 12:00:00.000'));
        $now = $clock->now();
        $ownerPending = $accounts->createPendingUser('purge-owner@example.test', $passwords->hash('owner password 12'), 'de', $now);
        $owner = $accounts->activateUser($ownerPending->id, $now);
        $employeePending = $accounts->createPendingUser('purge-employee@example.test', $passwords->hash('employee password 12'), 'de', $now);
        $employee = $accounts->activateUser($employeePending->id, $now);
        $otherPending = $accounts->createPendingUser('purge-other@example.test', $passwords->hash('other password 12'), 'de', $now);
        $other = $accounts->activateUser($otherPending->id, $now);
        $date = $now->format('Y-m-d H:i:s.v');

        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, \'operator\', ?, ?, NULL)')->execute([$owner->id, $employee->id, $date]);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('devices') . ' (public_id, owner_user_id, device_type_id, name, description, created_at, updated_at) VALUES (?, ?, NULL, ?, NULL, ?, ?)')->execute(['dev_purge_owner_' . bin2hex(random_bytes(8)), $owner->id, 'Purge owner device', $date, $date]);
        $deviceId = (int) $this->pdo->lastInsertId();

        $commandInsert = $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('device_commands') . ' (public_id, device_id, created_by_user_id, command_type, command_payload, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, \'pending\', ?, ?)',
        );
        $commandInsert->execute(['cmd_purge_' . bin2hex(random_bytes(8)), $deviceId, $employee->id, 'set_time', '{}', $date, $date]);
        $commandId = (int) $this->pdo->lastInsertId();

        $releaseInsert = $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('firmware_releases') . ' (public_id, version, status, board_target, board_revision, original_filename, storage_key, package_size_bytes, package_sha256, payload_size_bytes, payload_sha256, build_reference, release_notes, created_by_user_id, published_by_user_id, published_at, withdrawn_by_user_id, withdrawn_at, created_at, updated_at)'
            . ' VALUES (?, ?, ?, \'h707\', \'\', ?, ?, 8, ?, 4, ?, NULL, NULL, ?, ?, ?, ?, ?, ?, ?)',
        );
        $releaseIds = [];
        foreach ([
            ['1.0.0', 'published', $employee->id, $owner->id, null],
            ['1.0.1', 'published', $owner->id, $employee->id, null],
            ['1.0.2', 'withdrawn', $owner->id, $owner->id, $employee->id],
        ] as $index => [$version, $status, $createdBy, $publishedBy, $withdrawnBy]) {
            $releaseInsert->execute([
                'rel_purge_' . ($index + 1) . '_' . bin2hex(random_bytes(4)),
                $version,
                $status,
                'purge-' . ($index + 1) . '.gtfw',
                'purge/' . ($index + 1),
                hash('sha256', 'package-' . $index, true),
                hash('sha256', 'payload-' . $index, true),
                $createdBy,
                $publishedBy,
                $date,
                $withdrawnBy,
                $withdrawnBy === null ? null : $date,
                $date,
                $date,
            ]);
            $releaseIds[] = (int) $this->pdo->lastInsertId();
        }

        $assignmentInsert = $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('firmware_update_assignments') . ' (public_id, device_id, firmware_release_id, initiated_by_user_id, command_id, update_policy, status, observed_board_target, observed_board_revision, failure_code, created_at, updated_at) VALUES (?, ?, ?, ?, ?, \'wifi_only\', \'command_created\', \'h707\', NULL, NULL, ?, ?)',
        );
        $assignmentInsert->execute(['fua_purge_' . bin2hex(random_bytes(8)), $deviceId, $releaseIds[0], $employee->id, $commandId, $date, $date]);
        $assignmentId = (int) $this->pdo->lastInsertId();

        $activityInsert = $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('activities') . ' (public_id, device_id, created_by_user_id, client_activity_id, activity_type, status, started_at, ended_at, created_at, updated_at) VALUES (?, ?, ?, NULL, \'trip\', \'active\', NULL, NULL, ?, ?)',
        );
        $activityInsert->execute(['act_purge_' . bin2hex(random_bytes(8)), $deviceId, $employee->id, $date, $date]);
        $activityId = (int) $this->pdo->lastInsertId();

        $adjustmentInsert = $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('track_adjustments') . ' (device_id, track_id, performed_by_user_id, action, created_at, details_json) VALUES (?, NULL, ?, \'confirm\', ?, \'{}\')',
        );
        $adjustmentInsert->execute([$deviceId, $employee->id, $date]);
        $adjustmentId = (int) $this->pdo->lastInsertId();

        $grantInsert = $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('device_access_grants') . ' (owner_user_id, grantee_user_id, scope_kind, device_id, permission, created_at, revoked_at, revoked_by_user_id) VALUES (?, ?, \'device\', ?, \'read\', ?, ?, ?)',
        );
        $grantInsert->execute([$owner->id, $other->id, $deviceId, $date, $date, $employee->id]);
        $grantId = (int) $this->pdo->lastInsertId();

        $service = $this->accountService($accounts, $passwords, $clock);
        $service->deleteUser($owner->id, $employee->id);

        self::assertNull($accounts->findUserById($employee->id));
        self::assertNotNull($accounts->findUserById($owner->id));
        self::assertNotNull($accounts->findUserById($other->id));
        $role = $this->pdo->prepare('SELECT granted_by_user_id FROM ' . $this->tables->resolve('user_roles') . ' WHERE user_id = ?');
        $role->execute([$owner->id]);
        self::assertNull($role->fetchColumn());
        foreach ([
            ['device_commands', 'created_by_user_id', $commandId],
            ['firmware_update_assignments', 'initiated_by_user_id', $assignmentId],
            ['activities', 'created_by_user_id', $activityId],
            ['track_adjustments', 'performed_by_user_id', $adjustmentId],
            ['device_access_grants', 'revoked_by_user_id', $grantId],
        ] as [$table, $column, $id]) {
            $statement = $this->pdo->prepare('SELECT ' . $column . ' FROM ' . $this->tables->resolve($table) . ' WHERE id = ?');
            $statement->execute([$id]);
            self::assertNull($statement->fetchColumn(), $table . ' attribution was not detached.');
        }
        $releases = $this->pdo->query('SELECT created_by_user_id, published_by_user_id, withdrawn_by_user_id FROM ' . $this->tables->resolve('firmware_releases') . ' ORDER BY id DESC LIMIT 3');
        if ($releases === false) {
            throw new \RuntimeException('Could not read firmware releases.');
        }
        $releaseRows = [];
        foreach ($releases->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                throw new \RuntimeException('Invalid firmware release row.');
            }
            $releaseRows[] = $row;
        }
        $releaseRows = array_reverse($releaseRows);
        $releaseField = static function (array $row, string $field): ?int {
            $value = $row[$field] ?? null;
            if ($value === null) {
                return null;
            }
            if (is_int($value)) {
                return $value;
            }
            if (is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1) {
                return (int) $value;
            }
            throw new \RuntimeException('Invalid firmware actor field.');
        };
        self::assertSame($owner->id, $releaseField($releaseRows[0], 'published_by_user_id'));
        self::assertNull($releaseField($releaseRows[0], 'withdrawn_by_user_id'));
        self::assertNull($releaseField($releaseRows[0], 'created_by_user_id'));
        self::assertSame($owner->id, $releaseField($releaseRows[1], 'created_by_user_id'));
        self::assertNull($releaseField($releaseRows[1], 'published_by_user_id'));
        self::assertSame($owner->id, $releaseField($releaseRows[2], 'created_by_user_id'));
        self::assertSame($owner->id, $releaseField($releaseRows[2], 'published_by_user_id'));
        self::assertNull($releaseField($releaseRows[2], 'withdrawn_by_user_id'));
        $deviceCount = $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('devices') . ' WHERE id = ' . $deviceId);
        if ($deviceCount === false) {
            throw new \RuntimeException('Could not read owner device.');
        }
        self::assertSame(1, (int) $deviceCount->fetchColumn());
    }

    private function time(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    private function scalar(string $sql): mixed
    {
        $statement = $this->pdo->query($sql);
        self::assertNotFalse($statement);
        return $statement->fetchColumn();
    }

    private function scalarInt(string $sql): int
    {
        $value = $this->scalar($sql);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1) {
            return (int) $value;
        }
        self::fail('Expected an integer scalar.');
    }

    private function accountService(PdoAccountStore $accounts, PasswordService $passwords, FrozenClock $clock): AccountService
    {
        $sessions = new SessionService(
            new PdoSessionStore($this->pdo, $this->tables),
            $clock,
            new SessionConfig('tracking_session', true, true, 'Lax', 43200, 2592000),
            new TokenService(),
            str_repeat('k', 32),
            300,
            $accounts,
        );

        return new AccountService(
            $accounts,
            $passwords,
            $sessions,
            new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)),
            $clock,
            new TokenService(),
            new class implements Mailer {
                public function send(string $recipient, string $subject, string $body, ?string $htmlBody = null): void {}
            },
            new LegalConfig('terms-v1', 'privacy-v1'),
            'https://example.test/tracking',
        );
    }
}
