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

use JsonException;

final readonly class SchemaTableSnapshot
{
    /**
     * @param array<string, array{type: string, nullable: bool, default: string|null, extra: string, character_set: string|null, collation: string|null}> $columns
     * @param array<string, array{unique: bool, columns: list<string>, prefix_lengths: list<int|null>, directions: list<string|null>, type: string, ignored: bool}> $indexes
     * @param array<string, array{columns: list<string>, referenced_table: string, referenced_columns: list<string>, on_update: string, on_delete: string}> $foreignKeys
     * @param list<string> $checks
     */
    public function __construct(
        public array $columns,
        public array $indexes,
        public array $foreignKeys,
        public array $checks,
        public string $engine,
        public string $collation,
    ) {}

    /**
     * @throws JsonException
     */
    public function fingerprint(): string
    {
        $checks = $this->checks;
        sort($checks);
        $value = [
            'columns' => $this->columns,
            'indexes' => $this->indexes,
            'foreign_keys' => $this->foreignKeys,
            'checks' => $checks,
            'engine' => $this->engine,
            'collation' => $this->collation,
        ];

        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }
}
