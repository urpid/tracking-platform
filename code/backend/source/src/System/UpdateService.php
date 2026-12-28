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

use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Shared\Database\MigrationRunner;
use TrackingPlatform\Shared\Database\MigrationRunResult;

/** @phpstan-import-type Entry from BackendUpdateHistory */
final class UpdateService
{
    public function __construct(
        private readonly MigrationRunner $runner,
        private readonly AccessPolicy $access,
        private readonly BackendUpdateHistory $history,
    ) {}

    /** @return array{entries:list<Entry>, has_more:bool, snapshot:string} */
    public function historyPage(int $userId, int $page, ?string $snapshot = null): array
    {
        $this->assertOperator($userId);
        try {
            return $this->history->page($page, $snapshot);
        } catch (UpdateException $error) {
            throw $error;
        } catch (\Throwable) {
            throw new UpdateException('update_history_invalid');
        }
    }

    public function plan(int $operatorUserId, bool $includeApplied = true): UpdatePlan
    {
        $this->assertOperator($operatorUserId);
        try {
            $plan = $this->runner->plan($includeApplied);
            $applied = [];
            foreach ($plan->applied as $record) {
                $applied[] = [
                    'version' => $this->safeString($record['version'] ?? null),
                    'filename' => $this->safeString($record['filename'] ?? null),
                    'checksum' => $this->redactChecksum($this->safeString($record['checksum_sha256'] ?? null)),
                    'applied_at' => $this->safeString($record['applied_at'] ?? null),
                    'execution_time_ms' => $this->safeInt($record['execution_time_ms'] ?? null),
                ];
            }
            $pending = [];
            foreach ($plan->pending as $migration) {
                $pending[] = [
                    'version' => $migration->version,
                    'filename' => $migration->logicalFilename,
                    'checksum' => $this->redactChecksum($migration->checksumSha256),
                ];
            }

            return new UpdatePlan($applied, $pending);
        } catch (\Throwable) {
            throw new UpdateException('migration_state_invalid');
        }
    }

    public function apply(int $operatorUserId): MigrationRunResult
    {
        $this->assertOperator($operatorUserId);
        try {
            return $this->runner->apply();
        } catch (\Throwable) {
            throw new UpdateException('migration_apply_failed');
        }
    }

    private function assertOperator(int $userId): void
    {
        if (!$this->access->isOperator($userId)) {
            throw new UpdateException('forbidden');
        }
    }

    private function redactChecksum(string $checksum): string
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $checksum) !== 1) {
            throw new UpdateException('migration_state_invalid');
        }

        return substr($checksum, 0, 8) . '…' . substr($checksum, -8);
    }

    private function safeString(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            throw new UpdateException('migration_state_invalid');
        }

        return $value;
    }

    private function safeInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1) {
            return (int) $value;
        }
        throw new UpdateException('migration_state_invalid');
    }
}
