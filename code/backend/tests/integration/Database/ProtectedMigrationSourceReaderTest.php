<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Database;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;

final class ProtectedMigrationSourceReaderTest extends TestCase
{
    public function testReadsOnlyTheProtectedSqlPayload(): void
    {
        $root = sys_get_temp_dir() . '/tracking-platform-protected-migrations-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root, 0770, true));

        try {
            $store = new ProtectedFileStore($root);
            $store->write('migrations/0001_test.sql.php', 'CREATE TABLE {{table_prefix}}test (id INT);');
            $reader = new ProtectedMigrationSourceReader(new ProtectedFileStore($root));

            self::assertSame(
                'CREATE TABLE {{table_prefix}}test (id INT);',
                $reader->read($root . '/migrations/0001_test.sql.php'),
            );
        } finally {
            @unlink($root . '/migrations/0001_test.sql.php');
            @rmdir($root . '/migrations');
            @rmdir($root);
        }
    }
}
