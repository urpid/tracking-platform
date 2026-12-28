<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\System;

use DateTimeImmutable;
use DateTimeZone;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use FilesystemIterator;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\SchemaInspector;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\System\BackendUpdateService;
use TrackingPlatform\System\BackendUpdateHistory;
use TrackingPlatform\System\UpdateService;
use TrackingPlatform\System\UpdateException;
use TrackingPlatform\Tests\Support\DatabaseTestCase;

final class BackendUpdateServiceTest extends DatabaseTestCase
{
    private string $sourceServer;
    private string $productRoot;
    private int $operatorId;
    private int $regularUserId;
    private BackendUpdateService $service;
    private UpdateService $updates;
    /** @var list<string> */
    private array $packages = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sourceServer = dirname(__DIR__, 3) . '/source';
        MigrationRunnerFactory::create($this->pdo, $this->tables, $this->sourceServer . '/database/migrations')->apply();
        $this->operatorId = $this->createUser('backend-update-operator');
        $this->regularUserId = $this->createUser('backend-update-owner');
        $this->grantOperator($this->operatorId);
        $this->productRoot = sys_get_temp_dir() . '/tracking-backend-update-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->productRoot, 0700, true));
        $this->createInstalledTree();
        $access = new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables));
        $this->updates = new UpdateService(
            MigrationRunnerFactory::create($this->pdo, $this->tables, $this->sourceServer . '/database/migrations'),
            $access,
            new BackendUpdateHistory($this->pdo, $this->tables),
        );
        $this->service = new BackendUpdateService(
            $this->pdo,
            $this->tables,
            $access,
            $this->productRoot,
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->packages as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        if (isset($this->productRoot) && is_dir($this->productRoot)) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->productRoot, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                /** @var \SplFileInfo $file */
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->productRoot);
        }
        parent::tearDown();
    }

    public function testSequentialPackageKindsRejectWrongPredecessorsAndResumeAfterFailure(): void
    {
        self::assertSame('0.2.1', $this->service->status($this->operatorId)['version']);
        self::assertFalse($this->service->canInitialize($this->operatorId));
        $this->assertUpdateError(fn() => $this->service->initialize($this->operatorId), 'update_state');

        $baseCode = $this->codeFiles('0.2.1', 'base');
        $wrongPredecessor = $this->makePackage('0.0.9', '0.2.1', $baseCode, [], str_repeat('a', 40));
        $this->assertUpdateError(
            fn() => $this->service->stage($this->operatorId, $wrongPredecessor),
            'update_from_version',
        );

        $oldHistory = $this->allHistory($this->operatorId);
        $byVersion = array_column($oldHistory, 'from', 'version');
        self::assertArrayHasKey('0.2.0', $byVersion);
        self::assertNull($byVersion['0.2.0']);
        self::assertSame('0.2.0', $byVersion['0.2.1']);
        self::assertSame(['migration'], array_values(array_unique(array_column($oldHistory, 'kind'))));
        $this->assertUpdateError(fn() => $this->allHistory($this->regularUserId), 'forbidden');
        $newFiles = $this->codeFiles('0.2.2', 'code-only');
        $newFiles['assets/added.js'] = '/* new */';
        $validCode = $this->makePackage('0.2.1', '0.2.2', $newFiles, [], str_repeat('b', 40));
        $this->assertUpdateError(fn() => $this->service->status($this->regularUserId), 'forbidden');
        $this->assertUpdateError(fn() => $this->service->stage($this->regularUserId, $validCode), 'forbidden');

        $privateConfiguration = file_get_contents($this->productRoot . '/config/runtime.php');
        self::assertIsString($privateConfiguration);

        $this->service->stage($this->operatorId, $validCode);
        self::assertSame($oldHistory, $this->allHistory($this->operatorId));
        $staged = $this->service->status($this->operatorId);
        $stagedPackage = $staged['staged'];
        self::assertIsArray($stagedPackage);
        self::assertSame('0.2.1', $staged['version']);
        self::assertSame('0.2.1', $stagedPackage['from_version']);
        self::assertSame('0.2.2', $stagedPackage['to_version']);
        self::assertGreaterThan(0, $stagedPackage['code_files']);
        self::assertSame(0, $stagedPackage['sql_files']);

        $stateStore = new ProtectedFileStore($this->productRoot . '/config/backend-update');
        $state = json_decode($stateStore->read('state.php'), true, 128, JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertIsArray($state['operations'] ?? null);
        $firstOperation = $state['operations'][0] ?? null;
        self::assertIsString($firstOperation);
        $payloadPath = 'payload/' . hash('sha256', $firstOperation) . '.php';
        $payloadBytes = $stateStore->read($payloadPath);

        $this->service->start($this->operatorId, $stagedPackage['package_sha256']);
        $started = $this->allHistory($this->operatorId);
        self::assertCount(count($oldHistory) + 1, $started);
        self::assertSame('running', $started[0]['status']);
        self::assertSame('code', $started[0]['kind']);
        self::assertNull($started[0]['code_changes']);
        self::assertSame(0, $started[0]['migration_count']);
        self::assertSame($oldHistory, array_slice($started, 1));
        $stateStore->write($payloadPath, $payloadBytes . 'damaged');
        $this->assertUpdateError(fn() => $this->service->advance($this->operatorId), 'update_package_hash');
        $failed = $this->service->status($this->operatorId);
        self::assertTrue($failed['active']);
        self::assertSame('0.2.1', $failed['version']);
        self::assertSame('files', $failed['phase']);
        self::assertSame('update_package_hash', $failed['error']);

        $failedEntry = $this->allHistory($this->operatorId)[0];
        self::assertSame('failed', $failedEntry['status']);
        self::assertNull($failedEntry['code_changes']);
        self::assertSame('files', $failedEntry['error_phase']);
        self::assertSame('update_package_hash', $failedEntry['error_code']);
        $stateStore->write($payloadPath, $payloadBytes);
        self::assertFalse($this->service->advance($this->operatorId));
        self::assertSame('migrations', $this->service->status($this->operatorId)['phase']);
        self::assertFalse($this->service->advance($this->operatorId));
        self::assertSame('verify', $this->service->status($this->operatorId)['phase']);
        self::assertTrue($this->service->advance($this->operatorId));
        self::assertSame('0.2.2', $this->service->status($this->operatorId)['version']);
        self::assertSame("<?php namespace TrackingPlatform; return 'code-only';\n", file_get_contents($this->productRoot . '/src/Application.php'));
        self::assertSame($privateConfiguration, file_get_contents($this->productRoot . '/config/runtime.php'));

        $completedCode = $this->allHistory($this->operatorId);
        self::assertCount(count($oldHistory) + 1, $completedCode);
        self::assertSame('complete', $completedCode[0]['status']);
        self::assertSame([1, 1, 2], $completedCode[0]['code_changes']);
        self::assertFileDoesNotExist($this->productRoot . '/assets/removed.js');
        self::assertSame('update_package_hash', $completedCode[0]['error_code']);
        self::assertSame(hash_file('sha256', $validCode), $completedCode[0]['checksum']);
        $this->assertUpdateError(fn() => $this->service->stage($this->operatorId, $validCode), 'update_from_version');

        $sqlOnly = $this->makePackage('0.2.2', '0.2.3', [], $this->sqlFiles(false), str_repeat('c', 40));
        $this->applyPackage($sqlOnly);
        self::assertSame('0.2.3', $this->service->status($this->operatorId)['version']);
        self::assertTrue((new SchemaInspector($this->tables))->tableExists($this->pdo, 'backend_update_probe_one'));
        self::assertSame("<?php namespace TrackingPlatform; return 'code-only';\n", file_get_contents($this->productRoot . '/src/Application.php'));

        $mixed = $this->makePackage(
            '0.2.3',
            '0.2.4',
            $this->codeFiles('0.2.4', 'mixed-code'),
            $this->sqlFiles(true),
            str_repeat('d', 40),
        );
        $this->applyPackage($mixed);
        $completed = $this->service->status($this->operatorId);
        self::assertSame('0.2.4', $completed['version']);
        self::assertNull($completed['staged']);
        self::assertFalse($completed['active']);
        self::assertSame("<?php namespace TrackingPlatform; return 'mixed-code';\n", file_get_contents($this->productRoot . '/src/Application.php'));
        self::assertTrue((new SchemaInspector($this->tables))->tableExists($this->pdo, 'backend_update_probe_two'));
        $history = $this->allHistory($this->operatorId);
        self::assertCount(count($oldHistory) + 3, $history);
        self::assertSame(['mixed', 'sql', 'code'], array_column(array_slice($history, 0, 3), 'kind'));
        self::assertSame(['0.2.4', '0.2.3', '0.2.2'], array_column(array_slice($history, 0, 3), 'version'));
        self::assertSame([[0, 1, 2], [0, 0, 0], [1, 1, 2]], array_column(array_slice($history, 0, 3), 'code_changes'));
        self::assertSame(1, $history[0]['migration_count']);
        self::assertSame(1, $history[1]['migration_count']);
        self::assertSame(0, $history[2]['migration_count']);
        self::assertSame($oldHistory, array_slice($history, 3));
        self::assertSame($privateConfiguration, file_get_contents($this->productRoot . '/config/runtime.php'));
    }

    public function testUpdatePublishesNestedAssetsAndReplacementsWithARestrictiveUmask(): void
    {
        $files = $this->codeFiles('0.2.2', 'permissions');
        $files['.htaccess'] = "CGIPassAuth On\n";
        $files['assets/flasher/vendor/usblib.js'] = '/* USB */';
        $files['assets/flasher/index.html'] = '<title>Flasher</title>';
        $files['assets/app.css'] = 'body { color: black; }';
        $package = $this->makePackage('0.2.1', '0.2.2', $files, [], str_repeat('a', 40));
        $root = $this->productRoot;
        // An existing public parent and a nested directory left by the old updater.
        self::assertTrue(chmod($root . '/assets', 0755));
        self::assertTrue(mkdir($root . '/assets/flasher', 0750));
        self::assertTrue(chmod($root . '/assets/flasher', 0750));
        self::assertTrue(chmod($root . '/assets/vendor', 02770));
        $oldMask = umask(0077);
        try {
            $this->applyPackage($package);
            self::assertSame(0077, umask());
        } finally {
            umask($oldMask);
        }

        clearstatcache();
        self::assertSame(02775, fileperms($root . '/assets/vendor') & 07777, 'existing shared directory');
        foreach (['assets/flasher', 'assets/flasher/vendor'] as $directory) {
            self::assertSame(0755, fileperms($root . '/' . $directory) & 0777, $directory);
        }
        foreach (['assets/flasher/vendor/usblib.js', 'assets/flasher/index.html', 'assets/app.css',
            '.htaccess', 'backend-release.json', 'BUILD.json', 'LICENSE-NOTICE.md', 'THIRD-PARTY-NOTICES.md'] as $public) {
            self::assertSame(0644, fileperms($root . '/' . $public) & 0777, $public);
        }
        self::assertSame("CGIPassAuth On\n", file_get_contents($root . '/.htaccess'));
        foreach (['config/backend-update', 'config/backend-update/payload', 'config/backend-update/runtime/config',
            'config/backend-update/runtime/config/runtime.php', 'database/migrations'] as $private) {
            self::assertSame(0, fileperms($root . '/' . $private) & 0007, $private);
        }
    }

    public function testJumpFromBaselineSkipsBuildWithoutSql(): void
    {
        $package = $this->makePackage(
            '0.2.1',
            '0.2.3',
            $this->codeFiles('0.2.3', 'public target'),
            $this->sqlFiles(false),
            str_repeat('f', 40),
        );
        $this->applyPackage($package);
        $rows = $this->pdo->query('SELECT version, filename FROM ' . $this->tables->resolve('schema_migrations')
            . ' WHERE version IS NOT NULL ORDER BY history_id')->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame(['0.2.0' => '0.2.0.sql', '0.2.1' => '0.2.1.sql', '0.2.3' => '0.2.3.sql'], $rows);
        self::assertSame(1, $this->allHistory($this->operatorId)[0]['migration_count']);
        self::assertSame('0.2.3', $this->service->status($this->operatorId)['version']);
        self::assertTrue((new SchemaInspector($this->tables))->tableExists($this->pdo, 'backend_update_probe_one'));
    }

    public function testMixedPackageOwnsAllNewMigrationsAndDisplaysOneEntry(): void
    {
        $before = $this->allHistory($this->operatorId);
        $zip = $this->makePackage(
            '0.2.1',
            '0.2.4',
            $this->codeFiles('0.2.4', 'mixed'),
            $this->sqlFiles(true),
            str_repeat('e', 40),
        );
        $this->service->stage($this->operatorId, $zip);
        $statusStore = new ProtectedFileStore($this->productRoot . '/config/backend-update');
        $hash = hash_file('sha256', $zip);
        self::assertIsString($hash);
        $this->service->start($this->operatorId, $hash);
        do {
            self::assertFalse($this->service->advance($this->operatorId));
        } while ($this->service->status($this->operatorId)['phase'] === 'files');
        $beforeSql = $statusStore->read('state.php');
        self::assertFalse($this->service->advance($this->operatorId));
        // Interruption after durable migration inserts but before the phase checkpoint.
        $statusStore->write('state.php', $beforeSql);
        self::assertFalse($this->service->advance($this->operatorId));
        $beforeVerify = $statusStore->read('state.php');
        self::assertTrue($this->service->advance($this->operatorId));
        $firstCompletion = $this->allHistory($this->operatorId);
        $statusStore->write('state.php', $beforeVerify);
        self::assertTrue($this->service->advance($this->operatorId));
        $entries = $this->allHistory($this->operatorId);
        self::assertSame($firstCompletion, $entries);
        self::assertCount(count($before) + 1, $entries);
        self::assertSame('mixed', $entries[0]['kind']);
        self::assertSame(2, $entries[0]['migration_count']);
        self::assertSame($before, array_slice($entries, 1));
        $table = $this->tables->resolve('schema_migrations');
        $this->pdo->exec("UPDATE {$table} SET code_deleted = NULL WHERE update_status = 'complete'");
        $this->assertUpdateError(fn() => $this->allHistory($this->operatorId), 'update_history_invalid');
        $this->pdo->exec("UPDATE {$table} SET update_id = 999999 WHERE version = '0.2.0'");
        $this->assertUpdateError(fn() => $this->allHistory($this->operatorId), 'update_history_invalid');
    }

    public function testHistoryPagesKeepTheirBoundsWhenAnotherPackageArrives(): void
    {
        $table = $this->tables->resolve('schema_migrations');
        $insert = $this->pdo->prepare("INSERT INTO {$table} (version, filename, checksum_sha256, applied_at, execution_time_ms)
            VALUES (?, ?, REPEAT('a',64), UTC_TIMESTAMP(3), 0)");
        for ($patch = 17; $patch < 35; ++$patch) {
            $insert->execute(["0.1.$patch", "0.1.$patch.sql"]);
        }
        $first = $this->updates->historyPage($this->operatorId, 1);
        self::assertCount(10, $first['entries']);
        self::assertTrue($first['has_more']);
        $this->pdo->exec("INSERT INTO {$table} (attempt_key, checksum_sha256, applied_at, from_version, to_version, commit_sha, code_files, sql_files, update_status)
            VALUES (REPEAT('a',32), REPEAT('b',64), UTC_TIMESTAMP(3) + INTERVAL 1 DAY, '0.2.1', '0.2.2', REPEAT('c',40), 1, 0, 'running')");
        $second = $this->updates->historyPage($this->operatorId, 2, $first['snapshot']);
        self::assertCount(10, $second['entries']);
        self::assertFalse($second['has_more']);
        self::assertSame('0.1.24', $second['entries'][0]['version']);
        self::assertSame('0.1.23', $second['entries'][0]['from']);
        self::assertSame('0.2.2', $this->updates->historyPage($this->operatorId, 1)['entries'][0]['version']);
    }

    public function testDiscardOnlyMarksAnInterruptedStartAndKeepsItsHistoricalRow(): void
    {
        $initial = $this->allHistory($this->operatorId);
        $zip = $this->makePackage('0.2.1', '0.2.2', $this->codeFiles('0.2.2', 'retry'), [], str_repeat('f', 40));
        $this->service->stage($this->operatorId, $zip);
        $this->service->discard($this->operatorId);
        self::assertSame($initial, $this->allHistory($this->operatorId));
        $this->service->stage($this->operatorId, $zip);
        $store = new ProtectedFileStore($this->productRoot . '/config/backend-update');
        $prepared = $store->read('state.php');
        $hash = hash_file('sha256', $zip);
        self::assertIsString($hash);
        $this->service->start($this->operatorId, $hash);
        $store->write('state.php', $prepared);
        $this->service->discard($this->operatorId);
        $this->applyPackage($zip);
        $history = $this->allHistory($this->operatorId);
        self::assertCount(count($initial) + 2, $history);
        self::assertSame('complete', $history[0]['status']);
        self::assertSame('failed', $history[1]['status']);
        self::assertSame('update_discarded', $history[1]['error_code']);
    }

    /** @return list<array<string,mixed>> */
    private function allHistory(int $userId): array
    {
        $entries = [];
        $number = 1;
        do {
            $page = $this->updates->historyPage($userId, $number++);
            self::assertLessThanOrEqual(10, count($page['entries']));
            array_push($entries, ...$page['entries']);
        } while ($page['has_more']);
        return $entries;
    }

    private function applyPackage(string $packagePath): void
    {
        $this->service->stage($this->operatorId, $packagePath);
        $staged = $this->service->status($this->operatorId)['staged'];
        self::assertIsArray($staged);
        $this->service->start($this->operatorId, $staged['package_sha256']);

        $completed = false;
        $advanceCalls = 0;
        while (!$completed && $advanceCalls < 8) {
            $completed = $this->service->advance($this->operatorId);
            ++$advanceCalls;
        }
        self::assertTrue($completed, 'The update must complete through bounded advance calls.');
        self::assertGreaterThanOrEqual(3, $advanceCalls, 'File, migration, and verification phases require separate calls.');
    }

    private function createInstalledTree(): void
    {
        $code = $this->codeFiles('0.2.1', 'base');
        $code['assets/removed.js'] = '/* old */';
        foreach ($code as $relative => $bytes) {
            $this->writeProductFile($relative, $bytes);
        }
        $this->writeProductFile('config/runtime.php', "<?php return ['test_private_configuration' => true];\n");
        foreach (['known-schema.php', 'known-schema-steps.php'] as $file) {
            $this->copyProductFile($this->sourceServer . '/database/' . $file, 'database/' . $file);
        }
        foreach (glob($this->sourceServer . '/database/migrations/*.sql.php') ?: [] as $source) {
            $this->copyProductFile($source, 'database/migrations/' . basename($source));
        }

        $inventory = [];
        foreach ($code as $relative => $bytes) {
            $inventory[$relative] = hash('sha256', $bytes);
        }
        foreach (['database/known-schema.php', 'database/known-schema-steps.php', ...array_map(
            static fn(string $path): string => 'database/migrations/' . basename($path),
            glob($this->sourceServer . '/database/migrations/*.sql.php') ?: [],
        )] as $relative) {
            $bytes = file_get_contents($this->productRoot . '/' . $relative);
            self::assertIsString($bytes);
            $inventory[$relative] = hash('sha256', $bytes);
        }
        ksort($inventory, SORT_STRING);
        $this->writeProductFile('BUILD.json', json_encode([
            'commit' => str_repeat('1', 40),
            'version' => '0.2.1',
            'sha256' => $inventory,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /** @return array<string, string> */
    private function codeFiles(string $version, string $applicationBytes): array
    {
        $bootstrap = file_get_contents($this->sourceServer . '/update-bootstrap.php');
        self::assertIsString($bootstrap);
        $files = [
            'LICENSE-NOTICE.md' => "Test license notice\n",
            'THIRD-PARTY-NOTICES.md' => "Test third-party notices\n",
            'assets/app.css' => "body{color:#123}\n",
            'assets/backend-update.js' => "document.documentElement.dataset.update = 'ready';\n",
            'assets/vendor/jquery/jquery.min.js' => "window.jQuery = window.jQuery || function () {};\n",
            'backend-release.json' => json_encode(['schema' => 1, 'component' => 'backend', 'version' => $version], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n",
            'config/disposable-domains.example.php' => "<?php return [];\n",
            'config/runtime.example.php' => "<?php return [];\n",
            'cron.php' => "<?php // update test cron\n",
            'index.php' => "<?php // update test entrypoint\n",
            'languages/de.php' => "<?php return ['locale' => 'de'];\n",
            'languages/en.php' => "<?php return ['locale' => 'en'];\n",
            'src/Application.php' => "<?php namespace TrackingPlatform; return " . var_export($applicationBytes, true) . ";\n",
            'src/Shared/I18n/Translator.php' => "<?php namespace TrackingPlatform\\Shared\\I18n; final class Translator {}\n",
            'src/System/BackendUpdatePackage.php' => "<?php namespace TrackingPlatform\\System; final class BackendUpdatePackage {}\n",
            'src/System/BackendUpdateHistory.php' => "<?php namespace TrackingPlatform\\System; final class BackendUpdateHistory {}\n",
            'src/System/BackendUpdateService.php' => "<?php namespace TrackingPlatform\\System; final class BackendUpdateService {}\n",
            'src/System/UpdateController.php' => "<?php namespace TrackingPlatform\\System; final class UpdateController {}\n",
            'templates/layout.php' => "<?php echo 'layout';\n",
            'templates/system/migrations.php' => "<?php echo 'migrations';\n",
            'templates/system/update-history.php' => "<?php echo 'migrations';\n",
            'update-bootstrap.php' => $bootstrap,
            'vendor/autoload.php' => "<?php // test runtime autoloader\n",
            'vendor/composer/ClassLoader.php' => "<?php namespace Composer\\Autoload; class ClassLoader {}\n",
            'vendor/composer/autoload_real.php' => "<?php namespace Composer\\Autoload; return true;\n",
            'vendor/composer/autoload_static.php' => "<?php namespace Composer\\Autoload; return true;\n",
            'vendor/composer/platform_check.php' => "<?php return true;\n",
        ];
        ksort($files, SORT_STRING);
        return $files;
    }

    /** @return array<string, string> */
    private function sqlFiles(bool $includeSecondMigration): array
    {
        $schema = require $this->sourceServer . '/database/known-schema.php';
        $steps = require $this->sourceServer . '/database/known-schema-steps.php';
        self::assertIsArray($schema);
        self::assertIsArray($steps);
        $files = [];
        foreach (glob($this->sourceServer . '/database/migrations/*.sql.php') ?: [] as $source) {
            $bytes = file_get_contents($source);
            self::assertIsString($bytes);
            $files['migrations/' . basename($source)] = $bytes;
        }

        $newMigrations = ['0.2.3' => 'backend_update_probe_one'];
        if ($includeSecondMigration) {
            $newMigrations['0.2.4'] = 'backend_update_probe_two';
        }
        foreach ($newMigrations as $version => $logicalTable) {
            $filename = $version . '.sql.php';
            $sql = 'CREATE TABLE {{table_prefix}}' . $logicalTable
                . ' (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;';
            $fingerprint = $this->probeFingerprint($logicalTable);
            $previousSchema = end($schema);
            self::assertIsArray($previousSchema);
            $schema[$version] = $previousSchema + [$logicalTable => $fingerprint];
            ksort($schema[$version], SORT_STRING);
            $steps[$version] = [
                'checksum_sha256' => hash('sha256', $sql),
                'statements' => [0 => ['table' => $logicalTable, 'fingerprint' => $fingerprint]],
            ];
            $files['migrations/' . $filename] = ProtectedFileStore::prefix() . $sql;
        }

        ksort($schema, SORT_STRING);
        ksort($steps, SORT_STRING);
        $files['known-schema.php'] = "<?php\ndeclare(strict_types=1);\nreturn " . var_export($schema, true) . ";\n";
        $files['known-schema-steps.php'] = "<?php\ndeclare(strict_types=1);\nreturn " . var_export($steps, true) . ";\n";
        ksort($files, SORT_STRING);
        return $files;
    }

    private function probeFingerprint(string $logicalTable): string
    {
        $table = $this->tables->resolve($logicalTable);
        $inspector = new SchemaInspector($this->tables);
        if ($inspector->tableExists($this->pdo, $logicalTable)) {
            return $inspector->read($this->pdo, $logicalTable)->fingerprint();
        }
        $this->pdo->exec('CREATE TABLE ' . $table . ' (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        try {
            return $inspector->read($this->pdo, $logicalTable)->fingerprint();
        } finally {
            $this->pdo->exec('DROP TABLE ' . $table);
        }
    }

    /** @param array<string, string> $code
     * @param array<string, string> $sql
     */
    private function makePackage(string $from, string $to, array $code, array $sql, string $commit): string
    {
        $codeHashes = [];
        foreach ($code as $path => $bytes) {
            $codeHashes[$path] = hash('sha256', $bytes);
        }
        $sqlHashes = [];
        foreach ($sql as $path => $bytes) {
            $sqlHashes[$path] = hash('sha256', $bytes);
        }
        ksort($codeHashes, SORT_STRING);
        ksort($sqlHashes, SORT_STRING);
        $manifest = json_encode([
            'schema' => 1,
            'component' => 'backend',
            'from_version' => $from,
            'to_version' => $to,
            'commit' => $commit,
            'code' => (object) $codeHashes,
            'sql' => (object) $sqlHashes,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $path = sys_get_temp_dir() . '/tracking-backend-update-' . bin2hex(random_bytes(8)) . '.zip';
        $zip = new \ZipArchive();
        self::assertSame(true, $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        try {
            self::assertTrue($zip->addFromString('UPDATE.json', $manifest));
            foreach ($code as $relative => $bytes) {
                self::assertTrue($zip->addFromString('code/' . $relative, $bytes));
            }
            foreach ($sql as $relative => $bytes) {
                self::assertTrue($zip->addFromString('sql/' . $relative, $bytes));
            }
        } finally {
            $zip->close();
        }
        $this->packages[] = $path;
        return $path;
    }

    private function writeProductFile(string $relative, string $bytes): void
    {
        $path = $this->productRoot . '/' . $relative;
        $directory = dirname($path);
        if (!is_dir($directory)) {
            self::assertTrue(mkdir($directory, 0700, true));
        }
        self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
    }

    private function copyProductFile(string $source, string $relative): void
    {
        $bytes = file_get_contents($source);
        self::assertIsString($bytes);
        $this->writeProductFile($relative, $bytes);
    }

    private function createUser(string $prefix): int
    {
        $now = new DateTimeImmutable('2026-11-04 12:00:00.000', new DateTimeZone('UTC'));
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $passwords = new PasswordService(str_repeat('p', 32), false);
        return $accounts->activateUser(
            $accounts->createPendingUser($prefix . '-' . bin2hex(random_bytes(4)) . '@example.test', $passwords->hash('update test password 12'), 'de', $now)->id,
            $now,
        )->id;
    }

    private function grantOperator(int $userId): void
    {
        $date = '2026-11-04 12:00:00.000';
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('user_roles')
            . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, ?, ?, ?, NULL)',
        );
        $statement->execute([$userId, 'operator', $userId, $date]);
    }

    /** @param callable():mixed $operation */
    private function assertUpdateError(callable $operation, string $reason): void
    {
        try {
            $operation();
            self::fail('Expected update failure ' . $reason . ' was not raised.');
        } catch (UpdateException $error) {
            self::assertSame($reason, $error->reason);
        }
    }
}
