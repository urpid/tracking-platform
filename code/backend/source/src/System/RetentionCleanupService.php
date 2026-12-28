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

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Database\TransactionRunner;

/**
 * Removes expired deleted/superseded tracks (including orphaned raw positions
 * of invalid tracks) and obsolete technical rows in bounded batches.
 *
 * Uses non-blocking MariaDB advisory locks so multiple concurrent cron.php
 * workers never collide: never holds two GET_LOCKs at once on one connection,
 * and reuses PdoTrackRepository's per-device lock name and device-first row
 * locking order.
 */
final class RetentionCleanupService
{
    private readonly string $devices;
    private readonly string $tracks;
    private readonly string $trackPositions;
    private readonly string $positions;
    private readonly string $trackAdjustments;
    private readonly string $progress;
    private readonly string $checkpoints;
    private readonly string $activityPositions;
    private readonly string $adjustmentMembers;
    private readonly string $positionConflicts;
    private readonly string $motionEvents;
    private readonly string $deviceCommands;
    private readonly string $firmwareAssignments;
    private readonly string $apnAssignments;
    private readonly string $debugConfig;
    private readonly string $recomputeJobs;
    private readonly string $userSessions;
    private readonly string $emailVerificationTokens;
    private readonly string $passwordResetTokens;
    private readonly string $emailChangeTokens;
    private readonly string $rateLimitBuckets;
    private readonly string $rateLimitEvents;

    public function __construct(
        private readonly PDO $pdo,
        private readonly TableNameResolver $tables,
        private readonly TransactionRunner $transactions = new TransactionRunner(),
    ) {
        $this->devices = $tables->resolve('devices');
        $this->tracks = $tables->resolve('tracks');
        $this->trackPositions = $tables->resolve('track_positions');
        $this->positions = $tables->resolve('positions');
        $this->trackAdjustments = $tables->resolve('track_adjustments');
        $this->progress = $tables->resolve('tracking_device_progress');
        $this->checkpoints = $tables->resolve('tracking_motion_checkpoints');
        $this->activityPositions = $tables->resolve('activity_positions');
        $this->adjustmentMembers = $tables->resolve('tracking_adjustment_members');
        $this->positionConflicts = $tables->resolve('position_conflicts');
        $this->motionEvents = $tables->resolve('motion_events');
        $this->deviceCommands = $tables->resolve('device_commands');
        $this->firmwareAssignments = $tables->resolve('firmware_update_assignments');
        $this->apnAssignments = $tables->resolve('apn_data_assignments');
        $this->debugConfig = $tables->resolve('device_debug_configuration');
        $this->recomputeJobs = $tables->resolve('tracking_recompute_jobs');
        $this->userSessions = $tables->resolve('user_sessions');
        $this->emailVerificationTokens = $tables->resolve('user_email_verification_tokens');
        $this->passwordResetTokens = $tables->resolve('user_password_reset_tokens');
        $this->emailChangeTokens = $tables->resolve('user_email_change_tokens');
        $this->rateLimitBuckets = $tables->resolve('rate_limit_buckets');
        $this->rateLimitEvents = $tables->resolve('rate_limit_events');
    }

    public function run(int $retentionDays, DateTimeImmutable $now, ?int $deadlineNanoseconds = null, int $batchLimit = 500): RetentionCleanupResult
    {
        if ($retentionDays <= 0 || $batchLimit <= 0) {
            return new RetentionCleanupResult();
        }
        $nowUtc = $now->setTimezone(new DateTimeZone('UTC'));
        $cutoff = $nowUtc->modify('-' . $retentionDays . ' days')->format('Y-m-d H:i:s.v');
        $nowFormatted = $nowUtc->format('Y-m-d H:i:s.v');
        $databaseQuery = $this->pdo->query('SELECT DATABASE()');
        if ($databaseQuery === false || !is_string($database = $databaseQuery->fetchColumn())) {
            throw new RuntimeException('Cleanup lock scope unavailable.');
        }

        $deletedSessions = 0;
        $deletedAuthTokens = 0;
        $deletedRateLimits = 0;
        $globalLockSkipped = false;

        if (!$this->deadlineReached($deadlineNanoseconds)) {
            $globalLock = 'tracking-cleanup:' . substr(hash('sha256', $database . "\0" . $this->tables->prefix()), 0, 46);
            if (!$this->tryLock($globalLock)) {
                $globalLockSkipped = true;
            } else {
                try {
                    [$deletedSessions, $deletedAuthTokens, $deletedRateLimits] = $this->cleanGlobalTables($cutoff, $batchLimit, $deadlineNanoseconds);
                } finally {
                    $this->releaseLock($globalLock);
                }
            }
        }

        $deletedTracks = 0;
        $deletedTrackPositions = 0;
        $deletedPositions = 0;
        $deletedTrackAdjustments = 0;
        $deletedPositionConflicts = 0;
        $deletedDeviceCommands = 0;
        $deletedRecomputeJobs = 0;
        $skippedLockedDevices = 0;

        if (!$this->deadlineReached($deadlineNanoseconds)) {
            foreach ($this->candidateDevices($cutoff) as $deviceId) {
                if ($this->deadlineReached($deadlineNanoseconds)) {
                    break;
                }
                $deviceLock = 'tracking-device:' . substr(hash('sha256', $database . "\0" . $this->devices . "\0" . $deviceId), 0, 48);
                if (!$this->tryLock($deviceLock)) {
                    ++$skippedLockedDevices;
                    continue;
                }
                try {
                    $counts = $this->cleanDevice($deviceId, $cutoff, $nowFormatted, $batchLimit);
                    $deletedTracks += $counts['tracks'];
                    $deletedTrackPositions += $counts['track_positions'];
                    $deletedPositions += $counts['positions'];
                    $deletedTrackAdjustments += $counts['track_adjustments'];
                    $deletedPositionConflicts += $counts['position_conflicts'];
                    $deletedDeviceCommands += $counts['device_commands'];
                    $deletedRecomputeJobs += $counts['recompute_jobs'];
                } finally {
                    $this->releaseLock($deviceLock);
                }
            }
        }

        return new RetentionCleanupResult(
            $deletedTracks,
            $deletedTrackPositions,
            $deletedPositions,
            $deletedTrackAdjustments,
            $deletedPositionConflicts,
            $deletedDeviceCommands,
            $deletedRecomputeJobs,
            $deletedSessions,
            $deletedAuthTokens,
            $deletedRateLimits,
            $skippedLockedDevices,
            $globalLockSkipped,
        );
    }

    /** @return array{int, int, int} */
    private function cleanGlobalTables(string $cutoff, int $batchLimit, ?int $deadlineNanoseconds): array
    {
        $limit = max(1, $batchLimit);
        $sessions = 0;
        $tokens = 0;
        $rateLimits = 0;

        if (!$this->deadlineReached($deadlineNanoseconds)) {
            $statement = $this->pdo->prepare('DELETE FROM ' . $this->userSessions . ' WHERE (revoked_at IS NOT NULL AND revoked_at < ?) OR idle_expires_at < ? OR absolute_expires_at < ? LIMIT ' . $limit);
            $statement->execute([$cutoff, $cutoff, $cutoff]);
            $sessions = $statement->rowCount();
        }
        foreach ([$this->emailVerificationTokens, $this->passwordResetTokens, $this->emailChangeTokens] as $table) {
            if ($this->deadlineReached($deadlineNanoseconds)) {
                break;
            }
            $statement = $this->pdo->prepare('DELETE FROM ' . $table . ' WHERE expires_at < ? OR (used_at IS NOT NULL AND used_at < ?) OR (invalidated_at IS NOT NULL AND invalidated_at < ?) LIMIT ' . $limit);
            $statement->execute([$cutoff, $cutoff, $cutoff]);
            $tokens += $statement->rowCount();
        }
        if (!$this->deadlineReached($deadlineNanoseconds)) {
            $statement = $this->pdo->prepare('DELETE FROM ' . $this->rateLimitBuckets . ' WHERE updated_at < ? LIMIT ' . $limit);
            $statement->execute([$cutoff]);
            $rateLimits += $statement->rowCount();
        }
        if (!$this->deadlineReached($deadlineNanoseconds)) {
            $statement = $this->pdo->prepare('DELETE FROM ' . $this->rateLimitEvents . ' WHERE occurred_at < ? LIMIT ' . $limit);
            $statement->execute([$cutoff]);
            $rateLimits += $statement->rowCount();
        }

        return [$sessions, $tokens, $rateLimits];
    }

    /** @return list<int> */
    private function candidateDevices(string $cutoff): array
    {
        $statement = $this->pdo->prepare(
            'SELECT device_id FROM ' . $this->tracks . " WHERE status IN ('invalid', 'superseded') AND build_job_id IS NULL AND pending_supersede_job_id IS NULL AND updated_at < ?"
            . ' UNION SELECT device_id FROM ' . $this->positionConflicts . ' WHERE last_received_at < ?'
            . ' UNION SELECT device_id FROM ' . $this->deviceCommands . " WHERE status IN ('successful', 'failed', 'timed_out') AND COALESCE(completed_at, updated_at) < ?"
            . ' UNION SELECT device_id FROM ' . $this->recomputeJobs . " WHERE state = 'published' AND COALESCE(published_at, updated_at) < ?"
            . ' ORDER BY device_id ASC LIMIT 100',
        );
        $statement->execute([$cutoff, $cutoff, $cutoff, $cutoff]);
        $devices = [];
        while (($value = $statement->fetchColumn()) !== false) {
            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                $devices[] = (int) $value;
            }
        }
        return $devices;
    }

    /** @return array{tracks: int, track_positions: int, positions: int, track_adjustments: int, position_conflicts: int, device_commands: int, recompute_jobs: int} */
    private function cleanDevice(int $deviceId, string $cutoff, string $nowFormatted, int $batchLimit): array
    {
        return $this->transactions->run($this->pdo, function () use ($deviceId, $cutoff, $nowFormatted, $batchLimit): array {
            $counts = [
                'tracks' => 0,
                'track_positions' => 0,
                'positions' => 0,
                'track_adjustments' => 0,
                'position_conflicts' => 0,
                'device_commands' => 0,
                'recompute_jobs' => 0,
            ];
            $deviceLock = $this->pdo->prepare('SELECT id, last_valid_position_id, open_command_id FROM ' . $this->devices . ' WHERE id = ? FOR UPDATE');
            $deviceLock->execute([$deviceId]);
            $device = $deviceLock->fetch(PDO::FETCH_ASSOC);
            if (!is_array($device)) {
                return $counts;
            }
            $lastValidPositionId = $this->nullableInt($device['last_valid_position_id'] ?? null);
            $openCommandId = $this->nullableInt($device['open_command_id'] ?? null);

            $openJob = $this->pdo->prepare('SELECT 1 FROM ' . $this->recomputeJobs . " WHERE device_id = ? AND state IN ('pending', 'running', 'failed') LIMIT 1");
            $openJob->execute([$deviceId]);
            if ($openJob->fetchColumn() !== false) {
                return $counts;
            }

            $trackQuery = $this->pdo->prepare(
                'SELECT t.id, t.status, t.manually_edited FROM ' . $this->tracks . ' t'
                . " WHERE t.device_id = ? AND t.status IN ('invalid', 'superseded') AND t.build_job_id IS NULL AND t.pending_supersede_job_id IS NULL AND t.updated_at < ?"
                . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->progress . ' pr WHERE pr.device_id = t.device_id AND pr.open_track_id = t.id)'
                . ' ORDER BY t.updated_at ASC, t.id ASC LIMIT 25',
            );
            $trackQuery->execute([$deviceId, $cutoff]);
            $expiredTracks = $trackQuery->fetchAll(PDO::FETCH_ASSOC);

            $posBudget = max(1, $batchLimit);
            $deletedManualInvalid = false;
            foreach ($expiredTracks as $row) {
                if (!is_array($row) || $posBudget <= 0) {
                    break;
                }
                $trackId = $this->intValue($row['id'] ?? null);
                $status = is_string($row['status'] ?? null) ? $row['status'] : '';
                $manuallyEdited = $this->intValue($row['manually_edited'] ?? 0) === 1;

                if ($status === 'invalid') {
                    $this->pdo->prepare('UPDATE ' . $this->tracks . " SET start_position_id = NULL, end_position_id = NULL WHERE id = ? AND device_id = ? AND status = 'invalid'")
                        ->execute([$trackId, $deviceId]);

                    $memberQuery = $this->pdo->prepare('SELECT position_id FROM ' . $this->trackPositions . ' WHERE track_id = ? ORDER BY position_id DESC LIMIT ' . $posBudget);
                    $memberQuery->execute([$trackId]);
                    $memberIds = $this->intList($memberQuery->fetchAll(PDO::FETCH_COLUMN));

                    if ($memberIds !== []) {
                        $placeholders = $this->placeholders(count($memberIds));
                        $deleteMembers = $this->pdo->prepare('DELETE FROM ' . $this->trackPositions . ' WHERE track_id = ? AND position_id IN (' . $placeholders . ')');
                        $deleteMembers->execute([$trackId, ...$memberIds]);
                        $counts['track_positions'] += $deleteMembers->rowCount();
                        $posBudget -= count($memberIds);

                        $orphanQuery = $this->pdo->prepare(
                            'SELECT p.id FROM ' . $this->positions . ' p'
                            . ' WHERE p.device_id = ? AND p.id IN (' . $placeholders . ') AND p.id <> ?'
                            . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->trackPositions . ' tp WHERE tp.position_id = p.id)'
                            . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->tracks . ' t WHERE t.start_position_id = p.id OR t.end_position_id = p.id)'
                            . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->progress . ' pr WHERE pr.device_id = p.device_id AND pr.cursor_position_id = p.id)'
                            . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->checkpoints . ' cp WHERE cp.device_id = p.device_id AND cp.cursor_position_id = p.id)'
                            . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->activityPositions . ' ap WHERE ap.position_id = p.id)'
                            . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->adjustmentMembers . ' am WHERE am.device_id = p.device_id AND am.position_id = p.id)',
                        );
                        $orphanQuery->execute([$deviceId, ...$memberIds, $lastValidPositionId ?? 0]);
                        $orphanIds = $this->intList($orphanQuery->fetchAll(PDO::FETCH_COLUMN));

                        if ($orphanIds !== []) {
                            $orphanPlaceholders = $this->placeholders(count($orphanIds));
                            $this->pdo->prepare('UPDATE ' . $this->positionConflicts . ' SET position_id = NULL WHERE device_id = ? AND position_id IN (' . $orphanPlaceholders . ')')
                                ->execute([$deviceId, ...$orphanIds]);
                            $this->pdo->prepare('UPDATE ' . $this->motionEvents . ' SET position_id = NULL WHERE device_id = ? AND position_id IN (' . $orphanPlaceholders . ')')
                                ->execute([$deviceId, ...$orphanIds]);
                            $deletePositions = $this->pdo->prepare('DELETE FROM ' . $this->positions . ' WHERE device_id = ? AND id IN (' . $orphanPlaceholders . ')');
                            $deletePositions->execute([$deviceId, ...$orphanIds]);
                            $counts['positions'] += $deletePositions->rowCount();
                        }
                    }

                    $remaining = $this->pdo->prepare('SELECT 1 FROM ' . $this->trackPositions . ' WHERE track_id = ? LIMIT 1');
                    $remaining->execute([$trackId]);
                    if ($remaining->fetchColumn() === false) {
                        $this->pdo->prepare('UPDATE ' . $this->tracks . ' SET superseded_by_track_id = NULL WHERE superseded_by_track_id = ?')
                            ->execute([$trackId]);
                        $deleteAdjustments = $this->pdo->prepare('DELETE FROM ' . $this->trackAdjustments . ' WHERE device_id = ? AND track_id = ?');
                        $deleteAdjustments->execute([$deviceId, $trackId]);
                        $counts['track_adjustments'] += $deleteAdjustments->rowCount();
                        $deleteTrack = $this->pdo->prepare('DELETE FROM ' . $this->tracks . " WHERE id = ? AND device_id = ? AND status = 'invalid'");
                        $deleteTrack->execute([$trackId, $deviceId]);
                        $deleted = $deleteTrack->rowCount();
                        $counts['tracks'] += $deleted;
                        if ($deleted === 1 && $manuallyEdited) {
                            $deletedManualInvalid = true;
                        }
                    }
                } elseif ($status === 'superseded') {
                    $memberQuery = $this->pdo->prepare('SELECT position_id FROM ' . $this->trackPositions . ' WHERE track_id = ? ORDER BY position_id DESC LIMIT ' . $posBudget);
                    $memberQuery->execute([$trackId]);
                    $memberIds = $this->intList($memberQuery->fetchAll(PDO::FETCH_COLUMN));
                    if ($memberIds !== []) {
                        $placeholders = $this->placeholders(count($memberIds));
                        $deleteMembers = $this->pdo->prepare('DELETE FROM ' . $this->trackPositions . ' WHERE track_id = ? AND position_id IN (' . $placeholders . ')');
                        $deleteMembers->execute([$trackId, ...$memberIds]);
                        $counts['track_positions'] += $deleteMembers->rowCount();
                        $posBudget -= count($memberIds);
                    }

                    $remaining = $this->pdo->prepare('SELECT 1 FROM ' . $this->trackPositions . ' WHERE track_id = ? LIMIT 1');
                    $remaining->execute([$trackId]);
                    if ($remaining->fetchColumn() === false) {
                        $this->pdo->prepare('UPDATE ' . $this->tracks . ' SET superseded_by_track_id = NULL WHERE superseded_by_track_id = ?')
                            ->execute([$trackId]);
                        $deleteAdjustments = $this->pdo->prepare('DELETE FROM ' . $this->trackAdjustments . ' WHERE device_id = ? AND track_id = ?');
                        $deleteAdjustments->execute([$deviceId, $trackId]);
                        $counts['track_adjustments'] += $deleteAdjustments->rowCount();
                        $deleteTrack = $this->pdo->prepare('DELETE FROM ' . $this->tracks . " WHERE id = ? AND device_id = ? AND status = 'superseded'");
                        $deleteTrack->execute([$trackId, $deviceId]);
                        $counts['tracks'] += $deleteTrack->rowCount();
                    }
                }
            }

            if ($deletedManualInvalid) {
                $this->refreshManualSignature($deviceId, $nowFormatted);
            }

            $limit = max(1, $batchLimit);
            $deleteConflicts = $this->pdo->prepare('DELETE FROM ' . $this->positionConflicts . ' WHERE device_id = ? AND last_received_at < ? LIMIT ' . $limit);
            $deleteConflicts->execute([$deviceId, $cutoff]);
            $counts['position_conflicts'] = $deleteConflicts->rowCount();

            $commandIdsQuery = $this->pdo->prepare(
                'SELECT c.id FROM ' . $this->deviceCommands . ' c'
                . " WHERE c.device_id = ? AND c.status IN ('successful', 'failed', 'timed_out') AND COALESCE(c.completed_at, c.updated_at) < ? AND c.id <> ?"
                . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->firmwareAssignments . ' fua WHERE fua.device_id = c.device_id AND fua.command_id = c.id)'
                . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->apnAssignments . ' ada WHERE ada.device_id = c.device_id AND ada.command_id = c.id)'
                . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->debugConfig . ' ddc WHERE ddc.last_command_id = c.id)'
                . ' ORDER BY c.id ASC LIMIT ' . $limit,
            );
            $commandIdsQuery->execute([$deviceId, $cutoff, $openCommandId ?? 0]);
            $commandIds = $this->intList($commandIdsQuery->fetchAll(PDO::FETCH_COLUMN));
            if ($commandIds !== []) {
                $deleteCommands = $this->pdo->prepare('DELETE FROM ' . $this->deviceCommands . ' WHERE device_id = ? AND id IN (' . $this->placeholders(count($commandIds)) . ')');
                $deleteCommands->execute([$deviceId, ...$commandIds]);
                $counts['device_commands'] = $deleteCommands->rowCount();
            }

            $jobIdsQuery = $this->pdo->prepare(
                'SELECT j.id FROM ' . $this->recomputeJobs . ' j'
                . " WHERE j.device_id = ? AND j.state = 'published' AND COALESCE(j.published_at, j.updated_at) < ?"
                . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->tracks . ' t WHERE t.device_id = j.device_id AND (t.build_job_id = j.id OR t.pending_supersede_job_id = j.id))'
                . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->motionEvents . ' me WHERE me.device_id = j.device_id AND (me.build_job_id = j.id OR me.pending_delete_job_id = j.id))'
                . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->checkpoints . ' cp WHERE cp.device_id = j.device_id AND cp.build_job_id = j.id)'
                . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->progress . ' pr WHERE pr.device_id = j.device_id AND pr.build_job_id = j.id)'
                . ' AND NOT EXISTS (SELECT 1 FROM ' . $this->trackAdjustments . ' ta WHERE ta.device_id = j.device_id AND ta.source_job_id = j.id)'
                . ' ORDER BY j.id ASC LIMIT ' . $limit,
            );
            $jobIdsQuery->execute([$deviceId, $cutoff]);
            $jobIds = $this->intList($jobIdsQuery->fetchAll(PDO::FETCH_COLUMN));
            if ($jobIds !== []) {
                $deleteJobs = $this->pdo->prepare('DELETE FROM ' . $this->recomputeJobs . ' WHERE device_id = ? AND id IN (' . $this->placeholders(count($jobIds)) . ')');
                $deleteJobs->execute([$deviceId, ...$jobIds]);
                $counts['recompute_jobs'] = $deleteJobs->rowCount();
            }

            return $counts;
        });
    }

    private function refreshManualSignature(int $deviceId, string $nowFormatted): void
    {
        $progressQuery = $this->pdo->prepare('SELECT state_json FROM ' . $this->progress . ' WHERE device_id = ? FOR UPDATE');
        $progressQuery->execute([$deviceId]);
        $rawState = $progressQuery->fetchColumn();
        if (!is_string($rawState)) {
            return;
        }
        $state = json_decode($rawState, true);
        if (!is_array($state) || !array_key_exists('manual_signature', $state)) {
            return;
        }

        $query = $this->pdo->prepare('SELECT id, revision FROM ' . $this->tracks . " WHERE device_id = ? AND build_job_id IS NULL AND pending_supersede_job_id IS NULL AND manually_edited = 1 AND status <> 'superseded' ORDER BY id");
        $query->execute([$deviceId]);
        $hash = hash_init('sha256');
        hash_update($hash, '[');
        $first = true;
        while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row)) {
                continue;
            }
            if (!$first) {
                hash_update($hash, ',');
            }
            hash_update($hash, json_encode([$this->intValue($row['id'] ?? null), $this->intValue($row['revision'] ?? null)], JSON_THROW_ON_ERROR));
            $first = false;
        }
        hash_update($hash, ']');
        $state['manual_signature'] = hash_final($hash);

        $this->pdo->prepare('UPDATE ' . $this->progress . ' SET state_json = ?, updated_at = ? WHERE device_id = ?')
            ->execute([json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $nowFormatted, $deviceId]);
    }

    private function tryLock(string $name): bool
    {
        $statement = $this->pdo->prepare('SELECT GET_LOCK(:name, 0)');
        $statement->execute(['name' => $name]);
        $result = (string) $statement->fetchColumn();
        if ($result === '1') {
            return true;
        }
        if ($result === '0') {
            return false;
        }
        throw new RuntimeException('Cleanup advisory lock failed.');
    }

    private function releaseLock(string $name): void
    {
        $statement = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
        $statement->execute(['name' => $name]);
    }

    /** @phpstan-impure */
    private function deadlineReached(?int $deadlineNanoseconds): bool
    {
        return $deadlineNanoseconds !== null && hrtime(true) >= $deadlineNanoseconds;
    }

    private function placeholders(int $count): string
    {
        return implode(',', array_fill(0, $count, '?'));
    }

    /** @param array<mixed> $values
     *  @return list<int>
     */
    private function intList(array $values): array
    {
        $result = [];
        foreach ($values as $value) {
            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                $result[] = (int) $value;
            }
        }
        return $result;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        return $this->intValue($value);
    }

    private function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        throw new RuntimeException('Unexpected integer value during retention cleanup.');
    }
}
