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
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Time\Clock;

final class SessionService
{
    private const DEFAULT_TOUCH_THROTTLE_SECONDS = 300;

    public function __construct(
        private readonly SessionStore $store,
        private readonly Clock $clock,
        private readonly SessionConfig $configuration,
        private readonly TokenService $tokens,
        private readonly string $activitySigningKey,
        private readonly int $touchThrottleSeconds = self::DEFAULT_TOUCH_THROTTLE_SECONDS,
        private readonly ?SessionUserStatus $userStatus = null,
        string $cookiePath = '/',
    ) {
        if ($this->configuration->idleTimeoutSeconds < 1 || $this->configuration->absoluteTimeoutSeconds < 1) {
            throw new AuthException('session_timeout');
        }
        if ($this->touchThrottleSeconds < 0) {
            throw new AuthException('session_touch_throttle');
        }
        if (strlen($this->activitySigningKey) < 32) {
            throw new AuthException('session_activity_key');
        }
        $this->cookiePath = $this->normalizeCookiePath($cookiePath);
    }

    private readonly string $cookiePath;

    public function create(int $userId): SessionCredentials
    {
        if ($userId < 1) {
            throw new AuthException('session_user');
        }

        $now = $this->utcNow();
        $absoluteExpiresAt = $now->modify('+' . $this->configuration->absoluteTimeoutSeconds . ' seconds');
        $idleExpiresAt = $this->idleExpiry($now, $absoluteExpiresAt);
        $token = $this->tokens->generate('ses_');
        $record = $this->store->createSession(
            $userId,
            $this->tokens->hash($token),
            $now,
            $idleExpiresAt,
            $absoluteExpiresAt,
        );

        return new SessionCredentials($token, $record);
    }

    public function authenticate(string $token, ?string $activityCookie = null): ?SessionRecord
    {
        if ($token === '') {
            return null;
        }

        $record = $this->store->findByTokenHash($this->tokens->hash($token));
        if ($record === null) {
            return null;
        }

        $now = $this->utcNow();
        if ($record->isRevoked()) {
            return null;
        }
        $lastActivityAt = $this->activityTime($token, $activityCookie, $record, $now);
        $logicalIdleExpiresAt = $this->idleExpiry($lastActivityAt, $record->absoluteExpiresAt);
        $isExpired = $now >= $record->absoluteExpiresAt || $now >= $logicalIdleExpiresAt;
        if ($this->userStatus !== null && !$this->userStatus->isSessionUserUsable($record->userId)) {
            if (!$this->userStatus->isSessionUserPendingVerification($record->userId)) {
                $this->store->revokeSession($record->id, 'account_unusable', $now);
            } elseif ($isExpired) {
                $this->store->revokeSession($record->id, 'expired', $now);
            }
            return null;
        }
        if ($isExpired) {
            $this->store->revokeSession($record->id, 'expired', $now);
            return null;
        }

        if ($this->shouldTouch($record, $now)) {
            $idleExpiresAt = $this->idleExpiry($now, $record->absoluteExpiresAt);
            $this->store->touchSession($record->id, $now, $idleExpiresAt);
            return new SessionRecord(
                $record->id,
                $record->userId,
                $record->tokenHash,
                $record->createdAt,
                $now,
                $idleExpiresAt,
                $record->absoluteExpiresAt,
                $record->revokedAt,
                $record->revocationReason,
            );
        }

        return new SessionRecord(
            $record->id,
            $record->userId,
            $record->tokenHash,
            $record->createdAt,
            $lastActivityAt,
            $logicalIdleExpiresAt,
            $record->absoluteExpiresAt,
            $record->revokedAt,
            $record->revocationReason,
        );
    }

    public function isPendingVerificationSession(string $token): bool
    {
        if ($token === '' || $this->userStatus === null) {
            return false;
        }
        $record = $this->store->findByTokenHash($this->tokens->hash($token));
        if ($record === null || $record->isRevoked()) {
            return false;
        }
        $now = $this->utcNow();
        if ($now >= $record->absoluteExpiresAt || $now >= $record->idleExpiresAt) {
            return false;
        }

        return $this->userStatus->isSessionUserPendingVerification($record->userId);
    }

    public function revoke(SessionRecord $session, string $reason = 'logout'): void
    {
        $this->store->revokeSession($session->id, $reason, $this->utcNow());
    }

    public function revokeOtherSessions(SessionRecord $current, string $reason = 'security'): void
    {
        $this->store->revokeOtherSessions($current->userId, $current->id, $reason, $this->utcNow());
    }

    public function revokeAllForUser(int $userId, string $reason = 'security'): void
    {
        $this->store->revokeAllSessions($userId, $reason, $this->utcNow());
    }

    /** @return array{name: string, value: string, path: string, secure: bool, httponly: bool, samesite: string} */
    public function cookie(string $token): array
    {
        return [
            'name' => $this->configuration->cookieName,
            'value' => $token,
            'path' => $this->cookiePath,
            'secure' => $this->configuration->cookieSecure,
            'httponly' => $this->configuration->cookieHttpOnly,
            'samesite' => $this->configuration->cookieSameSite,
        ];
    }

    /** The signing key must be derived from server-only configuration, never the client cookie. */
    public function activityCookie(string $sessionToken): string
    {
        $timestamp = $this->epochMilliseconds($this->utcNow());
        return $timestamp . '.' . $this->base64Url(hash_hmac('sha256', 'TrackingPlatform:session-activity:v1:' . $sessionToken . ':' . $timestamp, $this->activitySigningKey, true));
    }

    public function activityCookieName(): string
    {
        return $this->configuration->cookieName . '_activity';
    }

    public function cookiePath(): string
    {
        return $this->cookiePath;
    }

    private function shouldTouch(SessionRecord $record, DateTimeImmutable $now): bool
    {
        if ($this->touchThrottleSeconds === 0) {
            return true;
        }

        return $this->epochMilliseconds($now) - $this->epochMilliseconds($record->lastUsedAt) >= $this->touchThrottleSeconds * 1000;
    }

    private function idleExpiry(DateTimeImmutable $now, DateTimeImmutable $absoluteExpiresAt): DateTimeImmutable
    {
        $candidate = $now->modify('+' . $this->configuration->idleTimeoutSeconds . ' seconds');
        return $candidate < $absoluteExpiresAt ? $candidate : $absoluteExpiresAt;
    }

    private function activityTime(string $sessionToken, ?string $activityCookie, SessionRecord $record, DateTimeImmutable $now): DateTimeImmutable
    {
        if ($activityCookie === null || preg_match('/\A([0-9]{1,20})\.([A-Za-z0-9_-]{43})\z/D', $activityCookie, $matches) !== 1) {
            return $record->lastUsedAt;
        }
        $timestamp = (int) $matches[1];
        $signature = $this->base64Url(hash_hmac('sha256', 'TrackingPlatform:session-activity:v1:' . $sessionToken . ':' . $timestamp, $this->activitySigningKey, true));
        if (!hash_equals($signature, $matches[2])) {
            return $record->lastUsedAt;
        }
        $seconds = intdiv($timestamp, 1000);
        $milliseconds = $timestamp % 1000;
        $activity = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%03d000', $seconds, $milliseconds), new DateTimeZone('UTC'));
        if ($activity === false) {
            return $record->lastUsedAt;
        }
        if ($activity > $now || $activity < $record->lastUsedAt) {
            return $record->lastUsedAt;
        }

        return $activity;
    }

    private function normalizeCookiePath(string $path): string
    {
        if ($path === '' || !str_starts_with($path, '/') || str_contains($path, ';') || str_contains($path, '?') || str_contains($path, '#')) {
            throw new AuthException('cookie_path');
        }
        return $path === '/' ? '/' : rtrim($path, '/') . '/';
    }

    private function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function epochMilliseconds(DateTimeImmutable $date): int
    {
        return ((int) $date->format('U')) * 1000 + (int) $date->format('v');
    }

    private function utcNow(): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
    }
}
