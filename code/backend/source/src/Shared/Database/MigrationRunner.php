<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Database;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use Closure;
use InvalidArgumentException;
use PDO;
use RuntimeException;

final class MigrationRunner
{
    /** @param null|Closure(list<MigrationFile>):void $catalogValidator */
    public function __construct(
        private readonly PDO $pdo,
        private readonly MigrationCatalog $catalog,
        private readonly TableNameResolver $tables,
        private readonly SchemaMigrationsRepository $repository,
        private readonly SqlScriptParser $parser,
        private readonly SchemaPreflight $preflight,
        private readonly int $lockTimeoutSeconds = 10,
        private readonly ?Closure $catalogValidator = null,
        private readonly ?SchemaExpectationProvider $statementExpectations = null,
    ) {
        if ($lockTimeoutSeconds < 0) {
            throw new InvalidArgumentException('The migration lock timeout must not be negative.');
        }
    }

    public function plan(bool $includeApplied = true): MigrationPlan
    {
        $migrations = $this->catalog->all();
        if ($this->catalogValidator !== null) {
            ($this->catalogValidator)($migrations);
        }
        $applied = [];
        if ($this->repository->exists($this->pdo)) {
            $this->repository->assertSchema($this->pdo);
            if (!$includeApplied) {
                $prefix = $this->repository->verifiedPrefixLength($this->pdo, $migrations);
                return new MigrationPlan([], array_slice($migrations, $prefix));
            }
            $applied = $this->repository->all($this->pdo);
        } elseif ($this->repository->hasApplicationTables($this->pdo)) {
            throw new RuntimeException('Application tables exist without migration history.');
        }
        $this->validateAppliedMigrations($migrations, $applied);

        $pending = [];
        foreach ($migrations as $migration) {
            if (!isset($applied['v' . $migration->version])) {
                $pending[] = $migration;
            }
        }

        return new MigrationPlan($applied, $pending);
    }

    public function apply(?int $updateId = null): MigrationRunResult
    {
        $lock = new MariaDbAdvisoryLock(
            $this->pdo,
            $this->migrationLockName(),
            $this->lockTimeoutSeconds,
        );
        $startedAt = hrtime(true);
        $executed = [];

        $lock->acquire();
        try {
            $plan = $this->plan();
            $prepared = [];
            foreach ($plan->pending as $migration) {
                $renderedSql = $this->tables->replacePlaceholder($migration->sql);
                $statements = $this->parser->parse($renderedSql);
                foreach ($statements as $statementNumber => $statement) {
                    $this->repository->assertStepHash($this->pdo, $migration, $statementNumber, hash('sha256', $statement));
                }
                $prepared[] = [
                    'migration' => $migration,
                    'rendered_sql' => $renderedSql,
                    'statements' => $statements,
                ];
            }

            if ($this->preflight instanceof MigrationPlanPreflight) {
                $this->preflight->beforePlan($this->pdo, $plan->pending, $plan->applied);
            } else {
                foreach ($prepared as $item) {
                    $this->preflight->before($this->pdo, $item['migration'], $item['rendered_sql']);
                }
            }

            if ($prepared !== []) {
                $this->repository->ensureTable($this->pdo);
            }

            foreach ($prepared as $item) {
                $migration = $item['migration'];
                $renderedSql = $item['rendered_sql'];
                $statementStartedAt = hrtime(true);

                foreach ($item['statements'] as $statementNumber => $statement) {
                    $statementHash = hash('sha256', $statement);
                    $this->repository->assertStepHash($this->pdo, $migration, $statementNumber, $statementHash);
                    $this->repository->startStep($this->pdo, $migration, $statementNumber, $statementHash);
                    $this->executeStatement($statement, $migration, $statementNumber);
                    $this->repository->completeStep($this->pdo, $migration, $statementNumber, $statementHash);
                }

                $executionTimeMilliseconds = (int) round((hrtime(true) - $statementStartedAt) / 1_000_000);
                $this->preflight->after($this->pdo, $migration, $renderedSql);
                $this->repository->insert($this->pdo, $migration, $executionTimeMilliseconds, $updateId);
                $executed[] = [
                    'version' => $migration->version,
                    'filename' => $migration->logicalFilename,
                    'execution_time_ms' => $executionTimeMilliseconds,
                ];
            }
        } finally {
            $lock->release();
        }

        return new MigrationRunResult(
            $executed,
            (int) round((hrtime(true) - $startedAt) / 1_000_000),
        );
    }

    private function executeStatement(string $statement, MigrationFile $migration, int $statementNumber): void
    {
        $trimmed = trim($statement);
        if (preg_match('/\AALTER\s+TABLE\s+(`?[a-z][a-z0-9_]*`?)/i', $trimmed, $tableMatch) === 1) {
            $table = trim($tableMatch[1], '`');
            preg_match_all('/\bADD\s+CONSTRAINT\s+(`?[a-z][a-z0-9_]*`?)/i', $trimmed, $added);
            $constraints = array_map(static fn(string $name): string => trim($name, '`'), $added[1]);
            if ($constraints !== [] && preg_match('/\bDROP\s+(?:CONSTRAINT|CHECK|FOREIGN\s+KEY|INDEX|KEY)\b/i', $trimmed) === 1) {
                // A replacement may deliberately reuse an existing name. Its
                // presence says nothing about whether the new rule ran. On
                // replay, only the registered post-statement schema proves it.
                if ($this->statementExpectations !== null) {
                    $expected = $this->statementExpectations->afterStatement($migration, $statementNumber);
                    $actual = (new SchemaInspector($this->tables))->read($this->pdo, $expected->logicalName);
                    if ($expected->fingerprint !== null && $actual->fingerprint() === $expected->fingerprint) {
                        return;
                    }
                }
                $this->pdo->exec($statement);
                return;
            }
            $existing = array_filter($constraints, fn(string $constraint): bool => $this->constraintExists($table, $constraint));
            if ($constraints !== [] && count($existing) === count($constraints)) {
                preg_match_all('/\bADD\s+COLUMN\s+IF\s+NOT\s+EXISTS\s+(`?[a-z][a-z0-9_]*`?)/i', $trimmed, $addedColumns);
                foreach ($addedColumns[1] as $column) {
                    if (!$this->columnExists($table, trim($column, '`'))) {
                        throw new RuntimeException('A migration statement checkpoint has drifted.');
                    }
                }
                preg_match_all('/\bADD\s+(?:UNIQUE\s+)?(?:KEY|INDEX)\s+IF\s+NOT\s+EXISTS\s+(`?[a-z][a-z0-9_]*`?)/i', $trimmed, $addedIndexes);
                foreach ($addedIndexes[1] as $index) {
                    if (!$this->indexExists($table, trim($index, '`'))) {
                        throw new RuntimeException('A migration statement checkpoint has drifted.');
                    }
                }
                return;
            }
            if ($existing !== []) {
                throw new RuntimeException('A migration statement checkpoint has drifted.');
            }
            if (preg_match('/\AALTER\s+TABLE\s+`?[a-z][a-z0-9_]*`?\s+DROP\s+CONSTRAINT\s+(`?[a-z][a-z0-9_]*`?)\s*\z/i', $trimmed, $drop) === 1 && !$this->constraintExists($table, trim($drop[1], '`'))) {
                return;
            }
        }
        $this->pdo->exec($statement);
    }

    private function constraintExists(string $table, string $constraint): bool
    {
        $check = $this->pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS '
            . 'WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND CONSTRAINT_NAME = :constraint_name',
        );
        $check->execute(['table_name' => $table, 'constraint_name' => $constraint]);
        return (int) $check->fetchColumn() === 1;
    }

    private function columnExists(string $table, string $column): bool
    {
        $check = $this->pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name',
        );
        $check->execute(['table_name' => $table, 'column_name' => $column]);
        return (int) $check->fetchColumn() === 1;
    }

    private function indexExists(string $table, string $index): bool
    {
        $check = $this->pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND INDEX_NAME = :index_name',
        );
        $check->execute(['table_name' => $table, 'index_name' => $index]);
        return (int) $check->fetchColumn() > 0;
    }

    private function migrationLockName(): string
    {
        $statement = $this->pdo->query('SELECT DATABASE()');
        $database = $statement === false ? null : $statement->fetchColumn();
        if (!is_string($database) || $database === '') {
            throw new RuntimeException('The database migration lock namespace could not be determined.');
        }
        return 'tracking_platform_migrations_' . substr(hash('sha256', $database . "\0" . $this->tables->prefix()), 0, 32);
    }

    /**
     * @param list<MigrationFile> $migrations
     * @param array<string, array{version: string, filename: string, checksum_sha256: string, applied_at: string, execution_time_ms: int}> $applied
     */
    private function validateAppliedMigrations(array $migrations, array $applied): void
    {
        $available = [];
        foreach ($migrations as $migration) {
            $available['v' . $migration->version] = $migration;
        }

        $highestAppliedVersion = null;
        foreach ($applied as $record) {
            $version = $record['version'];
            $migration = $available['v' . $version] ?? null;
            if ($migration === null) {
                throw new RuntimeException('An applied migration is missing from the released catalog.');
            }

            if ($record['filename'] !== $migration->logicalFilename || $record['checksum_sha256'] !== $migration->checksumSha256) {
                throw new RuntimeException('An applied migration has a changed filename or checksum.');
            }

            if ($highestAppliedVersion === null || MigrationFile::compareVersions($version, $highestAppliedVersion) > 0) {
                $highestAppliedVersion = $version;
            }
        }

        if ($highestAppliedVersion === null) {
            return;
        }

        foreach ($migrations as $migration) {
            if (MigrationFile::compareVersions($migration->version, $highestAppliedVersion) < 0 && !isset($applied['v' . $migration->version])) {
                throw new RuntimeException('A migration before an applied migration is missing from the database history.');
            }
        }
    }
}
