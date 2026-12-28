<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Database;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SqlScriptParser;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;

final class MigrationFilesTest extends TestCase
{
    public function testAllDeliveredMigrationsAreProtectedAndParseable(): void
    {
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $store = new ProtectedFileStore($directory);
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader($store));
        $parser = new SqlScriptParser();
        $migrations = $catalog->all();

        self::assertCount(2, $migrations);
        self::assertSame('0.2.1', $migrations[array_key_last($migrations)]->version);
        foreach ($migrations as $migration) {
            self::assertNotSame([], $parser->parse($migration->sql), $migration->logicalFilename);
            self::assertStringContainsString('{{table_prefix}}', $migration->sql, $migration->logicalFilename);
        }
    }
}
