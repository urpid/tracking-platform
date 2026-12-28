<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Auth\AuthException;
use TrackingPlatform\Auth\AuthMailRenderer;

final class AuthMailRendererTest extends TestCase
{
    public function testRendersAllKindsInGermanAndEnglishWithUnchangedSubjectsAndBothFormats(): void
    {
        $renderer = new AuthMailRenderer();
        $cases = [
            ['verify_email', 'de', 'E-Mail-Adresse bestätigen', 'Willkommen bei der Tracking Platform', 'E-Mail-Adresse bestätigen', '1 Stunde'],
            ['verify_email', 'en', 'Verify your email address', 'Welcome to Tracking Platform', 'Verify email address', '1 hour'],
            ['password_reset', 'de', 'Passwort zurücksetzen', 'Passwort zurücksetzen', 'Neues Passwort festlegen', '1 Stunde'],
            ['password_reset', 'en', 'Reset your password', 'Reset your password', 'Set new password', '1 hour'],
            ['email_change', 'de', 'E-Mail-Adresse ändern', 'E-Mail-Adresse bestätigen', 'Neue E-Mail-Adresse bestätigen', '1 Stunde'],
            ['email_change', 'en', 'Confirm your email change', 'Confirm your email change', 'Confirm new email address', '1 hour'],
        ];

        foreach ($cases as [$kind, $locale, $subject, $heading, $button, $duration]) {
            $link = 'https://example.test/tracking/index.php?route=' . $locale . '/action&x=1#tok_abc';
            $mail = $renderer->render($kind, $locale, $link, 60, 'https://example.test/tracking/');

            self::assertSame($subject, $mail['subject']);
            self::assertStringContainsString($heading, $mail['text']);
            self::assertStringContainsString($button, $mail['text']);
            self::assertStringContainsString($link, $mail['text']);
            self::assertStringContainsString($duration, $mail['text']);
            self::assertStringContainsString('https://example.test/tracking', $mail['text']);
            self::assertStringNotContainsString('https://example.test/tracking/', str_replace($link, '', $mail['text']));

            self::assertStringContainsString('<!doctype html>', $mail['html']);
            self::assertStringContainsString('<html lang="' . $locale . '">', $mail['html']);
            self::assertStringContainsString($heading, $mail['html']);
            self::assertStringContainsString($button, $mail['html']);
            self::assertStringContainsString($duration, $mail['html']);
            $ignore = $locale === 'de'
                ? 'Falls Sie diese Änderung nicht angefordert haben, können Sie diese E-Mail einfach ignorieren.'
                : 'If you did not request this change, you can safely ignore this email.';
            self::assertStringContainsString($ignore, $mail['text']);
            self::assertStringContainsString($ignore, $mail['html']);
            self::assertStringContainsString('route=' . $locale . '/action&amp;x=1#tok_abc', $mail['html']);
            self::assertStringNotContainsString('action&x=1', $mail['html']);
        }
    }

    public function testFormatsValidityDurationsDynamically(): void
    {
        $renderer = new AuthMailRenderer();
        $link = 'https://example.test/verify#tok';

        self::assertStringContainsString('1 Minute', $renderer->render('verify_email', 'de', $link, 1, 'https://example.test')['text']);
        self::assertStringContainsString('1 minute', $renderer->render('verify_email', 'en', $link, 1, 'https://example.test')['text']);
        self::assertStringContainsString('30 Minuten', $renderer->render('verify_email', 'de', $link, 30, 'https://example.test')['text']);
        self::assertStringContainsString('30 minutes', $renderer->render('verify_email', 'en', $link, 30, 'https://example.test')['text']);
        self::assertStringContainsString('1 Stunde', $renderer->render('verify_email', 'de', $link, 60, 'https://example.test')['text']);
        self::assertStringContainsString('1 hour', $renderer->render('verify_email', 'en', $link, 60, 'https://example.test')['text']);
        self::assertStringContainsString('2 Stunden', $renderer->render('verify_email', 'de', $link, 120, 'https://example.test')['text']);
        self::assertStringContainsString('2 hours', $renderer->render('verify_email', 'en', $link, 120, 'https://example.test')['text']);
    }

    public function testRejectsInvalidKindDurationOrLink(): void
    {
        $renderer = new AuthMailRenderer();

        foreach ([
            ['unknown', 'https://example.test/a', 60],
            ['verify_email', 'https://example.test/a', 0],
            ['verify_email', 'javascript:alert(1)', 60],
            ['verify_email', 'not-a-url', 60],
        ] as [$kind, $link, $minutes]) {
            try {
                $renderer->render($kind, 'de', $link, $minutes, 'https://example.test');
                self::fail('Expected AuthException for invalid mail render input.');
            } catch (AuthException $exception) {
                self::assertSame('mail_message', $exception->reason);
            }
        }
    }
}
