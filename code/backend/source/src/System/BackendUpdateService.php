<?php

declare(strict_types=1);

namespace TrackingPlatform\System;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use PDO;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Shared\Database\KnownSchemaExpectationProvider;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SchemaInspector;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;

/**
 * Installs one explicitly declared release transition; SQL retains its own checkpoints.
 * @phpstan-type Manifest array{schema:int,component:string,from_version:string,to_version:string,commit:string,code:array<string,string>,sql:array<string,string>}
 * @phpstan-type PayloadFile array{entry:string,sha256:string,size:int,section:'code'|'sql'}
 * @phpstan-type State array{attempt_key:?string,active:bool,phase:string,error:?string,package_sha256:string,manifest:Manifest,files:array<string,PayloadFile>,before:array<string,string>,target:array<string,string>,operations:list<string>,cursor:int}
 */
final class BackendUpdateService
{
    private readonly string $directory;
    private readonly BackendUpdateHistory $history;

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNameResolver $tables,
        private readonly AccessPolicy $access,
        private readonly string $root,
    ) {
        $this->directory = $root . '/config/backend-update';
        $this->history = new BackendUpdateHistory($pdo, $tables);
    }

    /** @return array{version:string,staged:?array{from_version:string,to_version:string,code_files:int,sql_files:int,package_sha256:string},active:bool,phase:?string,error:?string} */
    public function status(int $operator): array
    {
        $this->assertOperator($operator);
        $state = $this->state();
        return [
            'version' => ($state['active'] ?? false) ? $state['manifest']['from_version'] : $this->installedVersion(),
            'staged' => $state === null || $state['phase'] === 'complete' ? null : [
                'from_version' => $state['manifest']['from_version'],
                'to_version' => $state['manifest']['to_version'],
                'code_files' => count($state['manifest']['code']),
                'sql_files' => count($state['manifest']['sql']),
                'package_sha256' => $state['package_sha256'],
            ],
            'active' => $state['active'] ?? false,
            'phase' => $state['phase'] ?? null,
            'error' => $state['error'] ?? null,
        ];
    }

    public function stage(int $operator, string $uploadedPath): void
    {
        $this->assertOperator($operator);
        $lock = $this->lock();
        try {
            $previous = $this->state();
            if ($previous !== null && $previous['phase'] !== 'complete') {
                throw new UpdateException('update_state');
            }
            $package = BackendUpdatePackage::inspect($uploadedPath);
            if ($package->manifest['from_version'] !== $this->installedVersion()) {
                throw new UpdateException('update_from_version');
            }
            $before = $this->inventory();
            $this->assertInventory($before);
            $schema = MigrationRunnerFactory::create($this->pdo, $this->tables, $this->root . '/database/migrations')->plan();
            if ($schema->pending !== []) {
                throw new UpdateException('update_state');
            }
            $target = $before;
            foreach ($before as $relative => $hash) {
                $database = str_starts_with($relative, 'database/');
                if (($database && $package->manifest['sql'] !== []) || (!$database && $package->manifest['code'] !== [])) {
                    unset($target[$relative]);
                }
            }
            foreach ($package->files as $relative => $file) {
                $target[$relative] = $file['sha256'];
            }
            // SQL packages retain every historical migration, including its exact protected file bytes.
            foreach ($before as $relative => $hash) {
                if (str_starts_with($relative, 'database/migrations/') && ($target[$relative] ?? null) !== $hash) {
                    throw new UpdateException('update_package_invalid');
                }
            }
            foreach (array_unique([...array_keys($before), ...array_keys($target), 'BUILD.json']) as $relative) {
                $this->targetPath($relative, true);
                if (isset($target[$relative]) && !isset($before[$relative]) && is_file($this->root . '/' . $relative)) {
                    throw new UpdateException('update_state');
                }
            }
            $this->removeDirectory($this->directory . '/payload');
            $this->removeDirectory($this->directory . '/database');
            $store = $this->store();
            foreach ($package->files as $relative => $file) {
                $bytes = $package->read($relative);
                if (str_ends_with($relative, '.php') && token_get_all($bytes, TOKEN_PARSE) === []) {
                    throw new UpdateException('update_package_invalid');
                }
                $store->write('payload/' . hash('sha256', $relative) . '.php', $bytes);
            }
            ksort($target);
            $operations = array_keys($package->files);
            foreach (array_diff_key($before, $target) as $relative => $hash) {
                $operations[] = $relative;
            }
            usort($operations, static fn(string $left, string $right): int =>
                (in_array($left, ['index.php', 'cron.php', 'update-bootstrap.php'], true) ? 1 : 0)
                <=> (in_array($right, ['index.php', 'cron.php', 'update-bootstrap.php'], true) ? 1 : 0)
                ?: strcmp($left, $right));
            $packageHash = hash_file('sha256', $uploadedPath);
            if (!is_string($packageHash)) {
                throw new UpdateException('update_package_hash');
            }
            $this->save([
                'attempt_key' => bin2hex(random_bytes(16)), 'active' => false, 'phase' => 'prepared', 'error' => null,
                'package_sha256' => $packageHash,
                'manifest' => $package->manifest, 'files' => $package->files,
                'before' => $before, 'target' => $target, 'operations' => $operations, 'cursor' => 0,
            ]);
        } catch (UpdateException $error) {
            throw $error;
        } catch (\Throwable) {
            throw new UpdateException('update_package_invalid');
        } finally {
            \TrackingPlatformUpdateRuntime::releaseExclusive($lock);
        }
    }

    public function start(int $operator, string $packageHash): void
    {
        $this->assertOperator($operator);
        $lock = $this->lock();
        $updateId = null;
        try {
            $state = $this->state();
            if ($state === null || $state['phase'] !== 'prepared' || !hash_equals($state['package_sha256'], $packageHash)) {
                throw new UpdateException('update_not_staged');
            }
            if ($state['manifest']['from_version'] !== $this->installedVersion()) {
                throw new UpdateException('update_from_version');
            }
            if ($state['attempt_key'] === null) {
                $state['attempt_key'] = bin2hex(random_bytes(16));
                $this->save($state);
            }
            $updateId = $this->history->start($state['attempt_key'], $packageHash, $state['manifest']);
            $this->history->resume($updateId);
            $this->assertInventory($state['before']);
            foreach ($state['files'] as $relative => $file) {
                $bytes = $this->store()->read('payload/' . hash('sha256', $relative) . '.php');
                if (!hash_equals($file['sha256'], hash('sha256', $bytes))) {
                    throw new UpdateException('update_package_hash');
                }
                if ($file['section'] === 'sql') {
                    $this->writeFile($this->directory . '/' . $relative, $bytes);
                }
            }
            if ($state['manifest']['sql'] !== []) {
                // Package PHP metadata is loaded only after explicit confirmation, before replacing live files.
                try {
                    MigrationRunnerFactory::create($this->pdo, $this->tables, $this->directory . '/database/migrations')->plan();
                } catch (\Throwable) {
                    throw new UpdateException('update_package_invalid');
                }
            }
            $this->removeDirectory($this->directory . '/runtime');
            foreach ($state['before'] as $relative => $hash) {
                if (preg_match('~\A(?:src|vendor|templates|languages|database)/~', $relative) === 1) {
                    $bytes = file_get_contents($this->root . '/' . $relative);
                    if (!is_string($bytes)) {
                        throw new UpdateException('update_permissions');
                    }
                    $this->writeFile($this->directory . '/runtime/' . $relative, $bytes);
                }
            }
            foreach (glob($this->root . '/config/*.php') ?: [] as $path) {
                if (is_link($path)) {
                    throw new UpdateException('update_state');
                }
                $bytes = file_get_contents($path);
                if (!is_string($bytes)) {
                    throw new UpdateException('update_permissions');
                }
                $this->writeFile($this->directory . '/runtime/config/' . basename($path), $bytes);
            }
            $state['active'] = true;
            $state['phase'] = 'files';
            $state['error'] = null;
            $this->save($state); // No live file replacement precedes this durable maintenance marker.
        } catch (\Throwable $error) {
            $failure = $error instanceof UpdateException ? $error : new UpdateException('update_failed');
            if ($updateId !== null) {
                $this->history->fail($updateId, 'prepare', $failure->reason);
            }
            throw $failure;
        } finally {
            \TrackingPlatformUpdateRuntime::releaseExclusive($lock);
        }
    }

    public function advance(int $operator): bool
    {
        $this->assertOperator($operator);
        $lock = $this->lock();
        $state = null;
        $updateId = null;
        try {
            $state = $this->state();
            if ($state === null || !$state['active']) {
                throw new UpdateException('update_state');
            }
            if ($state['attempt_key'] === null) {
                throw new UpdateException('update_history_invalid');
            }
            $updateId = $this->history->id($state['attempt_key'], $state['package_sha256']);
            if ($state['error'] !== null) {
                $this->history->resume($updateId);
            }
            $state['error'] = null;
            if ($state['phase'] === 'files') {
                $deadline = microtime(true) + 3;
                $remaining = 40;
                while ($state['cursor'] < count($state['operations']) && $remaining-- > 0 && microtime(true) < $deadline) {
                    $relative = $state['operations'][$state['cursor']];
                    $target = $this->targetPath($relative, true);
                    if (isset($state['files'][$relative])) {
                        $file = $state['files'][$relative];
                        $bytes = $this->store()->read('payload/' . hash('sha256', $relative) . '.php');
                        if (!hash_equals($file['sha256'], hash('sha256', $bytes))) {
                            throw new UpdateException('update_package_hash');
                        }
                        $this->writeFile($target, $bytes);
                    } elseif (is_file($target) && !unlink($target)) {
                        throw new UpdateException('update_permissions');
                    }
                    if (function_exists('opcache_invalidate')) {
                        @opcache_invalidate($target, true);
                    }
                    ++$state['cursor'];
                    $this->save($state);
                }
                if ($state['cursor'] === count($state['operations'])) {
                    $state['phase'] = 'migrations';
                }
            } elseif ($state['phase'] === 'migrations') {
                // The recovery runtime stays pinned to the previous code while DDL runs in the target catalog.
                MigrationRunnerFactory::create($this->pdo, $this->tables, $this->root . '/database/migrations')->apply($updateId);
                $state['phase'] = 'verify';
            } elseif ($state['phase'] === 'verify') {
                $this->assertInventory($state['target']);
                $runner = MigrationRunnerFactory::create($this->pdo, $this->tables, $this->root . '/database/migrations');
                if ($runner->plan()->pending !== []) {
                    throw new UpdateException('update_state');
                }
                $directory = $this->root . '/database/migrations';
                $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader(new ProtectedFileStore($directory)));
                $migrations = $catalog->all();
                $known = KnownSchemaExpectationProvider::fromFile($this->root . '/database/known-schema.php');
                $last = end($migrations);
                if ($last !== false) {
                    foreach ($known->after($last) as $expectation) {
                        (new SchemaInspector($this->tables))->assertMatches($this->pdo, $expectation);
                    }
                }
                $buildBytes = json_encode([
                    'commit' => $state['manifest']['commit'],
                    'version' => $state['manifest']['to_version'],
                    'sha256' => $state['target'],
                ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
                $this->writeFile($this->root . '/BUILD.json', $buildBytes);
                $this->store()->write('installed.php', json_encode([
                    'version' => $state['manifest']['to_version'], 'commit' => $state['manifest']['commit'],
                    'package_sha256' => $state['package_sha256'],
                    'build_sha256' => hash('sha256', $buildBytes),
                ], JSON_THROW_ON_ERROR));
                $this->history->complete($updateId, $state['before'], $state['target']);
                $state['active'] = false;
                $state['phase'] = 'complete';
            } else {
                throw new UpdateException('update_state');
            }
            $this->save($state);
            return !$state['active'];
        } catch (\Throwable $error) {
            if (is_array($state) && $state['active']) {
                error_log('TrackingPlatform backend update failed phase=' . $state['phase'] . ' class=' . get_class($error));
                $state['error'] = $error instanceof UpdateException ? $error->reason : 'update_failed';
                $this->save($state);
                if ($updateId !== null) {
                    $this->history->fail($updateId, $state['phase'], $state['error']);
                }
            }
            throw $error instanceof UpdateException ? $error : new UpdateException('update_failed');
        } finally {
            \TrackingPlatformUpdateRuntime::releaseExclusive($lock);
        }
    }

    public function discard(int $operator): void
    {
        $this->assertOperator($operator);
        $lock = $this->lock();
        try {
            $state = $this->state();
            if (($state['active'] ?? false) === true) {
                throw new UpdateException('update_state');
            }
            if ($state !== null && $state['phase'] === 'prepared' && $state['attempt_key'] !== null) {
                $this->history->discardPreparation($state['attempt_key'], $state['package_sha256']);
            }
            $this->store()->delete('state.php');
            $this->removeDirectory($this->directory . '/payload');
            $this->removeDirectory($this->directory . '/database');
            $this->removeDirectory($this->directory . '/runtime');
        } finally {
            \TrackingPlatformUpdateRuntime::releaseExclusive($lock);
        }
    }

    public function canInitialize(int $operator): bool
    {
        $this->assertOperator($operator);
        return !file_exists($this->directory . '/installed.php')
            && $this->state() === null && $this->installedVersion() === '0.1.0';
    }

    /** One-time adoption of the legacy installation, before its first versioned ZIP update. */
    public function initialize(int $operator): void
    {
        $this->assertOperator($operator);
        $lock = $this->lock();
        try {
            if (!$this->canInitialize($operator)) {
                throw new UpdateException('update_state');
            }
            $this->assertInventory($this->inventory());
            MigrationRunnerFactory::create($this->pdo, $this->tables, $this->root . '/database/migrations')->apply();
            $hash = hash_file('sha256', $this->root . '/BUILD.json');
            if (!is_string($hash)) {
                throw new UpdateException('update_state');
            }
            $this->store()->write('installed.php', json_encode(['version' => '0.1.0', 'build_sha256' => $hash], JSON_THROW_ON_ERROR));
        } catch (\Throwable $error) {
            throw $error instanceof UpdateException ? $error : new UpdateException('update_failed');
        } finally {
            \TrackingPlatformUpdateRuntime::releaseExclusive($lock);
        }
    }

    private function assertOperator(int $operator): void
    {
        if (!$this->access->isOperator($operator)) {
            throw new UpdateException('forbidden');
        }
    }

    /** @return resource */
    private function lock()
    {
        if (!class_exists('TrackingPlatformUpdateRuntime', false)) {
            require_once $this->root . '/update-bootstrap.php';
        }
        try {
            return \TrackingPlatformUpdateRuntime::exclusive($this->root);
        } catch (\RuntimeException $error) {
            throw new UpdateException($error->getMessage() === 'update_busy' ? 'update_busy' : 'update_permissions');
        }
    }

    private function store(): ProtectedFileStore
    {
        return new ProtectedFileStore($this->directory);
    }

    /** @return State|null */
    private function state(): ?array
    {
        if (!file_exists($this->directory . '/state.php')) {
            return null;
        }
        $state = json_decode($this->store()->read('state.php'), true, 512, JSON_THROW_ON_ERROR);
        $savedError = is_array($state) ? ($state['error'] ?? null) : null;
        if (!is_array($state) || !is_bool($state['active'] ?? null) || !is_string($state['phase'] ?? null)
            || !in_array($state['phase'], ['prepared', 'files', 'migrations', 'verify', 'complete'], true)
            || ($savedError !== null && !is_string($savedError))
            || !is_string($state['package_sha256'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $state['package_sha256']) !== 1
            || !is_array($state['manifest'] ?? null) || !is_array($state['files'] ?? null)
            || !is_array($state['operations'] ?? null) || !array_is_list($state['operations'])
            || !is_int($state['cursor'] ?? null) || $state['cursor'] < 0 || $state['cursor'] > count($state['operations'])) {
            throw new UpdateException('update_state');
        }
        $attempt = null;
        if (array_key_exists('attempt_key', $state)) {
            $attempt = $state['attempt_key'];
            if (!is_string($attempt) || !preg_match('/\A[a-f0-9]{32}\z/D', $attempt)) {
                throw new UpdateException('update_state');
            }
        }
        $manifest = $state['manifest'];
        if (($manifest['schema'] ?? null) !== 1 || ($manifest['component'] ?? null) !== 'backend'
            || !is_string($manifest['from_version'] ?? null) || !is_string($manifest['to_version'] ?? null)
            || !is_string($manifest['commit'] ?? null)) {
            throw new UpdateException('update_state');
        }
        $files = [];
        foreach ($state['files'] as $relative => $file) {
            if (!is_string($relative) || !is_array($file) || !is_string($file['entry'] ?? null)
                || !is_string($file['sha256'] ?? null) || !is_int($file['size'] ?? null)
                || !in_array($file['section'] ?? null, ['code', 'sql'], true)) {
                throw new UpdateException('update_state');
            }
            $this->targetPath($relative, false);
            $files[$relative] = ['entry' => $file['entry'], 'sha256' => $file['sha256'], 'size' => $file['size'], 'section' => $file['section']];
        }
        $operations = [];
        foreach ($state['operations'] as $relative) {
            if (!is_string($relative)) {
                throw new UpdateException('update_state');
            }
            $this->targetPath($relative, false);
            $operations[] = $relative;
        }
        return [
            'attempt_key' => $attempt, 'active' => $state['active'], 'phase' => $state['phase'], 'error' => $savedError,
            'package_sha256' => $state['package_sha256'],
            'manifest' => ['schema' => 1, 'component' => 'backend', 'from_version' => $manifest['from_version'],
                'to_version' => $manifest['to_version'], 'commit' => $manifest['commit'],
                'code' => $this->hashMap($manifest['code'] ?? null), 'sql' => $this->hashMap($manifest['sql'] ?? null)],
            'files' => $files, 'operations' => $operations, 'cursor' => $state['cursor'],
            'before' => $this->hashMap($state['before'] ?? null), 'target' => $this->hashMap($state['target'] ?? null),
        ];
    }

    /** @param State $state */
    private function save(array $state): void
    {
        $this->store()->write('state.php', json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function installedVersion(): string
    {
        $bytes = is_file($this->directory . '/installed.php')
            ? $this->store()->read('installed.php')
            : file_get_contents($this->root . '/backend-release.json');
        $release = is_string($bytes) ? json_decode($bytes, true, 32, JSON_THROW_ON_ERROR) : null;
        if (!is_array($release) || !is_string($release['version'] ?? null)) {
            throw new UpdateException('update_state');
        }
        if (isset($release['build_sha256']) && $release['build_sha256'] !== hash_file('sha256', $this->root . '/BUILD.json')) {
            throw new UpdateException('update_state');
        }
        return $release['version'];
    }

    /** @return array<string,string> */
    private function hashMap(mixed $value): array
    {
        if (!is_array($value)) {
            throw new UpdateException('update_state');
        }
        $result = [];
        foreach ($value as $key => $hash) {
            if (!is_string($key) || !is_string($hash) || preg_match('/\A[a-f0-9]{64}\z/D', $hash) !== 1) {
                throw new UpdateException('update_state');
            }
            $result[$key] = $hash;
        }
        return $result;
    }

    /** @return array<string, string> */
    private function inventory(): array
    {
        $bytes = file_get_contents($this->root . '/BUILD.json');
        $build = is_string($bytes) ? json_decode($bytes, true, 512, JSON_THROW_ON_ERROR) : null;
        if (!is_array($build) || !is_array($build['sha256'] ?? null) || $build['sha256'] === []) {
            throw new UpdateException('update_state');
        }
        $inventory = [];
        foreach ($build['sha256'] as $relative => $hash) {
            if (!is_string($relative) || !is_string($hash) || preg_match('/\A[a-f0-9]{64}\z/D', $hash) !== 1) {
                throw new UpdateException('update_state');
            }
            $this->targetPath($relative, false);
            $inventory[$relative] = $hash;
        }
        return $inventory;
    }

    /** @param array<string, string> $files */
    private function assertInventory(array $files): void
    {
        foreach ($files as $relative => $hash) {
            $path = $this->targetPath($relative, false);
            if (!is_file($path)) {
                error_log('TrackingPlatform backend update inventory mismatch file=' . $relative . ' reason=missing');
                throw new UpdateException('update_state');
            }
            if (hash_file('sha256', $path) !== $hash) {
                error_log('TrackingPlatform backend update inventory mismatch file=' . $relative . ' reason=checksum');
                throw new UpdateException('update_state');
            }
        }
    }

    private function targetPath(string $relative, bool $writable): string
    {
        if (preg_match('~\A(?:(?:src|vendor|templates|assets|languages|database)/[A-Za-z0-9_./+-]+|config/(?:runtime|disposable-domains)\.example\.php|\.htaccess|index\.php|cron\.php|update-bootstrap\.php|backend-release\.json|BUILD\.json|LICENSE-NOTICE\.md|THIRD-PARTY-NOTICES\.md)\z~D', $relative) !== 1) {
            throw new UpdateException('update_package_invalid');
        }
        $path = $this->root;
        foreach (explode('/', $relative) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new UpdateException('update_package_invalid');
            }
            if (file_exists($path) && (!is_dir($path) || ($writable && !is_writable($path)))) {
                throw new UpdateException('update_permissions');
            }
            $path .= '/' . $part;
            if (is_link($path)) {
                throw new UpdateException('update_permissions');
            }
        }
        if (file_exists($path) && !is_file($path)) {
            throw new UpdateException('update_permissions');
        }
        return $path;
    }

    private function writeFile(string $path, string $bytes): void
    {
        $parent = dirname($path);
        $relative = substr($path, strlen($this->root) + 1);
        $asset = str_starts_with($relative, 'assets/');
        $publicFile = $asset || in_array($relative, [
            '.htaccess', 'BUILD.json', 'backend-release.json', 'LICENSE-NOTICE.md', 'THIRD-PARTY-NOTICES.md',
        ], true);
        if ($asset) {
            // PHP and the static web server can have different users and groups.
            $directory = $this->root;
            foreach (explode('/', dirname($relative)) as $component) {
                $directory .= '/' . $component;
                if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, 0755) && !is_dir($directory))) {
                    throw new UpdateException('update_permissions');
                }
                // Also repair directories created by older updates. Keep existing group and setgid bits.
                $mode = fileperms($directory);
                if ($mode === false || (($mode & 0011) !== 0011 && !chmod($directory, ($mode & 07777) | 0055))) {
                    throw new UpdateException('update_permissions');
                }
            }
        } elseif (!is_dir($parent) && !mkdir($parent, 0770, true) && !is_dir($parent)) {
            throw new UpdateException('update_permissions');
        }
        $temporary = $parent . '/.update-' . bin2hex(random_bytes(8)) . '.php';
        $handle = fopen($temporary, 'xb');
        if ($handle === false) {
            throw new UpdateException('update_permissions');
        }
        try {
            $offset = 0;
            while ($offset < strlen($bytes)) {
                $count = fwrite($handle, substr($bytes, $offset));
                if ($count === false || $count === 0) {
                    throw new UpdateException('update_permissions');
                }
                $offset += $count;
            }
            if (($publicFile && !chmod($temporary, 0644)) || !fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
                throw new UpdateException('update_permissions');
            }
            fclose($handle);
            $handle = null;
            if (!rename($temporary, $path)) {
                throw new UpdateException('update_permissions');
            }
            if (str_ends_with($path, '.php') && function_exists('opcache_invalidate')) {
                @opcache_invalidate($path, true);
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function removeDirectory(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_link($path) || !is_dir($path)) {
            throw new UpdateException('update_state');
        }
        foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO) as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                throw new UpdateException('update_state');
            }
            if ($entry->isLink()) {
                throw new UpdateException('update_state');
            }
            if ($entry->isDir()) {
                $this->removeDirectory($entry->getPathname());
            } elseif (!unlink($entry->getPathname())) {
                throw new UpdateException('update_permissions');
            }
        }
        if (!rmdir($path)) {
            throw new UpdateException('update_permissions');
        }
    }
}
