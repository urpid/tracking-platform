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

use RuntimeException;

final class KnownSchemaExpectationProvider implements SchemaExpectationProvider
{
    /**
     * @param array<array-key, array<string, string>> $snapshots
     * @param array<array-key, array{checksum_sha256:string,statements:array<int,array{table:string,fingerprint:string}>}> $statementSnapshots
     */
    public function __construct(private readonly array $snapshots, private readonly array $statementSnapshots = []) {}

    public static function fromFile(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('The known schema contract is missing or unreadable.');
        }

        $snapshots = require $path;
        if (!is_array($snapshots)) {
            throw new RuntimeException('The known schema contract is invalid.');
        }

        $validatedSnapshots = [];
        foreach ($snapshots as $version => $tables) {
            $version = (string) $version;
            if (preg_match('/\A' . MigrationFile::BUILD_VERSION . '\z/D', $version) !== 1 || !is_array($tables)) {
                throw new RuntimeException('The known schema contract contains an invalid migration version.');
            }
            $validatedSnapshots[$version] = [];
            foreach ($tables as $table => $fingerprint) {
                if (!is_string($table) || !is_string($fingerprint) || preg_match('/\A[a-f0-9]{64}\z/D', $fingerprint) !== 1) {
                    throw new RuntimeException('The known schema contract contains an invalid table fingerprint.');
                }
                $validatedSnapshots[$version][$table] = $fingerprint;
            }
        }

        $stepsPath = dirname($path) . '/known-schema-steps.php';
        if (!is_file($stepsPath) || !is_readable($stepsPath)) {
            throw new RuntimeException('The known migration statement contract is missing or unreadable.');
        }
        $steps = require $stepsPath;
        if (!is_array($steps)) {
            throw new RuntimeException('The known migration statement contract is invalid.');
        }
        $validatedSteps = [];
        foreach ($steps as $version => $definition) {
            $version = (string) $version;
            if (preg_match('/\A' . MigrationFile::BUILD_VERSION . '\z/D', $version) !== 1 || !is_array($definition) || !is_string($definition['checksum_sha256'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $definition['checksum_sha256']) !== 1 || !is_array($definition['statements'] ?? null)) {
                throw new RuntimeException('The known migration statement contract contains an invalid version.');
            }
            $statements = [];
            foreach ($definition['statements'] as $number => $state) {
                if (!is_int($number) || $number < 0 || !is_array($state) || !is_string($state['table'] ?? null) || preg_match('/\A[a-z][a-z0-9_]*\z/D', $state['table']) !== 1 || !is_string($state['fingerprint'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $state['fingerprint']) !== 1) {
                    throw new RuntimeException('The known migration statement contract contains an invalid table state.');
                }
                $statements[$number] = ['table' => $state['table'], 'fingerprint' => $state['fingerprint']];
            }
            $validatedSteps[$version] = ['checksum_sha256' => $definition['checksum_sha256'], 'statements' => $statements];
        }

        return new self($validatedSnapshots, $validatedSteps);
    }

    /**
     * @return list<SchemaTableExpectation>
     */
    public function before(MigrationFile $migration): array
    {
        $previousVersion = null;
        foreach (array_keys($this->snapshots) as $version) {
            $version = (string) $version;
            if (MigrationFile::compareVersions($version, $migration->version) < 0 && ($previousVersion === null || MigrationFile::compareVersions($version, $previousVersion) > 0)) {
                $previousVersion = $version;
            }
        }

        return $previousVersion === null ? [] : $this->expectationsFor($previousVersion);
    }

    /**
     * @return list<SchemaTableExpectation>
     */
    public function after(MigrationFile $migration): array
    {
        return $this->expectationsFor($migration->version);
    }

    public function afterStatement(MigrationFile $migration, int $statementNumber): SchemaTableExpectation
    {
        $definition = $this->statementSnapshots[$migration->version] ?? null;
        $state = $definition['statements'][$statementNumber] ?? null;
        if ($definition === null || $definition['checksum_sha256'] !== $migration->checksumSha256 || $state === null) {
            throw new RuntimeException('The known schema contract has no matching migration statement.');
        }
        return new SchemaTableExpectation($state['table'], [], [], [], [], fingerprint: $state['fingerprint']);
    }

    /** @param list<MigrationFile> $migrations */
    public function assertCatalogVersions(array $migrations): void
    {
        $catalogVersions = [];
        foreach ($migrations as $migration) {
            $catalogVersions[] = $migration->version;
        }
        $knownVersions = array_map('strval', array_keys($this->snapshots));
        $statementVersions = array_map('strval', array_keys($this->statementSnapshots));
        sort($catalogVersions);
        sort($knownVersions);
        sort($statementVersions);
        if ($catalogVersions !== $knownVersions || $catalogVersions !== $statementVersions) {
            throw new RuntimeException('The delivered migration catalog does not match the known schema contract.');
        }
        foreach ($migrations as $migration) {
            if (($this->statementSnapshots[$migration->version]['checksum_sha256'] ?? null) !== $migration->checksumSha256) {
                throw new RuntimeException('The delivered migration differs from its statement schema contract.');
            }
        }
    }

    /**
     * @return list<SchemaTableExpectation>
     */
    private function expectationsFor(string $version): array
    {
        $tables = $this->snapshots[$version] ?? null;
        if ($tables === null) {
            throw new RuntimeException('The known schema contract has no snapshot for the migration.');
        }

        $expectations = [];
        foreach ($tables as $logicalName => $fingerprint) {
            $expectations[] = new SchemaTableExpectation(
                $logicalName,
                [],
                [],
                [],
                [],
                'InnoDB',
                'utf8mb4_unicode_ci',
                $fingerprint,
            );
        }

        return $expectations;
    }
}
