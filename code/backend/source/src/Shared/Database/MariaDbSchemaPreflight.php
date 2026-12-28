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

use PDO;

final class MariaDbSchemaPreflight implements SchemaPreflight, MigrationPlanPreflight
{
    private ?bool $allowMissingTables = null;
    private bool $planChecked = false;

    public function __construct(
        private readonly SchemaInspector $inspector,
        private readonly SchemaExpectationProvider $expectations,
        private readonly ?SchemaMigrationsRepository $progress = null,
    ) {}

    public function before(PDO $pdo, MigrationFile $migration, string $renderedSql): void
    {
        if ($this->planChecked) {
            return;
        }
        $this->allowMissingTables ??= !$this->inspector->tableExists($pdo, 'schema_migrations');
        foreach ($this->expectations->before($migration) as $expectation) {
            if ($this->inspector->tableExists($pdo, $expectation->logicalName)) {
                $this->inspector->assertMatches($pdo, $expectation);
            } elseif (!$this->allowMissingTables) {
                throw new \RuntimeException('A schema table required by the migration history is missing.');
            }
        }
    }

    /**
     * @param list<MigrationFile> $pending
     * @param array<string, array{version: string, filename: string, checksum_sha256: string, applied_at: string, execution_time_ms: int}> $applied
     */
    public function beforePlan(PDO $pdo, array $pending, array $applied): void
    {
        if ($pending === []) {
            return;
        }
        $this->allowMissingTables = !$this->inspector->tableExists($pdo, 'schema_migrations');
        $recoveryStates = [];
        foreach ($pending as $migration) {
            foreach ($this->progress?->recordedStatementNumbers($pdo, $migration->version) ?? [] as $number) {
                $expectation = $this->expectations->afterStatement($migration, $number);
                $recoveryStates[$migration->version][$expectation->logicalName][] = $expectation;
            }
        }
        foreach ($this->expectations->before($pending[0]) as $expectation) {
            if ($this->inspector->tableExists($pdo, $expectation->logicalName)) {
                $matchesKnownState = false;
                foreach ([$expectation, ...($recoveryStates[$pending[0]->version][$expectation->logicalName] ?? [])] as $allowed) {
                    if ($this->matches($pdo, $allowed)) {
                        $matchesKnownState = true;
                        break;
                    }
                }
                if (!$matchesKnownState) {
                    throw new \RuntimeException('A table differs from both the applied schema and recorded migration steps.');
                }
            } elseif (!$this->allowMissingTables) {
                throw new \RuntimeException('A schema table required by the migration history is missing.');
            }
        }

        $schemaStates = [];
        $baseExpectations = [];
        foreach ($this->expectations->before($pending[0]) as $expectation) {
            $baseExpectations[$expectation->logicalName] = $expectation;
        }
        $schemaStates[] = $baseExpectations;
        $createdByPending = [];
        foreach ($pending as $migration) {
            $finalExpectations = [];
            foreach ($this->expectations->after($migration) as $expectation) {
                $finalExpectations[$expectation->logicalName] = $expectation;
            }
            $hasProgress = $this->progress?->hasMigrationSteps($pdo, $migration->version) ?? false;
            foreach ($this->touchedTables($migration->sql) as $operation) {
                $logicalName = $operation['table'];
                $final = $finalExpectations[$logicalName] ?? null;
                if ($final === null) {
                    throw new \RuntimeException('The migration has no known schema expectation for a touched table.');
                }
                $exists = $this->inspector->tableExists($pdo, $logicalName);
                if ($operation['kind'] === 'create') {
                    $createdByPending[] = $logicalName;
                    if (!$exists) {
                        continue;
                    }
                    $matchesKnownState = false;
                    foreach ([$final, ...($recoveryStates[$migration->version][$logicalName] ?? [])] as $allowed) {
                        if ($this->matches($pdo, $allowed)) {
                            $matchesKnownState = true;
                            break;
                        }
                    }
                    if (!$matchesKnownState) {
                        throw new \RuntimeException('A pre-existing migration table has incompatible schema.');
                    }
                    continue;
                }
                if (!$exists) {
                    if (in_array($logicalName, $createdByPending, true)) {
                        continue;
                    }
                    throw new \RuntimeException('A migration ALTER target table is missing.');
                }
                if ($this->matches($pdo, $final)) {
                    continue;
                }
                $matchesKnownState = false;
                foreach ($schemaStates as $state) {
                    $known = $state[$logicalName] ?? null;
                    if ($known !== null && $this->matches($pdo, $known)) {
                        $matchesKnownState = true;
                        break;
                    }
                }
                if (!$matchesKnownState) {
                    foreach ($recoveryStates[$migration->version][$logicalName] ?? [] as $allowed) {
                        if ($this->matches($pdo, $allowed)) {
                            $matchesKnownState = true;
                            break;
                        }
                    }
                }
                if ($matchesKnownState) {
                    continue;
                }
                if ($hasProgress) {
                    throw new \RuntimeException('A partially applied migration has incompatible schema.');
                }
                throw new \RuntimeException('A pre-existing ALTER target table has incompatible schema.');
            }
            $schemaStates[] = $finalExpectations;
            foreach ($recoveryStates[$migration->version] ?? [] as $logicalName => $recordedStates) {
                foreach ($recordedStates as $recordedState) {
                    $schemaStates[] = [$logicalName => $recordedState];
                }
            }
        }
        $this->planChecked = true;
    }

    public function after(PDO $pdo, MigrationFile $migration, string $renderedSql): void
    {
        foreach ($this->expectations->after($migration) as $expectation) {
            $this->inspector->assertMatches($pdo, $expectation);
        }
    }

    /** @return list<array{kind: string, table: string}> */
    private function touchedTables(string $sql): array
    {
        $tables = [];
        foreach ((new SqlScriptParser())->parse($sql) as $statement) {
            if (preg_match('/\A(CREATE|ALTER)\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(?:\{\{table_prefix\}\})?([a-z][a-z0-9_]*)`?/i', $statement, $match) === 1) {
                $tables[] = ['kind' => strtolower($match[1]) === 'create' ? 'create' : 'alter', 'table' => $match[2]];
            }
        }
        return $tables;
    }

    private function matches(PDO $pdo, SchemaTableExpectation $expectation): bool
    {
        try {
            $this->inspector->assertMatches($pdo, $expectation);
            return true;
        } catch (\RuntimeException $exception) {
            if ($exception instanceof \PDOException) {
                throw $exception;
            }
            return false;
        }
    }
}
