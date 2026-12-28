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

use TrackingPlatform\Shared\I18n\Translator;

final class AuthMailRenderer
{
    /** @return array{subject: string, text: string, html: string} */
    public function render(string $kind, string $locale, string $link, int $validityMinutes, string $baseUrl): array
    {
        if (!in_array($kind, ['verify_email', 'password_reset', 'email_change'], true)) {
            throw new AuthException('mail_message');
        }
        if ($validityMinutes < 1) {
            throw new AuthException('mail_message');
        }
        if (filter_var($link, FILTER_VALIDATE_URL) === false || preg_match('/\Ahttps?:\/\//i', $link) !== 1) {
            throw new AuthException('mail_message');
        }

        $language = $locale === 'de' ? 'de' : 'en';
        $brand = Translator::translate('mail.brand', $language);
        $greeting = Translator::translate('mail.common.greeting', $language);
        $fallbackLabel = Translator::translate('mail.common.fallback_link', $language);
        $validity = Translator::translate('mail.common.validity', $language, [
            'duration' => $this->formatDuration($validityMinutes, $language),
        ]);
        $footerUrl = rtrim($baseUrl, '/');
        $footer = Translator::translate('mail.common.footer', $language, ['url' => $footerUrl]);

        $subject = match ($kind) {
            'verify_email' => Translator::translate('mail.verify_email.subject', $language),
            'password_reset' => Translator::translate('auth.reset_your_password', $language),
            'email_change' => Translator::translate('mail.email_change.subject', $language),
        };
        $heading = match ($kind) {
            'verify_email' => Translator::translate('mail.verify_email.heading', $language),
            'password_reset' => Translator::translate('mail.password_reset.heading', $language),
            'email_change' => Translator::translate('mail.email_change.heading', $language),
        };
        $intro = match ($kind) {
            'verify_email' => Translator::translate('mail.verify_email.intro', $language),
            'password_reset' => Translator::translate('mail.password_reset.intro', $language),
            'email_change' => Translator::translate('mail.email_change.intro', $language),
        };
        $buttonLabel = match ($kind) {
            'verify_email' => Translator::translate('mail.verify_email.button', $language),
            'password_reset' => Translator::translate('mail.password_reset.button', $language),
            'email_change' => Translator::translate('mail.email_change.button', $language),
        };
        $ignore = Translator::translate('mail.common.ignore', $language);

        $text = implode("\n", [
            $brand,
            str_repeat('-', 40),
            $heading,
            '',
            $greeting,
            '',
            $intro,
            '',
            $buttonLabel . ':',
            $link,
            '',
            $validity,
            '',
            $ignore,
            str_repeat('-', 40),
            $footer,
        ]);

        $eBrand = $this->escape($brand);
        $eSubject = $this->escape($subject);
        $eHeading = $this->escape($heading);
        $eGreeting = $this->escape($greeting);
        $eIntro = $this->escape($intro);
        $eButtonLabel = $this->escape($buttonLabel);
        $eLink = $this->escape($link);
        $eValidity = $this->escape($validity);
        $eFallbackLabel = $this->escape($fallbackLabel);
        $eIgnore = $this->escape($ignore);
        $eFooter = $this->escape($footer);

        $html = <<<HTML
<!doctype html>
<html lang="{$language}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$eSubject}</title>
</head>
<body style="margin:0;padding:0;background-color:#f3f6f8;color:#213449;font-family:system-ui,-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;font-size:16px;line-height:1.5;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;border-collapse:collapse;background-color:#f3f6f8;">
<tr>
<td align="center" style="padding:24px 12px;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:560px;border-collapse:separate;background-color:#ffffff;border:1px solid #cbd5df;border-radius:8px;overflow:hidden;">
<tr>
<td style="padding:18px 24px;background-color:#006b67;color:#ffffff;font-size:18px;font-weight:600;letter-spacing:0.01em;">
{$eBrand}
</td>
</tr>
<tr>
<td style="padding:24px;">
<h1 style="margin:0 0 16px 0;font-size:20px;line-height:1.3;color:#213449;font-weight:600;">{$eHeading}</h1>
<p style="margin:0 0 12px 0;color:#213449;">{$eGreeting}</p>
<p style="margin:0 0 24px 0;color:#213449;">{$eIntro}</p>
<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="border-collapse:collapse;margin:0 0 24px 0;">
<tr>
<td style="border-radius:5px;background-color:#006b67;">
<a href="{$eLink}" style="display:inline-block;padding:12px 20px;color:#ffffff;text-decoration:none;font-size:15px;font-weight:600;border-radius:5px;">{$eButtonLabel}</a>
</td>
</tr>
</table>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;border-collapse:collapse;margin:0 0 20px 0;">
<tr>
<td style="padding:12px 14px;background-color:#e6f2f1;border-left:3px solid #006b67;border-radius:4px;font-size:14px;color:#213449;">
{$eValidity}
</td>
</tr>
</table>
<p style="margin:0 0 6px 0;font-size:13px;color:#516779;">{$eFallbackLabel}</p>
<p style="margin:0 0 20px 0;font-size:13px;line-height:1.45;word-break:break-all;">
<a href="{$eLink}" style="color:#006b67;text-decoration:underline;">{$eLink}</a>
</p>
<p style="margin:0;font-size:13px;color:#516779;">{$eIgnore}</p>
</td>
</tr>
<tr>
<td style="padding:14px 24px;background-color:#f7f9fb;border-top:1px solid #cbd5df;font-size:12px;color:#516779;">
{$eFooter}
</td>
</tr>
</table>
</td>
</tr>
</table>
</body>
</html>
HTML;

        return [
            'subject' => $subject,
            'text' => $text,
            'html' => $html,
        ];
    }

    private function formatDuration(int $validityMinutes, string $language): string
    {
        if ($validityMinutes === 60) {
            return Translator::translate('mail.validity.one_hour', $language);
        }
        if ($validityMinutes > 60 && $validityMinutes % 60 === 0) {
            return Translator::translate('mail.validity.hours', $language, [
                'count' => intdiv($validityMinutes, 60),
            ]);
        }
        if ($validityMinutes === 1) {
            return Translator::translate('mail.validity.one_minute', $language);
        }

        return Translator::translate('mail.validity.minutes', $language, [
            'count' => $validityMinutes,
        ]);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
