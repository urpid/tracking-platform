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

final class SchemaMigrationsRepository
{
    public function __construct(private readonly TableNameResolver $tables) {}

    public function ensureTable(PDO $pdo): void
    {
        $table = $this->tables->resolve('schema_migrations');
        if (!$this->exists($pdo)) {
            $pdo->exec(
                "CREATE TABLE {$table} ("
                . 'history_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,'
                . 'version VARCHAR(255) NULL, filename VARCHAR(255) NULL, checksum_sha256 CHAR(64) NOT NULL,'
                . 'applied_at DATETIME(3) NOT NULL, execution_time_ms INT UNSIGNED NULL, update_id BIGINT UNSIGNED NULL,'
                . 'attempt_key CHAR(32) NULL, from_version MEDIUMTEXT NULL, to_version MEDIUMTEXT NULL,'
                . 'commit_sha CHAR(40) NULL, code_files INT UNSIGNED NULL, sql_files INT UNSIGNED NULL,'
                . 'code_added INT UNSIGNED NULL, code_deleted INT UNSIGNED NULL, code_changed INT UNSIGNED NULL,'
                . 'update_status VARCHAR(12) NULL, finished_at DATETIME(3) NULL, error_phase VARCHAR(16) NULL, error_code VARCHAR(128) NULL,'
                . 'UNIQUE KEY uq_schema_migrations_filename (filename), UNIQUE KEY uq_migration_version (version),'
                . 'UNIQUE KEY uq_update_attempt (attempt_key), KEY ix_update_parent (update_id)'
                . ') ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
            );
        }

        $this->assertSchema($pdo);
        $this->ensureStepsTable($pdo);
        $this->assertStepsSchema($pdo);
    }

    public function exists(PDO $pdo): bool
    {
        $statement = $pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name',
        );
        $statement->execute(['table_name' => $this->tables->resolve('schema_migrations')]);

        return (int) $statement->fetchColumn() === 1;
    }

    public function hasApplicationTables(PDO $pdo): bool
    {
        $statement = $pdo->query(
            'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()',
        );
        if ($statement === false) {
            throw new \RuntimeException('The application table list could not be read.');
        }

        $metadataTables = [$this->tables->resolve('schema_migrations'), $this->tables->resolve('schema_migration_steps')];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $tableName) {
            if (is_string($tableName) && !in_array($tableName, $metadataTables, true) && str_starts_with($tableName, $this->tables->prefix())) {
                return true;
            }
        }

        return false;
    }

    public function assertSchema(PDO $pdo): void
    {
        if (!$this->exists($pdo)) {
            throw new \RuntimeException('The migration metadata table does not exist.');
        }

        $this->assertMetadataTable($pdo);
        if ($this->stepsExists($pdo)) {
            $this->assertStepsSchema($pdo);
        }
    }

    /**
     * @return array<string, array{version: string, filename: string, checksum_sha256: string, applied_at: string, execution_time_ms: int}>
     */
    public function all(PDO $pdo): array
    {
        if (!$this->exists($pdo)) {
            throw new \RuntimeException('The migration metadata table does not exist.');
        }

        $table = $this->tables->resolve('schema_migrations');
        $statement = $pdo->query(
            "SELECT version, filename, checksum_sha256, applied_at, execution_time_ms FROM {$table} WHERE version IS NOT NULL ORDER BY history_id ASC",
        );

        if ($statement === false) {
            throw new \RuntimeException('The migration history could not be read.');
        }

        $rows = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row)) {
                throw new \RuntimeException('The migration history contains an invalid row.');
            }

            $version = $this->scalarString($row, 'version');
            $rows['v' . $version] = [
                'version' => $version,
                'filename' => $this->scalarString($row, 'filename'),
                'checksum_sha256' => $this->scalarString($row, 'checksum_sha256'),
                'applied_at' => $this->scalarString($row, 'applied_at'),
                'execution_time_ms' => (int) $this->scalarString($row, 'execution_time_ms'),
            ];
        }

        return $rows;
    }

    /** Compare the shipped catalog to the applied prefix without loading history rows for the browser.
     * @param list<MigrationFile> $catalog
     */
    public function verifiedPrefixLength(PDO $pdo, array $catalog): int
    {
        $parameters = [];
        foreach ($catalog as $migration) {
            array_push($parameters, $migration->version, $migration->logicalFilename, $migration->checksumSha256);
        }
        $tuples = implode(',', array_fill(0, count($catalog), '(?,?,?)'));
        $matches = $catalog === [] ? 'FALSE' : "(BINARY version, BINARY filename, BINARY checksum_sha256) IN ({$tuples})";
        $table = $this->tables->resolve('schema_migrations');
        $ranks = implode(',', array_fill(0, count($catalog), '?'));
        $rank = $catalog === [] ? '0' : "FIELD(BINARY version,{$ranks})";
        $query = $pdo->prepare("SELECT COUNT(*) AS applied, MAX({$rank}) AS last_index,
            COUNT(CASE WHEN {$matches} AND execution_time_ms IS NOT NULL THEN 1 END) AS matched
            FROM {$table} WHERE version IS NOT NULL");
        $query->execute([...array_map(static fn(MigrationFile $item): string => $item->version, $catalog), ...$parameters]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_numeric($row['applied']) || $row['applied'] != $row['matched']
            || !is_numeric($row['last_index'] ?? 0) || (int) ($row['last_index'] ?? 0) !== (int) $row['applied']) {
            throw new \RuntimeException('Applied migrations do not match the released catalog prefix.');
        }
        return (int) $row['applied'];
    }

    public function insert(PDO $pdo, MigrationFile $migration, int $executionTimeMilliseconds, ?int $updateId = null): void
    {
        $table = $this->tables->resolve('schema_migrations');
        $values = ':version, :filename, :checksum_sha256, UTC_TIMESTAMP(3), :execution_time_ms';
        $statement = $pdo->prepare("INSERT INTO {$table} (version, filename, checksum_sha256, applied_at, execution_time_ms"
            . ($updateId === null ? ") VALUES ({$values})"
                : ", update_id) SELECT {$values}, history_id FROM {$table} WHERE history_id = :update_id AND update_status = 'running' AND version IS NULL"));
        $statement->execute([
            'version' => $migration->version,
            'filename' => $migration->logicalFilename,
            'checksum_sha256' => $migration->checksumSha256,
            'execution_time_ms' => $executionTimeMilliseconds,
            ...($updateId === null ? [] : ['update_id' => $updateId]),
        ]);
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('The migration history could not record the applied migration.');
        }
    }

    public function hasMigrationSteps(PDO $pdo, string $version): bool
    {
        if (!$this->stepsExists($pdo)) {
            return false;
        }
        $statement = $pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('schema_migration_steps') . ' WHERE migration_version = :version');
        $statement->execute(['version' => $version]);
        return (int) $statement->fetchColumn() > 0;
    }

    /** @return list<int> */
    public function recordedStatementNumbers(PDO $pdo, string $version): array
    {
        if (!$this->stepsExists($pdo)) {
            return [];
        }
        $statement = $pdo->prepare('SELECT statement_number FROM ' . $this->tables->resolve('schema_migration_steps') . ' WHERE migration_version = :version ORDER BY statement_number');
        $statement->execute(['version' => $version]);
        $numbers = [];
        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $number) {
            if (!is_int($number) && (!is_string($number) || preg_match('/\A[0-9]+\z/D', $number) !== 1)) {
                throw new \RuntimeException('The migration statement number is invalid.');
            }
            $numbers[] = (int) $number;
        }
        return $numbers;
    }

    public function assertStepHash(PDO $pdo, MigrationFile $migration, int $statementNumber, string $statementHash): void
    {
        if (!$this->stepsExists($pdo)) {
            return;
        }
        $statement = $pdo->prepare('SELECT migration_checksum_sha256, statement_hash, status FROM ' . $this->tables->resolve('schema_migration_steps') . ' WHERE migration_version = :version AND statement_number = :statement');
        $statement->execute(['version' => $migration->version, 'statement' => $statementNumber]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return;
        }
        if (!is_array($row) || ($row['migration_checksum_sha256'] ?? null) !== $migration->checksumSha256 || ($row['statement_hash'] ?? null) !== $statementHash || !in_array($row['status'] ?? null, ['started', 'done'], true)) {
            throw new \RuntimeException('A migration statement checkpoint has drifted.');
        }
    }

    public function startStep(PDO $pdo, MigrationFile $migration, int $statementNumber, string $statementHash): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('schema_migration_steps') . ' (migration_version, migration_checksum_sha256, statement_number, statement_hash, status, updated_at)'
            . ' VALUES (:version, :migration_hash, :statement, :hash, :status, UTC_TIMESTAMP(3))'
            . ' ON DUPLICATE KEY UPDATE migration_checksum_sha256 = VALUES(migration_checksum_sha256), statement_hash = VALUES(statement_hash), status = VALUES(status), updated_at = VALUES(updated_at)',
        );
        $statement->execute(['version' => $migration->version, 'migration_hash' => $migration->checksumSha256, 'statement' => $statementNumber, 'hash' => $statementHash, 'status' => 'started']);
    }

    public function completeStep(PDO $pdo, MigrationFile $migration, int $statementNumber, string $statementHash): void
    {
        $statement = $pdo->prepare(
            'UPDATE ' . $this->tables->resolve('schema_migration_steps') . ' SET migration_checksum_sha256 = :migration_hash, statement_hash = :hash, status = :status, updated_at = UTC_TIMESTAMP(3)'
            . ' WHERE migration_version = :version AND statement_number = :statement',
        );
        $statement->execute(['version' => $migration->version, 'migration_hash' => $migration->checksumSha256, 'statement' => $statementNumber, 'hash' => $statementHash, 'status' => 'done']);
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('A migration statement checkpoint could not be completed.');
        }
    }

    /**
     * @param array<mixed, mixed> $row
     */
    private function scalarString(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new \RuntimeException('The migration history contains an invalid value.');
        }

        return (string) $value;
    }

    private function assertMetadataTable(PDO $pdo): void
    {
        $required = ['nullable' => false, 'default' => null, 'extra' => ''];
        $text = $required + ['character_set' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'];
        $nullable = ['nullable' => true, 'default' => 'NULL', 'extra' => ''];
        $nullableText = $nullable + ['character_set' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'];
        $columns = [
            'history_id' => ['type' => 'bigint unsigned', 'extra' => 'auto_increment'] + $required,
            'version' => ['type' => 'varchar(255)'] + $nullableText,
            'filename' => ['type' => 'varchar(255)'] + $nullableText,
            'checksum_sha256' => ['type' => 'char(64)'] + $text,
            'applied_at' => ['type' => 'datetime(3)'] + $required,
            'update_id' => ['type' => 'bigint unsigned'] + $nullable,
            'finished_at' => ['type' => 'datetime(3)'] + $nullable,
        ];
        foreach (['execution_time_ms', 'code_files', 'sql_files', 'code_added', 'code_deleted', 'code_changed'] as $column) {
            $columns[$column] = ['type' => 'int unsigned'] + $nullable;
        }
        foreach (['attempt_key' => 'char(32)', 'from_version' => 'mediumtext', 'to_version' => 'mediumtext',
            'commit_sha' => 'char(40)', 'update_status' => 'varchar(12)', 'error_phase' => 'varchar(16)',
            'error_code' => 'varchar(128)'] as $column => $type) {
            $columns[$column] = ['type' => $type] + $nullableText;
        }
        $indexes = [
            'PRIMARY' => ['unique' => true, 'columns' => ['history_id']],
            'uq_schema_migrations_filename' => ['unique' => true, 'columns' => ['filename']],
            'uq_migration_version' => ['unique' => true, 'columns' => ['version']],
            'uq_update_attempt' => ['unique' => true, 'columns' => ['attempt_key']],
            'ix_update_parent' => ['unique' => false, 'columns' => ['update_id']],
        ];
        (new SchemaInspector($this->tables))->assertMatches($pdo, new SchemaTableExpectation(
            'schema_migrations',
            $columns,
            $indexes,
            [],
            [],
        ));
    }

    private function ensureStepsTable(PDO $pdo): void
    {
        $table = $this->tables->resolve('schema_migration_steps');
        if ($this->stepsExists($pdo)) {
            return;
        }
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS {$table} ("
            . 'migration_version VARCHAR(255) NOT NULL,'
            . 'migration_checksum_sha256 CHAR(64) NOT NULL,'
            . 'statement_number SMALLINT UNSIGNED NOT NULL,'
            . 'statement_hash CHAR(64) NOT NULL,'
            . 'status VARCHAR(16) NOT NULL,'
            . 'updated_at DATETIME(3) NOT NULL,'
            . 'PRIMARY KEY (migration_version, statement_number),'
            . "CONSTRAINT chk_schema_migration_steps_status CHECK (status IN ('started', 'done'))"
            . ') ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
        );
    }

    private function stepsExists(PDO $pdo): bool
    {
        $statement = $pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name',
        );
        $statement->execute(['table_name' => $this->tables->resolve('schema_migration_steps')]);
        return (int) $statement->fetchColumn() === 1;
    }

    private function assertStepsSchema(PDO $pdo): void
    {
        $required = ['nullable' => false, 'default' => null, 'extra' => ''];
        $text = $required + ['character_set' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'];
        (new SchemaInspector($this->tables))->assertMatches($pdo, new SchemaTableExpectation(
            'schema_migration_steps',
            [
                'migration_version' => ['type' => 'varchar(255)'] + $text,
                'migration_checksum_sha256' => ['type' => 'char(64)'] + $text,
                'statement_number' => ['type' => 'smallint unsigned'] + $required,
                'statement_hash' => ['type' => 'char(64)'] + $text,
                'status' => ['type' => 'varchar(16)'] + $text,
                'updated_at' => ['type' => 'datetime(3)'] + $required,
            ],
            ['PRIMARY' => ['unique' => true, 'columns' => ['migration_version', 'statement_number']]],
            [],
            ["`status` in ('started','done')"],
        ));
    }
}
