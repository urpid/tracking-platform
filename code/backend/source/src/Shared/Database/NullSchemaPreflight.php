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

final class NullSchemaPreflight implements SchemaPreflight
{
    public function before(PDO $pdo, MigrationFile $migration, string $renderedSql): void {}

    public function after(PDO $pdo, MigrationFile $migration, string $renderedSql): void {}
}
