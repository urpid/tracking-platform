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

use LogicException;

/**
 * Bcrypt receives base64(HMAC-SHA-384(password, installation pepper)) so its
 * native 72-byte input limit cannot truncate a user password.
 */
final class PasswordService
{
    private readonly string $algorithm;

    public function __construct(private readonly string $bcryptPepper, ?bool $useArgon2id = null)
    {
        if (strlen($this->bcryptPepper) < 32) {
            throw new AuthException('bcrypt_pepper');
        }
        $argon2idAvailable = in_array('argon2id', password_algos(), true);
        if ($useArgon2id === true && !$argon2idAvailable) {
            throw new LogicException('Argon2id is not available in this PHP installation.');
        }

        $this->algorithm = ($useArgon2id ?? $argon2idAvailable) ? 'argon2id' : 'bcrypt';
    }

    public function hash(string $password): string
    {
        $this->validateForCurrentAlgorithm($password);
        return password_hash($this->hashInputForAlgorithm($password, $this->algorithm), $this->algorithmId());
    }

    public function verify(string $password, string $storedHash): bool
    {
        $algorithm = password_get_info($storedHash)['algoName'];
        return password_verify($this->hashInputForAlgorithm($password, $algorithm), $storedHash);
    }

    public function needsRehash(string $storedHash): bool
    {
        try {
            return password_needs_rehash($storedHash, $this->algorithmId());
        } catch (\ValueError) {
            return true;
        }
    }

    public function rehashIfNeeded(string $password, string $storedHash): ?string
    {
        if (!$this->verify($password, $storedHash) || !$this->needsRehash($storedHash)) {
            return null;
        }

        return $this->hash($password);
    }

    public function algorithm(): string
    {
        return $this->algorithm;
    }

    private function algorithmId(): string
    {
        return $this->algorithm === 'argon2id' ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public function validateForCurrentAlgorithm(string $password): void
    {
        if (!mb_check_encoding($password, 'UTF-8') || mb_strlen($password, 'UTF-8') > 1024) {
            throw new AuthException('password_length');
        }
    }

    private function hashInputForAlgorithm(string $password, string $algorithm): string
    {
        if ($algorithm !== 'bcrypt') {
            return $password;
        }

        return base64_encode(hash_hmac('sha384', $password, $this->bcryptPepper, true));
    }
}
