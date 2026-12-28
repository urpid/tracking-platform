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
use TrackingPlatform\Shared\Database\MigrationFile;
use TrackingPlatform\Shared\Database\SchemaMigrationsRepository;
use TrackingPlatform\Shared\Database\TableNameResolver;

/**
 * @phpstan-import-type Manifest from BackendUpdateService
 * @phpstan-type Entry array{at:string,version:string,from:?string,kind:string,status:string,checksum:string,commit:?string,code_files:int,sql_files:int,code_changes:?list<int>,migration_count:int,error_phase:?string,error_code:?string,filename:?string,duration:?int}
 */
final readonly class BackendUpdateHistory
{
    public const PAGE_SIZE = 10;

    private string $table;

    public function __construct(private PDO $pdo, private TableNameResolver $tables)
    {
        $this->table = $tables->resolve('schema_migrations');
    }

    public function recordInstallation(string $version, string $checksum, ?string $commit, ?int $codeFiles): void
    {
        // Setup holds the operator transaction, including this history write.
        $existing = $this->pdo->query("SELECT from_version, to_version, checksum_sha256, update_status
            FROM {$this->table} WHERE version IS NULL ORDER BY history_id LIMIT 1 FOR UPDATE");
        if ($existing === false) {
            throw new UpdateException('update_history_invalid');
        }
        $row = $existing->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            if ($row['from_version'] !== null || $row['to_version'] !== $version
                || $row['checksum_sha256'] !== $checksum || $row['update_status'] !== 'complete') {
                throw new UpdateException('update_history_invalid');
            }
            return;
        }
        $key = substr(hash('sha256', 'installation:' . $checksum), 0, 32);
        $insert = $this->pdo->prepare("INSERT INTO {$this->table}
            (attempt_key, checksum_sha256, applied_at, to_version, commit_sha, code_files, sql_files,
             code_added, code_deleted, code_changed, update_status, finished_at)
            SELECT ?, ?, UTC_TIMESTAMP(3), ?, ?, ?, COUNT(*), ?, ?, ?, 'complete', UTC_TIMESTAMP(3)
            FROM {$this->table} WHERE version IS NOT NULL AND update_id IS NULL");
        $insert->execute([$key, $checksum, $version, $commit, $codeFiles, $codeFiles,
            $codeFiles === null ? null : 0, $codeFiles === null ? null : 0]);
        $link = $this->pdo->prepare("UPDATE {$this->table} SET update_id = ? WHERE version IS NOT NULL AND update_id IS NULL");
        $link->execute([$this->id($key, $checksum)]);
    }

    /** @param Manifest $manifest */
    public function start(string $key, string $hash, array $manifest): int
    {
        $statement = $this->pdo->prepare("INSERT INTO {$this->table}
            (attempt_key, checksum_sha256, applied_at, from_version, to_version, commit_sha, code_files, sql_files, update_status)
            VALUES (?, ?, UTC_TIMESTAMP(3), ?, ?, ?, ?, ?, 'running') ON DUPLICATE KEY UPDATE attempt_key = attempt_key");
        $statement->execute([$key, $hash, $manifest['from_version'], $manifest['to_version'], $manifest['commit'],
            count($manifest['code']), count($manifest['sql'])]);
        return $this->id($key, $hash);
    }

    public function id(string $key, string $hash): int
    {
        $statement = $this->pdo->prepare("SELECT history_id FROM {$this->table} WHERE attempt_key = ? AND checksum_sha256 = ? AND version IS NULL");
        $statement->execute([$key, $hash]);
        $id = $statement->fetchColumn();
        if ((!is_int($id) && !is_string($id)) || !ctype_digit((string) $id) || (int) $id < 1) {
            throw new UpdateException('update_history_invalid');
        }
        return (int) $id;
    }

    public function resume(int $id): void
    {
        $this->pdo->prepare("UPDATE {$this->table} SET update_status = 'running' WHERE history_id = ? AND update_status = 'failed'")->execute([$id]);
    }

    public function fail(int $id, string $phase, string $reason): void
    {
        $this->pdo->prepare("UPDATE {$this->table} SET update_status = 'failed', error_phase = ?, error_code = ?
            WHERE history_id = ? AND update_status <> 'complete'")->execute([$phase, $reason, $id]);
    }

    public function discardPreparation(string $key, string $hash): void
    {
        if (!(new SchemaMigrationsRepository($this->tables))->exists($this->pdo)) {
            return;
        }
        // The process may have stopped after the start row but before the maintenance marker.
        $this->pdo->prepare("UPDATE {$this->table} SET update_status = 'failed', error_phase = 'prepare', error_code = 'update_discarded'
            WHERE attempt_key = ? AND checksum_sha256 = ? AND update_status = 'running'")->execute([$key, $hash]);
    }

    /**
     * @param array<string,string> $before
     * @param array<string,string> $after
     */
    public function complete(int $id, array $before, array $after): void
    {
        $added = $deleted = $changed = 0;
        foreach ($after as $path => $hash) {
            if (str_starts_with($path, 'database/')) {
                continue;
            }
            if (!isset($before[$path])) {
                ++$added;
            } elseif ($before[$path] !== $hash) {
                ++$changed;
            }
        }
        foreach ($before as $path => $hash) {
            if (!isset($after[$path]) && !str_starts_with($path, 'database/')) {
                ++$deleted;
            }
        }
        $this->pdo->prepare("UPDATE {$this->table} SET update_status = 'complete', finished_at = COALESCE(finished_at, UTC_TIMESTAMP(3)),
            code_added = ?, code_deleted = ?, code_changed = ? WHERE history_id = ?")->execute([$added, $deleted, $changed, $id]);
    }

    /** @return array{entries:list<Entry>, has_more:bool, snapshot:string} */
    public function page(int $number, ?string $snapshot = null): array
    {
        if ($number < 1 || $number > intdiv(PHP_INT_MAX, self::PAGE_SIZE)) {
            throw new UpdateException('update_history_page');
        }
        $repository = new SchemaMigrationsRepository($this->tables);
        if (!$repository->exists($this->pdo)) {
            return ['entries' => [], 'has_more' => false, 'snapshot' => 'h0'];
        }
        $repository->assertSchema($this->pdo);
        $order = 'COALESCE(finished_at, applied_at) DESC, history_id DESC';
        if ($snapshot === null) {
            $last = $this->pdo->query("SELECT MAX(history_id) FROM {$this->table}");
            if ($last === false) {
                throw new UpdateException('update_history_invalid');
            }
            $snapshot = 'h' . ($last->fetchColumn() ?? '0');
        }
        if (!preg_match('/^h(0|[1-9][0-9]{0,19})$/D', $snapshot, $match)) {
            throw new UpdateException('update_history_page');
        }
        $where = "WHERE h.history_id <= {$match[1]} AND (h.update_id IS NULL OR NOT EXISTS
            (SELECT 1 FROM {$this->table} p WHERE p.history_id=h.update_id AND p.version IS NULL))";
        $pattern = MigrationFile::BUILD_VERSION;
        $childCount = "(SELECT CASE WHEN COUNT(*) = COUNT(CASE WHEN BINARY c.version REGEXP '^{$pattern}$'
            AND BINARY c.filename = BINARY CONCAT(c.version,'.sql')
            AND BINARY c.checksum_sha256 REGEXP '^[a-f0-9]{64}$' AND c.execution_time_ms IS NOT NULL
            AND c.attempt_key IS NULL AND c.update_status IS NULL AND c.finished_at IS NULL AND c.error_code IS NULL
            AND c.code_added IS NULL AND c.code_deleted IS NULL AND c.code_changed IS NULL
            THEN 1 END) THEN COUNT(*) ELSE -1 END FROM {$this->table} c WHERE c.update_id = page.history_id)";
        $limit = self::PAGE_SIZE;
        $offset = ($number - 1) * $limit;
        // Limit the parent rows before looking up predecessors or counting their linked migrations.
        $result = $this->pdo->query("SELECT page.*, (SELECT v.version FROM {$this->table} v
            WHERE page.version IS NOT NULL AND v.version IS NOT NULL AND v.history_id < page.history_id ORDER BY v.history_id DESC LIMIT 1) AS previous_version, {$childCount} AS migration_count
            FROM (SELECT h.history_id AS row_key FROM {$this->table} h {$where} ORDER BY {$order} LIMIT {$limit} OFFSET {$offset}) selected
            JOIN {$this->table} page ON page.history_id=selected.row_key ORDER BY {$order}");
        if ($result === false) {
            throw new UpdateException('update_history_invalid');
        }
        $entries = [];
        while (($row = $result->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row)) {
                throw new UpdateException('update_history_invalid');
            }
            $hash = $row['checksum_sha256'] ?? null;
            $at = $row['applied_at'] ?? null;
            if (!is_string($hash) || !preg_match('/\A[a-f0-9]{64}\z/D', $hash) || !is_string($at)) {
                throw new UpdateException('update_history_invalid');
            }
            $changes = [$row['code_added'] ?? null, $row['code_deleted'] ?? null, $row['code_changed'] ?? null];
            $codeChanges = null;
            if ($changes !== [null, null, null]) {
                $codeChanges = [];
                foreach ($changes as $count) {
                    if ((!is_int($count) && !is_string($count)) || !ctype_digit((string) $count)) {
                        throw new UpdateException('update_history_invalid');
                    }
                    $codeChanges[] = (int) $count;
                }
                if ($row['version'] !== null || ($row['update_status'] ?? null) !== 'complete'
                    || (in_array($row['code_files'], [0, '0'], true) && $codeChanges !== [0, 0, 0])) {
                    throw new UpdateException('update_history_invalid');
                }
            }
            if ($row['version'] !== null) {
                $version = $row['version'];
                $filename = $row['filename'];
                $previous = $row['previous_version'];
                if (!is_string($version) || !is_string($filename) || !BackendUpdatePackage::validVersion($version)
                    || ($previous !== null && (!is_string($previous) || !BackendUpdatePackage::validVersion($previous)))
                    || $filename !== $version . '.sql'
                    || !is_numeric($row['execution_time_ms']) || !ctype_digit((string) $row['execution_time_ms'])
                    || ($row['attempt_key'] ?? null) !== null || ($row['update_status'] ?? null) !== null
                    || ($row['finished_at'] ?? null) !== null || ($row['error_code'] ?? null) !== null) {
                    throw new UpdateException('update_history_invalid');
                }
                if (isset($row['update_id'])) {
                    throw new UpdateException('update_history_invalid');
                }
                $entries[] = ['at' => $at, 'version' => $version, 'from' => $previous, 'kind' => 'migration',
                    'status' => 'complete', 'checksum' => $hash, 'commit' => null, 'code_files' => 0, 'sql_files' => 1, 'code_changes' => [0, 0, 0],
                    'migration_count' => 1, 'error_phase' => null, 'error_code' => null, 'filename' => $filename,
                    'duration' => (int) $row['execution_time_ms']];
                continue;
            }
            $from = $row['from_version'];
            $to = $row['to_version'];
            $commit = $row['commit_sha'];
            $status = $row['update_status'];
            $finished = $row['finished_at'];
            $phase = $row['error_phase'];
            $error = $row['error_code'];
            $installation = $from === null;
            if (!is_numeric($row['migration_count']) || !ctype_digit((string) $row['migration_count'])
                || !is_numeric($row['history_id']) || (int) $row['history_id'] < 1
                || !is_string($row['attempt_key']) || !preg_match('/\A[a-f0-9]{32}\z/D', $row['attempt_key'])
                || $row['update_id'] !== null || $row['filename'] !== null || $row['execution_time_ms'] !== null
                || !is_string($to) || !BackendUpdatePackage::validVersion($to)
                || (!$installation && (!is_string($from) || !BackendUpdatePackage::validVersion($from)
                    || MigrationFile::compareVersions($to, $from) <= 0))
                || ((!$installation || $commit !== null) && (!is_string($commit) || !preg_match('/\A[a-f0-9]{40}\z/D', $commit)))
                || !in_array($status, ['running', 'failed', 'complete'], true)
                || ($status === 'complete' ? !is_string($finished) : $finished !== null)
                || ($error === null) !== ($phase === null) || ($status === 'failed' && $error === null)
                || ($phase !== null && !in_array($phase, ['prepare', 'files', 'migrations', 'verify'], true))
                || ($error !== null && (!is_string($error) || $error === ''))
                || ((!$installation || $row['code_files'] !== null) && !is_numeric($row['code_files']))
                || !is_numeric($row['sql_files'])
                || (!$installation && (int) $row['code_files'] + (int) $row['sql_files'] < 1)
                || ($installation && ($status !== 'complete' || $error !== null
                    || (int) $row['sql_files'] !== (int) $row['migration_count']
                    || ($commit === null ? $row['code_files'] !== null || $codeChanges !== null
                        : (int) $row['code_files'] < 1 || $codeChanges !== [(int) $row['code_files'], 0, 0])))) {
                throw new UpdateException('update_history_invalid');
            }
            $code = (int) $row['code_files'];
            $sqlFiles = (int) $row['sql_files'];
            $entries[] = ['at' => is_string($finished) ? $finished : $at, 'version' => $to,
                'from' => $from, 'kind' => !$installation && $code === 0 ? 'sql' : ($sqlFiles === 0 ? 'code' : 'mixed'),
                'status' => $status, 'checksum' => $hash, 'commit' => $commit, 'code_files' => $code, 'sql_files' => $sqlFiles,
                'code_changes' => !$installation && $code === 0 ? [0, 0, 0] : $codeChanges,
                'migration_count' => (int) $row['migration_count'], 'error_phase' => $phase, 'error_code' => $error, 'filename' => null, 'duration' => null];
        }
        $hasMore = false;
        if (count($entries) === $limit) {
            $nextOffset = $offset + $limit;
            $next = $this->pdo->query("SELECT 1 FROM {$this->table} h {$where} LIMIT 1 OFFSET {$nextOffset}");
            if ($next === false) {
                throw new UpdateException('update_history_invalid');
            }
            $hasMore = $next->fetchColumn() !== false;
        }
        return ['entries' => $entries, 'has_more' => $hasMore, 'snapshot' => $snapshot];
    }
}
