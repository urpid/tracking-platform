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
use TrackingPlatform\Shared\Storage\ProtectedFileStore;

final class MigrationRunnerFactory
{
    public static function create(
        PDO $pdo,
        TableNameResolver $tables,
        string $migrationDirectory,
        ?SchemaPreflight $preflight = null,
        ?string $knownSchemaPath = null,
    ): MigrationRunner {
        $store = new ProtectedFileStore($migrationDirectory);
        $repository = new SchemaMigrationsRepository($tables);
        $catalog = new MigrationCatalog($migrationDirectory, new ProtectedMigrationSourceReader($store));
        $known = new DeferredKnownSchemaExpectationProvider($knownSchemaPath ?? dirname($migrationDirectory) . '/known-schema.php');
        $preflight ??= new MariaDbSchemaPreflight(
            new SchemaInspector($tables),
            $known,
            $repository,
        );

        return new MigrationRunner(
            $pdo,
            $catalog,
            $tables,
            $repository,
            new SqlScriptParser(),
            $preflight,
            10,
            $known->assertCatalogVersions(...),
            $known,
        );
    }
}
