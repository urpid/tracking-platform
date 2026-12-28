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

interface SchemaExpectationProvider
{
    /**
     * @return list<SchemaTableExpectation>
     */
    public function before(MigrationFile $migration): array;

    /**
     * @return list<SchemaTableExpectation>
     */
    public function after(MigrationFile $migration): array;

    public function afterStatement(MigrationFile $migration, int $statementNumber): SchemaTableExpectation;
}
