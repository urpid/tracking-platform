<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Database;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationSourceReader;

final class MigrationCatalogTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'tracking-platform-migrations-');
        if ($temporaryPath === false || !unlink($temporaryPath) || !mkdir($temporaryPath)) {
            self::fail('Could not create a temporary migration directory.');
        }

        $this->directory = $temporaryPath;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testLoadsLogicalNamesFromProtectedPhysicalNamesInOrder(): void
    {
        file_put_contents($this->directory . '/0.1.10.sql.php', 'CREATE TABLE {{table_prefix}}devices (id INT);');
        file_put_contents($this->directory . '/0.1.9.sql.php', 'CREATE TABLE {{table_prefix}}users (id INT);');

        $catalog = new MigrationCatalog($this->directory, new class implements MigrationSourceReader {
            public function read(string $physicalPath): string
            {
                return (string) file_get_contents($physicalPath);
            }
        });

        $migrations = $catalog->all();

        self::assertSame(['0.1.9', '0.1.10'], array_map(static fn($migration): string => $migration->version, $migrations));
        self::assertSame('0.1.9.sql', $migrations[0]->logicalFilename);
        self::assertSame('0.1.10.sql', $migrations[1]->logicalFilename);
        self::assertSame(hash('sha256', 'CREATE TABLE {{table_prefix}}users (id INT);'), $migrations[0]->checksumSha256);
    }

    /** @return list<array{string}> */
    public static function invalidBuildFilenames(): array
    {
        return [['0.1.17.sql'], ['0024_old.sql.php'], ['0.1.17_extra.sql.php'], ['0.01.17.sql.php']];
    }

    #[DataProvider('invalidBuildFilenames')]
    public function testRejectsNamesOtherThanTheExactBuild(string $filename): void
    {
        file_put_contents($this->directory . '/' . $filename, 'SELECT 1;');
        $catalog = new MigrationCatalog($this->directory, new class implements MigrationSourceReader {
            public function read(string $physicalPath): string
            {
                return (string) file_get_contents($physicalPath);
            }
        });
        $this->expectException(InvalidArgumentException::class);
        $catalog->all();
    }
}
