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
use TrackingPlatform\Shared\Config\LegalConfig;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Time\Clock;
use TrackingPlatform\Users\UserRecord;

final class AccountService
{
    public const ACTION_TOKEN_TTL_MINUTES = 60;

    private readonly AuthMailRenderer $mailRenderer;

    public function __construct(
        private readonly AccountStore $store,
        private readonly PasswordService $passwords,
        private readonly SessionService $sessions,
        private readonly AccessPolicy $access,
        private readonly Clock $clock,
        private readonly TokenService $tokens,
        private readonly Mailer $mailer,
        private readonly LegalConfig $legal,
        private readonly string $baseUrl,
    ) {
        if ($this->baseUrl === '' || filter_var($this->baseUrl, FILTER_VALIDATE_URL) === false) {
            throw new AuthException('base_url');
        }
        $this->mailRenderer = new AuthMailRenderer();
    }

    /** @return array<string, mixed> */
    public function register(
        string $email,
        string $password,
        string $passwordConfirmation,
        string $termsVersion,
        string $privacyVersion,
        string $locale,
        string $source,
        string $remoteAddress,
        DateTimeImmutable $formRenderedAt,
        string $honeypot = '',
    ): array {
        $now = $this->utcNow();
        $this->assertFormWasRenderedLongEnough($formRenderedAt, $now);
        if ($honeypot !== '') {
            throw new AuthException('registration_honeypot');
        }
        $registrationRetryAfter = $this->store->consumeRegistrationRateLimit($remoteAddress, $now);
        if ($registrationRetryAfter !== null) {
            throw new AuthException('registration_rate_limit', $registrationRetryAfter);
        }

        $email = $this->normalizeEmail($email);
        $this->assertLegalVersions($termsVersion, $privacyVersion);
        $this->assertLocale($locale);
        $this->assertPassword($password, $passwordConfirmation);
        if ($this->store->isDisposableEmailDomain($this->emailDomain($email))) {
            throw new AuthException('disposable_email');
        }
        return $this->arrayResult($this->store->transaction(function () use ($email, $password, $locale, $termsVersion, $privacyVersion, $source, $now): array {
            $cutoff = $now->modify('-24 hours');
            $targetDeleted = $this->store->deleteExpiredPendingUserByEmail($email, $cutoff);
            $this->store->deleteExpiredPendingUsers($cutoff, $targetDeleted ? 99 : 100);
            if ($this->store->findUserByEmail($email) !== null) {
                throw new AuthException('email_exists');
            }
            $user = $this->store->createPendingUser($email, $this->passwords->hash($password), $locale, $now);
            $this->store->addLegalConsent($user->id, 'terms', $termsVersion, $source, $now);
            $this->store->addLegalConsent($user->id, 'privacy', $privacyVersion, $source, $now);

            $token = $this->tokens->generate('emv_');
            $this->store->saveActionToken('email_verification', $user->id, $this->tokens->hash($token), null, $now, $this->actionTokenExpiresAt($now));
            try {
                $this->sendActionMail($user->email, $locale, 'verify_email', $this->actionLink($locale, 'email-bestaetigen', 'verify-email', $token));
            } catch (\Throwable) {
                error_log('TrackingPlatform registration mail delivery failed.');
                throw new AuthException('mail_delivery');
            }

            return ['user_id' => $user->id, 'email' => $user->email, 'status' => 'pending_verification'];
        }));
    }

    /** @return array<string, mixed> */
    public function verifyEmail(string $token): array
    {
        if ($token === '') {
            throw new AuthException('invalid_token');
        }
        $hash = $this->tokens->hash($token);
        // Resolve the account before starting the transaction, then lock account before token.
        $userId = $this->store->findActionTokenUserId('email_verification', $hash);
        if ($userId === null) {
            throw new AuthException('invalid_token');
        }

        return $this->arrayResult($this->store->transaction(function () use ($hash, $userId): array {
            if ($this->store->lockUserForUpdate($userId) === null) {
                throw new AuthException('invalid_token');
            }
            $now = $this->utcNow();
            $action = $this->store->consumeActionToken('email_verification', $hash, $now);
            if ($action === null) {
                throw new AuthException('invalid_token');
            }
            $user = $this->store->activateUser($action->userId, $now);
            return ['user_id' => $user->id, 'status' => $user->status];
        }));
    }

    public function resendVerification(string $email, string $locale, string $source): bool
    {
        $email = $this->normalizeEmail($email);
        $user = $this->store->findUserByEmail($email);
        if ($user === null || $user->status !== 'pending_verification') {
            return true;
        }
        $now = $this->utcNow();
        $this->assertLocale($locale);

        try {
            $this->store->transaction(function () use ($user, $locale, $now): void {
                $locked = $this->store->lockUserForUpdate($user->id);
                if ($locked === null || $locked->status !== 'pending_verification' || $locked->suspendedAt !== null) {
                    return;
                }
                $lastCreated = $this->store->latestOpenActionTokenCreatedAt('email_verification', $locked->id);
                if ($lastCreated !== null && $lastCreated->modify('+5 minutes') > $now) {
                    throw new AuthException('verification_resend_rate_limit');
                }
                $this->store->invalidateOpenActionTokens('email_verification', $locked->id, $now);
                $token = $this->tokens->generate('emv_');
                $this->store->saveActionToken('email_verification', $locked->id, $this->tokens->hash($token), null, $now, $this->actionTokenExpiresAt($now));
                try {
                    $this->sendActionMail($locked->email, $locale, 'verify_email', $this->actionLink($locale, 'email-bestaetigen', 'verify-email', $token));
                } catch (\Throwable) {
                    error_log('TrackingPlatform verification mail delivery failed.');
                    throw new AuthException('mail_delivery');
                }
            });
        } catch (AuthException $exception) {
            if (in_array($exception->reason, ['verification_resend_rate_limit', 'mail_delivery'], true)) {
                return true;
            }
            throw $exception;
        }

        return true;
    }

    /** @return array{success: bool, user_id?: int, session?: SessionCredentials} */
    public function login(string $email, string $password, string $remoteAddress): array
    {
        $email = $this->normalizeEmail($email);
        $now = $this->utcNow();
        if (!$this->store->checkAndRecordLogin($email, $remoteAddress, $now)) {
            return ['success' => false];
        }
        try {
            $this->passwords->validateForCurrentAlgorithm($password);
        } catch (AuthException) {
            return ['success' => false];
        }
        $user = $this->store->findUserByEmail($email);
        if ($user === null || !$user->isVerified() || !$user->isActive()) {
            return ['success' => false];
        }
        if ($user->loginLockedUntil !== null && $user->loginLockedUntil > $now) {
            return ['success' => false];
        }
        if (!$this->passwords->verify($password, $user->passwordHash)) {
            $this->recordFailedLogin($user, $now);
            return ['success' => false];
        }

        $session = $this->store->transaction(function () use ($user, $password): SessionCredentials {
            $locked = $this->store->lockUserForUpdate($user->id);
            $now = $this->utcNow();
            if ($locked === null || !$locked->isActive() || !$locked->isVerified()
                || ($locked->loginLockedUntil !== null && $locked->loginLockedUntil > $now)
                || !$this->passwords->verify($password, $locked->passwordHash)) {
                throw new AuthException('login_failed');
            }
            $this->store->resetLoginFailures($user->id);
            if ($this->passwords->needsRehash($locked->passwordHash)) {
                $this->store->updatePassword($user->id, $this->passwords->hash($password), $now);
            }

            // Keep creation under the user lock so a concurrent reset cannot revoke
            // sessions before this login inserts its new one.
            return $this->sessions->create($user->id);
        });
        if (!$session instanceof SessionCredentials) {
            throw new AuthException('transaction_result');
        }

        return ['success' => true, 'user_id' => $user->id, 'session' => $session];
    }

    public function logout(SessionRecord $session): void
    {
        $this->sessions->revoke($session, 'logout');
    }

    public function changePassword(SessionRecord $session, string $currentPassword, string $password, string $passwordConfirmation): void
    {
        $user = $this->store->findUserById($session->userId);
        if ($user === null || !$user->isActive() || !$this->passwords->verify($currentPassword, $user->passwordHash)) {
            throw new AuthException('reauthentication_required');
        }
        $this->assertPassword($password, $passwordConfirmation);
        $now = $this->utcNow();
        $this->store->transaction(function () use ($session, $currentPassword, $password, $now): void {
            $locked = $this->store->lockUserForUpdate($session->userId);
            if ($locked === null || !$locked->isActive() || !$this->passwords->verify($currentPassword, $locked->passwordHash)) {
                throw new AuthException('reauthentication_required');
            }
            $this->store->updatePassword($locked->id, $this->passwords->hash($password), $now);
            $this->store->invalidateOpenActionTokens('password_reset', $locked->id, $now);
            $this->store->invalidateOpenActionTokens('email_change', $locked->id, $now);
            $this->sessions->revokeOtherSessions($session, 'password_changed');
        });
    }

    public function requestPasswordReset(string $email, string $remoteAddress, string $locale): bool
    {
        $email = $this->normalizeEmail($email);
        $now = $this->utcNow();
        $passwordResetRetryAfter = $this->store->consumePasswordResetRateLimit($email, $remoteAddress, $now);
        if ($passwordResetRetryAfter !== null) {
            throw new AuthException('password_reset_rate_limit', $passwordResetRetryAfter);
        }
        $user = $this->store->findUserByEmail($email);
        if ($user === null || !$user->isVerified() || $user->status === 'suspended') {
            return true;
        }
        $this->assertLocale($locale);

        try {
            $this->store->transaction(function () use ($user, $locale, $now): void {
                $locked = $this->store->lockUserForUpdate($user->id);
                if ($locked === null || !$locked->isActive() || !$locked->isVerified()) {
                    return;
                }
                $this->store->invalidateOpenActionTokens('password_reset', $locked->id, $now);
                $token = $this->tokens->generate('rst_');
                $this->store->saveActionToken('password_reset', $locked->id, $this->tokens->hash($token), null, $now, $this->actionTokenExpiresAt($now));
                try {
                    $this->sendActionMail($locked->email, $locale, 'password_reset', $this->actionLink($locale, 'passwort-zuruecksetzen', 'reset-password', $token));
                } catch (\Throwable) {
                    error_log('TrackingPlatform password reset mail delivery failed.');
                    throw new AuthException('mail_delivery');
                }
            });
        } catch (AuthException $exception) {
            if ($exception->reason === 'mail_delivery') {
                return true;
            }
            throw $exception;
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function resetPassword(string $token, string $password, string $passwordConfirmation): array
    {
        $this->assertPassword($password, $passwordConfirmation);
        $hash = $this->tokens->hash($token);
        $userId = $this->store->findActionTokenUserId('password_reset', $hash);
        if ($userId === null) {
            throw new AuthException('invalid_token');
        }

        return $this->arrayResult($this->store->transaction(function () use ($hash, $userId, $password): array {
            $before = $this->store->lockUserForUpdate($userId);
            if ($before === null) {
                throw new AuthException('invalid_token');
            }
            $now = $this->utcNow();
            $action = $this->store->consumeActionToken('password_reset', $hash, $now);
            if ($action === null) {
                throw new AuthException('invalid_token');
            }
            if (!$before->isActive() || !$before->isVerified()) {
                throw new AuthException('forbidden');
            }
            $user = $this->store->updatePassword($action->userId, $this->passwords->hash($password), $now);
            $this->store->invalidateOpenActionTokens('password_reset', $user->id, $now);
            $this->store->invalidateOpenActionTokens('email_change', $user->id, $now);
            $this->store->resetLoginFailures($user->id);
            $this->sessions->revokeAllForUser($user->id, 'password_reset');
            return ['user_id' => $user->id, 'status' => $user->status];
        }));
    }

    public function requestEmailChange(SessionRecord $session, string $newEmail, string $currentPassword, string $locale): bool
    {
        $user = $this->store->findUserById($session->userId);
        if ($user === null || !$user->isActive() || !$this->passwords->verify($currentPassword, $user->passwordHash)) {
            throw new AuthException('reauthentication_required');
        }
        $newEmail = $this->normalizeEmail($newEmail);
        if ($newEmail === $user->email) {
            throw new AuthException('email_unchanged');
        }
        if ($this->store->findUserByEmail($newEmail) !== null) {
            throw new AuthException('email_unavailable');
        }
        if ($this->store->isDisposableEmailDomain($this->emailDomain($newEmail))) {
            throw new AuthException('disposable_email');
        }
        $this->assertLocale($locale);
        $now = $this->utcNow();

        $this->store->transaction(function () use ($user, $newEmail, $currentPassword, $locale, $now): void {
            $locked = $this->store->lockUserForUpdate($user->id);
            if ($locked === null || !$locked->isActive() || !$this->passwords->verify($currentPassword, $locked->passwordHash)) {
                throw new AuthException('reauthentication_required');
            }
            if ($newEmail === $locked->email) {
                throw new AuthException('email_unchanged');
            }
            if ($this->store->findUserByEmail($newEmail) !== null) {
                throw new AuthException('email_unavailable');
            }
            $this->store->invalidateOpenActionTokens('email_change', $locked->id, $now);
            $token = $this->tokens->generate('ect_');
            $this->store->saveActionToken('email_change', $locked->id, $this->tokens->hash($token), $newEmail, $now, $this->actionTokenExpiresAt($now));
            $this->sendActionMail($newEmail, $locale, 'email_change', $this->actionLink($locale, 'email-aenderung-bestaetigen', 'confirm-email-change', $token));
        });

        return true;
    }

    /** @return array<string, mixed> */
    public function confirmEmailChange(string $token, ?SessionRecord $currentSession = null): array
    {
        $hash = $this->tokens->hash($token);
        $userId = $this->store->findActionTokenUserId('email_change', $hash);
        if ($userId === null) {
            throw new AuthException('invalid_token');
        }

        return $this->arrayResult($this->store->transaction(function () use ($hash, $userId, $currentSession): array {
            $userBeforeChange = $this->store->lockUserForUpdate($userId);
            if ($userBeforeChange === null) {
                throw new AuthException('invalid_token');
            }
            $now = $this->utcNow();
            $action = $this->store->consumeActionToken('email_change', $hash, $now);
            if ($action === null || $action->newEmail === null) {
                throw new AuthException('invalid_token');
            }
            if (!$userBeforeChange->isActive()) {
                throw new AuthException('forbidden');
            }
            $newEmail = $this->normalizeEmail($action->newEmail);
            if ($this->store->findUserByEmail($newEmail) !== null) {
                throw new AuthException('email_unavailable');
            }
            $user = $this->store->replaceEmail($action->userId, $newEmail, $now);
            if ($currentSession !== null && $currentSession->userId === $user->id) {
                $this->sessions->revokeOtherSessions($currentSession, 'email_changed');
            } else {
                $this->sessions->revokeAllForUser($user->id, 'email_changed');
            }
            return ['user_id' => $user->id, 'email' => $user->email];
        }));
    }

    public function hasCurrentLegalConsent(int $userId): bool
    {
        return $this->store->hasCurrentLegalConsents($userId, $this->legal->termsVersion, $this->legal->privacyVersion);
    }

    public function cleanupExpiredPendingAccounts(): int
    {
        $cutoff = $this->utcNow()->modify('-24 hours');
        $result = $this->store->transaction(fn(): int => $this->store->deleteExpiredPendingUsers($cutoff, 100));
        if (!is_int($result)) {
            throw new AuthException('cleanup_result');
        }

        return $result;
    }

    public function findUser(int $userId): ?UserRecord
    {
        return $this->store->findUserById($userId);
    }

    public function isOperator(int $userId): bool
    {
        return $this->access->isOperator($userId);
    }

    public function setPreferredLocale(int $userId, string $locale): void
    {
        $this->assertLocale($locale);
        $user = $this->store->findUserById($userId);
        if ($user === null || !$user->isActive()) {
            throw new AuthException('forbidden');
        }
        $this->store->setPreferredLocale($userId, $locale, $this->utcNow());
    }

    public function acceptCurrentLegalConsent(int $userId, string $termsVersion, string $privacyVersion, string $source): void
    {
        $this->assertLegalVersions($termsVersion, $privacyVersion);
        $now = $this->utcNow();
        $this->store->transaction(function () use ($userId, $source, $now): void {
            $user = $this->store->lockUserForUpdate($userId);
            if ($user === null || !$user->isActive()) {
                throw new AuthException('forbidden');
            }
            $this->store->addLegalConsent($userId, 'terms', $this->legal->termsVersion, $source, $now);
            $this->store->addLegalConsent($userId, 'privacy', $this->legal->privacyVersion, $source, $now);
        });
    }

    /** @return array<string, mixed> */
    public function suspendUser(int $actorUserId, int $targetUserId, string $reason): array
    {
        if (!$this->access->canChangeUserStatus($actorUserId, $targetUserId, true)) {
            throw new AuthException('forbidden');
        }
        $now = $this->utcNow();
        return $this->arrayResult($this->store->transaction(function () use ($actorUserId, $targetUserId, $reason, $now): array {
            $this->store->lockOperatorRoles();
            $userIds = array_unique([$actorUserId, $targetUserId]);
            sort($userIds, SORT_NUMERIC);
            $lockedUsers = [];
            foreach ($userIds as $userId) {
                $lockedUsers[$userId] = $this->store->lockUserForUpdate($userId);
            }
            $target = $lockedUsers[$targetUserId];
            if ($target === null || !$this->access->canChangeUserStatus($actorUserId, $targetUserId, true)) {
                throw new AuthException('forbidden');
            }
            if ($this->store->isActiveOperator($targetUserId) && $this->store->countActiveOperators() < 2) {
                throw new AuthException('last_operator');
            }
            $user = $this->store->suspendUser($targetUserId, $actorUserId, $reason, $now);
            $this->sessions->revokeAllForUser($targetUserId, 'account_suspended');
            return ['user_id' => $user->id, 'status' => $user->status];
        }));
    }

    /** @return array{user_id: int, status: string} */
    public function unsuspendUser(int $actorUserId, int $targetUserId): array
    {
        if (!$this->access->canChangeUserStatus($actorUserId, $targetUserId, false)) {
            throw new AuthException('forbidden');
        }
        $user = $this->store->unsuspendUser($targetUserId, $this->utcNow());
        return ['user_id' => $user->id, 'status' => $user->status];
    }

    public function deleteOwnAccount(int $userId, string $currentPassword): void
    {
        $this->performUserDeletion($userId, $userId, $currentPassword);
    }

    public function deleteUser(int $actorUserId, int $targetUserId): void
    {
        $this->performUserDeletion($actorUserId, $targetUserId, null);
    }

    private function performUserDeletion(int $actorUserId, int $targetUserId, ?string $requiredActorPassword): void
    {
        if (!$this->access->canDeleteUser($actorUserId, $targetUserId)) {
            throw new AuthException('forbidden');
        }
        if ($requiredActorPassword !== null) {
            $actor = $this->store->findUserById($actorUserId);
            if ($actor === null || !$this->passwords->verify($requiredActorPassword, $actor->passwordHash)) {
                throw new AuthException('reauthentication_required');
            }
        }
        $this->store->transaction(function () use ($actorUserId, $targetUserId, $requiredActorPassword): void {
            $this->store->lockOperatorRoles();
            $userIds = array_unique([$actorUserId, $targetUserId]);
            sort($userIds, SORT_NUMERIC);
            $lockedUsers = [];
            foreach ($userIds as $userId) {
                $lockedUsers[$userId] = $this->store->lockUserForUpdate($userId);
            }
            $lockedActor = $lockedUsers[$actorUserId];
            if ($lockedActor === null || !$lockedActor->isActive()) {
                throw new AuthException($requiredActorPassword !== null ? 'reauthentication_required' : 'forbidden');
            }
            if ($requiredActorPassword !== null && !$this->passwords->verify($requiredActorPassword, $lockedActor->passwordHash)) {
                throw new AuthException('reauthentication_required');
            }
            $target = $lockedUsers[$targetUserId];
            if ($target === null || !$this->access->canDeleteUser($actorUserId, $targetUserId)) {
                throw new AuthException('forbidden');
            }
            if ($this->store->isActiveOperator($targetUserId) && $this->store->countActiveOperators() < 2) {
                throw new AuthException('last_operator');
            }
            $this->sessions->revokeAllForUser($targetUserId, 'account_deleted');
            $this->store->deleteUserAggregate($targetUserId);
        });
    }

    private function recordFailedLogin(UserRecord $user, DateTimeImmutable $now): void
    {
        $this->store->transaction(function () use ($user, $now): void {
            $locked = $this->store->lockUserForUpdate($user->id);
            if ($locked === null || !$locked->isActive() || !$locked->isVerified()) {
                return;
            }
            $windowStartedAt = $locked->loginFailedWindowAt;
            $failedCount = $locked->loginFailedCount;
            if ($windowStartedAt === null || $windowStartedAt->modify('+15 minutes') <= $now) {
                $windowStartedAt = $now;
                $failedCount = 0;
            }
            $failedCount++;
            $lockedUntil = $failedCount >= 10 ? $now->modify('+15 minutes') : null;
            $this->store->recordLoginFailure($locked->id, $windowStartedAt, $failedCount, $lockedUntil);
        });
    }

    private function assertPassword(string $password, string $confirmation): void
    {
        if (!mb_check_encoding($password, 'UTF-8') || mb_strlen($password, 'UTF-8') < 12 || mb_strlen($password, 'UTF-8') > 1024) {
            throw new AuthException('password_length');
        }
        if (!hash_equals($password, $confirmation)) {
            throw new AuthException('password_confirmation');
        }
        $this->passwords->validateForCurrentAlgorithm($password);
    }

    private function assertLegalVersions(string $termsVersion, string $privacyVersion): void
    {
        if ($termsVersion !== $this->legal->termsVersion || $privacyVersion !== $this->legal->privacyVersion) {
            throw new AuthException('legal_version');
        }
    }

    private function assertLocale(string $locale): void
    {
        if (!in_array($locale, ['de', 'en'], true)) {
            throw new AuthException('locale');
        }
    }

    private function assertFormWasRenderedLongEnough(DateTimeImmutable $renderedAt, DateTimeImmutable $now): void
    {
        if ($renderedAt > $now || $renderedAt->modify('+3 seconds') > $now) {
            throw new AuthException('registration_form_too_fast');
        }
    }

    private function normalizeEmail(string $email): string
    {
        $normalized = mb_strtolower(trim($email), 'UTF-8');
        if ($normalized === '' || strlen($normalized) > 254 || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            throw new AuthException('email');
        }

        return $normalized;
    }

    private function emailDomain(string $email): string
    {
        $at = strrpos($email, '@');
        return $at === false ? '' : substr($email, $at + 1);
    }

    private function utcNow(): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
    }

    private function actionLink(string $locale, string $deRoute, string $enRoute, string $token): string
    {
        $route = $locale === 'de' ? $deRoute : $enRoute;
        return rtrim($this->baseUrl, '/') . '/index.php?route=' . $locale . '/' . $route . '#' . $token;
    }

    private function actionTokenExpiresAt(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->modify('+' . self::ACTION_TOKEN_TTL_MINUTES . ' minutes');
    }

    private function sendActionMail(string $recipient, string $locale, string $kind, string $link): void
    {
        $mail = $this->mailRenderer->render($kind, $locale, $link, self::ACTION_TOKEN_TTL_MINUTES, $this->baseUrl);
        $this->mailer->send($recipient, $mail['subject'], $mail['text'], $mail['html']);
    }

    /** @return array<string, mixed> */
    private function arrayResult(mixed $result): array
    {
        if (!is_array($result)) {
            throw new AuthException('transaction_result');
        }
        $normalized = [];
        foreach ($result as $key => $value) {
            if (!is_string($key)) {
                throw new AuthException('transaction_result');
            }
            $normalized[$key] = $value;
        }

        return $normalized;
    }
}
