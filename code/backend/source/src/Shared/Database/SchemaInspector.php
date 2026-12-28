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
use RuntimeException;

final class SchemaInspector
{
    public function __construct(private readonly TableNameResolver $tables) {}

    public function tableExists(PDO $pdo, string $logicalName): bool
    {
        $statement = $pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name',
        );
        $statement->execute(['table_name' => $this->tables->resolve($logicalName)]);

        return (int) $statement->fetchColumn() === 1;
    }

    public function read(PDO $pdo, string $logicalName): SchemaTableSnapshot
    {
        $table = $this->tables->resolve($logicalName);
        $properties = $this->readTableProperties($pdo, $table);

        return new SchemaTableSnapshot(
            $this->readColumns($pdo, $table),
            $this->readIndexes($pdo, $table),
            $this->readForeignKeys($pdo, $table),
            $this->readChecks($pdo, $table),
            $properties['engine'],
            $properties['collation'],
        );
    }

    public function assertMatches(PDO $pdo, SchemaTableExpectation $expectation): void
    {
        $actual = $this->read($pdo, $expectation->logicalName);
        if ($expectation->fingerprint !== null) {
            if ($actual->fingerprint() !== $expectation->fingerprint) {
                throw new RuntimeException('The table fingerprint does not match the schema contract.');
            }

            return;
        }

        $indexes = $expectation->indexes;
        foreach ($indexes as $name => $index) {
            $indexes[$name]['prefix_lengths'] = $index['prefix_lengths'] ?? array_fill(0, count($index['columns']), null);
            $indexes[$name]['directions'] = $index['directions'] ?? array_fill(0, count($index['columns']), 'A');
            $indexes[$name]['type'] = $index['type'] ?? 'BTREE';
            $indexes[$name]['ignored'] = $index['ignored'] ?? false;
        }
        $expected = new SchemaTableSnapshot(
            $this->normalizeColumns($expectation->columns),
            $indexes,
            $expectation->foreignKeys,
            $this->normalizeChecks($expectation->checks),
            $expectation->engine,
            $expectation->collation,
        );
        if ($actual != $expected) {
            throw new RuntimeException('The table does not match the schema contract.');
        }
    }

    /** @return array{engine: string, collation: string} */
    private function readTableProperties(PDO $pdo, string $table): array
    {
        $statement = $pdo->prepare(
            'SELECT ENGINE, TABLE_COLLATION FROM INFORMATION_SCHEMA.TABLES '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name',
        );
        $statement->execute(['table_name' => $table]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('The requested schema table does not exist.');
        }

        return [
            'engine' => $this->rowString($row, 'ENGINE'),
            'collation' => $this->rowString($row, 'TABLE_COLLATION'),
        ];
    }

    /** @return array<string, array{type: string, nullable: bool, default: string|null, extra: string, character_set: string|null, collation: string|null}> */
    private function readColumns(PDO $pdo, string $table): array
    {
        $statement = $pdo->prepare(
            'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME '
            . 'FROM INFORMATION_SCHEMA.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name '
            . 'ORDER BY ORDINAL_POSITION',
        );
        $statement->execute(['table_name' => $table]);

        $columns = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row)) {
                throw new RuntimeException('The information schema returned an invalid column row.');
            }

            $name = $this->rowString($row, 'COLUMN_NAME');
            $columns[$name] = [
                'type' => $this->normalizeType($this->rowString($row, 'COLUMN_TYPE')),
                'nullable' => $this->rowString($row, 'IS_NULLABLE') === 'YES',
                'default' => $row['COLUMN_DEFAULT'] === null ? null : $this->rowString($row, 'COLUMN_DEFAULT'),
                'extra' => strtolower($this->rowString($row, 'EXTRA')),
                'character_set' => $row['CHARACTER_SET_NAME'] === null ? null : $this->rowString($row, 'CHARACTER_SET_NAME'),
                'collation' => $row['COLLATION_NAME'] === null ? null : $this->rowString($row, 'COLLATION_NAME'),
            ];
        }

        return $columns;
    }

    /** @return array<string, array{unique: bool, columns: list<string>, prefix_lengths: list<int|null>, directions: list<string|null>, type: string, ignored: bool}> */
    private function readIndexes(PDO $pdo, string $table): array
    {
        $statement = $pdo->prepare(
            'SELECT * '
            . 'FROM INFORMATION_SCHEMA.STATISTICS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name '
            . 'ORDER BY INDEX_NAME, SEQ_IN_INDEX',
        );
        $statement->execute(['table_name' => $table]);

        $indexes = [];
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row)) {
                throw new RuntimeException('The information schema returned an invalid index row.');
            }

            $name = $this->rowString($row, 'INDEX_NAME');
            if (str_starts_with($name, $this->tables->prefix() . 'fk_')) {
                $name = substr($name, strlen($this->tables->prefix()));
            }
            $indexes[$name] ??= [
                'unique' => $this->rowString($row, 'NON_UNIQUE') === '0',
                'columns' => [],
                'prefix_lengths' => [],
                'directions' => [],
                'type' => $this->rowString($row, 'INDEX_TYPE'),
                'ignored' => ($row['IGNORED'] ?? 'NO') === 'YES',
            ];
            $indexes[$name]['columns'][] = $this->rowString($row, 'COLUMN_NAME');
            $indexes[$name]['prefix_lengths'][] = $row['SUB_PART'] === null ? null : (int) $this->rowString($row, 'SUB_PART');
            $indexes[$name]['directions'][] = $row['COLLATION'] === null ? null : $this->rowString($row, 'COLLATION');
        }

        ksort($indexes);
        return $indexes;
    }

    /** @return array<string, array{columns: list<string>, referenced_table: string, referenced_columns: list<string>, on_update: string, on_delete: string}> */
    private function readForeignKeys(PDO $pdo, string $table): array
    {
        $statement = $pdo->prepare(
            'SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, '
            . 'k.REFERENCED_COLUMN_NAME, k.ORDINAL_POSITION, r.UPDATE_RULE, r.DELETE_RULE '
            . 'FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k '
            . 'INNER JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS r '
            . 'ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME '
            . 'AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME '
            . 'WHERE k.CONSTRAINT_SCHEMA = DATABASE() AND k.TABLE_NAME = :table_name '
            . 'AND k.REFERENCED_TABLE_NAME IS NOT NULL '
            . 'ORDER BY k.CONSTRAINT_NAME, k.ORDINAL_POSITION',
        );
        $statement->execute(['table_name' => $table]);

        $keys = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                throw new RuntimeException('The information schema returned an invalid foreign key row.');
            }

            $name = $this->rowString($row, 'CONSTRAINT_NAME');
            if (!str_starts_with($name, $this->tables->prefix())) {
                throw new RuntimeException('A foreign key constraint name is outside the configured prefix.');
            }
            $name = substr($name, strlen($this->tables->prefix()));
            $keys[$name] ??= [
                'columns' => [],
                'referenced_table' => $this->logicalTable($this->rowString($row, 'REFERENCED_TABLE_NAME')),
                'referenced_columns' => [],
                'on_update' => $this->rowString($row, 'UPDATE_RULE'),
                'on_delete' => $this->rowString($row, 'DELETE_RULE'),
            ];
            $keys[$name]['columns'][] = $this->rowString($row, 'COLUMN_NAME');
            $keys[$name]['referenced_columns'][] = $this->rowString($row, 'REFERENCED_COLUMN_NAME');
        }

        ksort($keys);
        return $keys;
    }

    /** @return list<string> */
    private function readChecks(PDO $pdo, string $table): array
    {
        $statement = $pdo->prepare(
            'SELECT c.CHECK_CLAUSE FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS c '
            . 'INNER JOIN INFORMATION_SCHEMA.TABLE_CONSTRAINTS t '
            . 'ON t.CONSTRAINT_SCHEMA = c.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME = c.CONSTRAINT_NAME '
            . 'AND t.TABLE_NAME = c.TABLE_NAME '
            . 'WHERE c.CONSTRAINT_SCHEMA = DATABASE() AND c.TABLE_NAME = :table_name '
            . "AND t.CONSTRAINT_TYPE = 'CHECK' ORDER BY c.CONSTRAINT_NAME",
        );
        $statement->execute(['table_name' => $table]);

        $checks = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                throw new RuntimeException('The information schema returned an invalid check row.');
            }
            $checks[] = $this->normalizeCheck($this->rowString($row, 'CHECK_CLAUSE'));
        }
        sort($checks);

        return $checks;
    }

    /**
     * @param array<string, array{type: string, nullable: bool, default: string|null, extra: string, character_set?: string|null, collation?: string|null}> $columns
     * @return array<string, array{type: string, nullable: bool, default: string|null, extra: string, character_set: string|null, collation: string|null}>
     */
    private function normalizeColumns(array $columns): array
    {
        foreach ($columns as $name => $column) {
            $columns[$name]['type'] = $this->normalizeType($column['type']);
            $columns[$name]['extra'] = strtolower($column['extra']);
            $columns[$name]['character_set'] = $column['character_set'] ?? null;
            $columns[$name]['collation'] = $column['collation'] ?? null;
        }

        return $columns;
    }

    /**
     * @param list<string> $checks
     * @return list<string>
     */
    private function normalizeChecks(array $checks): array
    {
        return array_values(array_map(fn(string $check): string => $this->normalizeCheck($check), $checks));
    }

    private function logicalTable(string $physicalTable): string
    {
        $prefix = $this->tables->prefix();
        if (!str_starts_with($physicalTable, $prefix)) {
            throw new RuntimeException('A foreign key references a table outside the configured prefix.');
        }

        return substr($physicalTable, strlen($prefix));
    }

    /** @param array<mixed, mixed> $row */
    private function rowString(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new RuntimeException('The information schema contains an invalid value.');
        }

        return (string) $value;
    }

    private function normalizeType(string $type): string
    {
        $normalized = strtolower(trim($type));
        $normalized = (string) preg_replace('/\b(bigint|int|mediumint|smallint|tinyint)\(\d+\)/', '$1', $normalized);
        return preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
    }

    private function normalizeCheck(string $check): string
    {
        $normalized = strtolower(trim($check));
        return preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
    }
}
