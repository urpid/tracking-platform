<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\System;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\System\BackendUpdatePackage;
use TrackingPlatform\System\UpdateException;

final class BackendUpdatePackageTest extends TestCase
{
    private const COMMIT = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';
    private const MIGRATION_PREFIX = "<?php\nhttp_response_code(404);\nexit;\n__halt_compiler();\n";
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tracking-platform-backend-update-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700, true));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                continue;
            }
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->directory);
    }

    public function testInspectsBothSectionsAndVerifiesFilesAgainWhenRead(): void
    {
        $packagePath = $this->writePackage('both');
        $package = BackendUpdatePackage::inspect($packagePath);

        self::assertSame('0.1.0', $package->manifest['from_version']);
        self::assertSame('0.1.1', $package->manifest['to_version']);
        self::assertSame(self::COMMIT, $package->manifest['commit']);
        self::assertSame('source-index', $package->read('index.php'));
        self::assertSame(self::MIGRATION_PREFIX . 'CREATE TABLE example (id INT);', $package->read('database/migrations/0.1.0.sql.php'));
        self::assertSame('code', $package->files['index.php']['section']);
        self::assertSame('sql', $package->files['database/migrations/0.1.0.sql.php']['section']);

        $this->replacePackageEntry($packagePath, 'code/index.php', 'tampered');
        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('update_package_hash');
        $package->read('index.php');
    }

    public function testAllowsCodeOnlyAndSqlOnlyPackages(): void
    {
        $codePackage = BackendUpdatePackage::inspect($this->writePackage('code'));
        self::assertNotEmpty($codePackage->manifest['code']);
        self::assertSame([], $codePackage->manifest['sql']);

        $sqlPackage = BackendUpdatePackage::inspect($this->writePackage('sql'));
        self::assertSame([], $sqlPackage->manifest['code']);
        self::assertNotEmpty($sqlPackage->manifest['sql']);
    }

    public function testRejectsUndeclaredEntriesAndPathTraversal(): void
    {
        $path = $this->writePackage('code', extraEntries: ['code/undeclared.php' => 'not declared']);
        $this->expectPackageFailure($path, 'update_package_invalid');

        $path = $this->writePackage('code', extraCodePath: '../outside.php');
        $this->expectPackageFailure($path, 'update_package_invalid');
    }

    public function testRejectsCaseCollisionsAndChecksumMismatch(): void
    {
        $path = $this->writePackage('code', extraEntries: ['code/INDEX.php' => 'case collision']);
        $this->expectPackageFailure($path, 'update_package_invalid');

        $path = $this->writePackage('code', wrongHashPath: 'index.php');
        $this->expectPackageFailure($path, 'update_package_hash');
    }

    public function testRejectsDuplicateManifestKeys(): void
    {
        $path = $this->writePackage('code');
        $zip = new \ZipArchive();
        self::assertSame(true, $zip->open($path));
        $manifest = $zip->getFromName('UPDATE.json');
        self::assertIsString($manifest);
        self::assertTrue($zip->close());
        $duplicate = preg_replace('/"schema": 1,/', '"schema": 1, "schema": 1,', $manifest, 1);
        self::assertIsString($duplicate);
        $this->replacePackageEntry($path, 'UPDATE.json', $duplicate);
        $this->expectPackageFailure($path, 'update_package_invalid');
    }

    public function testRequiresVersionMarkerAndCompleteFullCodeSnapshot(): void
    {
        $path = $this->writePackage('code', markerVersion: '0.1.0');
        $this->expectPackageFailure($path, 'update_package_invalid');

        $path = $this->writePackage('code', omitCodePath: 'update-bootstrap.php');
        $this->expectPackageFailure($path, 'update_package_invalid');

        $path = $this->writePackage('code', omitCodePath: 'src/System/BackendUpdateService.php');
        $this->expectPackageFailure($path, 'update_package_invalid');
    }

    public function testRequiresCompleteProtectedSqlCatalog(): void
    {
        $path = $this->writePackage('sql', unprotectedMigration: true);
        $this->expectPackageFailure($path, 'update_package_invalid');
    }

    public function testBuildCliVerifiesDistributionAndCreatesNextReleasePackage(): void
    {
        $distributionPath = $this->writeDistribution();
        $outputPath = $this->directory . '/update.zip';
        $command = [
            PHP_BINARY,
            dirname(__DIR__, 3) . '/tools/build/build-backend-update.php',
            '--input', $distributionPath,
            '--output', $outputPath,
            '--from-version', '0.1.0',
            '--to-version', '0.1.1',
            '--contents=both',
        ];
        [$exitCode, $stdout, $stderr] = $this->runCommand($command);
        self::assertSame(0, $exitCode, $stderr);
        self::assertJson($stdout);
        self::assertFileExists($outputPath);

        $package = BackendUpdatePackage::inspect($outputPath);
        self::assertSame(self::COMMIT, $package->manifest['commit']);
        self::assertSame('0.1.1', $package->manifest['to_version']);
        self::assertSame("{\n    \"schema\": 1,\n    \"component\": \"backend\",\n    \"version\": \"0.1.1\"\n}\n", $package->read('backend-release.json'));
        self::assertSame("CGIPassAuth On\n", $package->read('.htaccess'));
        self::assertSame(self::MIGRATION_PREFIX . 'CREATE TABLE example (id INT);', $package->read('database/migrations/0.1.0.sql.php'));
    }

    public function testBuildCliRejectsChangedDistributionBytes(): void
    {
        $distributionPath = $this->writeDistribution();
        $this->replacePackageEntry($distributionPath, 'index.php', 'changed after build');
        $outputPath = $this->directory . '/bad-update.zip';
        [$exitCode] = $this->runCommand([
            PHP_BINARY,
            dirname(__DIR__, 3) . '/tools/build/build-backend-update.php',
            '--input', $distributionPath,
            '--output', $outputPath,
            '--from-version', '0.1.0',
            '--to-version', '0.1.1',
            '--contents=code',
        ]);
        self::assertNotSame(0, $exitCode);
        self::assertFileDoesNotExist($outputPath);
    }

    public function testShippedBackendAndFlasherTextFilesUseLfLineEndings(): void
    {
        $repository = dirname(__DIR__, 5);
        $roots = [
            'code/backend/source' => '~^(?:storage|logs|firmware|uploads|runtime|vendor)(?:/|$)~',
            'code/flasher/source' => null,
        ];
        $crlfFiles = [];
        foreach ($roots as $root => $excluded) {
            $directory = $repository . '/' . $root;
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($directory) + 1);
                if ($excluded !== null && preg_match($excluded, $relative) === 1) {
                    continue;
                }
                if (preg_match('/\.(?:png|jpe?g|gif|webp|ico|woff2?|ttf|eot|otf|zip|gz|br|pdf)$/i', $relative) === 1) {
                    continue;
                }
                $bytes = file_get_contents($file->getPathname());
                self::assertIsString($bytes);
                if (!str_contains($bytes, "\0") && str_contains($bytes, "\r\n")) {
                    $crlfFiles[] = $root . '/' . $relative;
                }
            }
        }
        sort($crlfFiles, SORT_STRING);
        self::assertSame([], $crlfFiles, 'Shipped text files must use LF line endings for FTP compatibility.');
    }

    /** @param array<string, string> $extraEntries */
    private function writePackage(
        string $contents,
        array $extraEntries = [],
        ?string $extraCodePath = null,
        ?string $wrongHashPath = null,
        ?string $markerVersion = null,
        ?string $omitCodePath = null,
        bool $unprotectedMigration = false,
    ): string {
        $code = $this->codeFiles($markerVersion ?? '0.1.1');
        if ($omitCodePath !== null) {
            unset($code[$omitCodePath]);
        }
        if ($extraCodePath !== null) {
            $code[$extraCodePath] = 'outside';
        }
        $sql = $this->sqlFiles($unprotectedMigration);
        if ($contents === 'code') {
            $sql = [];
        } elseif ($contents === 'sql') {
            $code = [];
        }
        $archiveEntries = [];
        $codeHashes = [];
        $sqlHashes = [];
        foreach ($code as $path => $bytes) {
            $archiveEntries['code/' . $path] = $bytes;
            $codeHashes[$path] = $wrongHashPath === $path ? str_repeat('0', 64) : hash('sha256', $bytes);
        }
        foreach ($sql as $path => $bytes) {
            $archiveEntries['sql/' . $path] = $bytes;
            $sqlHashes[$path] = hash('sha256', $bytes);
        }
        foreach ($extraEntries as $path => $bytes) {
            $archiveEntries[$path] = $bytes;
        }
        $archiveEntries['UPDATE.json'] = json_encode([
            'schema' => 1,
            'component' => 'backend',
            'from_version' => '0.1.0',
            'to_version' => '0.1.1',
            'commit' => self::COMMIT,
            'code' => (object) $codeHashes,
            'sql' => (object) $sqlHashes,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        return $this->writeZip('package-' . bin2hex(random_bytes(4)) . '.zip', $archiveEntries);
    }

    /** @return array<string, string> */
    private function codeFiles(string $version): array
    {
        $files = [
            'index.php' => 'source-index',
            'cron.php' => 'source-cron',
            'update-bootstrap.php' => 'source-bootstrap',
            'vendor/autoload.php' => 'source-autoload',
            'config/runtime.example.php' => 'source-runtime',
            'config/disposable-domains.example.php' => 'source-domains',
            'LICENSE-NOTICE.md' => 'license',
            'THIRD-PARTY-NOTICES.md' => 'notices',
            'src/Application.php' => 'source-app',
            'src/Shared/I18n/Translator.php' => 'source-translator',
            'src/System/BackendUpdateService.php' => 'source-update-service',
            'src/System/BackendUpdateHistory.php' => 'source-update-history',
            'src/System/BackendUpdatePackage.php' => 'source-package-parser',
            'src/System/UpdateController.php' => 'source-update-controller',
            'templates/layout.php' => 'source-template',
            'templates/system/migrations.php' => 'source-migrations-template',
            'templates/system/update-history.php' => 'source-migrations-template',
            'assets/app.css' => 'source-style',
            'assets/backend-update.js' => 'source-update-js',
            'assets/vendor/jquery/jquery.min.js' => 'source-jquery',
            'languages/de.php' => 'source-language',
            'languages/en.php' => 'source-en-language',
            'vendor/composer/autoload_real.php' => 'source-autoload-real',
            'vendor/composer/ClassLoader.php' => 'source-autoload-class-loader',
            'vendor/composer/platform_check.php' => 'source-platform-check',
            'vendor/composer/autoload_static.php' => 'source-autoload-static',
        ];
        $files['backend-release.json'] = json_encode(['schema' => 1, 'component' => 'backend', 'version' => $version], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        return $files;
    }

    /** @return array<string, string> */
    private function sqlFiles(bool $unprotectedMigration = false): array
    {
        return [
            'known-schema.php' => "<?php\nreturn [];\n",
            'known-schema-steps.php' => "<?php\nreturn [];\n",
            'migrations/0.1.0.sql.php' => ($unprotectedMigration ? '' : self::MIGRATION_PREFIX) . 'CREATE TABLE example (id INT);',
        ];
    }

    private function writeDistribution(): string
    {
        $files = $this->codeFiles('0.1.0');
        unset($files['backend-release.json']);
        $files['.htaccess'] = "CGIPassAuth On\n";
        $files += [
            'database/known-schema.php' => "<?php\nreturn [];\n",
            'database/known-schema-steps.php' => "<?php\nreturn [];\n",
            'database/migrations/0.1.0.sql.php' => self::MIGRATION_PREFIX . 'CREATE TABLE example (id INT);',
        ];
        $hashes = [];
        foreach ($files as $path => $bytes) {
            $hashes[$path] = hash('sha256', $bytes);
        }
        ksort($hashes, SORT_STRING);
        $build = json_encode([
            'commit' => self::COMMIT,
            'source_time_utc' => '2026-11-04T12:00:00.000Z',
            'sha256' => (object) $hashes,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $files['BUILD.json'] = $build;
        return $this->writeZip('distribution-' . bin2hex(random_bytes(4)) . '.zip', $files);
    }

    /** @param array<string, string> $entries */
    private function writeZip(string $name, array $entries): string
    {
        $path = $this->directory . '/' . $name;
        $zip = new \ZipArchive();
        self::assertSame(true, $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        foreach ($entries as $entry => $bytes) {
            self::assertTrue($zip->addFromString($entry, $bytes));
        }
        self::assertTrue($zip->close());
        return $path;
    }

    private function replacePackageEntry(string $path, string $entry, string $replacement): void
    {
        $source = new \ZipArchive();
        self::assertSame(true, $source->open($path));
        $temporaryPath = $path . '.replacement';
        $destination = new \ZipArchive();
        self::assertSame(true, $destination->open($temporaryPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $found = false;
        for ($index = 0; $index < $source->numFiles; $index++) {
            $stat = $source->statIndex($index);
            self::assertIsArray($stat);
            $name = $stat['name'];
            if ($name === $entry) {
                $bytes = $replacement;
                $found = true;
            } else {
                $bytes = $source->getFromIndex($index);
                self::assertIsString($bytes);
            }
            self::assertTrue($destination->addFromString($name, $bytes));
        }
        self::assertTrue($found);
        self::assertTrue($destination->close());
        self::assertTrue($source->close());
        self::assertTrue(rename($temporaryPath, $path));
    }

    private function expectPackageFailure(string $path, string $reason): void
    {
        try {
            BackendUpdatePackage::inspect($path);
            self::fail('Invalid package was accepted.');
        } catch (UpdateException $exception) {
            self::assertSame($reason, $exception->reason);
        }
    }

    /**
     * @param list<string> $command
     * @return array{0: int, 1: string, 2: string}
     */
    private function runCommand(array $command): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), is_string($stdout) ? $stdout : '', is_string($stderr) ? $stderr : ''];
    }
}
