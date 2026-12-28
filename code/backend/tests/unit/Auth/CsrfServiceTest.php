<?php

declare(strict_types=1);

namespace TrackingPlatform\BackendTests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Auth\AuthException;
use TrackingPlatform\Auth\CsrfService;

final class CsrfServiceTest extends TestCase
{
    public function testTokenIsBoundToTheRawSessionToken(): void
    {
        $service = new CsrfService();
        $token = $service->issue('ses_session_secret_a');

        self::assertTrue($service->validate('ses_session_secret_a', $token));
        self::assertFalse($service->validate('ses_session_secret_b', $token));
        self::assertFalse($service->validate('ses_session_secret_a', $token . 'x'));
        self::assertSame($token, $service->issue('ses_session_secret_a'));
    }

    public function testEmptySessionOrSubmittedTokenIsRejected(): void
    {
        $service = new CsrfService();

        self::assertFalse($service->validate('', 'token'));
        self::assertFalse($service->validate('session', ''));
        $this->expectException(AuthException::class);
        $service->issue('');
    }
}
