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

final class CsrfService
{
    public function issue(string $sessionToken): string
    {
        if ($sessionToken === '') {
            throw new AuthException('csrf_session');
        }

        return $this->base64Url(hash_hmac('sha256', 'TrackingPlatform:csrf:v1', $sessionToken, true));
    }

    public function validate(string $sessionToken, string $submittedToken): bool
    {
        if ($sessionToken === '' || $submittedToken === '') {
            return false;
        }

        return hash_equals($this->issue($sessionToken), $submittedToken);
    }

    private function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
