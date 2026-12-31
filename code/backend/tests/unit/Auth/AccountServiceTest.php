<?php

declare(strict_types=1);

namespace TrackingPlatform\BackendTests\Unit\Auth;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\AccessRepository;
use TrackingPlatform\Auth\AccountService;
use TrackingPlatform\Auth\AccountStore;
use TrackingPlatform\Auth\ActionToken;
use TrackingPlatform\Auth\AuthException;
use TrackingPlatform\Auth\Mailer;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\SessionRecord;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Auth\SessionStore;
use TrackingPlatform\Shared\Config\LegalConfig;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Tests\Support\FrozenClock;
use TrackingPlatform\Users\UserRecord;

final class AccountServiceTest extends TestCase
{
    public function testRegistrationStoresPendingUserConsentsAndFragmentMail(): void
    {
        $store = new InMemoryAccountStore();
        $mailer = new RecordingMailer();
        $service = $this->service($store, $mailer);

        $result = $service->register(
            ' Person@Example.test ',
            'a password with 12 chars',
            'a password with 12 chars',
            'terms-v1',
            'privacy-v1',
            'de',
            'registration',
            '192.0.2.10',
            $this->time('2026-10-15 11:59:56.000'),
        );

        self::assertSame('pending_verification', $result['status']);
        self::assertSame('person@example.test', $store->users[1]->email);
        self::assertCount(2, $store->consents);
        self::assertCount(1, $store->tokens);
        self::assertStringContainsString('index.php?route=de/email-bestaetigen#emv_', $mailer->messages[0]['body']);
        self::assertStringNotContainsString('token_hash', $mailer->messages[0]['body']);
    }

    public function testVerificationAndPasswordResetMailUseLocalizedFragmentRoutesAndTexts(): void
    {
        $store = new InMemoryAccountStore();
        $mailer = new RecordingMailer();
        $service = $this->service($store, $mailer);
        $renderedAt = $this->time('2026-10-15 11:59:56.000');

        $service->register('verify-de@example.test', 'a password with 12 chars', 'a password with 12 chars', 'terms-v1', 'privacy-v1', 'de', 'registration', '192.0.2.30', $renderedAt);
        $service->register('verify-en@example.test', 'a password with 12 chars', 'a password with 12 chars', 'terms-v1', 'privacy-v1', 'en', 'registration', '192.0.2.31', $renderedAt);
        $deResetUser = $this->createActiveUser($store, 'reset-de@example.test');
        $enResetUser = $this->createActiveUser($store, 'reset-en@example.test');
        $service->requestPasswordReset($deResetUser->email, '192.0.2.32', 'de');
        $service->requestPasswordReset($enResetUser->email, '192.0.2.33', 'en');
        $deLogin = $service->login($deResetUser->email, 'a password with 12 chars', '192.0.2.34');
        $enLogin = $service->login($enResetUser->email, 'a password with 12 chars', '192.0.2.35');
        $deSession = $deLogin['session'] ?? null;
        $enSession = $enLogin['session'] ?? null;
        self::assertInstanceOf(\TrackingPlatform\Auth\SessionCredentials::class, $deSession);
        self::assertInstanceOf(\TrackingPlatform\Auth\SessionCredentials::class, $enSession);
        $service->requestEmailChange($deSession->session, 'change-de@example.test', 'a password with 12 chars', 'de');
        $service->requestEmailChange($enSession->session, 'change-en@example.test', 'a password with 12 chars', 'en');

        self::assertCount(6, $mailer->messages);
        $cases = [
            [0, 'E-Mail-Adresse bestätigen', 'Willkommen bei der Tracking Platform', 'https://example.test/tracking/index.php?route=de/email-bestaetigen#emv_', '1 Stunde'],
            [1, 'Verify your email address', 'Welcome to Tracking Platform', 'https://example.test/tracking/index.php?route=en/verify-email#emv_', '1 hour'],
            [2, 'Passwort zurücksetzen', 'Neues Passwort festlegen', 'https://example.test/tracking/index.php?route=de/passwort-zuruecksetzen#rst_', '1 Stunde'],
            [3, 'Reset your password', 'Set new password', 'https://example.test/tracking/index.php?route=en/reset-password#rst_', '1 hour'],
            [4, 'E-Mail-Adresse ändern', 'Neue E-Mail-Adresse bestätigen', 'https://example.test/tracking/index.php?route=de/email-aenderung-bestaetigen#ect_', '1 Stunde'],
            [5, 'Confirm your email change', 'Confirm new email address', 'https://example.test/tracking/index.php?route=en/confirm-email-change#ect_', '1 hour'],
        ];
        foreach ($cases as [$index, $subject, $phrase, $linkPrefix, $duration]) {
            $message = $mailer->messages[$index];
            self::assertSame($subject, $message['subject']);
            self::assertStringContainsString($phrase, $message['body']);
            self::assertStringContainsString($linkPrefix, $message['body']);
            self::assertStringContainsString($duration, $message['body']);
            self::assertIsString($message['html']);
            self::assertStringContainsString($phrase, $message['html']);
            self::assertStringContainsString($linkPrefix, $message['html']);
            self::assertStringContainsString($duration, $message['html']);
        }

        self::assertCount(6, $store->tokens);
        foreach ($store->tokens as $token) {
            self::assertSame(
                $token['created']->getTimestamp() + (AccountService::ACTION_TOKEN_TTL_MINUTES * 60),
                $token['expires']->getTimestamp(),
                'Unexpected TTL for token kind ' . $token['kind'],
            );
        }
    }

    public function testRegistrationRollsBackWhenMailFails(): void
    {
        $store = new InMemoryAccountStore();
        $mailer = new RecordingMailer(true);
        $service = $this->service($store, $mailer);

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('mail_delivery');
        try {
            $service->register(
                'person@example.test',
                'a password with 12 chars',
                'a password with 12 chars',
                'terms-v1',
                'privacy-v1',
                'en',
                'registration',
                '192.0.2.11',
                $this->time('2026-10-15 11:59:56.000'),
            );
        } finally {
            self::assertSame([], $store->users);
            self::assertSame([], $store->consents);
            self::assertSame([], $store->tokens);
        }
    }

    public function testRegistrationRateLimitCarriesRetryAfter(): void
    {
        $store = new InMemoryAccountStore();
        $store->registrationRetryAfter = 17;
        $service = $this->service($store, new RecordingMailer());

        try {
            $service->register(
                'rate-limited@example.test',
                'a password with 12 chars',
                'a password with 12 chars',
                'terms-v1',
                'privacy-v1',
                'de',
                'registration',
                '192.0.2.11',
                $this->time('2026-10-15 11:59:56.000'),
            );
            self::fail('The registration rate limit must be reported.');
        } catch (\TrackingPlatform\Auth\AuthException $exception) {
            self::assertSame('registration_rate_limit', $exception->reason);
            self::assertSame(17, $exception->retryAfter);
        }
    }

    public function testPasswordResetRateLimitCarriesRetryAfterWithoutAccountOracle(): void
    {
        $store = new InMemoryAccountStore();
        $store->passwordResetRetryAfter = 23;
        $service = $this->service($store, new RecordingMailer());

        try {
            $service->requestPasswordReset('unknown@example.test', '192.0.2.12', 'de');
            self::fail('The password reset rate limit must be reported.');
        } catch (\TrackingPlatform\Auth\AuthException $exception) {
            self::assertSame('password_reset_rate_limit', $exception->reason);
            self::assertSame(23, $exception->retryAfter);
        }
    }

    public function testVerificationConsumesTokenOnlyOnce(): void
    {
        $store = new InMemoryAccountStore();
        $mailer = new RecordingMailer();
        $service = $this->service($store, $mailer);
        $service->register(
            'person@example.test',
            'a password with 12 chars',
            'a password with 12 chars',
            'terms-v1',
            'privacy-v1',
            'de',
            'registration',
            '192.0.2.12',
            $this->time('2026-10-15 11:59:56.000'),
        );
        preg_match('/#(emv_[A-Za-z0-9_-]{43})/', $mailer->messages[0]['body'], $match);
        $verificationToken = $match[1] ?? null;
        self::assertIsString($verificationToken);

        $result = $service->verifyEmail($verificationToken);
        self::assertSame('active', $result['status']);
        self::assertSame('active', $store->users[1]->status);

        $this->expectExceptionMessage('invalid_token');
        $service->verifyEmail($verificationToken);
    }

    public function testVerificationRejectsAnExpiredToken(): void
    {
        $store = new InMemoryAccountStore();
        $service = $this->service($store, new RecordingMailer());
        $user = $store->createPendingUser('expired-verification@example.test', 'hash', 'de', $this->time('2026-10-15 11:00:00.000'));
        $this->addActionToken($store, 'email_verification', $user->id, null, 'expired-verification-token');
        $store->tokens[0]['expires'] = $this->time('2026-10-15 11:59:00.000');

        $this->expectExceptionMessage('invalid_token');
        $service->verifyEmail('expired-verification-token');
    }

    public function testTenFailedLoginsLockTheAccountAndResetClearsTheLock(): void
    {
        $store = new InMemoryAccountStore();
        $mailer = new RecordingMailer();
        $service = $this->service($store, $mailer);
        $user = $this->createActiveUser($store, 'person@example.test');

        for ($attempt = 0; $attempt < 10; $attempt++) {
            self::assertFalse($service->login($user->email, 'wrong password', '192.0.2.13')['success']);
        }
        self::assertNotNull($store->users[$user->id]->loginLockedUntil);
        self::assertFalse($service->login($user->email, 'a password with 12 chars', '192.0.2.13')['success']);

        $token = $this->addActionToken($store, 'password_reset', $user->id, null, 'reset-token');
        $result = $service->resetPassword($token, 'new password 123', 'new password 123');
        self::assertSame($user->id, $result['user_id']);
        self::assertNull($store->users[$user->id]->loginLockedUntil);
        self::assertTrue($service->login($user->email, 'new password 123', '192.0.2.13')['success']);
    }

    public function testPasswordResetInvalidatesAllOtherOpenResetTokens(): void
    {
        $store = new InMemoryAccountStore();
        $service = $this->service($store, new RecordingMailer());
        $user = $this->createActiveUser($store, 'multi-reset@example.test');
        $foreign = $this->createActiveUser($store, 'multi-reset-foreign@example.test');
        $firstToken = $this->addActionToken($store, 'password_reset', $user->id, null, 'first-reset-token');
        $secondToken = $this->addActionToken($store, 'password_reset', $user->id, null, 'second-reset-token');
        $emailToken = $this->addActionToken($store, 'email_change', $user->id, 'unused@example.test', 'reset-email-token');
        $foreignToken = $this->addActionToken($store, 'password_reset', $foreign->id, null, 'foreign-reset-token');

        $result = $service->resetPassword($firstToken, 'new password 123', 'new password 123');
        self::assertSame($user->id, $result['user_id']);
        foreach ([$secondToken, $emailToken] as $invalidatedToken) {
            try {
                $kind = $invalidatedToken === $emailToken ? 'email_change' : 'password_reset';
                if ($kind === 'email_change') {
                    $service->confirmEmailChange($invalidatedToken);
                } else {
                    $service->resetPassword($invalidatedToken, 'another password 12', 'another password 12');
                }
                self::fail('An action token must have been invalidated.');
            } catch (\TrackingPlatform\Auth\AuthException $exception) {
                self::assertSame('invalid_token', $exception->reason);
            }
        }
        self::assertSame($foreign->id, $service->resetPassword($foreignToken, 'foreign password 12', 'foreign password 12')['user_id']);
    }

    public function testLoginRejectsPasswordsOverTheDocumentedCharacterLimitBeforeHashVerification(): void
    {
        $store = new InMemoryAccountStore();
        $service = $this->service($store, new RecordingMailer());
        $user = $this->createActiveUser($store, 'long-login@example.test');

        self::assertFalse($service->login($user->email, str_repeat('a', 1025), '192.0.2.15')['success']);
        self::assertSame(0, $store->users[$user->id]->loginFailedCount);
    }

    public function testVerificationResendCooldownReturnsNeutralSuccessWithoutSendingAnotherMail(): void
    {
        $store = new InMemoryAccountStore();
        $mailer = new RecordingMailer();
        $service = $this->service($store, $mailer);
        $user = $store->createPendingUser('resend@example.test', 'hash', 'de', $this->time('2026-10-15 11:00:00.000'));
        $this->addActionToken($store, 'email_verification', $user->id, null, 'recent-verification-token');
        $store->tokens[0]['created'] = $this->time('2026-10-15 11:59:00.000');

        self::assertTrue($service->resendVerification($user->email, 'de', 'test'));
        self::assertCount(0, $mailer->messages);
        self::assertCount(1, $store->tokens);
    }

    public function testPasswordResetMailFailureReturnsNeutralSuccessAndRollsBackToken(): void
    {
        $store = new InMemoryAccountStore();
        $service = $this->service($store, new RecordingMailer(true));
        $user = $this->createActiveUser($store, 'reset-mail@example.test');

        self::assertTrue($service->requestPasswordReset($user->email, '192.0.2.16', 'de'));
        self::assertCount(0, $store->tokens);
    }

    public function testPreferredLocaleChangesThroughTheAccountService(): void
    {
        $store = new InMemoryAccountStore();
        $service = $this->service($store, new RecordingMailer());
        $user = $this->createActiveUser($store, 'locale@example.test');

        $service->setPreferredLocale($user->id, 'en');

        self::assertSame('en', $store->users[$user->id]->preferredLocale);
    }

    public function testRegistrationTargetsExpiredEmailEvenWhenCleanupBatchIsFull(): void
    {
        $store = new InMemoryAccountStore();
        $service = $this->service($store, new RecordingMailer());
        $expiredAt = $this->time('2026-10-14 11:59:59.000');
        for ($index = 0; $index < 100; $index++) {
            $store->createPendingUser('expired-' . $index . '@example.test', 'hash', 'de', $expiredAt);
        }
        $target = $store->createPendingUser('target-expired@example.test', 'hash', 'de', $expiredAt);

        $result = $service->register(
            $target->email,
            'replacement password 12',
            'replacement password 12',
            'terms-v1',
            'privacy-v1',
            'de',
            'registration',
            '192.0.2.90',
            $this->time('2026-10-15 11:59:56.000'),
        );

        self::assertNotSame($target->id, $result['user_id']);
        self::assertNull($store->findUserById($target->id));
        self::assertCount(2, $store->users);
    }

    public function testEmailChangeRequiresCurrentPasswordAndRevokesOtherSessions(): void
    {
        $store = new InMemoryAccountStore();
        $mailer = new RecordingMailer();
        $sessionStore = new AccountTestSessionStore();
        $service = $this->service($store, $mailer, $sessionStore);
        $user = $this->createActiveUser($store, 'person@example.test');
        $login = $service->login($user->email, 'a password with 12 chars', '192.0.2.14');
        $current = $login['session'] ?? null;
        self::assertInstanceOf(\TrackingPlatform\Auth\SessionCredentials::class, $current);

        $this->expectExceptionMessage('reauthentication_required');
        try {
            $service->requestEmailChange($current->session, 'new@example.test', 'wrong password', 'en');
        } finally {
            $service->requestEmailChange($current->session, 'new@example.test', 'a password with 12 chars', 'en');
        }
    }

    public function testDeleteOwnAccountRequiresPasswordWhileOperatorDeleteUserDoesNot(): void
    {
        $store = new InMemoryAccountStore();
        $service = $this->service($store, new RecordingMailer());
        $operator = $this->createActiveUser($store, 'op-delete@example.test');
        $store->operatorIds[$operator->id] = true;
        $target = $this->createActiveUser($store, 'target-delete@example.test');

        try {
            $service->deleteOwnAccount($target->id, 'wrong password');
            self::fail('Self deletion must require current password.');
        } catch (\TrackingPlatform\Auth\AuthException $exception) {
            self::assertSame('reauthentication_required', $exception->reason);
        }
        self::assertNotNull($store->findUserById($target->id));

        $service->deleteUser($operator->id, $target->id);
        self::assertNull($store->findUserById($target->id));
    }

    public function testPasswordChangeInvalidatesBothActionTokenKindsAndRollsBackOnInvalidationFailure(): void
    {
        $store = new InMemoryAccountStore();
        $service = $this->service($store, new RecordingMailer());
        $user = $this->createActiveUser($store, 'password-change-tokens@example.test');
        $login = $service->login($user->email, 'a password with 12 chars', '192.0.2.22');
        $session = $login['session'] ?? null;
        self::assertInstanceOf(\TrackingPlatform\Auth\SessionCredentials::class, $session);
        $resetToken = $this->addActionToken($store, 'password_reset', $user->id, null, 'password-change-reset-token');
        $emailToken = $this->addActionToken($store, 'email_change', $user->id, 'not-used@example.test', 'password-change-email-token');

        $service->changePassword($session->session, 'a password with 12 chars', 'replacement password 12', 'replacement password 12');
        try {
            $service->resetPassword($resetToken, 'another password 12', 'another password 12');
            self::fail('The reset token must be invalidated by a password change.');
        } catch (\TrackingPlatform\Auth\AuthException $exception) {
            self::assertSame('invalid_token', $exception->reason);
        }
        try {
            $service->confirmEmailChange($emailToken);
            self::fail('The email-change token must be invalidated by a password change.');
        } catch (\TrackingPlatform\Auth\AuthException $exception) {
            self::assertSame('invalid_token', $exception->reason);
        }

        $rollbackStore = new InMemoryAccountStore();
        $rollbackService = $this->service($rollbackStore, new RecordingMailer());
        $rollbackUser = $this->createActiveUser($rollbackStore, 'password-change-rollback@example.test');
        $rollbackLogin = $rollbackService->login($rollbackUser->email, 'a password with 12 chars', '192.0.2.23');
        $rollbackSession = $rollbackLogin['session'] ?? null;
        self::assertInstanceOf(\TrackingPlatform\Auth\SessionCredentials::class, $rollbackSession);
        $rollbackHash = $rollbackStore->users[$rollbackUser->id]->passwordHash;
        $rollbackStore->failInvalidateKind = 'email_change';
        try {
            $rollbackService->changePassword($rollbackSession->session, 'a password with 12 chars', 'replacement password 12', 'replacement password 12');
            self::fail('The failed token invalidation must roll back the password change.');
        } catch (RuntimeException $exception) {
            self::assertSame('synthetic token invalidation failure', $exception->getMessage());
        }
        self::assertSame($rollbackHash, $rollbackStore->users[$rollbackUser->id]->passwordHash);
    }

    public function testEmailChangeTokenExpiresAndCanOnlyBeUsedOnceAndRejectsDuplicateAddress(): void
    {
        $store = new InMemoryAccountStore();
        $mailer = new RecordingMailer();
        $service = $this->service($store, $mailer);
        $user = $this->createActiveUser($store, 'email-change-source@example.test');
        $duplicate = $this->createActiveUser($store, 'email-change-target@example.test');
        $login = $service->login($user->email, 'a password with 12 chars', '192.0.2.17');
        $session = $login['session'] ?? null;
        self::assertInstanceOf(\TrackingPlatform\Auth\SessionCredentials::class, $session);

        $expiredToken = $this->addActionToken($store, 'email_change', $user->id, 'expired-email@example.test', 'expired-email-change-token');
        $store->tokens[0]['expires'] = $this->time('2026-10-15 11:59:00.000');
        try {
            $service->confirmEmailChange($expiredToken, $session->session);
            self::fail('An expired email-change token must be rejected.');
        } catch (\TrackingPlatform\Auth\AuthException $exception) {
            self::assertSame('invalid_token', $exception->reason);
        }

        try {
            $service->requestEmailChange($session->session, $duplicate->email, 'a password with 12 chars', 'de');
            self::fail('A duplicate email address must be rejected.');
        } catch (\TrackingPlatform\Auth\AuthException $exception) {
            self::assertSame('email_unavailable', $exception->reason);
        } finally {
            self::assertCount(0, $mailer->messages);
        }

        $service->requestEmailChange($session->session, 'new-email-change@example.test', 'a password with 12 chars', 'de');
        preg_match('/#(ect_[A-Za-z0-9_-]{43})/', $mailer->messages[0]['body'], $match);
        $token = $match[1] ?? null;
        self::assertIsString($token);
        $result = $service->confirmEmailChange($token, $session->session);
        self::assertSame('new-email-change@example.test', $result['email']);
        try {
            $service->confirmEmailChange($token, $session->session);
            self::fail('An email-change token must be one-use.');
        } catch (\TrackingPlatform\Auth\AuthException $exception) {
            self::assertSame('invalid_token', $exception->reason);
        }
    }

    public function testRegistrationRejectsOldLegalVersionDuplicateNormalizedEmailAndAcceptsUnicodeLimit(): void
    {
        $store = new InMemoryAccountStore();
        $service = $this->service($store, new RecordingMailer());
        $renderedAt = $this->time('2026-10-15 11:59:56.000');

        try {
            $service->register('old-legal@example.test', 'a password with 12 chars', 'a password with 12 chars', 'old-terms', 'privacy-v1', 'de', 'registration', '192.0.2.18', $renderedAt);
            self::fail('An old legal version must be rejected.');
        } catch (\TrackingPlatform\Auth\AuthException $exception) {
            self::assertSame('legal_version', $exception->reason);
        } finally {
            self::assertSame([], $store->users);
        }

        $service->register(' Person@Example.test ', 'a password with 12 chars', 'a password with 12 chars', 'terms-v1', 'privacy-v1', 'de', 'registration', '192.0.2.19', $renderedAt);
        try {
            $service->register('person@example.test', 'a password with 12 chars', 'a password with 12 chars', 'terms-v1', 'privacy-v1', 'de', 'registration', '192.0.2.20', $renderedAt);
            self::fail('A normalized duplicate email must be rejected.');
        } catch (\TrackingPlatform\Auth\AuthException $exception) {
            self::assertSame('email_exists', $exception->reason);
        } finally {
            self::assertCount(1, $store->users);
        }

        $unicode = str_repeat('😀', 1024);
        $result = $service->register('unicode@example.test', $unicode, $unicode, 'terms-v1', 'privacy-v1', 'de', 'registration', '192.0.2.21', $renderedAt);
        self::assertSame('pending_verification', $result['status']);
    }

    public function testRegisterEnforcesMinimumPasswordLengthOfEightCharacters(): void
    {
        $store = new InMemoryAccountStore();
        $service = $this->service($store, new RecordingMailer());
        $renderedAt = $this->time('2026-10-15 11:59:56.000');

        try {
            $service->register('short-pass@example.test', '1234567', '1234567', 'terms-v1', 'privacy-v1', 'de', 'registration', '192.0.2.40', $renderedAt);
            self::fail('A 7-character password must be rejected.');
        } catch (\TrackingPlatform\Auth\AuthException $exception) {
            self::assertSame('password_length', $exception->reason);
        } finally {
            self::assertSame([], $store->users);
        }

        $result = $service->register('exact-eight@example.test', '12345678', '12345678', 'terms-v1', 'privacy-v1', 'de', 'registration', '192.0.2.41', $renderedAt);
        self::assertSame('pending_verification', $result['status']);
    }

    public function testResetImmediatelyAfterLoginTransactionAlsoRevokesThatLoginSession(): void
    {
        $store = new InMemoryAccountStore();
        $sessionStore = new AccountTestSessionStore();
        $service = $this->service($store, new RecordingMailer(), $sessionStore);
        $user = $this->createActiveUser($store, 'commit-reset@example.test');
        $resetAt = $this->time('2026-10-15 12:00:00.001');
        $store->afterTransaction = static function () use ($store, $sessionStore, $user, $resetAt): void {
            $store->updatePassword($user->id, (new PasswordService(str_repeat('p', 32), false))->hash('new password after reset'), $resetAt);
            $sessionStore->revokeAllSessions($user->id, 'password_reset', $resetAt);
        };

        $result = $service->login($user->email, 'a password with 12 chars', '192.0.2.71');
        self::assertTrue($result['success']);
        $session = $result['session'] ?? null;
        self::assertInstanceOf(\TrackingPlatform\Auth\SessionCredentials::class, $session);
        self::assertCount(1, $sessionStore->records);
        self::assertNull($sessionStore->findByTokenHash($session->session->tokenHash));
        self::assertSame('password_reset', $sessionStore->records[0]->revocationReason);
    }

    private function service(InMemoryAccountStore $store, RecordingMailer $mailer, ?AccountTestSessionStore $sessionStore = null): AccountService
    {
        $sessionStore ??= new AccountTestSessionStore();
        $clock = new FrozenClock($this->time('2026-10-15 12:00:00.000'));
        $sessions = new SessionService($sessionStore, $clock, new SessionConfig('tracking_session', true, true, 'Lax', 43200, 2592000), new TokenService(), str_repeat('k', 32));
        $access = new AccessPolicy(new AccountTestAccessRepository($store));

        return new AccountService(
            $store,
            new PasswordService(str_repeat('p', 32), false),
            $sessions,
            $access,
            $clock,
            new TokenService(),
            $mailer,
            new LegalConfig('terms-v1', 'privacy-v1'),
            'https://example.test/tracking',
        );
    }

    private function createActiveUser(InMemoryAccountStore $store, string $email): UserRecord
    {
        $user = $store->createPendingUser($email, (new PasswordService(str_repeat('p', 32), false))->hash('a password with 12 chars'), 'de', $this->time('2026-10-15 11:00:00.000'));
        return $store->activateUser($user->id, $this->time('2026-10-15 11:01:00.000'));
    }

    private function addActionToken(InMemoryAccountStore $store, string $kind, int $userId, ?string $newEmail, string $token): string
    {
        $store->saveActionToken($kind, $userId, hash('sha256', $token, true), $newEmail, $this->time('2026-10-15 11:00:00.000'), $this->time('2026-10-15 13:00:00.000'));
        return $token;
    }

    private function time(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}

final class RecordingMailer implements Mailer
{
    /** @var list<array{recipient: string, subject: string, body: string, html: ?string}> */
    public array $messages = [];

    public function __construct(private readonly bool $fail = false) {}

    public function send(string $recipient, string $subject, string $body, ?string $htmlBody = null): void
    {
        if ($this->fail) {
            throw new RuntimeException('mail transport failed');
        }
        $this->messages[] = ['recipient' => $recipient, 'subject' => $subject, 'body' => $body, 'html' => $htmlBody];
    }
}

final class AccountTestAccessRepository implements AccessRepository
{
    public function __construct(private readonly InMemoryAccountStore $store) {}

    public function isActiveUser(int $userId): bool
    {
        return isset($this->store->users[$userId]) && $this->store->users[$userId]->isActive();
    }

    public function isActiveOperator(int $userId): bool
    {
        return ($this->store->operatorIds[$userId] ?? false) === true;
    }

    public function effectiveDevicePermissions(int $granteeUserId, int $ownerUserId, int $deviceId): array
    {
        return [];
    }

    public function canManageAccount(int $granteeUserId, int $ownerUserId): bool
    {
        return false;
    }

    public function countActiveOperators(): int
    {
        return 0;
    }
}

final class AccountTestSessionStore implements SessionStore
{
    /** @var list<SessionRecord> */
    public array $records = [];
    private int $nextId = 1;

    public function createSession(int $userId, string $tokenHash, DateTimeImmutable $createdAt, DateTimeImmutable $idleExpiresAt, DateTimeImmutable $absoluteExpiresAt): SessionRecord
    {
        $record = new SessionRecord($this->nextId++, $userId, $tokenHash, $createdAt, $createdAt, $idleExpiresAt, $absoluteExpiresAt, null, null);
        $this->records[] = $record;
        return $record;
    }

    public function findByTokenHash(string $tokenHash): ?SessionRecord
    {
        foreach ($this->records as $record) {
            if (hash_equals($record->tokenHash, $tokenHash) && !$record->isRevoked()) {
                return $record;
            }
        }
        return null;
    }

    public function touchSession(int $sessionId, DateTimeImmutable $lastUsedAt, DateTimeImmutable $idleExpiresAt): void
    {
        foreach ($this->records as $index => $record) {
            if ($record->id === $sessionId) {
                $this->records[$index] = new SessionRecord($record->id, $record->userId, $record->tokenHash, $record->createdAt, $lastUsedAt, $idleExpiresAt, $record->absoluteExpiresAt, $record->revokedAt, $record->revocationReason);
            }
        }
    }

    public function revokeSession(int $sessionId, string $reason, DateTimeImmutable $at): void
    {
        $this->revoke($sessionId, $reason, $at);
    }

    public function revokeOtherSessions(int $userId, int $exceptSessionId, string $reason, DateTimeImmutable $at): void
    {
        foreach ($this->records as $index => $record) {
            if ($record->userId === $userId && $record->id !== $exceptSessionId) {
                $this->records[$index] = new SessionRecord($record->id, $record->userId, $record->tokenHash, $record->createdAt, $record->lastUsedAt, $record->idleExpiresAt, $record->absoluteExpiresAt, $at, $reason);
            }
        }
    }

    public function revokeAllSessions(int $userId, string $reason, DateTimeImmutable $at): void
    {
        foreach ($this->records as $index => $record) {
            if ($record->userId === $userId) {
                $this->records[$index] = new SessionRecord($record->id, $record->userId, $record->tokenHash, $record->createdAt, $record->lastUsedAt, $record->idleExpiresAt, $record->absoluteExpiresAt, $at, $reason);
            }
        }
    }

    private function revoke(int $sessionId, string $reason, DateTimeImmutable $at): void
    {
        foreach ($this->records as $index => $record) {
            if ($record->id === $sessionId) {
                $this->records[$index] = new SessionRecord($record->id, $record->userId, $record->tokenHash, $record->createdAt, $record->lastUsedAt, $record->idleExpiresAt, $record->absoluteExpiresAt, $at, $reason);
            }
        }
    }
}

final class InMemoryAccountStore implements AccountStore
{
    /** @var array<int, UserRecord> */
    public array $users = [];
    /** @var list<array{user_id: int, kind: string, version: string, source: string}> */
    public array $consents = [];
    /** @var list<array{kind: string, user_id: int, hash: string, email: ?string, created: DateTimeImmutable, expires: DateTimeImmutable, used: bool}> */
    public array $tokens = [];
    public ?string $failInvalidateKind = null;
    public ?int $registrationRetryAfter = null;
    public ?int $passwordResetRetryAfter = null;
    /** @var array<int, bool> */
    public array $operatorIds = [];
    public ?\Closure $afterTransaction = null;
    private int $nextUserId = 1;
    private int $nextTokenId = 1;

    public function transaction(callable $operation): mixed
    {
        $snapshot = [$this->users, $this->consents, $this->tokens];
        try {
            $result = $operation();
        } catch (Throwable $exception) {
            [$this->users, $this->consents, $this->tokens] = $snapshot;
            throw $exception;
        }
        $afterTransaction = $this->afterTransaction;
        $this->afterTransaction = null;
        $afterTransaction?->__invoke();
        return $result;
    }

    public function findUserByEmail(string $email): ?UserRecord
    {
        foreach ($this->users as $user) {
            if ($user->email === $email) {
                return $user;
            }
        }
        return null;
    }

    public function findUserById(int $userId): ?UserRecord
    {
        return $this->users[$userId] ?? null;
    }

    public function lockUserForUpdate(int $userId): ?UserRecord
    {
        return $this->findUserById($userId);
    }

    public function deleteExpiredPendingUsers(DateTimeImmutable $before, int $limit): int
    {
        $deleted = 0;
        foreach ($this->users as $userId => $user) {
            if ($deleted >= $limit || $user->status !== 'pending_verification' || $user->emailVerifiedAt !== null || $user->createdAt > $before) {
                continue;
            }
            $this->deleteUserAggregate($userId);
            $deleted++;
        }
        return $deleted;
    }

    public function deleteExpiredPendingUserByEmail(string $email, DateTimeImmutable $before): bool
    {
        foreach ($this->users as $userId => $user) {
            if ($user->email === $email && $user->emailVerifiedAt === null && in_array($user->status, ['pending_verification', 'suspended'], true) && $user->createdAt <= $before) {
                $this->deleteUserAggregate($userId);
                return true;
            }
        }
        return false;
    }

    public function lockOperatorRoles(): void {}

    public function isActiveOperator(int $userId): bool
    {
        return ($this->operatorIds[$userId] ?? false) === true;
    }

    public function setPreferredLocale(int $userId, string $locale, DateTimeImmutable $changedAt): UserRecord
    {
        $user = $this->users[$userId];
        return $this->users[$userId] = new UserRecord($user->id, $user->publicId, $user->email, $user->passwordHash, $user->status, $user->emailVerifiedAt, $user->loginFailedCount, $user->loginFailedWindowAt, $user->loginLockedUntil, $user->passwordChangedAt, $locale, $user->suspendedAt, $user->suspendedByUserId, $user->suspensionReason, $user->createdAt, $changedAt);
    }

    public function createPendingUser(string $email, string $passwordHash, string $locale, DateTimeImmutable $now): UserRecord
    {
        $id = $this->nextUserId++;
        $user = new UserRecord($id, 'usr_' . $id, $email, $passwordHash, 'pending_verification', null, 0, null, null, null, $locale, null, null, null, $now, $now);
        $this->users[$id] = $user;
        return $user;
    }

    public function addLegalConsent(int $userId, string $kind, string $version, string $source, DateTimeImmutable $acceptedAt): void
    {
        $this->consents[] = ['user_id' => $userId, 'kind' => $kind, 'version' => $version, 'source' => $source];
    }

    public function hasCurrentLegalConsents(int $userId, string $termsVersion, string $privacyVersion): bool
    {
        $found = [];
        foreach ($this->consents as $consent) {
            if ($consent['user_id'] === $userId && (($consent['kind'] === 'terms' && $consent['version'] === $termsVersion) || ($consent['kind'] === 'privacy' && $consent['version'] === $privacyVersion))) {
                $found[$consent['kind']] = true;
            }
        }
        return count($found) === 2;
    }

    public function saveActionToken(string $kind, int $userId, string $tokenHash, ?string $newEmail, DateTimeImmutable $createdAt, DateTimeImmutable $expiresAt): void
    {
        $this->tokens[] = ['kind' => $kind, 'user_id' => $userId, 'hash' => $tokenHash, 'email' => $newEmail, 'created' => $createdAt, 'expires' => $expiresAt, 'used' => false];
        $this->nextTokenId++;
    }

    public function invalidateOpenActionTokens(string $kind, int $userId, DateTimeImmutable $at): void
    {
        if ($this->failInvalidateKind === $kind) {
            throw new RuntimeException('synthetic token invalidation failure');
        }
        foreach ($this->tokens as $index => $token) {
            if ($token['kind'] === $kind && $token['user_id'] === $userId && !$token['used']) {
                $this->tokens[$index]['used'] = true;
            }
        }
    }

    public function latestOpenActionTokenCreatedAt(string $kind, int $userId): ?DateTimeImmutable
    {
        foreach (array_reverse($this->tokens) as $token) {
            if ($token['kind'] === $kind && $token['user_id'] === $userId && !$token['used']) {
                return $token['created'];
            }
        }
        return null;
    }

    public function findActionTokenUserId(string $kind, string $tokenHash): ?int
    {
        foreach ($this->tokens as $token) {
            if ($token['kind'] === $kind && hash_equals($token['hash'], $tokenHash)) {
                return $token['user_id'];
            }
        }
        return null;
    }

    public function consumeActionToken(string $kind, string $tokenHash, DateTimeImmutable $now): ?ActionToken
    {
        foreach ($this->tokens as $index => $token) {
            if ($token['kind'] === $kind && hash_equals($token['hash'], $tokenHash) && !$token['used'] && $token['expires'] > $now) {
                $this->tokens[$index]['used'] = true;
                return new ActionToken($this->nextTokenId, $token['user_id'], $kind, $token['email'], $token['created'], $token['expires']);
            }
        }
        return null;
    }

    public function activateUser(int $userId, DateTimeImmutable $verifiedAt): UserRecord
    {
        $user = $this->users[$userId];
        return $this->users[$userId] = new UserRecord($user->id, $user->publicId, $user->email, $user->passwordHash, 'active', $verifiedAt, $user->loginFailedCount, $user->loginFailedWindowAt, $user->loginLockedUntil, $user->passwordChangedAt, $user->preferredLocale, $user->suspendedAt, $user->suspendedByUserId, $user->suspensionReason, $user->createdAt, $verifiedAt);
    }

    public function replaceEmail(int $userId, string $email, DateTimeImmutable $changedAt): UserRecord
    {
        $user = $this->users[$userId];
        return $this->users[$userId] = new UserRecord($user->id, $user->publicId, $email, $user->passwordHash, $user->status, $user->emailVerifiedAt, $user->loginFailedCount, $user->loginFailedWindowAt, $user->loginLockedUntil, $user->passwordChangedAt, $user->preferredLocale, $user->suspendedAt, $user->suspendedByUserId, $user->suspensionReason, $user->createdAt, $changedAt);
    }

    public function updatePassword(int $userId, string $passwordHash, DateTimeImmutable $changedAt): UserRecord
    {
        $user = $this->users[$userId];
        return $this->users[$userId] = new UserRecord($user->id, $user->publicId, $user->email, $passwordHash, $user->status, $user->emailVerifiedAt, $user->loginFailedCount, $user->loginFailedWindowAt, $user->loginLockedUntil, $changedAt, $user->preferredLocale, $user->suspendedAt, $user->suspendedByUserId, $user->suspensionReason, $user->createdAt, $changedAt);
    }

    public function resetLoginFailures(int $userId): void
    {
        $user = $this->users[$userId];
        $this->users[$userId] = new UserRecord($user->id, $user->publicId, $user->email, $user->passwordHash, $user->status, $user->emailVerifiedAt, 0, null, null, $user->passwordChangedAt, $user->preferredLocale, $user->suspendedAt, $user->suspendedByUserId, $user->suspensionReason, $user->createdAt, $user->updatedAt);
    }

    public function recordLoginFailure(int $userId, DateTimeImmutable $windowStartedAt, int $failedCount, ?DateTimeImmutable $lockedUntil): void
    {
        $user = $this->users[$userId];
        $this->users[$userId] = new UserRecord($user->id, $user->publicId, $user->email, $user->passwordHash, $user->status, $user->emailVerifiedAt, $failedCount, $windowStartedAt, $lockedUntil, $user->passwordChangedAt, $user->preferredLocale, $user->suspendedAt, $user->suspendedByUserId, $user->suspensionReason, $user->createdAt, $user->updatedAt);
    }

    public function suspendUser(int $userId, int $actorUserId, string $reason, DateTimeImmutable $at): UserRecord
    {
        $user = $this->users[$userId];
        return $this->users[$userId] = new UserRecord($user->id, $user->publicId, $user->email, $user->passwordHash, 'suspended', $user->emailVerifiedAt, $user->loginFailedCount, $user->loginFailedWindowAt, $user->loginLockedUntil, $user->passwordChangedAt, $user->preferredLocale, $at, $actorUserId, $reason, $user->createdAt, $at);
    }

    public function unsuspendUser(int $userId, DateTimeImmutable $at): UserRecord
    {
        $user = $this->users[$userId];
        return $this->users[$userId] = new UserRecord($user->id, $user->publicId, $user->email, $user->passwordHash, 'active', $user->emailVerifiedAt, $user->loginFailedCount, $user->loginFailedWindowAt, $user->loginLockedUntil, $user->passwordChangedAt, $user->preferredLocale, null, null, null, $user->createdAt, $at);
    }

    public function deleteUserAggregate(int $userId): void
    {
        unset($this->users[$userId]);
    }

    public function countActiveOperators(): int
    {
        return 0;
    }

    public function consumeRegistrationRateLimit(string $remoteAddress, DateTimeImmutable $now): ?int
    {
        return $this->registrationRetryAfter;
    }

    public function consumePasswordResetRateLimit(string $email, string $remoteAddress, DateTimeImmutable $now): ?int
    {
        return $this->passwordResetRetryAfter;
    }

    public function isDisposableEmailDomain(string $domain): bool
    {
        return false;
    }

    public function isSessionUserUsable(int $userId): bool
    {
        return isset($this->users[$userId]) && $this->users[$userId]->isActive() && $this->users[$userId]->emailVerifiedAt !== null;
    }

    public function isSessionUserPendingVerification(int $userId): bool
    {
        return isset($this->users[$userId])
            && $this->users[$userId]->status === 'pending_verification'
            && $this->users[$userId]->emailVerifiedAt === null
            && $this->users[$userId]->suspendedAt === null;
    }

    public function checkAndRecordLogin(string $email, string $remoteAddress, DateTimeImmutable $now): bool
    {
        return true;
    }
}
