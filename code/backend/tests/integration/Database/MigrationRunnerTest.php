<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Database;

use PDO;
use RuntimeException;
use PHPUnit\Framework\Attributes\DataProvider;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationFile;
use TrackingPlatform\Shared\Database\MigrationRunner;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\KnownSchemaExpectationProvider;
use TrackingPlatform\Shared\Database\MariaDbSchemaPreflight;
use TrackingPlatform\Shared\Database\NullSchemaPreflight;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SchemaInspector;
use TrackingPlatform\Shared\Database\SchemaMigrationsRepository;
use TrackingPlatform\Shared\Database\SchemaPreflight;
use TrackingPlatform\Shared\Database\SchemaTableExpectation;
use TrackingPlatform\Shared\Database\SqlScriptParser;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;

final class MigrationRunnerTest extends DatabaseTestCase
{
    public function testFreshSchemaRunsAllMigrationsAndSecondRunIsNoOp(): void
    {
        $runner = $this->applicationRunner();

        $first = $runner->apply();
        self::assertCount(2, $first->executed);
        self::assertSame(['track_id', 'position_order', 'position_id'], $this->indexColumns('track_positions', 'idx_track_positions_order'));

        $second = $runner->apply();
        self::assertSame([], $second->executed);
        self::assertCount(2, $runner->plan()->applied);
        self::assertSame(2, $this->queryCount('schema_migrations'));
    }

    /** @return iterable<string, array{string, int}> */
    public static function migrationStatementInterruptions(): iterable
    {
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader(new ProtectedFileStore($directory)));
        foreach ($catalog->all() as $migration) {
            foreach ((new SqlScriptParser())->parse($migration->sql) as $number => $statement) {
                yield $migration->version . ' after statement ' . $number => [$migration->version, $number];
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function columnEncodingDrift(): iterable
    {
        yield 'collation only' => ['utf8mb4', 'utf8mb4_bin'];
        yield 'character set and collation' => ['latin1', 'latin1_bin'];
    }

    #[DataProvider('columnEncodingDrift')]
    public function testSchemaFingerprintRejectsColumnEncodingDrift(string $charset, string $collation): void
    {
        $table = $this->tables->resolve('encoding_probe');
        $this->pdo->exec('CREATE TABLE ' . $table . ' (id INT PRIMARY KEY, label VARCHAR(128)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $inspector = new SchemaInspector($this->tables);
        $original = $inspector->read($this->pdo, 'encoding_probe');
        self::assertSame('utf8mb4', $original->columns['label']['character_set']);
        self::assertSame('utf8mb4_unicode_ci', $original->columns['label']['collation']);
        self::assertNull($original->columns['id']['character_set']);
        self::assertNull($original->columns['id']['collation']);
        $this->pdo->exec('ALTER TABLE ' . $table . ' MODIFY label VARCHAR(128) CHARACTER SET ' . $charset . ' COLLATE ' . $collation);
        $changed = $inspector->read($this->pdo, 'encoding_probe');
        self::assertNotSame($original->fingerprint(), $changed->fingerprint());
        self::assertSame($charset, $changed->columns['label']['character_set']);
        self::assertSame($collation, $changed->columns['label']['collation']);
        self::assertSame($original->collation, $changed->collation);
        $this->expectException(RuntimeException::class);
        $inspector->assertMatches($this->pdo, new SchemaTableExpectation('encoding_probe', [], [], [], [], fingerprint: $original->fingerprint()));
    }

    /** @return iterable<string, array{string, string}> */
    public static function controlTableDrift(): iterable
    {
        foreach (['schema_migrations' => 'version', 'schema_migration_steps' => 'migration_version'] as $table => $column) {
            yield $table . ' column encoding' => [$table, 'MODIFY ' . $column . ' CHAR(4) CHARACTER SET latin1 COLLATE latin1_bin NOT NULL'];
            yield $table . ' table collation' => [$table, 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'];
            yield $table . ' nontransactional engine' => [$table, 'ENGINE=Aria'];
        }
        yield 'missing step status check' => ['schema_migration_steps', 'DROP CONSTRAINT chk_schema_migration_steps_status'];
        yield 'unique index prefix' => ['schema_migrations', 'DROP INDEX uq_schema_migrations_filename, ADD UNIQUE KEY uq_schema_migrations_filename (filename(1))'];
        yield 'descending index' => ['schema_migrations', 'DROP INDEX uq_schema_migrations_filename, ADD UNIQUE KEY uq_schema_migrations_filename (filename DESC)'];
        yield 'ignored index' => ['schema_migrations', 'ALTER INDEX uq_schema_migrations_filename IGNORED'];
    }

    #[DataProvider('controlTableDrift')]
    public function testMigrationControlTablesRejectChangedStorageSemantics(string $table, string $alteration): void
    {
        $repository = new SchemaMigrationsRepository($this->tables);
        $repository->ensureTable($this->pdo);
        $this->pdo->exec('ALTER TABLE ' . $this->tables->resolve($table) . ' ' . $alteration);
        $this->expectException(RuntimeException::class);
        $repository->assertSchema($this->pdo);
    }

    #[DataProvider('migrationStatementInterruptions')]
    public function testProductionResumeFromEveryStatement(string $interruptedVersion, int $interruptedStatement): void
    {
        [$directory, $catalog] = $this->temporaryCatalog();
        $migrations = $catalog->all();
        $metadataDirectory = $directory . '-metadata';
        self::assertTrue(mkdir($metadataDirectory, 0700));
        $metadataSource = dirname(__DIR__, 3) . '/source/database';
        try {
            foreach ($migrations as $migration) {
                if (version_compare($migration->version, $interruptedVersion) >= 0) {
                    unlink($migration->physicalPath);
                }
            }
            foreach (['known-schema.php', 'known-schema-steps.php'] as $filename) {
                $snapshots = require $metadataSource . '/' . $filename;
                self::assertIsArray($snapshots);
                foreach (array_keys($snapshots) as $version) {
                    if (version_compare((string) $version, $interruptedVersion) >= 0) {
                        unset($snapshots[$version]);
                    }
                }
                file_put_contents($metadataDirectory . '/' . $filename, "<?php\nreturn " . var_export($snapshots, true) . ";\n");
            }
            MigrationRunnerFactory::create($this->pdo, $this->tables, $directory, knownSchemaPath: $metadataDirectory . '/known-schema.php')->apply();
            $repository = new SchemaMigrationsRepository($this->tables);
            $repository->ensureTable($this->pdo);
            $store = new ProtectedFileStore($directory);
            foreach ($migrations as $migration) {
                $store->write(basename($migration->physicalPath), $migration->sql);
                if ($migration->version !== $interruptedVersion) {
                    continue;
                }
                foreach ((new SqlScriptParser())->parse($this->tables->replacePlaceholder($migration->sql)) as $number => $sql) {
                    if ($number > $interruptedStatement) {
                        break;
                    }
                    $hash = hash('sha256', $sql);
                    $repository->startStep($this->pdo, $migration, $number, $hash);
                    $this->pdo->exec($sql);
                    if ($number < $interruptedStatement) {
                        $repository->completeStep($this->pdo, $migration, $number, $hash);
                    }
                }
            }
            foreach (['known-schema.php', 'known-schema-steps.php'] as $filename) {
                copy($metadataSource . '/' . $filename, $metadataDirectory . '/' . $filename);
            }
            $runner = MigrationRunnerFactory::create($this->pdo, $this->tables, $directory, knownSchemaPath: $metadataDirectory . '/known-schema.php');
            $runner->apply();
            self::assertCount(count($migrations), $runner->plan()->applied);
            self::assertSame([], $runner->plan()->pending);
        } finally {
            $this->removeTemporaryDirectory($directory);
            $this->removeTemporaryDirectory($metadataDirectory);
        }
    }

    public function testPlanDoesNotCreateMigrationMetadata(): void
    {
        $runner = $this->applicationRunner();

        $plan = $runner->plan();

        self::assertSame([], $plan->applied);
        self::assertCount(2, $plan->pending);
        self::assertFalse($this->tableExists('schema_migrations'));
    }

    public function testSchemaPreflightIgnoresTableNamesInsideCommentsAndValues(): void
    {
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader(new ProtectedFileStore($directory)));
        $first = $catalog->all()[0];
        $sql = "-- CREATE TABLE {{table_prefix}}comment_example (id INT);\n"
            . "/* ALTER TABLE {{table_prefix}}block_example ADD COLUMN probe INT; */\n"
            . $first->sql
            . "\nSELECT 'CREATE TABLE {{table_prefix}}string_example (id INT)';\n";
        $migration = new MigrationFile($first->logicalFilename, $first->physicalPath, $sql);
        $preflight = new MariaDbSchemaPreflight(
            new SchemaInspector($this->tables),
            KnownSchemaExpectationProvider::fromFile(dirname(__DIR__, 3) . '/source/database/known-schema.php'),
            new SchemaMigrationsRepository($this->tables),
        );

        $preflight->beforePlan($this->pdo, [$migration], []);

        self::assertFalse($this->tableExists('schema_migrations'));
        self::assertFalse($this->tableExists('users'));
    }

    public function testFactoryDefersCatalogMismatchUntilPlanBeforeDdl(): void
    {
        [$directory, $catalog] = $this->temporaryCatalog();
        foreach ($catalog->all() as $migration) {
            if ($migration->version === '0.2.0') {
                unlink($migration->physicalPath);
            }
        }
        $runner = MigrationRunnerFactory::create(
            $this->pdo,
            $this->tables,
            $directory,
            null,
            dirname(__DIR__, 3) . '/source/database/known-schema.php',
        );
        $rejected = false;
        try {
            $runner->plan();
        } catch (RuntimeException) {
            $rejected = true;
        }
        self::assertTrue($rejected);
        self::assertFalse($this->tableExists('schema_migrations'));
        $this->removeTemporaryDirectory($directory);
    }

    public function testChecksumDriftIsRejectedBeforeAnotherMigrationRuns(): void
    {
        $this->applicationRunner()->apply();
        [$directory, $catalog] = $this->temporaryCatalog(static function (MigrationFile $migration): string {
            return $migration->version === '0.2.0' ? $migration->sql . "\n-- changed after release\n" : $migration->sql;
        });

        $checksumRejected = false;
        try {
            $runner = $this->runnerForCatalog($catalog);
            $runner->plan();
        } catch (RuntimeException) {
            $checksumRejected = true;
        } finally {
            $this->removeTemporaryDirectory($directory);
        }
        self::assertTrue($checksumRejected);
    }

    public function testSchemaPreflightRejectsExistingDriftBeforePendingSql(): void
    {
        $this->applicationRunner()->apply();
        $this->pdo->exec('ALTER TABLE ' . $this->tables->resolve('users') . ' ADD COLUMN drift_probe INT NULL');
        [$directory] = $this->temporaryCatalog();
        $store = new ProtectedFileStore($directory);
        $store->write('0.2.3.sql.php', 'CREATE TABLE {{table_prefix}}drift_probe (id INT NOT NULL PRIMARY KEY);');
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader($store));
        $knownSchema = require dirname(__DIR__, 3) . '/source/database/known-schema.php';
        if (!is_array($knownSchema) || !is_array($knownSchema['0.2.0'] ?? null) || !is_string($knownSchema['0.2.0']['users'] ?? null)) {
            self::fail('The known schema contract is invalid.');
        }
        $usersFingerprint = $knownSchema['0.2.0']['users'];
        $inspector = new SchemaInspector($this->tables);
        $preflight = new class ($inspector, $usersFingerprint) implements SchemaPreflight {
            public function __construct(private readonly SchemaInspector $inspector, private readonly string $usersFingerprint) {}

            public function before(PDO $pdo, MigrationFile $migration, string $renderedSql): void
            {
                if ($migration->version === '0.2.3') {
                    $this->inspector->assertMatches(
                        $pdo,
                        new SchemaTableExpectation('users', [], [], [], [], 'InnoDB', 'utf8mb4_unicode_ci', $this->usersFingerprint),
                    );
                }
            }

            public function after(PDO $pdo, MigrationFile $migration, string $renderedSql): void {}
        };

        $driftRejected = false;
        try {
            $runner = $this->runnerForCatalog($catalog, $preflight);
            $runner->apply();
        } catch (RuntimeException) {
            $driftRejected = true;
        } finally {
            $this->removeTemporaryDirectory($directory);
        }

        self::assertTrue($driftRejected);
        self::assertFalse($this->tableExists('drift_probe'));
        self::assertSame(2, $this->queryCount('schema_migrations'));
    }

    public function testSkippedBuildHasNoSqlAndLaterBuildRunsOnce(): void
    {
        [$directory, $catalog] = $this->temporaryCatalog();
        try {
            $runner = $this->runnerForCatalog($catalog);
            self::assertSame(['0.2.0', '0.2.1'], array_column($runner->apply()->executed, 'version'));
            $store = new ProtectedFileStore($directory);
            $store->write('0.2.3.sql.php', 'CREATE TABLE {{table_prefix}}probe (id INT PRIMARY KEY);');
            self::assertSame(['0.2.3'], array_column($runner->apply()->executed, 'version'));
            self::assertSame([], $runner->apply()->executed);
            self::assertSame([], $runner->plan(false)->pending);
            $this->pdo->exec('DELETE FROM ' . $this->tables->resolve('schema_migrations') . " WHERE version='0.2.0'");
            $this->expectException(RuntimeException::class);
            $runner->plan(false);
        } finally {
            $this->removeTemporaryDirectory($directory);
        }
    }

    public function testOccupiedPrefixIsRejectedBeforeSetupWrites(): void
    {
        $this->pdo->exec('CREATE TABLE ' . $this->tables->resolve('device_tokens') . ' (id INT PRIMARY KEY)');
        try {
            $this->applicationRunner()->apply();
            self::fail('An occupied prefix was accepted');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('without migration history', $error->getMessage());
        }
        self::assertFalse($this->tableExists('schema_migrations'));
        self::assertFalse($this->tableExists('users'));
    }

    private function applicationRunner(): MigrationRunner
    {
        return MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations');
    }

    private function runnerForCatalog(MigrationCatalog $catalog, ?SchemaPreflight $preflight = null): MigrationRunner
    {
        return new MigrationRunner(
            $this->pdo,
            $catalog,
            $this->tables,
            new SchemaMigrationsRepository($this->tables),
            new SqlScriptParser(),
            $preflight ?? new NullSchemaPreflight(),
        );
    }

    /**
     * @param (callable(MigrationFile): string)|null $transform
     * @return array{0: string, 1: MigrationCatalog}
     */
    private function temporaryCatalog(?callable $transform = null): array
    {
        $directory = sys_get_temp_dir() . '/tracking-platform-test-migrations-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0770, true));
        $sourceDirectory = dirname(__DIR__, 3) . '/source/database/migrations';
        $sourceStore = new ProtectedFileStore($sourceDirectory);
        $targetStore = new ProtectedFileStore($directory);
        $sourceCatalog = new MigrationCatalog($sourceDirectory, new ProtectedMigrationSourceReader($sourceStore));
        foreach ($sourceCatalog->all() as $migration) {
            $contents = $transform === null ? $migration->sql : $transform($migration);
            if (!is_string($contents)) {
                throw new RuntimeException('The migration transform must return SQL text.');
            }
            $targetStore->write(basename($migration->physicalPath), $contents);
        }

        return [$directory, new MigrationCatalog($directory, new ProtectedMigrationSourceReader($targetStore))];
    }

    private function removeTemporaryDirectory(string $directory): void
    {
        foreach (glob($directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($directory);
    }

    private function tableExists(string $logicalName): bool
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name');
        $statement->execute(['table_name' => $this->tables->resolve($logicalName)]);
        return (int) $statement->fetchColumn() === 1;
    }

    private function queryCount(string $logicalName): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve($logicalName));
        if ($statement === false) {
            throw new RuntimeException('The count query failed.');
        }

        return (int) $statement->fetchColumn();
    }

    /** @return list<string> */
    private function indexColumns(string $logicalName, string $index): array
    {
        $statement = $this->pdo->prepare('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND INDEX_NAME = :index_name ORDER BY SEQ_IN_INDEX');
        $statement->execute(['table_name' => $this->tables->resolve($logicalName), 'index_name' => $index]);
        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }
}
