<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Security;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final class TokenService
{
    public function generate(string $prefix): string
    {
        $this->assertPrefix($prefix);

        return $prefix . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public function hash(string $token): string
    {
        return hash('sha256', $token, true);
    }

    public function prefix(string $token): string
    {
        if (preg_match('/^([a-z]{2,8}_)([A-Za-z0-9_-]{43})$/D', $token, $matches) !== 1) {
            throw new \InvalidArgumentException('Invalid token format.');
        }

        return $matches[1] . substr($matches[2], 0, 8);
    }

    public function valid(string $token, string $prefix): bool
    {
        $this->assertPrefix($prefix);
        if (!str_starts_with($token, $prefix)) {
            return false;
        }
        $encoded = substr($token, strlen($prefix));
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $encoded) !== 1) {
            return false;
        }
        $bytes = base64_decode(strtr($encoded, '-_', '+/') . '=', true);

        return $bytes !== false && strlen($bytes) === 32
            && rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=') === $encoded;
    }

    private function assertPrefix(string $prefix): void
    {
        if (preg_match('/^[a-z]{2,8}_$/D', $prefix) !== 1) {
            throw new \InvalidArgumentException('Invalid token prefix.');
        }
    }
}
