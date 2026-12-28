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

use DirectoryIterator;
use InvalidArgumentException;
use RuntimeException;

final class MigrationCatalog
{
    public function __construct(
        private readonly string $directory,
        private readonly MigrationSourceReader $sourceReader,
    ) {}

    /**
     * @return list<MigrationFile>
     */
    public function all(): array
    {
        if (!is_dir($this->directory) || !is_readable($this->directory)) {
            throw new RuntimeException('The migration directory is missing or unreadable.');
        }

        $directory = realpath($this->directory);
        if ($directory === false) {
            throw new RuntimeException('The migration directory cannot be resolved.');
        }

        $migrations = [];
        $versions = [];

        foreach (new DirectoryIterator($directory) as $entry) {
            if ($entry->isDot() || !$entry->isFile()) {
                continue;
            }

            $physicalFilename = $entry->getFilename();
            if (preg_match('/\A' . MigrationFile::BUILD_VERSION . '\.sql\.php\z/D', $physicalFilename) !== 1) {
                throw new InvalidArgumentException('The migration directory contains a file with an invalid name.');
            }

            if ($entry->isLink()) {
                throw new InvalidArgumentException('Migration symlinks are not allowed.');
            }

            $physicalPath = $entry->getPathname();
            $resolvedPath = realpath($physicalPath);
            if ($resolvedPath === false || !str_starts_with($resolvedPath, $directory . DIRECTORY_SEPARATOR)) {
                throw new InvalidArgumentException('A migration path escapes the migration directory.');
            }

            $logicalFilename = substr($physicalFilename, 0, -4);
            $migration = new MigrationFile(
                $logicalFilename,
                $resolvedPath,
                $this->sourceReader->read($resolvedPath),
            );

            if (isset($versions[$migration->version])) {
                throw new InvalidArgumentException('Migration versions must be unique.');
            }

            $versions[$migration->version] = true;
            $migrations[] = $migration;
        }

        usort(
            $migrations,
            static fn(MigrationFile $left, MigrationFile $right): int => MigrationFile::compareVersions($left->version, $right->version),
        );

        for ($i = 1; $i < count($migrations); ++$i) {
            if (MigrationFile::compareVersions($migrations[$i - 1]->version, $migrations[$i]->version) === 0) {
                throw new InvalidArgumentException('Migration versions must have distinct build precedence.');
            }
        }

        return $migrations;
    }
}
