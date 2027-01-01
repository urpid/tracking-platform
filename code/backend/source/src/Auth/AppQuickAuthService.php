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
use PDOException;
use TrackingPlatform\Devices\DeviceException;
use TrackingPlatform\Devices\DeviceRecord;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Shared\Config\LegalConfig;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Http\UrlGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Time\Clock;
use TrackingPlatform\Users\UserRecord;

final class AppQuickAuthService
{
    private readonly AuthMailRenderer $mailRenderer;

    public function __construct(
        private readonly AccountStore $store,
        private readonly PasswordService $passwords,
        private readonly SessionService $sessions,
        private readonly TokenService $tokens,
        private readonly Mailer $mailer,
        private readonly PdoDeviceRepository $devices,
        private readonly LegalConfig $legal,
        private readonly LimitsConfig $limits,
        private readonly Clock $clock,
        private readonly string $baseUrl,
    ) {
        if ($this->baseUrl === '' || filter_var($this->baseUrl, FILTER_VALIDATE_URL) === false) {
            throw new AuthException('base_url');
        }
        $this->mailRenderer = new AuthMailRenderer();
    }

    /**
     * @return array{status: string, device: DeviceRecord, session: SessionCredentials}
     */
    public function quickAuth(
        string $email,
        string $password,
        bool $acceptedLegal,
        string $termsVersion,
        string $privacyVersion,
        string $locale,
        string $deviceToken,
        ?string $deviceName,
        string $remoteAddress,
    ): array {
        $now = $this->utcNow();
        $this->assertLocale($locale);
        $normalizedEmail = $this->normalizeEmail($email);
        $this->assertPassword($password);
        if (!$this->tokens->valid($deviceToken, 'dvt_')) {
            throw new AuthException('invalid_token');
        }
        $resolvedDeviceName = $this->resolveDeviceName($deviceName, $now);
        $tokenHash = $this->tokens->hash($deviceToken);

        $existing = $this->store->findUserByEmail($normalizedEmail);
        if ($existing !== null && $existing->isVerified()) {
            return $this->loginAndCreateDevice(
                $existing,
                $normalizedEmail,
                $password,
                $acceptedLegal,
                $termsVersion,
                $privacyVersion,
                $deviceToken,
                $tokenHash,
                $resolvedDeviceName,
                $remoteAddress,
                $now,
            );
        }

        if ($existing !== null && ($existing->status !== 'pending_verification' || $existing->suspendedAt !== null)) {
            throw new AuthException('invalid_credentials');
        }

        return $this->registerOrOverwritePendingAndCreateDevice(
            $normalizedEmail,
            $password,
            $acceptedLegal,
            $termsVersion,
            $privacyVersion,
            $locale,
            $deviceToken,
            $tokenHash,
            $resolvedDeviceName,
            $remoteAddress,
            $now,
        );
    }

    /**
     * @return array{status: string, device: DeviceRecord, session: SessionCredentials}
     */
    private function loginAndCreateDevice(
        UserRecord $existing,
        string $normalizedEmail,
        string $password,
        bool $acceptedLegal,
        string $termsVersion,
        string $privacyVersion,
        string $deviceToken,
        string $tokenHash,
        string $deviceName,
        string $remoteAddress,
        DateTimeImmutable $now,
    ): array {
        if (!$existing->isActive()) {
            throw new AuthException('invalid_credentials');
        }
        if (!$this->store->checkAndRecordLogin($normalizedEmail, $remoteAddress, $now)) {
            throw new AuthException('login_rate_limit');
        }
        if ($existing->loginLockedUntil !== null && $existing->loginLockedUntil > $now) {
            throw new AuthException('invalid_credentials');
        }
        if (!$this->passwords->verify($password, $existing->passwordHash)) {
            $this->recordFailedLogin($existing, $now);
            throw new AuthException('invalid_credentials');
        }
        $needsConsent = !$this->store->hasCurrentLegalConsents($existing->id, $this->legal->termsVersion, $this->legal->privacyVersion);
        if ($needsConsent) {
            $this->assertLegalConsentAccepted($acceptedLegal, $termsVersion, $privacyVersion);
        }

        try {
            $result = $this->store->transaction(function () use (
                $existing,
                $password,
                $acceptedLegal,
                $termsVersion,
                $privacyVersion,
                $deviceToken,
                $tokenHash,
                $deviceName,
            ): array {
                $locked = $this->store->lockUserForUpdate($existing->id);
                $txNow = $this->utcNow();
                if (
                    $locked === null
                    || !$locked->isActive()
                    || !$locked->isVerified()
                    || ($locked->loginLockedUntil !== null && $locked->loginLockedUntil > $txNow)
                    || !$this->passwords->verify($password, $locked->passwordHash)
                ) {
                    throw new AuthException('invalid_credentials');
                }
                $this->store->resetLoginFailures($locked->id);
                if ($this->passwords->needsRehash($locked->passwordHash)) {
                    $this->store->updatePassword($locked->id, $this->passwords->hash($password), $txNow);
                }
                if (!$this->store->hasCurrentLegalConsents($locked->id, $this->legal->termsVersion, $this->legal->privacyVersion)) {
                    $this->assertLegalConsentAccepted($acceptedLegal, $termsVersion, $privacyVersion);
                    $this->store->addLegalConsent($locked->id, 'terms', $this->legal->termsVersion, 'app_quick_auth', $txNow);
                    $this->store->addLegalConsent($locked->id, 'privacy', $this->legal->privacyVersion, 'app_quick_auth', $txNow);
                }
                try {
                    $ownedCount = $this->devices->countOwnedDevicesForUpdate($locked->id);
                } catch (DeviceException) {
                    throw new AuthException('invalid_credentials');
                }
                $existingToken = $this->devices->tokenByHash($tokenHash);
                if ($existingToken !== null) {
                    $rawDeviceId = $existingToken['device_id'] ?? null;
                    $existingDeviceId = is_int($rawDeviceId)
                        ? $rawDeviceId
                        : (is_string($rawDeviceId) && ctype_digit($rawDeviceId) ? (int) $rawDeviceId : 0);
                    $existingDevice = ($existingToken['status'] ?? null) === 'active' && $existingDeviceId > 0
                        ? $this->devices->findById($existingDeviceId)
                        : null;
                    if ($existingDevice === null || $existingDevice->ownerUserId !== $locked->id) {
                        throw new AuthException('token_already_registered');
                    }
                    $session = $this->sessions->create($locked->id);

                    return ['status' => 'active', 'device' => $existingDevice, 'session' => $session];
                }
                if ($ownedCount >= $this->limits->devicesPerPrivateAccount) {
                    throw new AuthException('device_limit');
                }
                $device = $this->devices->insert($locked->id, null, $deviceName, null, $txNow);
                $this->devices->insertToken($device->id, 1, $this->tokens->prefix($deviceToken), $tokenHash, $txNow);
                $session = $this->sessions->create($locked->id);

                return ['status' => 'active', 'device' => $device, 'session' => $session];
            });
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new AuthException('token_already_registered');
            }
            throw $exception;
        }

        return $this->validatedResult($result);
    }

    /**
     * @return array{status: string, device: DeviceRecord, session: SessionCredentials}
     */
    private function registerOrOverwritePendingAndCreateDevice(
        string $normalizedEmail,
        string $password,
        bool $acceptedLegal,
        string $termsVersion,
        string $privacyVersion,
        string $locale,
        string $deviceToken,
        string $tokenHash,
        string $deviceName,
        string $remoteAddress,
        DateTimeImmutable $now,
    ): array {
        $this->assertLegalConsentAccepted($acceptedLegal, $termsVersion, $privacyVersion);
        if ($this->store->isDisposableEmailDomain($this->emailDomain($normalizedEmail))) {
            throw new AuthException('disposable_email');
        }
        $retryAfter = $this->store->consumeRegistrationRateLimit($remoteAddress, $now);
        if ($retryAfter !== null) {
            throw new AuthException('registration_rate_limit', $retryAfter);
        }

        try {
            $result = $this->store->transaction(function () use (
                $normalizedEmail,
                $password,
                $locale,
                $deviceToken,
                $tokenHash,
                $deviceName,
                $now,
            ): array {
                $this->store->deleteExpiredPendingUsers($now->modify('-24 hours'), 100);
                $current = $this->store->findUserByEmail($normalizedEmail);
                if ($current !== null) {
                    $locked = $this->store->lockUserForUpdate($current->id);
                    if ($locked !== null) {
                        if ($locked->status === 'pending_verification' && !$locked->isVerified() && $locked->suspendedAt === null) {
                            $this->sessions->revokeAllForUser($locked->id, 'pending_overwritten');
                            $this->store->deleteUserAggregate($locked->id);
                        } else {
                            throw new AuthException('email_exists');
                        }
                    }
                }
                if ($this->devices->tokenByHash($tokenHash) !== null) {
                    throw new AuthException('token_already_registered');
                }
                $user = $this->store->createPendingUser($normalizedEmail, $this->passwords->hash($password), $locale, $now);
                $this->store->addLegalConsent($user->id, 'terms', $this->legal->termsVersion, 'app_quick_auth', $now);
                $this->store->addLegalConsent($user->id, 'privacy', $this->legal->privacyVersion, 'app_quick_auth', $now);
                $device = $this->devices->insert($user->id, null, $deviceName, null, $now);
                $this->devices->insertToken($device->id, 1, $this->tokens->prefix($deviceToken), $tokenHash, $now);

                $verificationToken = $this->tokens->generate('emv_');
                $this->store->saveActionToken(
                    'email_verification',
                    $user->id,
                    $this->tokens->hash($verificationToken),
                    null,
                    $now,
                    $now->modify('+' . AccountService::ACTION_TOKEN_TTL_MINUTES . ' minutes'),
                );
                $link = $this->verificationLink($locale, $verificationToken);
                try {
                    $mail = $this->mailRenderer->render(
                        'verify_email',
                        $locale,
                        $link,
                        AccountService::ACTION_TOKEN_TTL_MINUTES,
                        $this->baseUrl,
                    );
                    $this->mailer->send($user->email, $mail['subject'], $mail['text'], $mail['html']);
                } catch (\Throwable) {
                    error_log('TrackingPlatform app quick-auth mail delivery failed.');
                    throw new AuthException('mail_delivery');
                }

                $session = $this->sessions->create($user->id);

                return ['status' => 'pending_verification', 'device' => $device, 'session' => $session];
            });
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() === '23000') {
                throw new AuthException('token_already_registered');
            }
            throw $exception;
        }

        return $this->validatedResult($result);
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

    private function assertLocale(string $locale): void
    {
        if (!in_array($locale, ['de', 'en'], true)) {
            throw new AuthException('locale');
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

    private function assertPassword(string $password): void
    {
        if (!mb_check_encoding($password, 'UTF-8') || mb_strlen($password, 'UTF-8') < 8 || mb_strlen($password, 'UTF-8') > 1024) {
            throw new AuthException('password_length');
        }
        $this->passwords->validateForCurrentAlgorithm($password);
    }

    private function assertLegalConsentAccepted(bool $acceptedLegal, string $termsVersion, string $privacyVersion): void
    {
        if (!$acceptedLegal || $termsVersion !== $this->legal->termsVersion || $privacyVersion !== $this->legal->privacyVersion) {
            throw new AuthException('legal_consent_required');
        }
    }

    private function resolveDeviceName(?string $deviceName, DateTimeImmutable $now): string
    {
        if ($deviceName === null) {
            return 'Device-' . $now->format('Ymd-Hi');
        }
        if (!mb_check_encoding($deviceName, 'UTF-8')) {
            throw new AuthException('invalid_device_name');
        }
        $trimmed = trim($deviceName);
        if ($trimmed === '') {
            return 'Device-' . $now->format('Ymd-Hi');
        }
        if (mb_strlen($trimmed, 'UTF-8') > 120 || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new AuthException('invalid_device_name');
        }

        return $trimmed;
    }

    private function emailDomain(string $email): string
    {
        $at = strrpos($email, '@');
        return $at === false ? '' : substr($email, $at + 1);
    }

    private function verificationLink(string $locale, string $token): string
    {
        $route = $locale === 'de' ? 'email-bestaetigen' : 'verify-email';
        return (new UrlGenerator($this->baseUrl))->actionLink($locale . '/' . $route, $token);
    }

    private function utcNow(): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * @return array{status: string, device: DeviceRecord, session: SessionCredentials}
     */
    private function validatedResult(mixed $result): array
    {
        if (
            !is_array($result)
            || !is_string($result['status'] ?? null)
            || !($result['device'] ?? null) instanceof DeviceRecord
            || !($result['session'] ?? null) instanceof SessionCredentials
        ) {
            throw new AuthException('transaction_result');
        }

        return [
            'status' => $result['status'],
            'device' => $result['device'],
            'session' => $result['session'],
        ];
    }
}
