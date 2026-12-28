<?php

declare(strict_types=1);

namespace TrackingPlatform\BackendTests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Auth\PasswordService;

final class PasswordServiceTest extends TestCase
{
    public function testArgon2idPreservesThePasswordAndVerifiesIt(): void
    {
        if (!in_array('argon2id', password_algos(), true)) {
            self::markTestSkipped('Argon2id is unavailable.');
        }

        $service = new PasswordService(str_repeat('p', 32), true);
        $hash = $service->hash("  password with spaces  ");

        self::assertSame('argon2id', $service->algorithm());
        self::assertTrue($service->verify("  password with spaces  ", $hash));
        self::assertFalse($service->verify('password with spaces', $hash));
        self::assertFalse($service->needsRehash($hash));
    }

    public function testBcryptFallbackVerifiesExactly72Bytes(): void
    {
        $service = new PasswordService(str_repeat('p', 32), false);
        $password = str_repeat('a', 72);
        $hash = $service->hash($password);

        self::assertSame('bcrypt', $service->algorithm());
        self::assertTrue($service->verify($password, $hash));
    }

    public function testBcryptFallbackPrehashesBytesBeyondTheNativeBcryptLimit(): void
    {
        $service = new PasswordService(str_repeat('p', 32), false);
        $password = str_repeat('a', 72) . 'suffix-a';
        $otherPassword = str_repeat('a', 72) . 'suffix-b';
        $hash = $service->hash($password);

        self::assertTrue($service->verify($password, $hash));
        self::assertFalse($service->verify($otherPassword, $hash));
    }

    public function testAHashFromAnotherAlgorithmIsMarkedForRehash(): void
    {
        if (!in_array('argon2id', password_algos(), true)) {
            self::markTestSkipped('Argon2id is unavailable.');
        }

        $bcrypt = new PasswordService(str_repeat('p', 32), false);
        $argon2id = new PasswordService(str_repeat('p', 32), true);
        $password = 'correct horse battery staple';
        $oldHash = $bcrypt->hash($password);

        self::assertTrue($argon2id->needsRehash($oldHash));
        $newHash = $argon2id->rehashIfNeeded($password, $oldHash);
        self::assertIsString($newHash);
        self::assertTrue($argon2id->verify($password, $newHash));
        self::assertFalse($argon2id->needsRehash($newHash));
    }

    public function testMalformedHashNeverVerifiesAndRequiresRehash(): void
    {
        $service = new PasswordService(str_repeat('p', 32), false);

        self::assertFalse($service->verify('a password that is long enough', 'not-a-password-hash'));
        self::assertTrue($service->needsRehash('not-a-password-hash'));
    }

    public function testWrongBcryptPepperCannotVerify(): void
    {
        $service = new PasswordService(str_repeat('p', 32), false);
        $otherService = new PasswordService(str_repeat('q', 32), false);
        $hash = $service->hash(str_repeat('a', 1024));

        self::assertTrue($service->verify(str_repeat('a', 1024), $hash));
        self::assertFalse($otherService->verify(str_repeat('a', 1024), $hash));
    }

    public function testBcryptFallbackPreservesA1024CharacterUnicodePassword(): void
    {
        $service = new PasswordService(str_repeat('p', 32), false);
        $password = str_repeat('ä', 1024);

        $hash = $service->hash($password);

        self::assertTrue($service->verify($password, $hash));
        self::assertFalse($service->verify($password . 'x', $hash));
    }
}
