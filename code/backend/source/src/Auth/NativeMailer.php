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

use RuntimeException;
use TrackingPlatform\Shared\Config\MailConfig;

final class NativeMailer implements Mailer
{
    public function __construct(private readonly MailConfig $configuration) {}

    public function send(string $recipient, string $subject, string $body, ?string $htmlBody = null): void
    {
        if ($this->configuration->transport !== 'mail') {
            throw new RuntimeException('Unsupported mail transport.');
        }
        if (preg_match('/[\r\n]/', $recipient . $subject . $this->configuration->fromAddress . $this->configuration->fromName) === 1) {
            throw new RuntimeException('Invalid mail header.');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $recipient . $this->configuration->fromAddress . $this->configuration->fromName) === 1) {
            throw new RuntimeException('Invalid mail header.');
        }
        if (
            !mb_check_encoding($subject, 'UTF-8')
            || !mb_check_encoding($this->configuration->fromName, 'UTF-8')
            || !mb_check_encoding($body, 'UTF-8')
            || ($htmlBody !== null && !mb_check_encoding($htmlBody, 'UTF-8'))
        ) {
            throw new RuntimeException('Invalid UTF-8 mail content.');
        }

        $encodedSubject = mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n", 9);
        $fromHeader = 'From: ' . mb_encode_mimeheader($this->configuration->fromName, 'UTF-8', 'B', "\r\n", 6) . ' <' . $this->configuration->fromAddress . '>';
        $normalizedBody = str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $body));

        if ($htmlBody === null || $htmlBody === '') {
            $headers = [
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
                $fromHeader,
            ];
            $payload = $normalizedBody;
        } else {
            $boundary = 'tp-alt-' . bin2hex(random_bytes(16));
            $normalizedHtml = str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $htmlBody));
            $headers = [
                'MIME-Version: 1.0',
                'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
                $fromHeader,
            ];
            $payload = '--' . $boundary . "\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
                . quoted_printable_encode($normalizedBody) . "\r\n"
                . '--' . $boundary . "\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
                . quoted_printable_encode($normalizedHtml) . "\r\n"
                . '--' . $boundary . '--';
        }

        if (!mail($recipient, $encodedSubject, $payload, implode("\r\n", $headers))) {
            throw new RuntimeException('Mail delivery handoff failed.');
        }
    }
}
