<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Database;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\Database\KnownSchemaExpectationProvider;
use TrackingPlatform\Shared\Database\MigrationFile;

final class KnownSchemaExpectationProviderTest extends TestCase
{
    public function testSchemaBeforeUsesNumericBuildOrderAcrossSkippedVersions(): void
    {
        $directory = sys_get_temp_dir() . '/tracking-known-schema-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        $migration = new MigrationFile('0.1.9.sql', __FILE__, 'CREATE TABLE {{table_prefix}}probe (id INT);');
        $fingerprint = str_repeat('a', 64);
        try {
            file_put_contents($directory . '/known-schema.php', "<?php\nreturn " . var_export(['0.1.9' => ['probe' => $fingerprint]], true) . ";\n");
            file_put_contents($directory . '/known-schema-steps.php', "<?php\nreturn " . var_export(['0.1.9' => ['checksum_sha256' => $migration->checksumSha256, 'statements' => [0 => ['table' => 'probe', 'fingerprint' => $fingerprint]]]], true) . ";\n");
            $provider = KnownSchemaExpectationProvider::fromFile($directory . '/known-schema.php');
            $provider->assertCatalogVersions([$migration]);
            self::assertSame($fingerprint, $provider->after($migration)[0]->fingerprint);
            self::assertSame('probe', $provider->afterStatement($migration, 0)->logicalName);
            self::assertSame($fingerprint, $provider->before(new MigrationFile('0.1.17.sql', __FILE__, 'SELECT 1;'))[0]->fingerprint);
        } finally {
            unlink($directory . '/known-schema.php');
            unlink($directory . '/known-schema-steps.php');
            rmdir($directory);
        }
    }
}
