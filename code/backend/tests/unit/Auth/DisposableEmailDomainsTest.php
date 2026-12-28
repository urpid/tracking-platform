<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Auth\DisposableEmailDomains;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\Storage\StorageException;

final class DisposableEmailDomainsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tracking-domain-list-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testEmptyDefaultAndOperatorReplacementUseExactDomains(): void
    {
        $store = new ProtectedFileStore($this->directory);
        $domains = new DisposableEmailDomains($store);
        self::assertFalse($domains->contains('mail.invalid'));
        copy(dirname(__DIR__, 3) . '/source/config/disposable-domains.example.php', $this->directory . '/disposable-domains.php');
        self::assertFalse($domains->contains('mail.invalid'));
        $store->write('disposable-domains.php', "# Operator list\r\n\r\n  MAIL.invalid \r\nsecond.invalid\n");
        self::assertTrue($domains->contains('mail.invalid'));
        self::assertTrue($domains->contains('SECOND.INVALID'));
        self::assertFalse($domains->contains('sub.mail.invalid'));
        self::assertFalse($domains->contains('notmail.invalid'));
        $store->write('disposable-domains.php', "replacement.invalid\n");
        self::assertFalse($domains->contains('mail.invalid'));
        self::assertTrue($domains->contains('replacement.invalid'));
    }

    public function testUnprotectedFileIsRejectedWithoutExecutingIt(): void
    {
        $sentinel = $this->directory . '/executed';
        file_put_contents($this->directory . '/disposable-domains.php', '<?php file_put_contents(' . var_export($sentinel, true) . ', "executed");');
        try {
            (new DisposableEmailDomains(new ProtectedFileStore($this->directory)))->contains('mail.invalid');
            self::fail('An unprotected domain list must not be accepted.');
        } catch (StorageException) {
            self::assertFileDoesNotExist($sentinel);
        }
    }
}
