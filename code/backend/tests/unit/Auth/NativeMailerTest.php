<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use TrackingPlatform\Auth\NativeMailer;
use TrackingPlatform\Shared\Config\MailConfig;

final class NativeMailerTest extends TestCase
{
    private string $directory;
    private string $captureScript;
    private string $runnerScript;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tracking-native-mail-' . bin2hex(random_bytes(8));
        if (!mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            self::fail('Could not create the mail test directory.');
        }
        $this->captureScript = $this->directory . '/capture.php';
        $this->runnerScript = $this->directory . '/runner.php';
        file_put_contents($this->captureScript, <<<'PHP'
<?php
$payload = file_get_contents('php://stdin');
$path = getenv('MAIL_CAPTURE_PATH');
$argsPath = getenv('MAIL_CAPTURE_ARGS_PATH');
if (
    !is_string($payload)
    || !is_string($path)
    || !is_string($argsPath)
    || file_put_contents($path, $payload, LOCK_EX) === false
    || file_put_contents($argsPath, json_encode(array_slice($argv, 1), JSON_THROW_ON_ERROR), LOCK_EX) === false
) {
    exit(2);
}
exit((int) (getenv('MAIL_CAPTURE_EXIT') ?: '0'));
PHP);
        file_put_contents($this->runnerScript, <<<'PHP'
<?php
require $argv[1];
$mailer = new \TrackingPlatform\Auth\NativeMailer(new \TrackingPlatform\Shared\Config\MailConfig('mail', getenv('MAIL_FROM_ADDRESS'), getenv('MAIL_FROM_NAME')));
$htmlBody = getenv('MAIL_HTML_BODY');
try {
    $mailer->send(getenv('MAIL_RECIPIENT'), getenv('MAIL_SUBJECT'), getenv('MAIL_BODY'), $htmlBody === false ? null : $htmlBody);
    exit(0);
} catch (\Throwable $exception) {
    fwrite(STDERR, $exception->getMessage());
    exit(7);
}
PHP);
    }

    protected function tearDown(): void
    {
        foreach ([$this->captureScript, $this->runnerScript, $this->directory . '/message.eml', $this->directory . '/args.json'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testSuccessfulMailHandoffCapturesMimeEncodedUtf8HeadersAndUtf8Body(): void
    {
        $subject = 'Bestätigung – Café';
        $fromName = 'Prüfung – Plattform';
        $body = "Grüße aus dem Test\r\nToken: synthetic-token";
        $result = $this->runChild($subject, $fromName, $body, 0);

        self::assertSame(0, $result['exit'], $result['stderr']);
        $message = file_get_contents($this->directory . '/message.eml');
        self::assertIsString($message);
        self::assertStringContainsString('Content-Type: text/plain; charset=UTF-8', $message);
        self::assertStringContainsString('Content-Transfer-Encoding: 8bit', $message);
        self::assertStringContainsString($body, $message);
        [$headers] = explode("\r\n\r\n", $message, 2);
        self::assertMatchesRegularExpression('/\A[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} \+0000\z/D', $this->headerValue($headers, 'Date'));
        self::assertMatchesRegularExpression('/\A<[0-9a-f]{32}@example\.test>\z/D', $this->headerValue($headers, 'Message-ID'));
        self::assertSame(['-fsender@example.test'], $this->capturedArgs());
        self::assertStringNotContainsString($subject, $headers);
        self::assertStringNotContainsString($fromName, $headers);
        self::assertStringContainsString($subject, mb_decode_mimeheader($this->headerValue($headers, 'Subject')));
        self::assertStringContainsString($fromName, mb_decode_mimeheader($this->headerValue($headers, 'From')));
    }

    public function testMailFalseIsReportedAsHandoffFailure(): void
    {
        $result = $this->runChild('Subject', 'Sender', 'Body', 1);

        self::assertSame(7, $result['exit'], $result['stderr']);
        self::assertStringContainsString('Mail delivery handoff failed.', $result['stderr']);
    }

    public function testHeaderInjectionAndInvalidUtf8AreRejectedBeforeMail(): void
    {
        $this->expectException(RuntimeException::class);
        (new NativeMailer(new MailConfig('mail', 'sender@example.test', 'Sender')))->send('recipient@example.test', "Subject\r\nBcc: attacker@example.test", 'Body');
    }

    public function testFromNameInjectionAndUnsupportedTransportAreRejected(): void
    {
        try {
            (new NativeMailer(new MailConfig('mail', 'sender@example.test', "Sender\nBcc: attacker@example.test")))->send('recipient@example.test', 'Subject', 'Body');
            self::fail('The injected sender name was accepted.');
        } catch (RuntimeException $exception) {
            self::assertSame('Invalid mail header.', $exception->getMessage());
        }

        try {
            (new NativeMailer(new MailConfig('mail', 'sender@example.test', 'Sender')))->send("recipient@example.test\r\nBcc: attacker@example.test", 'Subject', 'Body');
            self::fail('The injected recipient was accepted.');
        } catch (RuntimeException $exception) {
            self::assertSame('Invalid mail header.', $exception->getMessage());
        }

        $this->expectExceptionMessage('Unsupported mail transport.');
        (new NativeMailer(new MailConfig('smtp', 'sender@example.test', 'Sender')))->send('recipient@example.test', 'Subject', 'Body');
    }

    public function testInvalidUtf8BodyIsRejected(): void
    {
        $this->expectExceptionMessage('Invalid UTF-8 mail content.');
        (new NativeMailer(new MailConfig('mail', 'sender@example.test', 'Sender')))->send('recipient@example.test', 'Subject', "\xFF");
    }

    public function testInvalidUtf8HtmlBodyIsRejected(): void
    {
        $this->expectExceptionMessage('Invalid UTF-8 mail content.');
        (new NativeMailer(new MailConfig('mail', 'sender@example.test', 'Sender')))->send('recipient@example.test', 'Subject', 'Plain', "\xFF");
    }

    public function testMultipartAlternativeMailEncodesPlainAndHtmlPartsWithUtf8(): void
    {
        $subject = 'E-Mail-Adresse bestätigen';
        $fromName = 'Tracking Platform – Prüflauf';
        $link = 'https://example.test/tracking/index.php?route=de/email-bestaetigen#emv_synthetic-token';
        $text = "Guten Tag,\nBitte bestätigen:\n" . $link;
        $html = '<!doctype html><html lang="de"><body><p>Grüße</p><a href="' . $link . '">Bestätigen</a></body></html>';
        $result = $this->runChild($subject, $fromName, $text, 0, $html);

        self::assertSame(0, $result['exit'], $result['stderr']);
        $message = file_get_contents($this->directory . '/message.eml');
        self::assertIsString($message);
        [$headers, $payload] = explode("\r\n\r\n", $message, 2);
        $contentType = $this->headerValue($headers, 'Content-Type');
        self::assertStringStartsWith('multipart/alternative; boundary="', $contentType);
        self::assertSame(1, preg_match('/boundary="([^"]+)"/', $contentType, $match));
        $boundary = $match[1];

        $parts = explode('--' . $boundary, $payload);
        self::assertCount(4, $parts);
        self::assertStringContainsString("Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable", $parts[1]);
        self::assertStringContainsString("Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable", $parts[2]);

        [, $rawText] = explode("\r\n\r\n", $parts[1], 2);
        [, $rawHtml] = explode("\r\n\r\n", $parts[2], 2);
        self::assertSame(str_replace("\n", "\r\n", $text), rtrim(quoted_printable_decode($rawText), "\r\n"));
        self::assertSame($html, rtrim(quoted_printable_decode($rawHtml), "\r\n"));
        self::assertMatchesRegularExpression('/\A[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} \+0000\z/D', $this->headerValue($headers, 'Date'));
        self::assertMatchesRegularExpression('/\A<[0-9a-f]{32}@example\.test>\z/D', $this->headerValue($headers, 'Message-ID'));
        self::assertSame(['-fsender@example.test'], $this->capturedArgs());
        self::assertStringContainsString($subject, mb_decode_mimeheader($this->headerValue($headers, 'Subject')));
        self::assertStringContainsString($fromName, mb_decode_mimeheader($this->headerValue($headers, 'From')));
    }

    public function testMessageIdAndEnvelopeSenderDeriveDynamicallyFromConfiguredFromAddress(): void
    {
        $result = $this->runChild('Subject', 'Sender', 'Body', 0, null, 'app@justweird.test');

        self::assertSame(0, $result['exit'], $result['stderr']);
        $message = file_get_contents($this->directory . '/message.eml');
        self::assertIsString($message);
        [$headers] = explode("\r\n\r\n", $message, 2);
        self::assertMatchesRegularExpression('/\A<[0-9a-f]{32}@justweird\.test>\z/D', $this->headerValue($headers, 'Message-ID'));
        self::assertSame(['-fapp@justweird.test'], $this->capturedArgs());
    }

    public function testUnsafeEnvelopeSenderCharactersOmitAdditionalMailParameter(): void
    {
        $result = $this->runChild('Subject', 'Sender', 'Body', 0, null, '-leading@example.test');

        self::assertSame(0, $result['exit'], $result['stderr']);
        $message = file_get_contents($this->directory . '/message.eml');
        self::assertIsString($message);
        [$headers] = explode("\r\n\r\n", $message, 2);
        self::assertMatchesRegularExpression('/\A<[0-9a-f]{32}@example\.test>\z/D', $this->headerValue($headers, 'Message-ID'));
        self::assertSame([], $this->capturedArgs());
    }

    /** @return array{exit:int,stdout:string,stderr:string} */
    private function runChild(string $subject, string $fromName, string $body, int $captureExit, ?string $htmlBody = null, string $fromAddress = 'sender@example.test'): array
    {
        $capturePath = $this->directory . '/message.eml';
        $argsPath = $this->directory . '/args.json';
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $command = PHP_BINARY . ' ' . escapeshellarg($this->captureScript);
        $environment = [
            'MAIL_CAPTURE_PATH' => $capturePath,
            'MAIL_CAPTURE_ARGS_PATH' => $argsPath,
            'MAIL_CAPTURE_EXIT' => (string) $captureExit,
            'MAIL_FROM_ADDRESS' => $fromAddress,
            'MAIL_FROM_NAME' => $fromName,
            'MAIL_RECIPIENT' => 'recipient@example.test',
            'MAIL_SUBJECT' => $subject,
            'MAIL_BODY' => $body,
        ];
        if ($htmlBody !== null) {
            $environment['MAIL_HTML_BODY'] = $htmlBody;
        }
        $pipes = [];
        $process = proc_open([PHP_BINARY, '-d', 'sendmail_path=' . $command, $this->runnerScript, $autoload], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, null, $environment);
        if (!is_resource($process)) {
            self::fail('Could not start the isolated mail subprocess.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        return ['exit' => $exit, 'stdout' => is_string($stdout) ? $stdout : '', 'stderr' => is_string($stderr) ? $stderr : ''];
    }

    /** @return list<string> */
    private function capturedArgs(): array
    {
        $raw = file_get_contents($this->directory . '/args.json');
        self::assertIsString($raw);
        $decoded = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return array_values(array_map(static fn(mixed $item): string => is_string($item) ? $item : '', $decoded));
    }

    private function headerValue(string $headers, string $name): string
    {
        if (preg_match('/^' . preg_quote($name, '/') . ': (.*(?:\r\n[ \t].*)*)$/mi', $headers, $match) !== 1) {
            self::fail('Header not found: ' . $name);
        }
        return rtrim(str_replace(["\r\n ", "\r\n\t"], '', $match[1]), "\r");
    }
}
