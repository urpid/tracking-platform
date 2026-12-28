<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\Security\TokenService;

final class TokenServiceTest extends TestCase
{
    public function testGeneratedTokenHasFullEntropyEncodingAndSeparateStorageRepresentation(): void
    {
        $tokens = new TokenService();
        $token = $tokens->generate('shr_');
        self::assertTrue($tokens->valid($token, 'shr_'));
        self::assertFalse($tokens->valid($token, 'dvt_'));
        self::assertSame(47, strlen($token));
        self::assertSame(32, strlen($tokens->hash($token)));
        self::assertSame(substr($token, 0, 12), $tokens->prefix($token));
        self::assertNotSame($token, $tokens->generate('shr_'));
    }

    public function testNonCanonicalBase64CannotAliasAnExistingToken(): void
    {
        $tokens = new TokenService();
        self::assertTrue($tokens->valid('dvt_' . str_repeat('A', 43), 'dvt_'));
        // The last two pad bits must be zero; B would decode to the same bytes as A.
        self::assertFalse($tokens->valid('dvt_' . str_repeat('A', 42) . 'B', 'dvt_'));
        self::assertFalse($tokens->valid('dvt_' . str_repeat('A', 43) . '=', 'dvt_'));
        self::assertFalse($tokens->valid(' dvt_' . str_repeat('A', 43), 'dvt_'));
    }
}
