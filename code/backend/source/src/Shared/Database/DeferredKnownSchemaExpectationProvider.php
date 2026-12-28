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

final class DeferredKnownSchemaExpectationProvider implements SchemaExpectationProvider
{
    private ?KnownSchemaExpectationProvider $provider = null;

    public function __construct(private readonly string $path) {}

    /** @return list<SchemaTableExpectation> */
    public function before(MigrationFile $migration): array
    {
        return $this->provider()->before($migration);
    }

    /** @return list<SchemaTableExpectation> */
    public function after(MigrationFile $migration): array
    {
        return $this->provider()->after($migration);
    }

    public function afterStatement(MigrationFile $migration, int $statementNumber): SchemaTableExpectation
    {
        return $this->provider()->afterStatement($migration, $statementNumber);
    }

    /** @param list<MigrationFile> $migrations */
    public function assertCatalogVersions(array $migrations): void
    {
        $this->provider()->assertCatalogVersions($migrations);
    }

    private function provider(): KnownSchemaExpectationProvider
    {
        return $this->provider ??= KnownSchemaExpectationProvider::fromFile($this->path);
    }
}
