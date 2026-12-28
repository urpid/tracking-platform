<?php

declare(strict_types=1);

namespace TrackingPlatform\Tracking;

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
use PDOStatement;
use Throwable;
use TrackingPlatform\Positions\PdoPositionReadRepository;
use TrackingPlatform\Positions\PositionPoint;
use TrackingPlatform\Positions\PositionValidationResult;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Database\TransactionRunner;
use TrackingPlatform\Shared\Id\PublicIdGenerator;

/**
 * @phpstan-type RecomputePoint array{id: int, measured_at: string, latitude: float, longitude: float}
 * @phpstan-type RecomputeState array{
 *     previous: RecomputePoint|null,
 *     motion_state: 'stopped'|'possibly_moving'|'moving'|'possibly_stopped',
 *     movement_evidence_points: int,
 *     movement_anchor: RecomputePoint|null,
 *     stop_anchor: RecomputePoint|null,
 *     current_track_id: int|null,
 *     current_distance_meters: float,
 *     current_position_order: int,
 *     current_start_event_id: int|null,
 *     manual_signature: string|null,
 *     context_complete: bool,
 *     context_cursor: RecomputePoint|null
 * }
 * @phpstan-type PublicationState array{
 *     version: 1,
 *     mode: 'discard'|'forward'|'repair'|'historical',
 *     phase: 'discard_checkpoints'|'discard_events'|'discard_all_members'|'discard_all_tracks'|'discard_finish'|'discard_members'|'discard_tracks'|'reserve_tracks'|'mark_events'|'gate'|'finalize_tracks'|'delete_events'|'publish_tracks'|'publish_events'|'delete_checkpoints'|'delete_checkpoint_conflicts'|'publish_checkpoints'|'finish',
 *     resume: 'range_restart'|'historical_prepare'|null,
 *     from_at: string,
 *     to_at: string,
 *     from_id: int|null,
 *     to_id: int|null,
 *     hidden_track_id: int,
 *     hidden_event_id: int,
 *     full_snapshot: bool,
 *     converged: bool,
 *     source_complete: bool,
 *     progress_source_id: int
 * }
 */
final class PdoTrackRepository
{
    private readonly string $tracksTable;
    private readonly string $trackPositionsTable;
    private readonly string $positionsTable;
    private readonly string $motionEventsTable;
    private readonly string $recomputeJobsTable;
    private readonly string $progressTable;
    private readonly string $checkpointsTable;
    private readonly string $devicesTable;
    private readonly string $deviceTrackConfigurationTable;
    private readonly PdoPositionReadRepository $positionReader;
    private readonly PdoTrackAdjustmentRepository $trackAdjustments;
    /** @var list<array{track_id: int, position_id: int, position_order: int}> */
    private array $pendingTrackPositions = [];
    /** @var array<int, array{device_id: int, end_position_id: int, end_at: string, updated_at: string, job_id: int, published: bool, manually_edited: bool, revision_increment: int}> */
    private array $pendingTrackUpdates = [];
    /** @var list<array{device_id: int, configuration_hash: string, configuration_json: string, source_position_id: int, cursor_measured_at: string, cursor_position_id: int, state_json: string, build_job_id: int, updated_at: string}> */
    private array $pendingCheckpoints = [];
    /** @var array<int, int> event id => job id */
    private array $pendingEventDeletes = [];
    /** @var array<int, int> track id => job id */
    private array $pendingTrackInvalidations = [];
    /** @var array<int, true> */
    private array $jobOwnedTracks = [];
    private bool $pendingManualTrackUpdate = false;
    /** @var list<array{id: int, revision: int, first_at: DateTimeImmutable|null}>|null */
    private ?array $manualRevisionTimeline = null;
    private ?int $manualRevisionDeviceId = null;

    public function __construct(
        private readonly PDO $pdo,
        TableNameResolver $tables,
        private readonly TransactionRunner $transactions = new TransactionRunner(),
        ?PdoPositionReadRepository $positionReader = null,
    ) {
        $this->tracksTable = $tables->resolve('tracks');
        $this->trackPositionsTable = $tables->resolve('track_positions');
        $this->positionsTable = $tables->resolve('positions');
        $this->motionEventsTable = $tables->resolve('motion_events');
        $this->recomputeJobsTable = $tables->resolve('tracking_recompute_jobs');
        $this->progressTable = $tables->resolve('tracking_device_progress');
        $this->checkpointsTable = $tables->resolve('tracking_motion_checkpoints');
        $this->devicesTable = $tables->resolve('devices');
        $this->deviceTrackConfigurationTable = $tables->resolve('device_track_configuration');
        $this->positionReader = $positionReader ?? new PdoPositionReadRepository($pdo, $tables);
        $this->trackAdjustments = new PdoTrackAdjustmentRepository($pdo, $tables);
    }

    public function transaction(callable $operation): mixed
    {
        return $this->transactions->run($this->pdo, $operation);
    }

    /** @param list<PositionValidationResult> $items */
    public function enqueueForIngest(int $deviceId, array $items, DateTimeImmutable $now, ?TrackRecomputeConfiguration $configuration = null): void
    {
        $times = [];
        foreach ($items as $item) {
            if (!$item->usablePosition || $item->measuredAt === null) {
                continue;
            }
            $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $item->measuredAt, new DateTimeZone('UTC'));
            if ($time !== false) {
                $times[] = $time;
            }
        }
        if ($times === []) {
            return;
        }
        $configuration ??= $this->configurationForDevice($deviceId);
        usort($times, static fn(DateTimeImmutable $left, DateTimeImmutable $right): int => $left <=> $right);
        $first = $times[0];
        $last = $times[count($times) - 1];
        $minimum = new DateTimeImmutable('0000-01-01T00:00:00.000Z');
        $maximum = new DateTimeImmutable('9999-12-31T23:59:59.999Z');
        $from = $configuration->maximumGapSeconds > $first->getTimestamp() - $minimum->getTimestamp() ? $minimum : $first->modify('-' . $configuration->maximumGapSeconds . ' seconds');
        $to = $configuration->maximumGapSeconds > $maximum->getTimestamp() - $last->getTimestamp() ? $maximum : $last->modify('+' . $configuration->maximumGapSeconds . ' seconds');
        $this->enqueueWork($deviceId, $from, $to, $configuration, $now, 'ingest', $first, $last);
    }

    public function enqueueRange(int $deviceId, DateTimeImmutable $from, DateTimeImmutable $to, TrackRecomputeConfiguration $configuration, DateTimeImmutable $now): void
    {
        $this->enqueueWork($deviceId, $from, $to, $configuration, $now, 'repair');
    }

    private function enqueueWork(int $deviceId, DateTimeImmutable $from, DateTimeImmutable $to, TrackRecomputeConfiguration $configuration, DateTimeImmutable $now, string $kind, ?DateTimeImmutable $inputFrom = null, ?DateTimeImmutable $inputTo = null): void
    {
        if ($to < $from) {
            throw new TrackException('recompute_range');
        }
        $configurationJson = json_encode([
            'maximum_gap_seconds' => $configuration->maximumGapSeconds,
            'minimum_movement_meters' => $configuration->minimumMovementMeters,
            'stillness_radius_meters' => $configuration->stillnessRadiusMeters,
            'confirmation_points' => $configuration->confirmationPoints,
            'stopped_seconds' => $configuration->stoppedSeconds,
            'algorithm_version' => $configuration->algorithmVersion,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $stateJson = json_encode($this->initialState(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->transactions->run($this->pdo, function () use ($deviceId, $from, $to, $configuration, $configurationJson, $stateJson, $now, $kind, $inputFrom, $inputTo): void {
            $device = $this->pdo->prepare('SELECT id FROM ' . $this->devicesTable . ' WHERE id = ? FOR UPDATE');
            $device->execute([$deviceId]);
            if ($device->fetchColumn() === false) {
                throw new TrackException('track_not_found');
            }
            $date = $this->format($now);
            $statement = $this->pdo->prepare(
                'INSERT INTO ' . $this->recomputeJobsTable . ' (device_id, from_at, to_at, cursor_measured_at, cursor_position_id, state, algorithm_version, configuration_json, state_json, error_message, attempt_count, created_at, updated_at, published_at, work_kind, configuration_sha256, input_from_at, input_to_at)'
                . ' VALUES (:device, :from_at, :to_at, NULL, NULL, \'pending\', :algorithm, :configuration, :state, NULL, 0, :created, :updated, NULL, :kind, :hash, :input_from, :input_to)',
            );
            $statement->execute([
                'device' => $deviceId,
                'from_at' => $this->format($from),
                'to_at' => $this->format($to),
                'algorithm' => $configuration->algorithmVersion,
                'configuration' => $configurationJson,
                'state' => $stateJson,
                'created' => $date,
                'updated' => $date,
                'kind' => $kind,
                'hash' => hash('sha256', $configurationJson, true),
                'input_from' => $inputFrom === null ? null : $this->format($inputFrom),
                'input_to' => $inputTo === null ? null : $this->format($inputTo),
            ]);
            $this->coalesceWaitingJobs($deviceId, $from, $to, $configurationJson);
        });
    }

    // Bounded metadata-only work under the device row lock. A worker repeats
    // this before calculation so transitive overlaps and legacy backlogs can
    // collapse across batches without making an upload transaction unbounded.
    private function coalesceWaitingJobs(int $deviceId, DateTimeImmutable $from, DateTimeImmutable $to, string $configurationJson): int
    {
        $query = $this->pdo->prepare(
            'SELECT id, from_at, to_at, work_kind, input_from_at, input_to_at FROM ' . $this->recomputeJobsTable . ' FORCE INDEX (idx_recompute_jobs_device_kind_state)'
            . ' WHERE device_id = :device AND state = \'pending\' AND attempt_count = 0'
            . ' AND cursor_position_id IS NULL AND cursor_measured_at IS NULL AND source_position_id IS NULL'
            . ' AND work_kind IN (\'ingest\', \'repair\') AND from_at <= :to AND to_at >= :from'
             . ' AND (configuration_sha256 = :hash OR configuration_sha256 IS NULL) AND BINARY configuration_json = :configuration AND BINARY state_json = :state'
            . ' ORDER BY created_at, id LIMIT 500 FOR UPDATE',
        );
        $query->execute([
            'device' => $deviceId, 'from' => $this->format($from), 'to' => $this->format($to),
            'hash' => hash('sha256', $configurationJson, true), 'configuration' => $configurationJson,
            'state' => json_encode($this->initialState(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ]);
        $jobs = [];
        while (($job = $this->fetch($query)) !== null) {
            $jobs[] = $job;
        }
        if (count($jobs) < 2) {
            return 0;
        }
        $from = $this->dateValue($jobs[0]['from_at']);
        $to = $this->dateValue($jobs[0]['to_at']);
        $kind = 'ingest';
        $inputFrom = null;
        $inputTo = null;
        foreach ($jobs as $job) {
            $from = min($from, $this->dateValue($job['from_at']));
            $to = max($to, $this->dateValue($job['to_at']));
            if ($job['work_kind'] === 'repair') {
                $kind = 'repair';
            }
            if ($job['input_from_at'] !== null && $job['input_to_at'] !== null) {
                $inputFrom = $inputFrom === null ? $this->dateValue($job['input_from_at']) : min($inputFrom, $this->dateValue($job['input_from_at']));
                $inputTo = $inputTo === null ? $this->dateValue($job['input_to_at']) : max($inputTo, $this->dateValue($job['input_to_at']));
            }
        }
        $id = $this->intValue($jobs[0]['id']);
        $update = $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET from_at = ?, to_at = ?, work_kind = ?, configuration_sha256 = ?, input_from_at = ?, input_to_at = ? WHERE id = ?');
        $update->execute([
            $this->format($from), $this->format($to), $kind, hash('sha256', $configurationJson, true),
            $kind === 'repair' || $inputFrom === null ? null : $this->format($inputFrom),
            $kind === 'repair' || $inputTo === null ? null : $this->format($inputTo), $id,
        ]);
        $ids = array_map(fn(array $job): int => $this->intValue($job['id']), array_slice($jobs, 1));
        $delete = $this->pdo->prepare('DELETE FROM ' . $this->recomputeJobsTable . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $delete->execute($ids);
        return count($ids);
    }

    /** @phpstan-impure
     *  @param list<int> $skipDeviceIds Devices already failed in this worker run.
     */
    public function processNextBatch(int $maxPoints = 500, ?DateTimeImmutable $now = null, array $skipDeviceIds = [], ?int $deadlineNanoseconds = null): TrackRecomputeProcessResult
    {
        if ($maxPoints < 1) {
            throw new TrackException('recompute_batch_size');
        }
        foreach ($skipDeviceIds as $id) {
            if (!is_int($id) || $id < 1) {
                throw new TrackException('recompute_device_id');
            }
        }
        $maxPoints = min(5000, $maxPoints);
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $jobId = null;
        $deviceId = null;
        $lockName = null;
        $previousAttemptCount = null;
        $legacyAdjustmentJob = false;
        $retryBefore = $this->format($now->modify('-60 seconds'));
        $this->resetMutationPlan();
        try {
            $claim = $this->claimNextDevice($skipDeviceIds, $deadlineNanoseconds, $retryBefore, $this->format($now));
            if ($claim === null) {
                return new TrackRecomputeProcessResult(null, 'idle', 0);
            }
            [$deviceId, $lockName] = $claim;
            $head = $this->pdo->prepare('SELECT * FROM ' . $this->recomputeJobsTable . ' WHERE device_id = ? AND state IN (\'pending\', \'running\', \'failed\') AND ' . $this->jobEligibilitySql() . ' ORDER BY ' . $this->jobPrioritySql() . ' DESC, created_at, id LIMIT 1');
            $head->execute([$deviceId, $retryBefore, $this->format($now)]);
            $candidate = $this->fetch($head);
            if ($candidate === null) {
                return new TrackRecomputeProcessResult(null, 'skipped', 0, deviceId: $deviceId);
            }
            $jobId = $this->intValue($candidate['id']);
            $previousAttemptCount = $this->intValue($candidate['attempt_count']);
            $legacyAdjustmentJob = $candidate['work_kind'] === 'adjustment';
            return $this->transactions->run($this->pdo, function () use ($maxPoints, $now, &$jobId, &$previousAttemptCount, $deviceId, $retryBefore): TrackRecomputeProcessResult {
                $deviceLock = $this->pdo->prepare('SELECT id FROM ' . $this->devicesTable . ' WHERE id = :device FOR UPDATE');
                $deviceLock->execute(['device' => $deviceId]);
                if ($deviceLock->fetchColumn() === false) {
                    return new TrackRecomputeProcessResult(null, 'skipped', 0, deviceId: $deviceId);
                }
                $jobQuery = $this->pdo->prepare('SELECT * FROM ' . $this->recomputeJobsTable . ' WHERE device_id = ? AND state IN (\'pending\', \'running\', \'failed\') AND ' . $this->jobEligibilitySql() . ' ORDER BY ' . $this->jobPrioritySql() . ' DESC, created_at ASC, id ASC LIMIT 1 FOR UPDATE');
                $jobQuery->execute([$deviceId, $retryBefore, $this->format($now)]);
                $job = $this->fetch($jobQuery);
                if ($job === null || $this->intValue($job['id']) !== $jobId) {
                    return new TrackRecomputeProcessResult(null, 'skipped', 0, deviceId: $deviceId);
                }
                $jobId = $this->intValue($job['id'] ?? null);
                $previousAttemptCount = $this->intValue($job['attempt_count'] ?? null);
                $configuration = null;
                $state = null;
                if ($job['work_kind'] !== 'adjustment') {
                    $configuration = $this->configuration($job['configuration_json'] ?? null);
                    $state = $this->state($job['state_json'] ?? null);
                }
                if ($job['state'] === 'pending' && $previousAttemptCount === 0 && in_array($job['work_kind'], ['ingest', 'repair'], true) &&
                    $this->coalesceWaitingJobs($deviceId, $this->dateValue($job['from_at']), $this->dateValue($job['to_at']), $this->stringValue($job['configuration_json'])) > 0) {
                    $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET updated_at = ? WHERE id = ?')->execute([$this->format($now), $jobId]);
                    return new TrackRecomputeProcessResult($jobId, 'pending', 0, deviceId: $deviceId);
                }
                $this->startRecomputeJob($jobId, $now);
                if ($job['work_kind'] === 'adjustment') {
                    return $this->trackAdjustments->excludeQueuedJob($job, $now);
                }
                if (!$configuration instanceof TrackRecomputeConfiguration || !is_array($state)) {
                    throw new TrackException('recompute_state');
                }
                if ($job['publication_state_json'] !== null) {
                    return $this->processPublicationBatch($job, $deviceId, $maxPoints, $now);
                }
                if ($job['source_position_id'] === null) {
                    if ($previousAttemptCount > 0 && !$this->isUnstartedJob($job, $deviceId, $state)) {
                        throw new TrackException('recompute_state');
                    }
                    $source = $this->pdo->prepare('SELECT COALESCE(MAX(id), 0) FROM ' . $this->positionsTable . ' WHERE device_id = ?');
                    $source->execute([$deviceId]);
                    $job['source_position_id'] = $this->intValue($source->fetchColumn());
                    $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET source_position_id = ? WHERE id = ?')->execute([$job['source_position_id'], $jobId]);
                }
                $sourcePositionId = $this->intValue($job['source_position_id']);
                if ($job['work_kind'] === 'repair' && $job['request_json'] === null && $previousAttemptCount === 0) {
                    $progress = $this->pdo->prepare('SELECT device_id FROM ' . $this->progressTable . ' WHERE device_id = ?');
                    $progress->execute([$deviceId]);
                    if ($progress->fetchColumn() !== false) {
                        $this->savePublicationState($jobId, $this->newDiscardState($job, 'historical_prepare'), $now);
                        return new TrackRecomputeProcessResult($jobId, 'pending', 0, deviceId: $deviceId);
                    }
                }
                if ($job['work_kind'] === 'repair' && $job['request_json'] !== null) {
                    return $this->processHistoricalRepair($job, $deviceId, $maxPoints, $configuration, $now);
                }
                if ($job['work_kind'] === 'ingest') {
                    return $this->processForwardBatch($job, $deviceId, $maxPoints, $configuration, $now);
                }
                $this->assertStatePoints($deviceId, $state, $sourcePositionId);
                $this->assertUnpublishedState($deviceId, $jobId, $state);
                $cursorMeasuredAt = ($job['cursor_measured_at'] ?? null) === null ? null : $this->dateValue($job['cursor_measured_at']);
                $cursorPositionId = ($job['cursor_position_id'] ?? null) === null ? null : $this->intValue($job['cursor_position_id']);
                $from = $this->dateValue($job['from_at'] ?? null);
                $to = $this->dateValue($job['to_at'] ?? null);
                // A delayed earlier request can publish a longer track between work steps.
                $rangeQuery = $this->pdo->prepare('SELECT MIN(start_at) AS start_at, MAX(end_at) AS end_at FROM ' . $this->tracksTable . ' WHERE device_id = :device AND build_job_id IS NULL AND pending_supersede_job_id IS NULL AND manually_edited = 0 AND status NOT IN (\'superseded\', \'invalid\') AND (start_at IS NULL OR start_at <= :to) AND (end_at IS NULL OR end_at >= :from)');
                do {
                    $previousFrom = $from;
                    $previousTo = $to;
                    $rangeQuery->execute(['device' => $deviceId, 'from' => $this->format($from), 'to' => $this->format($to)]);
                    $bounds = $this->fetch($rangeQuery);
                    if (($bounds['start_at'] ?? null) !== null) {
                        $from = min($from, $this->dateValue($bounds['start_at']));
                    }
                    if (($bounds['end_at'] ?? null) !== null) {
                        $to = max($to, $this->dateValue($bounds['end_at']));
                    }
                } while ($from != $previousFrom || $to != $previousTo);
                $rangeChanged = $this->format($from) !== $job['from_at'] || $this->format($to) !== $job['to_at'];
                if ($rangeChanged) {
                    $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET from_at = :from, to_at = :to WHERE id = :id')->execute(['from' => $this->format($from), 'to' => $this->format($to), 'id' => $jobId]);
                }
                $manualRanges = $this->manualProtectionRanges($deviceId, $from, $to);
                $manualSignature = $this->manualRevisionSignature($deviceId);
                if ($cursorPositionId !== null && ($rangeChanged || $state['manual_signature'] !== $manualSignature || !$state['context_complete'])) {
                    // Restart only this unpublished build after a range expansion or correction.
                    $this->savePublicationState($jobId, $this->newDiscardState($job, 'range_restart'), $now);
                    return new TrackRecomputeProcessResult($jobId, 'pending', 0, deviceId: $deviceId);
                }
                $state['manual_signature'] = $manualSignature;
                if ($rangeChanged) {
                    $state['context_complete'] = false;
                    $state['context_cursor'] = null;
                }
                $contextProcessed = 0;
                if (!$state['context_complete']) {
                    // A range boundary is not a physical stop. Find a real gap or
                    // the beginning of the measurements before replaying motion.
                    $context = $state['context_cursor'] === null
                        ? ($this->positionReader->historyAfter($deviceId, $from, $to, limit: 1, sourcePositionId: $sourcePositionId)->points[0] ?? null)
                        : $this->statePoint($state['context_cursor']);
                    $contextFrom = $from;
                    if ($context === null) {
                        $state['context_complete'] = true;
                    } else {
                        $contextPage = $this->positionReader->historyBefore($deviceId, $context->measuredAt, $context->id, $maxPoints, $sourcePositionId);
                        $this->assertMemoryReserve();
                        foreach ($contextPage->points as $point) {
                            ++$contextProcessed;
                            $gap = $context->measuredAt->getTimestamp() - $point->measuredAt->getTimestamp() + ((int) $context->measuredAt->format('v') - (int) $point->measuredAt->format('v')) / 1000;
                            if ($gap > $configuration->maximumGapSeconds) {
                                $state['context_complete'] = true;
                                break;
                            }
                            $from = min($from, $point->measuredAt);
                            $context = $point;
                        }
                        if (!$contextPage->hasMore) {
                            $state['context_complete'] = true;
                        }
                        $state['context_cursor'] = $state['context_complete'] ? null : $this->pointState($context);
                    }
                    if ($from != $contextFrom) {
                        $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET from_at = :from WHERE id = :id')->execute(['from' => $this->format($from), 'id' => $jobId]);
                    }
                    if (!$state['context_complete'] || $from != $contextFrom || $contextProcessed === $maxPoints) {
                        // The next step also rechecks complete overlapping tracks
                        // and manual ranges after the backward range expansion.
                        $this->updateRecomputeJobProgress($jobId, null, null, $state, $now);
                        return new TrackRecomputeProcessResult($jobId, 'pending', $contextProcessed);
                    }
                }
                $page = $this->positionReader->historyAfter($deviceId, $from, $to, $cursorMeasuredAt, $cursorPositionId, $maxPoints - $contextProcessed, $sourcePositionId);
                $this->assertMemoryReserve();
                $manualRangeIndex = 0;
                foreach ($page->points as $point) {
                    $protected = false;
                    while (isset($manualRanges[$manualRangeIndex])) {
                        $manualRange = $manualRanges[$manualRangeIndex];
                        $previous = $state['previous'] === null ? null : $this->statePoint($state['previous']);
                        if ($point->measuredAt < $manualRange['from']) {
                            break;
                        }
                        if ($previous !== null && $previous->measuredAt > $manualRange['to']) {
                            ++$manualRangeIndex;
                            continue;
                        }
                        if ($previous !== null) {
                            $this->finishSegment($jobId, $deviceId, $state, $configuration, $now, $previous, false);
                            $state['previous'] = null;
                            $state['movement_anchor'] = null;
                        }
                        if ($point->measuredAt <= $manualRange['to']) {
                            $protected = true;
                            break;
                        }
                        ++$manualRangeIndex;
                    }
                    if (!$protected) {
                        $this->processPoint($jobId, $deviceId, $point, $state, $configuration, $now, $sourcePositionId);
                        $this->saveMotionCheckpoint($jobId, $deviceId, $sourcePositionId, $state, $this->stringValue($job['configuration_json']), $now);
                    }
                }
                $processed = count($page->points);
                if ($page->hasMore) {
                    $last = $page->points[$processed - 1];
                    $this->flushMutationPlan();
                    $this->updateRecomputeJobProgress($jobId, $last->measuredAt, $last->id, $state, $now);
                    return new TrackRecomputeProcessResult($jobId, 'pending', $processed + $contextProcessed);
                }
                if ($processed > 0) {
                    $last = $page->points[$processed - 1];
                    $cursorMeasuredAt = $last->measuredAt;
                    $cursorPositionId = $last->id;
                }
                $fullSnapshot = $this->coversSourceSnapshot($deviceId, $from, $to, $sourcePositionId);
                $previous = $state['previous'];
                if (!$fullSnapshot && is_array($previous)) {
                    $this->finishSegment($jobId, $deviceId, $state, $configuration, $now, $this->statePoint($previous), false);
                }
                $this->flushMutationPlan();
                $this->discardDeviceProgress($deviceId, $jobId);
                $this->updateRecomputeJobProgress($jobId, $cursorMeasuredAt, $cursorPositionId, $state, $now);
                $this->savePublicationState($jobId, $this->newPublicationState('repair', $from, $to, null, null, $state, $configuration, $fullSnapshot, false), $now);
                return new TrackRecomputeProcessResult($jobId, 'pending', $processed + $contextProcessed);
            });
        } catch (Throwable $failure) {
            if ($jobId === null) {
                // Infrastructure/claim failures do not describe a failed job.
                throw $failure;
            }
            if ($previousAttemptCount !== null) {
                try {
                    $excludedReason = $this->corruptWorkReason($failure);
                    if ($excludedReason !== null && $deviceId !== null && $this->excludeCorruptJob($jobId, $deviceId, $previousAttemptCount, $excludedReason, $now)) {
                        return new TrackRecomputeProcessResult($jobId, 'excluded', 0, $excludedReason, $deviceId, false);
                    }
                    $retryReason = $failure instanceof TrackException ? $failure->reason : 'recompute_failed';
                    $this->recordRecomputeFailure($jobId, $previousAttemptCount, $retryReason, $now);
                } catch (Throwable) {
                    // A later worker can retry when failure recording also fails.
                }
            }
            $retryReason = $failure instanceof TrackException ? $failure->reason : 'recompute_failed';
            return new TrackRecomputeProcessResult($jobId, 'failed', 0, $retryReason, $deviceId, !$legacyAdjustmentJob);
        } finally {
            $this->resetMutationPlan();
            if ($lockName !== null) {
                $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
                $release->execute(['name' => $lockName]);
                if ((string) $release->fetchColumn() !== '1') {
                    throw new TrackException('recompute_lock_release');
                }
            }
        }
    }

    /** @return RecomputeState */
    private function initialState(): array
    {
        return [
            'previous' => null, 'motion_state' => 'stopped', 'movement_evidence_points' => 0,
            'movement_anchor' => null, 'stop_anchor' => null, 'current_track_id' => null,
            'current_distance_meters' => 0.0, 'current_position_order' => 0,
            'current_start_event_id' => null, 'manual_signature' => null,
            'context_complete' => false, 'context_cursor' => null,
        ];
    }

    /** @param array<string, mixed> $job
     *  @param RecomputeState $state
     */
    private function isUnstartedJob(array $job, int $deviceId, array $state): bool
    {
        if ($job['cursor_measured_at'] !== null || $job['cursor_position_id'] !== null || $job['request_json'] !== null || $job['publication_state_json'] !== null || !in_array($job['publication_ready'], [0, '0'], true) || $state !== $this->initialState()) {
            return false;
        }
        $query = $this->pdo->prepare('SELECT EXISTS(SELECT 1 FROM ' . $this->tracksTable . ' WHERE device_id = ? AND build_job_id = ?) OR EXISTS(SELECT 1 FROM ' . $this->motionEventsTable . ' WHERE device_id = ? AND build_job_id = ?) OR EXISTS(SELECT 1 FROM ' . $this->checkpointsTable . ' WHERE device_id = ? AND build_job_id = ?) OR EXISTS(SELECT 1 FROM ' . $this->progressTable . ' WHERE device_id = ? AND build_job_id = ?)');
        $query->execute([$deviceId, $job['id'], $deviceId, $job['id'], $deviceId, $job['id'], $deviceId, $job['id']]);
        return (int) $query->fetchColumn() === 0;
    }

    /** @param 'forward'|'repair'|'historical' $mode
     *  @param RecomputeState $state
     *  @return PublicationState
     */
    private function newPublicationState(string $mode, DateTimeImmutable $from, DateTimeImmutable $to, ?int $fromId, ?int $toId, array $state, TrackRecomputeConfiguration $configuration, bool $fullSnapshot, bool $converged, bool $sourceComplete = true, int $progressSourceId = 0): array
    {
        $candidate = $state['current_track_id'] !== null && ($state['current_start_event_id'] === null || $state['current_distance_meters'] < $configuration->minimumMovementMeters);
        return [
            'version' => 1,
            'mode' => $mode,
            'phase' => 'discard_members',
            'resume' => null,
            'from_at' => $this->format($from),
            'to_at' => $this->format($to),
            'from_id' => $fromId,
            'to_id' => $toId,
            'hidden_track_id' => $candidate ? $this->intValue($state['current_track_id']) : 0,
            'hidden_event_id' => $candidate && $state['current_start_event_id'] !== null ? $this->intValue($state['current_start_event_id']) : 0,
            'full_snapshot' => $fullSnapshot,
            'converged' => $converged,
            'source_complete' => $sourceComplete,
            'progress_source_id' => $progressSourceId,
        ];
    }

    /** @param array<string, mixed> $job
     *  @param 'range_restart'|'historical_prepare' $resume
     *  @return PublicationState
     */
    private function newDiscardState(array $job, string $resume): array
    {
        return [
            'version' => 1,
            'mode' => 'discard',
            'phase' => 'discard_checkpoints',
            'resume' => $resume,
            'from_at' => $this->stringValue($job['from_at']),
            'to_at' => $this->stringValue($job['to_at']),
            'from_id' => null,
            'to_id' => null,
            'hidden_track_id' => 0,
            'hidden_event_id' => 0,
            'full_snapshot' => false,
            'converged' => false,
            'source_complete' => false,
            'progress_source_id' => 0,
        ];
    }

    /** @param PublicationState $state */
    private function savePublicationState(int $jobId, array $state, DateTimeImmutable $now): void
    {
        $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET state = \'pending\', publication_state_json = ?, updated_at = ? WHERE id = ?')->execute([json_encode($state, JSON_THROW_ON_ERROR), $this->format($now), $jobId]);
    }

    /** @return PublicationState */
    private function publicationState(mixed $raw): array
    {
        $data = json_decode($this->stringValue($raw), true, flags: JSON_THROW_ON_ERROR);
        $phases = ['discard_checkpoints', 'discard_events', 'discard_all_members', 'discard_all_tracks', 'discard_finish', 'discard_members', 'discard_tracks', 'reserve_tracks', 'mark_events', 'gate', 'finalize_tracks', 'delete_events', 'publish_tracks', 'publish_events', 'delete_checkpoints', 'delete_checkpoint_conflicts', 'publish_checkpoints', 'finish'];
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || !in_array($data['mode'] ?? null, ['discard', 'forward', 'repair', 'historical'], true) || !in_array($data['phase'] ?? null, $phases, true)
            || !array_key_exists('resume', $data) || !in_array($data['resume'], [null, 'range_restart', 'historical_prepare'], true)
            || !is_string($data['from_at'] ?? null) || !is_string($data['to_at'] ?? null) || $data['from_at'] > $data['to_at']
            || !array_key_exists('from_id', $data) || !array_key_exists('to_id', $data)
            || !is_int($data['hidden_track_id'] ?? null) || $data['hidden_track_id'] < 0
            || !is_int($data['hidden_event_id'] ?? null) || $data['hidden_event_id'] < 0
            || !is_bool($data['full_snapshot'] ?? null) || !is_bool($data['converged'] ?? null) || !is_bool($data['source_complete'] ?? null)
            || !is_int($data['progress_source_id'] ?? null) || $data['progress_source_id'] < 0) {
            throw new TrackException('recompute_state');
        }
        $fromId = $data['from_id'];
        $toId = $data['to_id'];
        if (($fromId !== null && (!is_int($fromId) || $fromId < 1)) || ($toId !== null && (!is_int($toId) || $toId < 1)) || ($data['converged'] && $toId === null)) {
            throw new TrackException('recompute_state');
        }
        if (($data['mode'] === 'discard') !== ($data['resume'] !== null)) {
            throw new TrackException('recompute_state');
        }
        return ['version' => 1, 'mode' => $data['mode'], 'phase' => $data['phase'], 'resume' => $data['resume'], 'from_at' => $data['from_at'], 'to_at' => $data['to_at'], 'from_id' => $fromId, 'to_id' => $toId, 'hidden_track_id' => $data['hidden_track_id'], 'hidden_event_id' => $data['hidden_event_id'], 'full_snapshot' => $data['full_snapshot'], 'converged' => $data['converged'], 'source_complete' => $data['source_complete'], 'progress_source_id' => $data['progress_source_id']];
    }

    /** @param list<mixed> $parameters
     *  @return array{list<int>, bool}
     */
    private function publicationIdsPage(string $sql, array $parameters, int $limit): array
    {
        $query = $this->pdo->prepare($sql . ' LIMIT ' . ($limit + 1));
        $query->execute($parameters);
        $raw = $query->fetchAll(PDO::FETCH_COLUMN);
        $ids = [];
        foreach (array_slice($raw, 0, $limit) as $id) {
            $ids[] = $this->intValue($id);
        }
        return [$ids, count($raw) > $limit];
    }

    /** @param PublicationState $state
     *  @return array{string, list<int|string>}
     */
    private function publicationTrackBounds(array $state): array
    {
        if ($state['mode'] === 'repair') {
            return ['(start_at IS NULL OR start_at <= ?) AND (end_at IS NULL OR end_at >= ?)', [$state['to_at'], $state['from_at']]];
        }
        $right = $state['converged'] ? '(start_at < ? OR (start_at = ? AND start_position_id < ?))' : 'start_at <= ?';
        $parameters = $state['converged'] ? [$state['to_at'], $state['to_at'], $this->intValue($state['to_id'])] : [$state['to_at']];
        $left = $state['from_id'] === null ? 'end_at >= ?' : '(end_at > ? OR (end_at = ? AND end_position_id > ?))';
        array_push($parameters, $state['from_at']);
        if ($state['from_id'] !== null) {
            array_push($parameters, $state['from_at'], $state['from_id']);
        }
        return ['(start_at IS NULL OR ' . $right . ') AND (end_at IS NULL OR ' . $left . ')', $parameters];
    }

    /** @param PublicationState $state
     *  @return array{string, list<int|string>}
     */
    private function publicationEventBounds(array $state, string $timeColumn = 'event_at', string $idColumn = 'position_id'): array
    {
        if ($state['mode'] === 'repair') {
            return [$timeColumn . ' >= ? AND ' . $timeColumn . ' <= ?', [$state['from_at'], $state['to_at']]];
        }
        $left = $state['from_id'] === null ? $timeColumn . ' >= ?' : '(' . $timeColumn . ' > ? OR (' . $timeColumn . ' = ? AND ' . $idColumn . ' > ?))';
        $parameters = [$state['from_at']];
        if ($state['from_id'] !== null) {
            array_push($parameters, $state['from_at'], $state['from_id']);
        }
        $right = $state['to_id'] === null ? $timeColumn . ' <= ?' : '(' . $timeColumn . ' < ? OR (' . $timeColumn . ' = ? AND ' . $idColumn . ' <= ?))';
        $parameters[] = $state['to_at'];
        if ($state['to_id'] !== null) {
            array_push($parameters, $state['to_at'], $state['to_id']);
        }
        return [$left . ' AND ' . $right, $parameters];
    }

    /** @param array<string, mixed> $job */
    private function processPublicationBatch(array $job, int $deviceId, int $limit, DateTimeImmutable $now): TrackRecomputeProcessResult
    {
        $jobId = $this->intValue($job['id']);
        $state = $this->publicationState($job['publication_state_json']);
        if ($state['mode'] === 'discard') {
            return $this->processDiscardBatch($job, $deviceId, $state, $limit, $now);
        }
        $readyValue = $job['publication_ready'] ?? null;
        if (!in_array($readyValue, [0, '0', 1, '1'], true)) {
            throw new TrackException('recompute_state');
        }
        $ready = (int) $readyValue;
        $afterGate = in_array($state['phase'], ['finalize_tracks', 'delete_events', 'publish_tracks', 'publish_events', 'delete_checkpoints', 'delete_checkpoint_conflicts', 'publish_checkpoints', 'finish'], true);
        if (($ready === 1) !== $afterGate) {
            throw new TrackException('recompute_state');
        }
        $pending = function () use ($jobId, $deviceId, &$state, $now): TrackRecomputeProcessResult {
            $this->savePublicationState($jobId, $state, $now);
            return new TrackRecomputeProcessResult($jobId, 'pending', 0, deviceId: $deviceId);
        };

        if ($state['phase'] === 'discard_members') {
            $query = $this->pdo->prepare('SELECT tp.track_id, tp.position_id FROM ' . $this->trackPositionsTable . ' tp INNER JOIN ' . $this->tracksTable . ' t ON t.id = tp.track_id WHERE t.device_id = ? AND t.build_job_id = ? AND t.status = \'invalid\' ORDER BY tp.track_id, tp.position_id LIMIT ' . ($limit + 1));
            $query->execute([$deviceId, $jobId]);
            $rows = $query->fetchAll(PDO::FETCH_ASSOC);
            $delete = $this->pdo->prepare('DELETE FROM ' . $this->trackPositionsTable . ' WHERE track_id = ? AND position_id = ?');
            foreach (array_slice($rows, 0, $limit) as $row) {
                if (!is_array($row)) {
                    throw new TrackException('recompute_state');
                }
                $delete->execute([$this->intValue($row['track_id'] ?? null), $this->intValue($row['position_id'] ?? null)]);
            }
            if (count($rows) <= $limit) {
                $state['phase'] = 'discard_tracks';
            }
            return $pending();
        }
        if ($state['phase'] === 'discard_tracks') {
            [$ids, $more] = $this->publicationIdsPage('SELECT id FROM ' . $this->tracksTable . ' WHERE device_id = ? AND build_job_id = ? AND status = \'invalid\' ORDER BY id', [$deviceId, $jobId], $limit);
            $delete = $this->pdo->prepare('DELETE FROM ' . $this->tracksTable . ' WHERE id = ? AND device_id = ? AND build_job_id = ? AND status = \'invalid\'');
            foreach ($ids as $id) {
                $delete->execute([$id, $deviceId, $jobId]);
                if ($delete->rowCount() !== 1) {
                    throw new TrackException('recompute_state');
                }
            }
            if (!$more) {
                $state['phase'] = $state['mode'] === 'forward' ? 'gate' : 'reserve_tracks';
            }
            return $pending();
        }
        if ($state['phase'] === 'reserve_tracks') {
            [$bounds, $boundParameters] = $this->publicationTrackBounds($state);
            [$ids, $more] = $this->publicationIdsPage('SELECT id FROM ' . $this->tracksTable . ' WHERE device_id = ? AND build_job_id IS NULL AND pending_supersede_job_id IS NULL AND manually_edited = 0 AND status NOT IN (\'superseded\', \'invalid\') AND ' . $bounds . ' ORDER BY id', [$deviceId, ...$boundParameters], $limit);
            $reserve = $this->pdo->prepare('UPDATE ' . $this->tracksTable . ' SET pending_supersede_job_id = ? WHERE id = ? AND device_id = ? AND build_job_id IS NULL AND pending_supersede_job_id IS NULL AND manually_edited = 0 AND status NOT IN (\'superseded\', \'invalid\')');
            foreach ($ids as $id) {
                $reserve->execute([$jobId, $id, $deviceId]);
                if ($reserve->rowCount() !== 1) {
                    throw new TrackException('recompute_state');
                }
            }
            if (!$more) {
                $state['phase'] = 'mark_events';
            }
            return $pending();
        }
        if ($state['phase'] === 'mark_events') {
            [$bounds, $boundParameters] = $this->publicationEventBounds($state);
            [$ids, $more] = $this->publicationIdsPage('SELECT id FROM ' . $this->motionEventsTable . ' WHERE device_id = ? AND build_job_id IS NULL AND pending_delete_job_id IS NULL AND source = \'automatic\' AND ' . $bounds . ' ORDER BY id', [$deviceId, ...$boundParameters], $limit);
            $mark = $this->pdo->prepare('UPDATE ' . $this->motionEventsTable . ' SET pending_delete_job_id = ? WHERE id = ? AND device_id = ? AND build_job_id IS NULL AND pending_delete_job_id IS NULL AND source = \'automatic\'');
            foreach ($ids as $id) {
                $mark->execute([$jobId, $id, $deviceId]);
                if ($mark->rowCount() !== 1) {
                    throw new TrackException('recompute_state');
                }
            }
            if (!$more) {
                $state['phase'] = 'gate';
            }
            return $pending();
        }
        if ($state['phase'] === 'gate') {
            $gate = $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET publication_ready = 1 WHERE id = ? AND device_id = ? AND publication_ready = 0 AND publication_state_json IS NOT NULL');
            $gate->execute([$jobId, $deviceId]);
            if ($gate->rowCount() !== 1) {
                throw new TrackException('recompute_state');
            }
            $state['phase'] = $state['mode'] === 'forward' ? 'publish_tracks' : 'finalize_tracks';
            return $pending();
        }
        if ($state['phase'] === 'finalize_tracks') {
            [$ids, $more] = $this->publicationIdsPage('SELECT id FROM ' . $this->tracksTable . ' WHERE device_id = ? AND pending_supersede_job_id = ? ORDER BY id', [$deviceId, $jobId], $limit);
            $finalize = $this->pdo->prepare('UPDATE ' . $this->tracksTable . ' SET status = \'superseded\', revision = revision + 1, pending_supersede_job_id = NULL, updated_at = ? WHERE id = ? AND device_id = ? AND pending_supersede_job_id = ?');
            foreach ($ids as $id) {
                $finalize->execute([$this->format($now), $id, $deviceId, $jobId]);
                if ($finalize->rowCount() !== 1) {
                    throw new TrackException('recompute_state');
                }
            }
            if (!$more) {
                $state['phase'] = 'delete_events';
            }
            return $pending();
        }
        if ($state['phase'] === 'delete_events') {
            [$ids, $more] = $this->publicationIdsPage('SELECT id FROM ' . $this->motionEventsTable . ' WHERE device_id = ? AND pending_delete_job_id = ? ORDER BY id', [$deviceId, $jobId], $limit);
            $delete = $this->pdo->prepare('DELETE FROM ' . $this->motionEventsTable . ' WHERE id = ? AND device_id = ? AND pending_delete_job_id = ?');
            foreach ($ids as $id) {
                $delete->execute([$id, $deviceId, $jobId]);
            }
            if (!$more) {
                $state['phase'] = 'publish_tracks';
            }
            return $pending();
        }
        if ($state['phase'] === 'publish_tracks') {
            $hidden = $state['hidden_track_id'];
            [$ids, $more] = $this->publicationIdsPage('SELECT id FROM ' . $this->tracksTable . ' WHERE device_id = ? AND build_job_id = ?' . ($hidden === 0 ? '' : ' AND id <> ?') . ' ORDER BY id', $hidden === 0 ? [$deviceId, $jobId] : [$deviceId, $jobId, $hidden], $limit);
            $publish = $this->pdo->prepare('UPDATE ' . $this->tracksTable . ' SET build_job_id = NULL, updated_at = ? WHERE id = ? AND device_id = ? AND build_job_id = ?');
            foreach ($ids as $id) {
                $publish->execute([$this->format($now), $id, $deviceId, $jobId]);
            }
            if (!$more) {
                $state['phase'] = 'publish_events';
            }
            return $pending();
        }
        if ($state['phase'] === 'publish_events') {
            $hidden = $state['hidden_event_id'];
            [$ids, $more] = $this->publicationIdsPage('SELECT id FROM ' . $this->motionEventsTable . ' WHERE device_id = ? AND build_job_id = ?' . ($hidden === 0 ? '' : ' AND id <> ?') . ' ORDER BY id', $hidden === 0 ? [$deviceId, $jobId] : [$deviceId, $jobId, $hidden], $limit);
            $publish = $this->pdo->prepare('UPDATE ' . $this->motionEventsTable . ' SET build_job_id = NULL WHERE id = ? AND device_id = ? AND build_job_id = ?');
            foreach ($ids as $id) {
                $publish->execute([$id, $deviceId, $jobId]);
            }
            if (!$more) {
                $state['phase'] = $state['mode'] === 'forward' ? 'delete_checkpoint_conflicts' : 'delete_checkpoints';
            }
            return $pending();
        }
        if ($state['phase'] === 'delete_checkpoints') {
            $configurationHash = hash('sha256', $this->stringValue($job['configuration_json']), true);
            [$bounds, $boundParameters] = $this->publicationEventBounds($state, 'cursor_measured_at', 'cursor_position_id');
            [$ids, $more] = $this->publicationIdsPage('SELECT id FROM ' . $this->checkpointsTable . ' WHERE device_id = ? AND configuration_sha256 = ? AND build_job_id IS NULL AND ' . $bounds . ' ORDER BY id', [$deviceId, $configurationHash, ...$boundParameters], $limit);
            $delete = $this->pdo->prepare('DELETE FROM ' . $this->checkpointsTable . ' WHERE id = ? AND device_id = ? AND build_job_id IS NULL');
            foreach ($ids as $id) {
                $delete->execute([$id, $deviceId]);
            }
            if (!$more) {
                $state['phase'] = 'delete_checkpoint_conflicts';
            }
            return $pending();
        }
        if ($state['phase'] === 'delete_checkpoint_conflicts') {
            [$ids, $more] = $this->publicationIdsPage('SELECT old.id FROM ' . $this->checkpointsTable . ' old INNER JOIN ' . $this->checkpointsTable . ' staged ON staged.device_id = old.device_id AND staged.configuration_sha256 = old.configuration_sha256 AND staged.cursor_position_id = old.cursor_position_id WHERE old.device_id = ? AND old.build_job_id IS NULL AND staged.build_job_id = ? ORDER BY old.id', [$deviceId, $jobId], $limit);
            $delete = $this->pdo->prepare('DELETE FROM ' . $this->checkpointsTable . ' WHERE id = ? AND device_id = ? AND build_job_id IS NULL');
            foreach ($ids as $id) {
                $delete->execute([$id, $deviceId]);
            }
            if (!$more) {
                $state['phase'] = 'publish_checkpoints';
            }
            return $pending();
        }
        if ($state['phase'] === 'publish_checkpoints') {
            [$ids, $more] = $this->publicationIdsPage('SELECT id FROM ' . $this->checkpointsTable . ' WHERE device_id = ? AND build_job_id = ? ORDER BY id', [$deviceId, $jobId], $limit);
            $publish = $this->pdo->prepare('UPDATE ' . $this->checkpointsTable . ' SET build_job_id = NULL, publication_key = 0 WHERE id = ? AND device_id = ? AND build_job_id = ?');
            foreach ($ids as $id) {
                $publish->execute([$id, $deviceId, $jobId]);
            }
            if (!$more) {
                $state['phase'] = 'finish';
            }
            return $pending();
        }
        return $this->finishPublication($job, $deviceId, $state, $now);
    }

    /** @param array<string, mixed> $job
     *  @param PublicationState $state
     */
    private function processDiscardBatch(array $job, int $deviceId, array &$state, int $limit, DateTimeImmutable $now): TrackRecomputeProcessResult
    {
        $jobId = $this->intValue($job['id']);
        $pending = function () use ($jobId, $deviceId, &$state, $now): TrackRecomputeProcessResult {
            $this->savePublicationState($jobId, $state, $now);
            return new TrackRecomputeProcessResult($jobId, 'pending', 0, deviceId: $deviceId);
        };
        if ($state['phase'] === 'discard_checkpoints') {
            [$ids, $more] = $this->publicationIdsPage('SELECT id FROM ' . $this->checkpointsTable . ' WHERE device_id = ? AND build_job_id = ? ORDER BY id', [$deviceId, $jobId], $limit);
            $delete = $this->pdo->prepare('DELETE FROM ' . $this->checkpointsTable . ' WHERE id = ? AND device_id = ? AND build_job_id = ?');
            foreach ($ids as $id) {
                $delete->execute([$id, $deviceId, $jobId]);
            }
            if (!$more) {
                $state['phase'] = 'discard_events';
            }
            return $pending();
        }
        if ($state['phase'] === 'discard_events') {
            [$ids, $more] = $this->publicationIdsPage('SELECT id FROM ' . $this->motionEventsTable . ' WHERE device_id = ? AND build_job_id = ? ORDER BY id', [$deviceId, $jobId], $limit);
            $delete = $this->pdo->prepare('DELETE FROM ' . $this->motionEventsTable . ' WHERE id = ? AND device_id = ? AND build_job_id = ?');
            foreach ($ids as $id) {
                $delete->execute([$id, $deviceId, $jobId]);
            }
            if (!$more) {
                $state['phase'] = 'discard_all_members';
            }
            return $pending();
        }
        if ($state['phase'] === 'discard_all_members') {
            $query = $this->pdo->prepare('SELECT tp.track_id, tp.position_id FROM ' . $this->trackPositionsTable . ' tp INNER JOIN ' . $this->tracksTable . ' t ON t.id = tp.track_id WHERE t.device_id = ? AND t.build_job_id = ? ORDER BY tp.track_id, tp.position_id LIMIT ' . ($limit + 1));
            $query->execute([$deviceId, $jobId]);
            $rows = $query->fetchAll(PDO::FETCH_ASSOC);
            $delete = $this->pdo->prepare('DELETE FROM ' . $this->trackPositionsTable . ' WHERE track_id = ? AND position_id = ?');
            foreach (array_slice($rows, 0, $limit) as $row) {
                if (!is_array($row)) {
                    throw new TrackException('recompute_state');
                }
                $delete->execute([$this->intValue($row['track_id'] ?? null), $this->intValue($row['position_id'] ?? null)]);
            }
            if (count($rows) <= $limit) {
                $state['phase'] = 'discard_all_tracks';
            }
            return $pending();
        }
        if ($state['phase'] === 'discard_all_tracks') {
            [$ids, $more] = $this->publicationIdsPage('SELECT id FROM ' . $this->tracksTable . ' WHERE device_id = ? AND build_job_id = ? ORDER BY id', [$deviceId, $jobId], $limit);
            $delete = $this->pdo->prepare('DELETE FROM ' . $this->tracksTable . ' WHERE id = ? AND device_id = ? AND build_job_id = ?');
            foreach ($ids as $id) {
                $delete->execute([$id, $deviceId, $jobId]);
            }
            if (!$more) {
                $state['phase'] = 'discard_finish';
            }
            return $pending();
        }
        if ($state['phase'] !== 'discard_finish' || $state['resume'] === null) {
            throw new TrackException('recompute_state');
        }
        if ($state['resume'] === 'historical_prepare') {
            $this->prepareHistoricalRepairAfterCleanup($job, $deviceId, $now);
            return new TrackRecomputeProcessResult($jobId, 'pending', 0, deviceId: $deviceId);
        }
        $initial = $this->initialState();
        $parameters = ['state' => json_encode($initial, JSON_THROW_ON_ERROR), 'updated' => $this->format($now), 'id' => $jobId];
        $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET state = \'pending\', cursor_measured_at = NULL, cursor_position_id = NULL, state_json = :state, publication_ready = 0, publication_state_json = NULL, updated_at = :updated WHERE id = :id')->execute($parameters);
        return new TrackRecomputeProcessResult($jobId, 'pending', 0, deviceId: $deviceId);
    }

    /** @param array<string, mixed> $job
     *  @param PublicationState $publication
     */
    private function finishPublication(array $job, int $deviceId, array $publication, DateTimeImmutable $now): TrackRecomputeProcessResult
    {
        $jobId = $this->intValue($job['id']);
        $sourceId = $this->intValue($job['source_position_id']);
        $state = $this->state($job['state_json']);
        $cursorAt = $job['cursor_measured_at'] === null ? null : $this->dateValue($job['cursor_measured_at']);
        $cursorId = $job['cursor_position_id'] === null ? null : $this->intValue($job['cursor_position_id']);
        $configurationJson = $this->stringValue($job['configuration_json']);
        if ($publication['mode'] === 'forward') {
            $this->saveDeviceProgress($deviceId, $jobId, $publication['progress_source_id'], $cursorAt, $cursorId, $state, $configurationJson, $now);
            if ($publication['source_complete']) {
                $this->finishRecomputeJob($jobId, $now);
                return new TrackRecomputeProcessResult($jobId, 'published', 0, deviceId: $deviceId);
            }
            $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET state = \'pending\', publication_ready = 0, publication_state_json = NULL, updated_at = ? WHERE id = ?')->execute([$this->format($now), $jobId]);
            return new TrackRecomputeProcessResult($jobId, 'pending', 0, deviceId: $deviceId);
        }
        if ($publication['mode'] === 'historical' && $publication['converged']) {
            $tailQuery = $this->pdo->prepare('SELECT * FROM ' . $this->progressTable . ' WHERE device_id = ?');
            $tailQuery->execute([$deviceId]);
            $tail = $this->fetch($tailQuery);
            $metadata = json_decode($this->stringValue($job['request_json']), true, flags: JSON_THROW_ON_ERROR);
            if ($tail === null || !is_array($metadata) || !is_string($metadata['manual_signature'] ?? null) || $tail['cursor_measured_at'] === null) {
                throw new TrackException('recompute_state');
            }
            $tailState = $this->state($tail['state_json']);
            $tailState['manual_signature'] = $metadata['manual_signature'];
            if (!$this->bindProgressState($deviceId, $jobId, $tail, $tailState, $sourceId)) {
                throw new TrackException('recompute_state');
            }
            $tailAt = $this->dateValue($tail['cursor_measured_at']);
            $tailId = $tail['cursor_position_id'] === null ? null : $this->intValue($tail['cursor_position_id']);
            $this->saveDeviceProgress($deviceId, $jobId, $sourceId, $tailAt, $tailId, $tailState, $configurationJson, $now);
            $this->updateRecomputeJobProgress($jobId, $tailAt, $tailId, $tailState, $now);
            $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET state = \'pending\', work_kind = \'ingest\', request_json = NULL, input_from_at = ?, input_to_at = ?, publication_ready = 0, publication_state_json = NULL WHERE id = ?')->execute([$publication['from_at'], max($publication['to_at'], $this->stringValue($tail['cursor_measured_at'])), $jobId]);
            return new TrackRecomputeProcessResult($jobId, 'pending', 0, deviceId: $deviceId);
        }
        if ($publication['mode'] === 'historical' || $publication['full_snapshot']) {
            $this->saveDeviceProgress($deviceId, $jobId, $sourceId, $cursorAt, $cursorId, $state, $configurationJson, $now);
        }
        $this->finishRecomputeJob($jobId, $now);
        return new TrackRecomputeProcessResult($jobId, 'published', 0, deviceId: $deviceId);
    }

    /** @return list<array{from: DateTimeImmutable, to: DateTimeImmutable}> */
    private function manualProtectionRanges(int $deviceId, ?DateTimeImmutable $from = null, ?DateTimeImmutable $to = null): array
    {
        if (($from === null) !== ($to === null)) {
            throw new TrackException('recompute_range');
        }
        $bounds = $from === null ? '' : ' HAVING MIN(p.measured_at) <= :to AND MAX(p.measured_at) >= :from';
        $query = $this->pdo->prepare('SELECT MIN(p.measured_at) AS first_at, MAX(p.measured_at) AS last_at FROM ' . $this->tracksTable . ' t INNER JOIN ' . $this->trackPositionsTable . ' tp ON tp.track_id = t.id INNER JOIN ' . $this->positionsTable . ' p ON p.id = tp.position_id WHERE t.device_id = :device AND t.build_job_id IS NULL AND t.pending_supersede_job_id IS NULL AND t.manually_edited = 1 AND t.status <> \'superseded\' GROUP BY t.id, t.revision' . $bounds . ' ORDER BY first_at, last_at');
        $parameters = ['device' => $deviceId];
        if ($from !== null && $to !== null) {
            $parameters['from'] = $this->format($from);
            $parameters['to'] = $this->format($to);
        }
        $query->execute($parameters);
        /** @var list<array{from: DateTimeImmutable, to: DateTimeImmutable}> $ranges */
        $ranges = [];
        while (($row = $this->fetch($query)) !== null) {
            $next = ['from' => $this->dateValue($row['first_at']), 'to' => $this->dateValue($row['last_at'])];
            $last = count($ranges) - 1;
            if ($last >= 0 && $next['from'] <= $ranges[$last]['to']) {
                $ranges[$last]['to'] = max($ranges[$last]['to'], $next['to']);
                continue;
            }
            $ranges[] = $next;
            if ((count($ranges) & 127) === 0) {
                $this->assertMemoryReserve();
            }
        }
        return $ranges;
    }

    private function manualRevisionSignature(int $deviceId, ?DateTimeImmutable $through = null): string
    {
        if ($this->manualRevisionTimeline === null || $this->manualRevisionDeviceId !== $deviceId) {
            $query = $this->pdo->prepare('SELECT t.id, t.revision, MIN(p.measured_at) AS first_at FROM ' . $this->tracksTable . ' t LEFT JOIN ' . $this->trackPositionsTable . ' tp ON tp.track_id = t.id LEFT JOIN ' . $this->positionsTable . ' p ON p.id = tp.position_id WHERE t.device_id = ? AND t.build_job_id IS NULL AND t.pending_supersede_job_id IS NULL AND t.manually_edited = 1 AND t.status <> \'superseded\' GROUP BY t.id, t.revision ORDER BY t.id');
            $query->execute([$deviceId]);
            $this->manualRevisionTimeline = [];
            while (($row = $this->fetch($query)) !== null) {
                $this->manualRevisionTimeline[] = [
                    'id' => $this->intValue($row['id']),
                    'revision' => $this->intValue($row['revision']),
                    'first_at' => $row['first_at'] === null ? null : $this->dateValue($row['first_at']),
                ];
                if ((count($this->manualRevisionTimeline) & 127) === 0) {
                    $this->assertMemoryReserve();
                }
            }
            $this->manualRevisionDeviceId = $deviceId;
        }
        $hash = hash_init('sha256');
        hash_update($hash, '[');
        $first = true;
        $timeline = $this->manualRevisionTimeline ?? throw new TrackException('recompute_state');
        foreach ($timeline as $row) {
            if ($through === null || ($row['first_at'] !== null && $row['first_at'] <= $through)) {
                if (!$first) {
                    hash_update($hash, ',');
                }
                hash_update($hash, json_encode([$row['id'], $row['revision']], JSON_THROW_ON_ERROR));
                $first = false;
            }
        }
        hash_update($hash, ']');
        return hash_final($hash);
    }

    /** @param array<string, mixed> $job */
    private function processForwardBatch(array &$job, int $deviceId, int $maxPoints, TrackRecomputeConfiguration $configuration, DateTimeImmutable $now): TrackRecomputeProcessResult
    {
        $jobId = $this->intValue($job['id']);
        $sourceId = $this->intValue($job['source_position_id']);
        $configurationJson = $this->stringValue($job['configuration_json']);
        $query = $this->pdo->prepare('SELECT * FROM ' . $this->progressTable . ' WHERE device_id = ?');
        $query->execute([$deviceId]);
        $progress = $this->fetch($query);
        $state = $this->initialState();
        $cursorAt = null;
        $cursorId = null;
        $baseSource = 0;
        $manualSignature = $this->manualRevisionSignature($deviceId);
        $usable = true;
        if ($progress !== null) {
            $storedConfiguration = $this->stringValue($progress['configuration_json']);
            if (!hash_equals(hash('sha256', $storedConfiguration, true), $this->stringValue($progress['configuration_sha256']))) {
                throw new TrackException('recompute_state');
            }
            $usable = $this->intValue($progress['checkpoint_version']) === 1;
            $state = $this->state($progress['state_json']);
            $cursorAt = $progress['cursor_measured_at'] === null ? null : $this->dateValue($progress['cursor_measured_at']);
            $cursorId = $progress['cursor_position_id'] === null ? null : $this->intValue($progress['cursor_position_id']);
            $baseSource = $this->intValue($progress['source_position_id']);
            if ($sourceId < $baseSource) {
                throw new TrackException('recompute_state');
            }
            $continuing = $progress['build_job_id'] !== null && $this->intValue($progress['build_job_id']) === $jobId;
            if ($continuing && ($job['cursor_measured_at'] !== $progress['cursor_measured_at'] || $job['cursor_position_id'] !== $progress['cursor_position_id'] || $this->state($job['state_json']) !== $state)) {
                throw new TrackException('recompute_state');
            }
            if (!$continuing && $cursorAt !== null) {
                $late = $this->pdo->prepare('SELECT id FROM ' . $this->positionsTable . ' WHERE device_id = ? AND id > ? AND id <= ? AND usable_position = 1 AND measured_at <= ? LIMIT 1');
                $late->execute([$deviceId, $baseSource, $sourceId, $this->format($cursorAt)]);
                $usable = $usable && $late->fetchColumn() === false;
            }
            $usable = $usable && $state['manual_signature'] === $manualSignature;
            if ($usable) {
                $usable = $this->bindProgressState($deviceId, $jobId, $progress, $state, $sourceId);
            }
        } else {
            $existing = $this->pdo->prepare('SELECT EXISTS(SELECT 1 FROM ' . $this->tracksTable . ' t WHERE t.device_id = ? AND ' . $this->publishedTrackSql('t') . ') OR EXISTS(SELECT 1 FROM ' . $this->motionEventsTable . ' WHERE device_id = ?)');
            $existing->execute([$deviceId, $deviceId]);
            $usable = (int) $existing->fetchColumn() === 0;
        }
        if (!$usable) {
            $this->savePublicationState($jobId, $this->newDiscardState($job, 'historical_prepare'), $now);
            return new TrackRecomputeProcessResult($jobId, 'pending', 0, deviceId: $deviceId);
        }
        $state['context_complete'] = true;
        $state['context_cursor'] = null;
        $state['manual_signature'] = $manualSignature;
        $page = $this->positionReader->historyAfter($deviceId, new DateTimeImmutable('0000-01-01T00:00:00.000Z'), new DateTimeImmutable('9999-12-31T23:59:59.999Z'), $cursorAt, $cursorId, $maxPoints, $sourceId);
        $this->assertMemoryReserve();
        foreach ($page->points as $point) {
            $this->processPoint($jobId, $deviceId, $point, $state, $configuration, $now, $sourceId);
            $this->saveMotionCheckpoint($jobId, $deviceId, $sourceId, $state, $configurationJson, $now);
        }
        $manualTrackChanged = $this->flushMutationPlan();
        if ($manualTrackChanged) {
            $state['manual_signature'] = $this->manualRevisionSignature($deviceId);
        }
        $count = count($page->points);
        if ($count > 0) {
            $last = $page->points[$count - 1];
            $cursorAt = $last->measuredAt;
            $cursorId = $last->id;
        }
        $this->updateRecomputeJobProgress($jobId, $cursorAt, $cursorId, $state, $now);
        $publication = $this->newPublicationState('forward', $this->dateValue($job['from_at']), $this->dateValue($job['to_at']), null, null, $state, $configuration, false, false, !$page->hasMore, $page->hasMore ? $baseSource : $sourceId);
        $this->savePublicationState($jobId, $publication, $now);
        return new TrackRecomputeProcessResult($jobId, 'pending', $count, deviceId: $deviceId);
    }

    /** @param RecomputeState $state */
    private function saveMotionCheckpoint(int $jobId, int $deviceId, int $sourceId, array $state, string $configurationJson, DateTimeImmutable $now): void
    {
        // Self-anchored stops and the first point after a gap have no open
        // track to copy or mutate when a later repair restores this state.
        if ($state['previous'] === null || $state['motion_state'] !== 'stopped' || $state['current_track_id'] !== null || $state['movement_anchor'] !== $state['previous']) {
            return;
        }
        $at = $this->dateValue($state['previous']['measured_at']);
        $snapshot = $state;
        $snapshot['manual_prefix_signature'] = $this->manualRevisionSignature($deviceId, $at);
        $this->pendingCheckpoints[] = [
            'device_id' => $deviceId,
            'configuration_hash' => hash('sha256', $configurationJson, true),
            'configuration_json' => $configurationJson,
            'source_position_id' => $sourceId,
            'cursor_measured_at' => $this->format($at),
            'cursor_position_id' => $state['previous']['id'],
            'state_json' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            'build_job_id' => $jobId,
            'updated_at' => $this->format($now),
        ];
        $this->assertMutationMemoryReserve();
    }

    /** @param array<string, mixed> $job */
    private function prepareHistoricalRepairAfterCleanup(array &$job, int $deviceId, DateTimeImmutable $now): void
    {
        $jobId = $this->intValue($job['id']);
        $sourceId = $this->intValue($job['source_position_id']);
        $configurationJson = $this->stringValue($job['configuration_json']);
        $manualSignature = $this->manualRevisionSignature($deviceId);
        $from = $this->dateValue($job['input_from_at'] ?? $job['from_at']);
        $to = $this->dateValue($job['input_to_at'] ?? $job['to_at']);
        $isIngest = $job['work_kind'] === 'ingest';
        $query = $this->pdo->prepare('SELECT * FROM ' . $this->progressTable . ' WHERE device_id = ?');
        $query->execute([$deviceId]);
        $progress = $this->fetch($query);
        if ($progress !== null && $progress['cursor_measured_at'] !== null && ($isIngest || $progress['configuration_json'] === $configurationJson)) {
            $late = $this->pdo->prepare('SELECT MIN(measured_at) AS first_at, MAX(measured_at) AS last_at FROM ' . $this->positionsTable . ' WHERE device_id = ? AND id > ? AND id <= ? AND usable_position = 1 AND measured_at <= ?');
            $late->execute([$deviceId, $progress['source_position_id'], $sourceId, $progress['cursor_measured_at']]);
            $range = $this->fetch($late);
            if (($range['first_at'] ?? null) !== null && $range['last_at'] !== null) {
                $from = $this->dateValue($range['first_at']);
                $to = $this->dateValue($range['last_at']);
                if (!$isIngest) {
                    $from = min($from, $this->dateValue($job['from_at']));
                    $to = max($to, $this->dateValue($job['to_at']));
                }
            }
            if ($this->state($progress['state_json'])['manual_signature'] !== $manualSignature) {
                // Until every manual change has its own queued dirty interval,
                // include all protected manual ranges when adopting old work.
                $manual = $this->pdo->prepare('SELECT MIN(p.measured_at) AS first_at, MAX(p.measured_at) AS last_at FROM ' . $this->tracksTable . ' t INNER JOIN ' . $this->trackPositionsTable . ' tp ON tp.track_id = t.id INNER JOIN ' . $this->positionsTable . ' p ON p.id = tp.position_id WHERE t.device_id = ? AND t.build_job_id IS NULL AND t.pending_supersede_job_id IS NULL AND t.manually_edited = 1 AND t.status <> \'superseded\'');
                $manual->execute([$deviceId]);
                $range = $this->fetch($manual);
                if (($range['first_at'] ?? null) !== null && $range['last_at'] !== null) {
                    $from = min($from, $this->dateValue($range['first_at']));
                    $to = max($to, $this->dateValue($range['last_at']));
                }
            }
        } else {
            $from = new DateTimeImmutable('0000-01-01T00:00:00.000Z');
        }
        if ($isIngest) {
            $checkpoint = $this->pdo->prepare(
                'SELECT c.* FROM ' . $this->checkpointsTable . ' c'
                . ' WHERE c.device_id = ? AND c.build_job_id IS NULL AND c.source_position_id <= ? AND c.cursor_measured_at < ?'
                . ' AND NOT EXISTS ('
                . 'SELECT 1 FROM ' . $this->tracksTable . ' t'
                . ' WHERE t.device_id = c.device_id AND t.build_job_id IS NULL AND t.pending_supersede_job_id IS NULL'
                . ' AND t.status NOT IN (\'superseded\', \'invalid\')'
                . ' AND t.start_at < c.cursor_measured_at AND t.end_at > c.cursor_measured_at'
                . ')'
                . ' ORDER BY c.cursor_measured_at DESC, c.cursor_position_id DESC,'
                . ' CASE WHEN c.configuration_sha256 = ? AND BINARY c.configuration_json = ? THEN 1 ELSE 0 END DESC LIMIT 1',
            );
            $checkpoint->execute([$deviceId, $sourceId, $this->format($from), hash('sha256', $configurationJson, true), $configurationJson]);
        } else {
            $checkpoint = $this->pdo->prepare('SELECT * FROM ' . $this->checkpointsTable . ' WHERE device_id = ? AND build_job_id IS NULL AND configuration_sha256 = ? AND BINARY configuration_json = ? AND source_position_id <= ? AND cursor_measured_at < ? ORDER BY cursor_measured_at DESC, cursor_position_id DESC LIMIT 1');
            $checkpoint->execute([$deviceId, hash('sha256', $configurationJson, true), $configurationJson, $sourceId, $this->format($from)]);
        }
        $boundary = $this->fetch($checkpoint);
        $state = $this->initialState();
        $cursorAt = $cursorId = null;
        if ($boundary !== null) {
            $candidate = $this->state($boundary['state_json']);
            $metadata = json_decode($this->stringValue($boundary['state_json']), true, flags: JSON_THROW_ON_ERROR);
            if ($this->intValue($boundary['checkpoint_version']) === 1 && $candidate['motion_state'] === 'stopped' && $candidate['current_track_id'] === null && $candidate['previous'] === $candidate['movement_anchor'] && is_array($metadata) && ($metadata['manual_prefix_signature'] ?? null) === $this->manualRevisionSignature($deviceId, $this->dateValue($boundary['cursor_measured_at']))) {
                $this->assertStatePoints($deviceId, $candidate, $sourceId);
                if (($candidate['previous']['id'] ?? null) !== $this->intValue($boundary['cursor_position_id']) || ($candidate['previous']['measured_at'] ?? null) !== $boundary['cursor_measured_at']) {
                    throw new TrackException('recompute_state');
                }
                $state = $candidate;
                $cursorAt = $this->stringValue($boundary['cursor_measured_at']);
                $cursorId = $this->intValue($boundary['cursor_position_id']);
            }
        }
        $state['context_complete'] = true;
        $state['context_cursor'] = null;
        $state['manual_signature'] = $manualSignature;
        $job['work_kind'] = 'repair';
        $job['from_at'] = $cursorAt ?? '0000-01-01 00:00:00.000';
        $job['to_at'] = '9999-12-31 23:59:59.999';
        $job['cursor_measured_at'] = $cursorAt;
        $job['cursor_position_id'] = $cursorId;
        $job['state_json'] = json_encode($state, JSON_THROW_ON_ERROR);
        $job['request_json'] = json_encode(['repair_version' => 1, 'left_cursor_id' => $cursorId, 'dirty_to_at' => $this->format($to), 'manual_signature' => $manualSignature], JSON_THROW_ON_ERROR);
        $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET state = \'pending\', work_kind = \'repair\', from_at = ?, to_at = ?, cursor_measured_at = ?, cursor_position_id = ?, state_json = ?, request_json = ?, publication_ready = 0, publication_state_json = NULL, updated_at = ? WHERE id = ?')
            ->execute([$job['from_at'], $job['to_at'], $cursorAt, $cursorId, $job['state_json'], $job['request_json'], $this->format($now), $jobId]);
    }

    /** @param array<string, mixed> $job */
    private function processHistoricalRepair(array $job, int $deviceId, int $maxPoints, TrackRecomputeConfiguration $configuration, DateTimeImmutable $now): TrackRecomputeProcessResult
    {
        $jobId = $this->intValue($job['id']);
        $sourceId = $this->intValue($job['source_position_id']);
        $configurationJson = $this->stringValue($job['configuration_json']);
        $metadata = json_decode($this->stringValue($job['request_json']), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($metadata) || ($metadata['repair_version'] ?? null) !== 1 || !array_key_exists('left_cursor_id', $metadata) || ($metadata['left_cursor_id'] !== null && (!is_int($metadata['left_cursor_id']) || $metadata['left_cursor_id'] < 1)) || !is_string($metadata['manual_signature'] ?? null)) {
            throw new TrackException('recompute_state');
        }
        if ($metadata['manual_signature'] !== $this->manualRevisionSignature($deviceId)) {
            $this->savePublicationState($jobId, $this->newDiscardState($job, 'historical_prepare'), $now);
            return new TrackRecomputeProcessResult($jobId, 'pending', 0, deviceId: $deviceId);
        }
        $state = $this->state($job['state_json']);
        $this->assertStatePoints($deviceId, $state, $sourceId);
        $this->assertUnpublishedState($deviceId, $jobId, $state);
        $from = $this->dateValue($job['from_at']);
        $cursorAt = $job['cursor_measured_at'] === null ? null : $this->dateValue($job['cursor_measured_at']);
        $cursorId = $job['cursor_position_id'] === null ? null : $this->intValue($job['cursor_position_id']);
        $dirtyTo = $this->dateValue($metadata['dirty_to_at'] ?? null);
        $query = $this->pdo->prepare('SELECT * FROM ' . $this->progressTable . ' WHERE device_id = ?');
        $query->execute([$deviceId]);
        $tail = $this->fetch($query);
        $protectedRanges = $this->manualProtectionRanges($deviceId);
        $page = $this->positionReader->historyAfter($deviceId, $from, new DateTimeImmutable('9999-12-31T23:59:59.999Z'), $cursorAt, $cursorId, $maxPoints, $sourceId);
        $this->assertMemoryReserve();
        $converged = false;
        $processed = 0;
        $manualRangeIndex = 0;
        foreach ($page->points as $point) {
            $protected = false;
            while (isset($protectedRanges[$manualRangeIndex])) {
                $range = $protectedRanges[$manualRangeIndex];
                $previous = $state['previous'] === null ? null : $this->statePoint($state['previous']);
                if ($point->measuredAt < $range['from']) {
                    break;
                }
                if ($previous !== null && $previous->measuredAt > $range['to']) {
                    ++$manualRangeIndex;
                    continue;
                }
                if ($previous !== null) {
                    $this->finishSegment($jobId, $deviceId, $state, $configuration, $now, $previous, false);
                    $state['previous'] = $state['movement_anchor'] = null;
                }
                if ($point->measuredAt <= $range['to']) {
                    $protected = true;
                    break;
                }
                ++$manualRangeIndex;
            }
            if (!$protected) {
                $this->processPoint($jobId, $deviceId, $point, $state, $configuration, $now, $sourceId);
                $this->saveMotionCheckpoint($jobId, $deviceId, $sourceId, $state, $configurationJson, $now);
            }
            ++$processed;
            $cursorAt = $point->measuredAt;
            $cursorId = $point->id;
            if ($tail !== null && $tail['configuration_json'] === $configurationJson && $tail['cursor_measured_at'] !== null && $point->measuredAt <= $this->dateValue($tail['cursor_measured_at']) && $point->measuredAt > $dirtyTo && $state['motion_state'] === 'stopped' && $state['previous'] === $state['movement_anchor']) {
                $checkpoint = $this->pdo->prepare('SELECT state_json FROM ' . $this->checkpointsTable . ' WHERE device_id = ? AND build_job_id IS NULL AND configuration_sha256 = ? AND cursor_position_id = ?');
                $checkpoint->execute([$deviceId, hash('sha256', $configurationJson, true), $point->id]);
                $old = $checkpoint->fetchColumn();
                if (is_string($old)) {
                    $before = $this->state($old);
                    $after = $state;
                    foreach (['manual_signature', 'context_complete', 'context_cursor'] as $key) {
                        unset($before[$key], $after[$key]);
                    }
                    $converged = $before === $after;
                    if ($converged) {
                        break;
                    }
                }
            }
        }
        $this->flushMutationPlan();
        $this->updateRecomputeJobProgress($jobId, $cursorAt, $cursorId, $state, $now);
        if (!$converged && $page->hasMore) {
            return new TrackRecomputeProcessResult($jobId, 'pending', $processed, deviceId: $deviceId);
        }
        $to = $cursorAt ?? $from;
        $leftId = $metadata['left_cursor_id'];
        if (!$converged) {
            $this->discardDeviceProgress($deviceId, $jobId);
        }
        $this->savePublicationState($jobId, $this->newPublicationState('historical', $from, $to, $leftId, $cursorId, $state, $configuration, false, $converged), $now);
        return new TrackRecomputeProcessResult($jobId, 'pending', $processed, deviceId: $deviceId);
    }

    /** @param RecomputeState $state */
    private function assertUnpublishedState(int $deviceId, int $jobId, array $state): void
    {
        if ($state['current_track_id'] !== null) {
            $owned = $this->lock($state['current_track_id'], $deviceId);
            if ($owned === null || $owned['build_job_id'] === null || $this->intValue($owned['build_job_id']) !== $jobId || $this->intValue($owned['manually_edited']) !== 0 || $owned['status'] !== 'provisional') {
                throw new TrackException('recompute_state');
            }
            $last = $this->pdo->prepare('SELECT position_id, position_order FROM ' . $this->trackPositionsTable . ' WHERE track_id = ? ORDER BY position_order DESC LIMIT 1');
            $last->execute([$state['current_track_id']]);
            $point = $this->fetch($last);
            if ($point === null || $this->intValue($point['position_id']) !== ($state['previous']['id'] ?? null) || $this->intValue($point['position_order']) !== $state['current_position_order'] || $this->intValue($owned['end_position_id']) !== $this->intValue($point['position_id'])) {
                throw new TrackException('recompute_state');
            }
        }
        if ($state['current_start_event_id'] !== null) {
            $event = $this->pdo->prepare('SELECT id FROM ' . $this->motionEventsTable . ' WHERE device_id = ? AND id = ? AND build_job_id = ? AND source = \'automatic\' AND state = \'moving\'');
            $event->execute([$deviceId, $state['current_start_event_id'], $jobId]);
            if ($event->fetchColumn() === false) {
                throw new TrackException('recompute_state');
            }
        }
    }

    /** @param array<string, mixed> $progress
     *  @param RecomputeState $state
     */
    private function bindProgressState(int $deviceId, int $jobId, array $progress, array $state, int $sourceId): bool
    {
        $trackId = $progress['open_track_id'] === null ? null : $this->intValue($progress['open_track_id']);
        $eventId = $progress['start_event_id'] === null ? null : $this->intValue($progress['start_event_id']);
        if ($trackId !== $state['current_track_id'] || $eventId !== $state['current_start_event_id']) {
            throw new TrackException('recompute_state');
        }
        $this->assertStatePoints($deviceId, $state, $sourceId);
        if ($progress['cursor_position_id'] !== null) {
            $query = $this->pdo->prepare('SELECT measured_at FROM ' . $this->positionsTable . ' WHERE device_id = ? AND id = ? AND id <= ? AND usable_position = 1');
            $query->execute([$deviceId, $progress['cursor_position_id'], $sourceId]);
            if ($query->fetchColumn() !== $progress['cursor_measured_at']) {
                throw new TrackException('recompute_state');
            }
        }
        if ($trackId === null) {
            return true;
        }
        $track = $this->lock($trackId, $deviceId);
        if ($track === null || $track['pending_supersede_job_id'] !== null || $track['status'] !== 'provisional' || $this->intValue($track['revision']) !== $this->intValue($progress['open_track_revision'])) {
            return false;
        }
        $last = $this->pdo->prepare('SELECT position_id, position_order FROM ' . $this->trackPositionsTable . ' WHERE track_id = ? ORDER BY position_order DESC LIMIT 1');
        $last->execute([$trackId]);
        $point = $this->fetch($last);
        if ($point === null || $this->intValue($point['position_order']) !== $state['current_position_order'] || $this->intValue($point['position_id']) !== ($state['previous']['id'] ?? null) || $this->intValue($track['end_position_id']) !== $this->intValue($point['position_id'])) {
            throw new TrackException('recompute_state');
        }
        $owner = $progress['build_job_id'] === null ? null : $this->intValue($progress['build_job_id']);
        if ($owner === null) {
            throw new TrackException('recompute_state');
        }
        if ($owner !== $jobId) {
            $query = $this->pdo->prepare('SELECT state FROM ' . $this->recomputeJobsTable . ' WHERE device_id = ? AND id = ?');
            $query->execute([$deviceId, $owner]);
            if ($query->fetchColumn() !== 'published') {
                throw new TrackException('recompute_state');
            }
        }
        if ($track['build_job_id'] !== null) {
            if ($this->intValue($track['build_job_id']) !== $owner) {
                throw new TrackException('recompute_state');
            }
            $this->pdo->prepare('UPDATE ' . $this->tracksTable . ' SET build_job_id = ? WHERE id = ?')->execute([$jobId, $trackId]);
        }
        if ($eventId !== null) {
            $query = $this->pdo->prepare('SELECT build_job_id FROM ' . $this->motionEventsTable . ' WHERE device_id = ? AND id = ? AND source = \'automatic\' AND state = \'moving\'');
            $query->execute([$deviceId, $eventId]);
            $event = $this->fetch($query);
            if ($event === null || ($event['build_job_id'] !== null && $this->intValue($event['build_job_id']) !== $owner)) {
                throw new TrackException('recompute_state');
            }
            if ($event['build_job_id'] !== null) {
                $this->pdo->prepare('UPDATE ' . $this->motionEventsTable . ' SET build_job_id = ? WHERE id = ?')->execute([$jobId, $eventId]);
            }
        }
        $this->pdo->prepare('UPDATE ' . $this->progressTable . ' SET build_job_id = ? WHERE device_id = ?')->execute([$jobId, $deviceId]);
        return true;
    }

    /** @param RecomputeState $state */
    private function assertStatePoints(int $deviceId, array $state, int $sourceId): void
    {
        foreach (['previous', 'movement_anchor', 'stop_anchor', 'context_cursor'] as $key) {
            $point = $state[$key];
            if ($point === null) {
                continue;
            }
            $query = $this->pdo->prepare('SELECT measured_at, latitude, longitude FROM ' . $this->positionsTable . ' WHERE device_id = ? AND id = ? AND id <= ? AND usable_position = 1');
            $query->execute([$deviceId, $point['id'], $sourceId]);
            $row = $this->fetch($query);
            if ($row === null || $row['measured_at'] !== $point['measured_at'] || $this->floatValue($row['latitude']) !== $point['latitude'] || $this->floatValue($row['longitude']) !== $point['longitude']) {
                throw new TrackException('recompute_state');
            }
        }
    }

    /** @param RecomputeState $state */
    private function saveDeviceProgress(int $deviceId, int $jobId, int $sourceId, ?DateTimeImmutable $cursorAt, ?int $cursorId, array $state, string $configurationJson, DateTimeImmutable $now): void
    {
        $revision = null;
        if ($state['current_track_id'] !== null) {
            $track = $this->lock($state['current_track_id'], $deviceId);
            if ($track === null) {
                throw new TrackException('recompute_state');
            }
            $revision = $this->intValue($track['revision']);
        }
        $query = $this->pdo->prepare('INSERT INTO ' . $this->progressTable . ' (device_id, checkpoint_version, configuration_sha256, configuration_json, source_position_id, cursor_measured_at, cursor_position_id, state_json, open_track_id, open_track_revision, start_event_id, build_job_id, updated_at) VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE checkpoint_version = VALUES(checkpoint_version), configuration_sha256 = VALUES(configuration_sha256), configuration_json = VALUES(configuration_json), source_position_id = VALUES(source_position_id), cursor_measured_at = VALUES(cursor_measured_at), cursor_position_id = VALUES(cursor_position_id), state_json = VALUES(state_json), open_track_id = VALUES(open_track_id), open_track_revision = VALUES(open_track_revision), start_event_id = VALUES(start_event_id), build_job_id = VALUES(build_job_id), updated_at = VALUES(updated_at)');
        $query->execute([$deviceId, hash('sha256', $configurationJson, true), $configurationJson, $sourceId, $cursorAt === null ? null : $this->format($cursorAt), $cursorId, json_encode($state, JSON_THROW_ON_ERROR), $state['current_track_id'], $revision, $state['current_start_event_id'], $jobId, $this->format($now)]);
    }

    private function coversSourceSnapshot(int $deviceId, DateTimeImmutable $from, DateTimeImmutable $to, int $sourceId): bool
    {
        foreach (['ASC', 'DESC'] as $direction) {
            $query = $this->pdo->prepare('SELECT measured_at FROM ' . $this->positionsTable . ' WHERE device_id = ? AND usable_position = 1 AND measured_at IS NOT NULL AND id <= ? ORDER BY measured_at ' . $direction . ', id ' . $direction . ' LIMIT 1');
            $query->execute([$deviceId, $sourceId]);
            $time = $query->fetchColumn();
            if ($time !== false && ($this->dateValue($time) < $from || $this->dateValue($time) > $to)) {
                return false;
            }
        }
        return true;
    }

    private function discardDeviceProgress(int $deviceId, int $replacementJobId): void
    {
        $query = $this->pdo->prepare('SELECT open_track_id, start_event_id, build_job_id FROM ' . $this->progressTable . ' WHERE device_id = ?');
        $query->execute([$deviceId]);
        $progress = $this->fetch($query);
        if ($progress !== null) {
            $this->pdo->prepare('DELETE FROM ' . $this->progressTable . ' WHERE device_id = ?')->execute([$deviceId]);
        }
        if ($progress === null || $progress['build_job_id'] === null || $this->intValue($progress['build_job_id']) === $replacementJobId || $progress['open_track_id'] === null) {
            return;
        }
        $trackId = $this->intValue($progress['open_track_id']);
        $track = $this->lock($trackId, $deviceId);
        if ($track !== null && $track['pending_supersede_job_id'] === null && $track['build_job_id'] !== null && $this->intValue($track['build_job_id']) === $this->intValue($progress['build_job_id']) && $this->intValue($track['manually_edited']) === 0) {
            if ($progress['start_event_id'] !== null) {
                $this->pdo->prepare('DELETE FROM ' . $this->motionEventsTable . ' WHERE device_id = ? AND id = ? AND build_job_id = ?')->execute([$deviceId, $progress['start_event_id'], $progress['build_job_id']]);
            }
            $reassign = $this->pdo->prepare('UPDATE ' . $this->tracksTable . ' SET status = \'invalid\', build_job_id = ? WHERE id = ? AND device_id = ? AND build_job_id = ? AND pending_supersede_job_id IS NULL AND manually_edited = 0');
            $reassign->execute([$replacementJobId, $trackId, $deviceId, $progress['build_job_id']]);
            if ($reassign->rowCount() !== 1) {
                throw new TrackException('recompute_state');
            }
        }
    }

    public function pendingForDevice(int $deviceId, ?DateTimeImmutable $now = null): ?TrackRecomputePending
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $statement = $this->pdo->prepare('SELECT id, from_at, to_at, state, error_message, updated_at FROM ' . $this->recomputeJobsTable . ' WHERE device_id = ? AND state IN (\'pending\', \'running\', \'failed\') ORDER BY ' . $this->jobEligibilitySql() . ' DESC, ' . $this->jobPrioritySql() . ' DESC, created_at ASC, id ASC LIMIT 1');
        $statement->execute([$deviceId, $this->format($now->modify('-60 seconds')), $this->format($now)]);
        $row = $this->fetch($statement);
        if ($row === null) {
            return null;
        }
        return new TrackRecomputePending(
            $this->intValue($row['id'] ?? null),
            $this->dateValue($row['from_at'] ?? null),
            $this->dateValue($row['to_at'] ?? null),
            $this->stringValue($row['state'] ?? null),
            $row['error_message'] === null ? null : $this->stringValue($row['error_message']),
            $this->dateValue($row['updated_at'] ?? null),
        );
    }

    /** @return list<TrackRecord> */
    public function list(int $deviceId, int $limit = 100, int $offset = 0): array
    {
        return $this->listPage($deviceId, $limit, $offset)->tracks;
    }

    public function isLatestVisibleTrack(int $deviceId, int $trackId): bool
    {
        $statement = $this->pdo->prepare('SELECT t.id FROM ' . $this->tracksTable . ' t LEFT JOIN ' . $this->progressTable . ' progress ON progress.device_id = t.device_id WHERE t.device_id = ? AND t.status NOT IN (\'superseded\', \'invalid\') AND ' . $this->publishedTrackSql('t') . ' ORDER BY (progress.open_track_id = t.id) DESC, t.end_at DESC, t.start_at DESC, t.id DESC LIMIT 1');
        $statement->execute([$deviceId]);
        $latest = $statement->fetchColumn();
        return $latest !== false && $this->intValue($latest) === $trackId;
    }

    private function publishedTrackSql(string $alias): string
    {
        return '((' . $alias . '.build_job_id IS NULL AND (' . $alias . '.pending_supersede_job_id IS NULL OR NOT EXISTS (SELECT 1 FROM ' . $this->recomputeJobsTable . ' source_publication WHERE source_publication.id = ' . $alias . '.pending_supersede_job_id AND source_publication.device_id = ' . $alias . '.device_id AND source_publication.publication_ready = 1))) OR (' . $alias . '.build_job_id IS NOT NULL AND EXISTS (SELECT 1 FROM ' . $this->recomputeJobsTable . ' target_publication WHERE target_publication.id = ' . $alias . '.build_job_id AND target_publication.device_id = ' . $alias . '.device_id AND target_publication.publication_ready = 1 AND target_publication.publication_state_json IS NOT NULL AND CAST(JSON_UNQUOTE(JSON_EXTRACT(target_publication.publication_state_json, \'$.hidden_track_id\')) AS UNSIGNED) <> ' . $alias . '.id)))';
    }

    public function listPage(int $deviceId, int $limit = 100, int $offset = 0): TrackListPage
    {
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new TrackException('track_pagination');
        }
        $statement = $this->pdo->prepare('SELECT t.* FROM ' . $this->tracksTable . ' t WHERE t.device_id = :device AND t.status NOT IN (\'superseded\', \'invalid\') AND ' . $this->publishedTrackSql('t') . ' ORDER BY t.start_at DESC, t.id DESC LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset);
        $statement->execute(['device' => $deviceId]);
        $tracks = [];
        while (($row = $this->fetch($statement)) !== null) {
            $tracks[] = $this->record($row);
        }
        $hasMore = count($tracks) > $limit;
        return new TrackListPage($hasMore ? array_slice($tracks, 0, $limit) : $tracks, $hasMore);
    }

    public function find(int $deviceId, string $publicId): ?TrackRecord
    {
        $statement = $this->pdo->prepare('SELECT t.* FROM ' . $this->tracksTable . ' t WHERE t.device_id = :device AND t.public_id = :public_id AND t.status NOT IN (\'superseded\', \'invalid\') AND ' . $this->publishedTrackSql('t') . ' LIMIT 1');
        $statement->execute(['device' => $deviceId, 'public_id' => $publicId]);
        $row = $this->fetch($statement);
        return $row === null ? null : $this->record($row);
    }

    /**
     * @template TResult
     * @param callable(): TResult $read
     * @return TResult
     */
    public function readSnapshot(callable $read): mixed
    {
        return $this->transactions->run($this->pdo, static fn(): mixed => $read());
    }

    public function adjacent(int $deviceId, string $publicId, string $direction): ?TrackRecord
    {
        if (!in_array($direction, ['newer', 'older'], true)) {
            throw new TrackException('track_direction');
        }
        // A previously displayed track can have been superseded meanwhile.
        // Its device-scoped ordering key remains a cursor, never a returned row.
        $anchorQuery = $this->pdo->prepare('SELECT t.id, t.start_at FROM ' . $this->tracksTable . ' t WHERE t.device_id = :device AND t.public_id = :public_id AND (t.build_job_id IS NULL OR ' . $this->publishedTrackSql('t') . ') LIMIT 1');
        $anchorQuery->execute(['device' => $deviceId, 'public_id' => $publicId]);
        $anchor = $this->fetch($anchorQuery);
        if ($anchor === null) {
            throw new TrackException('track_not_found');
        }
        $newer = $direction === 'newer';
        $comparison = $newer ? '>' : '<';
        $order = $newer ? 'ASC' : 'DESC';
        $parameters = ['device' => $deviceId, 'anchor_id' => $this->intValue($anchor['id'])];
        if ($anchor['start_at'] === null) {
            $condition = '(start_at IS NULL AND id ' . $comparison . ' :anchor_id)';
            if ($newer) {
                $condition = '(start_at IS NOT NULL OR ' . $condition . ')';
            }
        } else {
            $condition = '(start_at ' . $comparison . ' :compare_at OR (start_at = :equal_at AND id ' . $comparison . ' :anchor_id)';
            $condition .= $newer ? ')' : ' OR start_at IS NULL)';
            $parameters['compare_at'] = $this->stringValue($anchor['start_at']);
            $parameters['equal_at'] = $parameters['compare_at'];
        }
        $query = $this->pdo->prepare('SELECT t.* FROM ' . $this->tracksTable . ' t WHERE t.device_id = :device AND t.status NOT IN (\'superseded\', \'invalid\') AND ' . $this->publishedTrackSql('t') . ' AND ' . $condition . ' ORDER BY t.start_at ' . $order . ', t.id ' . $order . ' LIMIT 1');
        $query->execute($parameters);
        $row = $this->fetch($query);
        return $row === null ? null : $this->record($row);
    }

    /** @return list<PositionPoint> */
    public function positions(int $trackId): array
    {
        $points = [];
        $offset = 0;
        do {
            $page = $this->positionsPage($trackId, 500, $offset);
            array_push($points, ...$page->positions);
            if (!$page->hasMore) {
                return $points;
            }
            $offset += 500;
        } while (true);
    }

    public function positionsPage(int $trackId, int $limit = 500, int $offset = 0): TrackPositionPage
    {
        if ($limit < 1 || $limit > 500 || $offset < 0) {
            throw new TrackException('track_pagination');
        }
        $statement = $this->pdo->prepare('SELECT tp.position_order, p.id, p.measured_at, p.latitude, p.longitude, p.satellites, p.hdop FROM ' . $this->trackPositionsTable . ' tp INNER JOIN ' . $this->tracksTable . ' t ON t.id = tp.track_id LEFT JOIN ' . $this->trackPositionsTable . ' start_tp ON start_tp.track_id = t.id AND start_tp.position_id = t.start_position_id LEFT JOIN ' . $this->trackPositionsTable . ' end_tp ON end_tp.track_id = t.id AND end_tp.position_id = t.end_position_id INNER JOIN ' . $this->positionsTable . ' p ON p.id = tp.position_id WHERE tp.track_id = :track AND ' . $this->publishedTrackSql('t') . ' AND p.usable_position = 1 AND (t.start_position_id IS NULL OR tp.position_order >= start_tp.position_order) AND (t.end_position_id IS NULL OR tp.position_order <= end_tp.position_order) ORDER BY COALESCE(tp.position_order, 18446744073709551615), p.measured_at, p.id LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset);
        $statement->execute(['track' => $trackId]);
        $points = [];
        while (($row = $this->fetch($statement)) !== null) {
            $points[] = new PositionPoint($this->intValue($row['id'] ?? null), $this->dateValue($row['measured_at'] ?? null), $this->floatValue($row['latitude'] ?? null), $this->floatValue($row['longitude'] ?? null), $row['satellites'] === null ? null : $this->intValue($row['satellites']), $row['hdop'] === null ? null : $this->floatValue($row['hdop']));
        }
        $hasMore = count($points) > $limit;
        return new TrackPositionPage($hasMore ? array_slice($points, 0, $limit) : $points, $hasMore);
    }

    /** @return array{date:?string,previous_day:?string,next_day:?string,tracks:list<TrackRecord>,has_more:bool,offset:int,total:int,invalid_tracks:int} */
    public function dayPage(int $deviceId, ?string $day, string $timezone, int $offset = 0): array
    {
        if ($offset < 0) {
            throw new TrackException('track_pagination');
        }
        $zone = $this->trackTimezone($timezone);
        $visible = 't.device_id = ? AND t.status NOT IN (\'invalid\', \'superseded\') AND ' . $this->publishedTrackSql('t');
        $invalid = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tracksTable . ' t WHERE ' . $visible . ' AND (t.start_at IS NULL OR t.end_at IS NULL OR t.end_at < t.start_at)');
        $invalid->execute([$deviceId]);
        $invalidCount = (int) $invalid->fetchColumn();
        $visible .= ' AND t.start_at IS NOT NULL AND t.end_at IS NOT NULL AND t.end_at >= t.start_at';
        if ($day !== null) {
            $this->trackLocalDay($day, $zone);
        }
        $anchor = $day === null ? null : $this->trackLocalDay($day, $zone);
        $latest = $this->pdo->prepare('SELECT t.start_at FROM ' . $this->tracksTable . ' t WHERE ' . $visible . ($anchor === null ? '' : ' AND t.start_at < ?') . ' ORDER BY t.start_at DESC, t.id DESC LIMIT 1');
        $latest->execute($anchor === null ? [$deviceId] : [$deviceId, $this->format($anchor->modify('+1 day'))]);
        $at = $latest->fetchColumn();
        if ($at === false && $anchor !== null) {
            $next = $this->pdo->prepare('SELECT t.start_at FROM ' . $this->tracksTable . ' t WHERE ' . $visible . ' AND t.start_at >= ? ORDER BY t.start_at, t.id LIMIT 1');
            $next->execute([$deviceId, $this->format($anchor)]);
            $at = $next->fetchColumn();
        }
        if ($at === false) {
            return ['date' => null, 'previous_day' => null, 'next_day' => null, 'tracks' => [], 'has_more' => false, 'offset' => 0, 'total' => 0, 'invalid_tracks' => $invalidCount];
        }
        $selected = $this->dateValue($at)->setTimezone($zone)->format('Y-m-d');
        if ($selected !== $day) {
            $offset = 0;
        }
        $start = $this->trackLocalDay($selected, $zone);
        $end = $start->modify('+1 day');
        $range = ' AND t.start_at >= ? AND t.start_at < ?';
        $params = [$deviceId, $this->format($start), $this->format($end)];
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tracksTable . ' t WHERE ' . $visible . $range);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $rows = $this->pdo->prepare('SELECT t.* FROM ' . $this->tracksTable . ' t WHERE ' . $visible . $range . ' ORDER BY t.start_at DESC, t.id DESC LIMIT 100 OFFSET ' . $offset);
        $rows->execute($params);
        $tracks = [];
        while (($row = $this->fetch($rows)) !== null) {
            $tracks[] = $this->record($row);
        }
        $neighbors = [];
        foreach ([['<', 'DESC', $start], ['>=', 'ASC', $end]] as [$comparison, $order, $boundary]) {
            $q = $this->pdo->prepare('SELECT t.start_at FROM ' . $this->tracksTable . ' t WHERE ' . $visible . ' AND t.start_at ' . $comparison . ' ? ORDER BY t.start_at ' . $order . ', t.id ' . $order . ' LIMIT 1');
            $q->execute([$deviceId, $this->format($boundary)]);
            $value = $q->fetchColumn();
            $neighbors[] = $value === false ? null : $this->dateValue($value)->setTimezone($zone)->format('Y-m-d');
        }
        return ['date' => $selected, 'previous_day' => $neighbors[0], 'next_day' => $neighbors[1], 'tracks' => $tracks, 'has_more' => $offset + count($tracks) < $total, 'offset' => $offset, 'total' => $total, 'invalid_tracks' => $invalidCount];
    }

    /** @return array{month:?string,days:list<string>,previous_month:?string,next_month:?string} */
    public function calendarDays(int $deviceId, ?string $month, string $timezone): array
    {
        $zone = $this->trackTimezone($timezone);
        if ($month !== null && preg_match('/\A\d{4}-\d{2}\z/D', $month) !== 1) {
            throw new TrackException('track_date');
        }
        $page = $this->dayPage($deviceId, $month === null ? null : $month . '-' . $this->trackLocalDay($month . '-01', $zone)->format('t'), $timezone);
        if ($page['date'] === null) {
            return ['month' => null, 'days' => [], 'previous_month' => null, 'next_month' => null];
        }
        $month = substr($page['date'], 0, 7);
        $start = $this->trackLocalDay($month . '-01', $zone);
        $end = $start->modify('+1 month');
        $visible = 't.device_id = ? AND t.status NOT IN (\'invalid\', \'superseded\') AND ' . $this->publishedTrackSql('t') . ' AND t.start_at IS NOT NULL AND t.end_at IS NOT NULL AND t.end_at >= t.start_at';
        $days = [];
        // At most 31 indexed existence probes; never load all historical dates/tracks.
        for ($date = $start; $date < $end; $date = $date->modify('+1 day')) {
            $q = $this->pdo->prepare('SELECT 1 FROM ' . $this->tracksTable . ' t WHERE ' . $visible . ' AND t.start_at >= ? AND t.start_at < ? LIMIT 1');
            $q->execute([$deviceId, $this->format($date), $this->format($date->modify('+1 day'))]);
            if ($q->fetchColumn() !== false) {
                $days[] = $date->format('Y-m-d');
            }
        }
        $neighbors = [];
        foreach ([['<', 'DESC', $start], ['>=', 'ASC', $end]] as [$comparison, $order, $boundary]) {
            $q = $this->pdo->prepare('SELECT t.start_at FROM ' . $this->tracksTable . ' t WHERE ' . $visible . ' AND t.start_at ' . $comparison . ' ? ORDER BY t.start_at ' . $order . ', t.id ' . $order . ' LIMIT 1');
            $q->execute([$deviceId, $this->format($boundary)]);
            $value = $q->fetchColumn();
            $neighbors[] = $value === false ? null : $this->dateValue($value)->setTimezone($zone)->format('Y-m');
        }
        return ['month' => $month, 'days' => $days, 'previous_month' => $neighbors[0], 'next_month' => $neighbors[1]];
    }

    private function trackTimezone(string $timezone): DateTimeZone
    {
        if (!in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new TrackException('track_timezone');
        }
        return new DateTimeZone($timezone);
    }

    private function trackLocalDay(string $day, DateTimeZone $zone): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, $zone);
        if ($date === false || $date->format('Y-m-d') !== $day) {
            throw new TrackException('track_date');
        }
        return $date;
    }

    /**
     * @param array{south:float,west:float,north:float,east:float}|null $bounds
     * @param list<int> $knownIds
     * @return array{track:TrackRecord,revision:int,bounds:array{south:float,west:float,north:float,east:float}|null,order:list<int>,segments:list<list<int>>,points:list<array{id:int,latitude:float,longitude:float,measured_at:string}>,source_count:int,delete_protected:bool,previous:?TrackRecord}
     */
    public function mapForTrack(int $deviceId, string $publicId, int $revision, int $target, ?array $bounds, array $knownIds = [], ?int $selectedId = null): array
    {
        if ($target < 128 || $target > 5000 || count($knownIds) > 5000 || !array_is_list($knownIds)) {
            throw new TrackException('track_map_request');
        }
        foreach ($knownIds as $id) {
            if (!is_int($id) || $id < 1) {
                throw new TrackException('track_map_request');
            }
        }
        if ($selectedId !== null && $selectedId < 1) {
            throw new TrackException('track_map_request');
        }
        if ($bounds !== null) {
            foreach (['south', 'west', 'north', 'east'] as $key) {
                if (!isset($bounds[$key]) || !is_numeric($bounds[$key]) || !is_finite((float) $bounds[$key])) {
                    throw new TrackException('track_map_request');
                }
            }
            if ($bounds['south'] < -90 || $bounds['north'] > 90 || $bounds['south'] > $bounds['north'] || $bounds['west'] < -180 || $bounds['west'] > 180 || $bounds['east'] <= $bounds['west'] || $bounds['east'] - $bounds['west'] > 360) {
                throw new TrackException('track_map_request');
            }
        }
        if (!$this->pdo->inTransaction()) {
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        return $this->readSnapshot(function () use ($deviceId, $publicId, $revision, $target, $bounds, $knownIds, $selectedId): array {
            $track = $this->find($deviceId, $publicId);
            if ($track === null) {
                throw new TrackException('track_not_found');
            }
            if ($track->revision !== $revision) {
                throw new TrackException('revision_conflict');
            }
            if ($track->startAt === null || $track->endAt === null || $track->startPositionId === null || $track->endPositionId === null || $track->endAt < $track->startAt) {
                throw new TrackException('track_incomplete');
            }
            $q = $this->pdo->prepare('SELECT position_id, position_order FROM ' . $this->trackPositionsTable . ' WHERE track_id = ? AND position_id IN (?, ?)');
            $q->execute([$track->id, $track->startPositionId, $track->endPositionId]);
            $ends = [];
            while (($row = $this->fetch($q)) !== null) {
                $ends[$this->intValue($row['position_id'])] = $row['position_order'] === null ? null : $this->intValue($row['position_order']);
            }
            $first = $ends[$track->startPositionId] ?? null;
            $last = $ends[$track->endPositionId] ?? null;
            if ($first === null || $last === null || $first > $last) {
                throw new TrackException('track_incomplete');
            }
            $invalid = $this->pdo->prepare('SELECT 1 FROM ' . $this->trackPositionsTable . ' WHERE track_id = ? AND position_order IS NULL LIMIT 1');
            $invalid->execute([$track->id]);
            if ($invalid->fetchColumn() !== false) {
                throw new TrackException('track_incomplete');
            }
            if ($selectedId !== null) {
                $member = $this->pdo->prepare('SELECT 1 FROM ' . $this->trackPositionsTable . ' tp INNER JOIN ' . $this->positionsTable . ' p ON p.id = tp.position_id WHERE tp.track_id = ? AND tp.position_id = ? AND tp.position_order BETWEEN ? AND ? AND p.usable_position = 1');
                $member->execute([$track->id, $selectedId, $first, $last]);
                if ($member->fetchColumn() === false) {
                    throw new TrackException('track_position');
                }
            }
            $source = fn(): iterable => $this->trackViewportStream($track->id, $first, $last, $bounds, $selectedId);
            $count = 0;
            $required = [];
            $previous = null;
            $extent = null;
            $longitudeCenter = null;
            foreach ($source() as $row) {
                ++$count;
                if ($previous === null || $row['segment'] !== $previous['segment']) {
                    $required[$row['point']->id] = true;
                    if ($previous !== null) {
                        $required[$previous['point']->id] = true;
                    }
                }
                if ($row['point']->id === $selectedId) {
                    $required[$selectedId] = true;
                }
                if (count($required) > $target) {
                    throw new TrackException('track_view_too_complex');
                }
                $p = $row['point'];
                $longitudeCenter ??= $p->longitude;
                $displayLongitude = $p->longitude + 360 * round(($longitudeCenter - $p->longitude) / 360);
                if ($extent === null) {
                    $extent = ['south' => $p->latitude, 'west' => $displayLongitude, 'north' => $p->latitude, 'east' => $displayLongitude];
                } else {
                    $extent['south'] = min($extent['south'], $p->latitude);
                    $extent['north'] = max($extent['north'], $p->latitude);
                    $extent['west'] = min($extent['west'], $displayLongitude);
                    $extent['east'] = max($extent['east'], $displayLongitude);
                }
                $previous = $row;
            }
            if ($previous !== null) {
                $required[$previous['point']->id] = true;
            }
            if (count($required) > $target) {
                throw new TrackException('track_view_too_complex');
            }
            $chosen = $required;
            if ($count > 0) {
                $points = static function () use ($source): iterable {
                    foreach ($source() as $row) {
                        yield $row['point'];
                    }
                };
                $reduced = (new \TrackingPlatform\Positions\PositionHistoryReducer())->reduceStream($points, $count, max(2, $target - count($required)));
                foreach ($reduced as $point) {
                    if (count($chosen) >= $target) {
                        break;
                    } $chosen[$point->id] = true;
                }
                if (count($chosen) < min($count, $target)) {
                    foreach ($source() as $row) {
                        $chosen[$row['point']->id] = true;
                        if (count($chosen) >= min($count, $target)) {
                            break;
                        }
                    }
                }
            }
            $known = array_fill_keys($knownIds, true);
            $order = [];
            $segments = [];
            $new = [];
            $segment = null;
            foreach ($source() as $row) {
                $point = $row['point'];
                if (!isset($chosen[$point->id])) {
                    continue;
                }
                if ($segment !== $row['segment']) {
                    $segments[] = [];
                    $segment = $row['segment'];
                }
                $segments[count($segments) - 1][] = $point->id;
                $order[] = $point->id;
                if (!isset($known[$point->id])) {
                    $new[] = ['id' => $point->id, 'latitude' => $point->latitude, 'longitude' => $point->longitude, 'measured_at' => $point->measuredAt->format('Y-m-d\TH:i:s.v\Z')];
                }
            }
            return ['track' => $track, 'revision' => $track->revision, 'bounds' => $extent, 'order' => $order, 'segments' => $segments, 'points' => $new, 'source_count' => $count, 'delete_protected' => $this->isLatestVisibleTrack($deviceId, $track->id), 'previous' => $this->adjacent($deviceId, $publicId, 'older')];
        });
    }

    /**
     * @param array{south:float,west:float,north:float,east:float}|null $bounds
     * @return \Generator<int,array{point:PositionPoint,segment:int}>
     */
    private function trackViewportStream(int $trackId, int $first, int $last, ?array $bounds, ?int $selectedId): \Generator
    {
        $afterOrder = -1;
        $afterId = 0;
        $previousOrder = null;
        $segment = 0;
        $joins = '';
        $condition = '';
        if ($bounds !== null) {
            $center = ($bounds['west'] + $bounds['east']) / 2;
            $longitude = static fn(string $alias): string => '(' . $alias . '.longitude + 360 * ROUND((' . sprintf('%.10F', $center) . ' - ' . $alias . '.longitude) / 360))';
            $joins = ' LEFT JOIN ' . $this->trackPositionsTable . ' before_tp ON before_tp.track_id = tp.track_id AND before_tp.position_order = CAST(tp.position_order AS SIGNED) - 1 AND before_tp.position_order >= ' . $first . ' LEFT JOIN ' . $this->positionsTable . ' bp ON bp.id = before_tp.position_id AND bp.usable_position = 1 LEFT JOIN ' . $this->trackPositionsTable . ' after_tp ON after_tp.track_id = tp.track_id AND after_tp.position_order = CAST(tp.position_order AS SIGNED) + 1 AND after_tp.position_order <= ' . $last . ' LEFT JOIN ' . $this->positionsTable . ' ap ON ap.id = after_tp.position_id AND ap.usable_position = 1';
            $segments = [];
            foreach (['bp', 'ap'] as $alias) {
                $segments[] = '(LEAST(p.latitude, COALESCE(' . $alias . '.latitude, p.latitude)) <= ' . sprintf('%.10F', $bounds['north']) . ' AND GREATEST(p.latitude, COALESCE(' . $alias . '.latitude, p.latitude)) >= ' . sprintf('%.10F', $bounds['south']) . ' AND LEAST(' . $longitude('p') . ', COALESCE(' . $longitude($alias) . ', ' . $longitude('p') . ')) <= ' . sprintf('%.10F', $bounds['east']) . ' AND GREATEST(' . $longitude('p') . ', COALESCE(' . $longitude($alias) . ', ' . $longitude('p') . ')) >= ' . sprintf('%.10F', $bounds['west']) . ')';
            }
            $condition = ' AND (' . implode(' OR ', $segments) . ($selectedId === null ? '' : ' OR p.id = ' . $selectedId) . ')';
        }
        do {
            $q = $this->pdo->prepare('SELECT p.id, p.measured_at, p.latitude, p.longitude, tp.position_order' . ($bounds === null ? '' : ', bp.latitude AS before_lat, bp.longitude AS before_lon, ap.latitude AS after_lat, ap.longitude AS after_lon') . ' FROM ' . $this->trackPositionsTable . ' tp INNER JOIN ' . $this->positionsTable . ' p ON p.id = tp.position_id' . $joins . ' WHERE tp.track_id = ? AND tp.position_order >= ? AND tp.position_order <= ? AND (tp.position_order > ? OR (tp.position_order = ? AND p.id > ?)) AND p.usable_position = 1' . $condition . ' ORDER BY tp.position_order, p.id LIMIT 512');
            $q->execute([$trackId, $first, $last, $afterOrder, $afterOrder, $afterId]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            $q->closeCursor();
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw new TrackException('track_incomplete');
                }
                $order = $this->intValue($row['position_order'] ?? null);
                $id = $this->intValue($row['id'] ?? null);
                if ($order < $afterOrder || ($order === $afterOrder && $id <= $afterId) || ($previousOrder !== null && $order === $previousOrder)) {
                    throw new TrackException('track_incomplete');
                }
                $afterOrder = $order;
                $afterId = $id;
                $latitude = $this->floatValue($row['latitude']);
                $longitude = $this->floatValue($row['longitude']);
                if (!is_finite($latitude) || !is_finite($longitude) || abs($latitude) > 90 || abs($longitude) > 180 || $row['measured_at'] === null) {
                    throw new TrackException('track_incomplete');
                }
                if ($bounds !== null && $id !== $selectedId) {
                    $inside = false;
                    foreach (['before', 'after'] as $prefix) {
                        $lat = $row[$prefix . '_lat'] === null ? $latitude : $this->floatValue($row[$prefix . '_lat']);
                        $lon = $row[$prefix . '_lon'] === null ? $longitude : $this->floatValue($row[$prefix . '_lon']);
                        if ($this->segmentInViewport($longitude, $latitude, $lon, $lat, $bounds)) {
                            $inside = true;
                        }
                    }
                    if (!$inside) {
                        continue;
                    }
                }
                if ($previousOrder === null || $order !== $previousOrder + 1) {
                    ++$segment;
                }
                $previousOrder = $order;
                yield ['point' => new PositionPoint($id, $this->dateValue($row['measured_at']), $latitude, $longitude), 'segment' => $segment];
            }
        } while (count($rows) === 512);
    }

    /** @param array{south:float,west:float,north:float,east:float} $bounds */
    private function segmentInViewport(float $x1, float $y1, float $x2, float $y2, array $bounds): bool
    {
        $center = ($bounds['west'] + $bounds['east']) / 2;
        $x1 += 360 * round(($center - $x1) / 360);
        $x2 += 360 * round(($center - $x2) / 360);
        $low = 0.0;
        $high = 1.0;
        foreach ([[-($x2 - $x1), $x1 - $bounds['west']], [$x2 - $x1, $bounds['east'] - $x1], [-($y2 - $y1), $y1 - $bounds['south']], [$y2 - $y1, $bounds['north'] - $y1]] as [$p, $q]) {
            if ($p == 0.0) {
                if ($q < 0) {
                    return false;
                } continue;
            }
            $r = $q / $p;
            if ($p < 0) {
                $low = max($low, $r);
            } else {
                $high = min($high, $r);
            }
            if ($low > $high) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, mixed> $details */
    public function applyAdjustment(int|string $trackIdentifier, int $deviceId, int $userId, string $action, array $details, DateTimeImmutable $now, int $expectedRevision): TrackAdjustmentResult
    {
        return $this->trackAdjustments->applyImmediate($deviceId, $userId, (string) $trackIdentifier, $action, $details, $expectedRevision, $now);
    }

    public function findAdjustment(int $deviceId, string $publicId): ?TrackAdjustmentJob
    {
        return $this->trackAdjustments->find($deviceId, $publicId);
    }

    private function distanceMeters(PositionPoint $left, PositionPoint $right): float
    {
        $earthRadius = 6371000.0;
        $lat1 = deg2rad($left->latitude);
        $lat2 = deg2rad($right->latitude);
        $deltaLat = $lat2 - $lat1;
        $deltaLon = deg2rad($right->longitude - $left->longitude);
        $a = sin($deltaLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($deltaLon / 2) ** 2;
        return 2 * $earthRadius * asin(min(1.0, sqrt($a)));
    }

    /** @return array<string,mixed>|null */
    private function lock(int $trackId, int $deviceId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM ' . $this->tracksTable . ' WHERE id = :id AND device_id = :device LIMIT 1 FOR UPDATE');
        $statement->execute(['id' => $trackId, 'device' => $deviceId]);
        return $this->fetch($statement);
    }

    private function insertTrack(int $deviceId, int $startId, int $endId, DateTimeImmutable $startAt, DateTimeImmutable $endAt, string $algorithmVersion, DateTimeImmutable $now, string $status = 'provisional', bool $manuallyEdited = false, string $detectionMethod = 'synthetic', ?int $buildJobId = null): int
    {
        $date = $this->format($now);
        $statement = $this->pdo->prepare('INSERT INTO ' . $this->tracksTable . ' (public_id, device_id, start_position_id, end_position_id, start_at, end_at, status, detection_method, algorithm_version, revision, manually_edited, build_job_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?)');
        $statement->execute([(new PublicIdGenerator())->generate('trp_'), $deviceId, $startId, $endId, $this->format($startAt), $this->format($endAt), $status, $detectionMethod, $algorithmVersion, $manuallyEdited ? 1 : 0, $buildJobId, $date, $date]);
        return (int) $this->pdo->lastInsertId();
    }

    private function insertTrackPosition(int $trackId, PositionPoint $point, int $order): void
    {
        $this->pendingTrackPositions[] = ['track_id' => $trackId, 'position_id' => $point->id, 'position_order' => $order];
        $this->assertMutationMemoryReserve();
    }

    private function resetMutationPlan(): void
    {
        $this->pendingTrackPositions = [];
        $this->pendingTrackUpdates = [];
        $this->pendingCheckpoints = [];
        $this->pendingTrackInvalidations = [];
        $this->pendingEventDeletes = [];
        $this->jobOwnedTracks = [];
        $this->pendingManualTrackUpdate = false;
        $this->manualRevisionTimeline = null;
        $this->manualRevisionDeviceId = null;
    }

    private function assertMutationMemoryReserve(): void
    {
        $entries = count($this->pendingTrackPositions) + count($this->pendingCheckpoints);
        if (($entries & 127) !== 0) {
            return;
        }
        $this->assertMemoryReserve();
    }

    private function assertMemoryReserve(): void
    {
        $configured = trim((string) ini_get('memory_limit'));
        if ($configured === '' || $configured === '-1') {
            return;
        }
        $unit = strtolower(substr($configured, -1));
        $number = $unit >= '0' && $unit <= '9' ? $configured : substr($configured, 0, -1);
        if (!is_numeric($number)) {
            throw new TrackException('recompute_memory');
        }
        $bytes = (int) $number;
        $bytes *= match ($unit) {
            'g' => 1024 * 1024 * 1024,
            'm' => 1024 * 1024,
            'k' => 1024,
            default => 1,
        };
        if ($bytes > 0 && memory_get_usage(true) > intdiv($bytes * 85, 100)) {
            throw new TrackException('recompute_memory');
        }
    }

    private function queueTrackUpdate(int $trackId, int $deviceId, PositionPoint $point, DateTimeImmutable $now, int $jobId): void
    {
        if (!isset($this->pendingTrackUpdates[$trackId])) {
            $published = false;
            $manuallyEdited = false;
            if (!isset($this->jobOwnedTracks[$trackId])) {
                $scope = $this->pdo->prepare('SELECT progress.open_track_id, progress.build_job_id, track.manually_edited FROM ' . $this->progressTable . ' progress LEFT JOIN ' . $this->tracksTable . ' track ON track.device_id = progress.device_id AND track.id = progress.open_track_id WHERE progress.device_id = ?');
                $scope->execute([$deviceId]);
                $progress = $this->fetch($scope);
                $published = $progress !== null && $progress['open_track_id'] !== null && $progress['build_job_id'] !== null
                    && $this->intValue($progress['open_track_id']) === $trackId && $this->intValue($progress['build_job_id']) === $jobId;
                $manuallyEdited = $published && $this->intValue($progress['manually_edited']) === 1;
            }
            $this->pendingTrackUpdates[$trackId] = [
                'device_id' => $deviceId,
                'end_position_id' => $point->id,
                'end_at' => $this->format($point->measuredAt),
                'updated_at' => $this->format($now),
                'job_id' => $jobId,
                'published' => $published,
                'manually_edited' => $manuallyEdited,
                'revision_increment' => 0,
            ];
            $this->pendingManualTrackUpdate = $this->pendingManualTrackUpdate || $manuallyEdited;
        }
        $this->pendingTrackUpdates[$trackId]['end_position_id'] = $point->id;
        $this->pendingTrackUpdates[$trackId]['end_at'] = $this->format($point->measuredAt);
        ++$this->pendingTrackUpdates[$trackId]['revision_increment'];
    }

    private function flushMutationPlan(): bool
    {
        $manualTrackChanged = $this->pendingManualTrackUpdate;
        foreach (array_chunk($this->pendingTrackPositions, 500) as $rows) {
            $values = [];
            $parameters = [];
            foreach ($rows as $row) {
                $values[] = '(?, ?, ?)';
                array_push($parameters, $row['track_id'], $row['position_id'], $row['position_order']);
            }
            $statement = $this->pdo->prepare('INSERT INTO ' . $this->trackPositionsTable . ' (track_id, position_id, position_order) VALUES ' . implode(', ', $values));
            $statement->execute($parameters);
        }
        foreach ($this->pendingTrackUpdates as $trackId => $update) {
            $statement = $this->pdo->prepare('UPDATE ' . $this->tracksTable . ' SET end_position_id = :end_position, end_at = :end_at, revision = revision + :revision_increment, updated_at = :updated WHERE id = :id AND device_id = :device AND pending_supersede_job_id IS NULL AND status = \'provisional\' AND ((build_job_id = :job AND manually_edited = 0) OR (build_job_id IS NULL AND :published = 1))');
            $statement->execute([
                'end_position' => $update['end_position_id'],
                'end_at' => $update['end_at'],
                'revision_increment' => $update['revision_increment'],
                'updated' => $update['updated_at'],
                'id' => $trackId,
                'device' => $update['device_id'],
                'job' => $update['job_id'],
                'published' => $update['published'] ? 1 : 0,
            ]);
            if ($statement->rowCount() !== 1) {
                throw new TrackException('recompute_state');
            }
        }
        if ($manualTrackChanged) {
            $this->manualRevisionTimeline = null;
            $this->manualRevisionDeviceId = null;
            foreach ($this->pendingCheckpoints as $index => $checkpoint) {
                $snapshot = json_decode($checkpoint['state_json'], true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($snapshot)) {
                    throw new TrackException('recompute_state');
                }
                $snapshot['manual_prefix_signature'] = $this->manualRevisionSignature($checkpoint['device_id'], $this->dateValue($checkpoint['cursor_measured_at']));
                $this->pendingCheckpoints[$index]['state_json'] = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }
        }
        foreach (array_chunk($this->pendingCheckpoints, 100) as $rows) {
            $values = [];
            $parameters = [];
            foreach ($rows as $row) {
                $values[] = '(?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                array_push(
                    $parameters,
                    $row['device_id'],
                    $row['configuration_hash'],
                    $row['configuration_json'],
                    $row['source_position_id'],
                    $row['cursor_measured_at'],
                    $row['cursor_position_id'],
                    $row['state_json'],
                    $row['build_job_id'],
                    $row['build_job_id'],
                    $row['updated_at'],
                );
            }
            $statement = $this->pdo->prepare('INSERT INTO ' . $this->checkpointsTable . ' (device_id, checkpoint_version, configuration_sha256, configuration_json, source_position_id, cursor_measured_at, cursor_position_id, state_json, build_job_id, publication_key, updated_at) VALUES ' . implode(', ', $values) . ' ON DUPLICATE KEY UPDATE source_position_id = VALUES(source_position_id), state_json = VALUES(state_json), updated_at = VALUES(updated_at)');
            $statement->execute($parameters);
        }
        foreach ($this->pendingEventDeletes as $eventId => $jobId) {
            $statement = $this->pdo->prepare('DELETE FROM ' . $this->motionEventsTable . ' WHERE id = ? AND build_job_id = ?');
            $statement->execute([$eventId, $jobId]);
        }
        foreach ($this->pendingTrackInvalidations as $trackId => $jobId) {
            $statement = $this->pdo->prepare('UPDATE ' . $this->tracksTable . ' SET status = \'invalid\' WHERE id = :id AND build_job_id = :job AND manually_edited = 0');
            $statement->execute(['id' => $trackId, 'job' => $jobId]);
            if ($statement->rowCount() !== 1) {
                throw new TrackException('recompute_state');
            }
        }
        $this->pendingTrackPositions = [];
        $this->pendingTrackUpdates = [];
        $this->pendingCheckpoints = [];
        $this->pendingEventDeletes = [];
        $this->pendingTrackInvalidations = [];
        $this->pendingManualTrackUpdate = false;
        return $manualTrackChanged;
    }

    /** @param list<int> $skipDeviceIds
     *  @return array{int, string}|null
     */
    private function claimNextDevice(array $skipDeviceIds, ?int $deadlineNanoseconds, string $retryBefore, string $now): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT candidate.device_id FROM (SELECT job.device_id, job.updated_at, job.id,'
            . ' ROW_NUMBER() OVER (PARTITION BY job.device_id ORDER BY ' . $this->jobPrioritySql('job') . ' DESC, job.created_at ASC, job.id ASC) AS device_rank'
            . ' FROM ' . $this->recomputeJobsTable . ' job'
            . ' WHERE job.state IN (\'pending\', \'running\', \'failed\') AND ' . $this->jobEligibilitySql('job')
            . ($skipDeviceIds === [] ? '' : ' AND job.device_id NOT IN (' . implode(',', array_fill(0, count($skipDeviceIds), '?')) . ')')
            . ') candidate WHERE candidate.device_rank = 1 ORDER BY candidate.updated_at ASC, candidate.id ASC',
        );
        $statement->execute([$retryBefore, $now, ...$skipDeviceIds]);
        $database = $this->pdo->query('SELECT DATABASE()');
        if ($database === false || !is_string($scope = $database->fetchColumn())) {
            throw new TrackException('recompute_lock_scope');
        }
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:name, 0)');
        while (($candidate = $statement->fetchColumn()) !== false) {
            if ($deadlineNanoseconds !== null && hrtime(true) >= $deadlineNanoseconds) {
                return null;
            }
            $deviceId = $this->intValue($candidate);
            $name = 'tracking-device:' . substr(hash('sha256', $scope . "\0" . $this->devicesTable . "\0" . $deviceId), 0, 48);
            $lock->execute(['name' => $name]);
            $acquired = (string) $lock->fetchColumn();
            if ($acquired === '1') {
                return [$deviceId, $name];
            }
            if ($acquired !== '0') {
                throw new TrackException('recompute_lock');
            }
        }
        return null;
    }

    private function jobPrioritySql(string $alias = ''): string
    {
        $prefix = $alias === '' ? '' : $alias . '.';
        return '(CASE WHEN ' . $prefix . 'publication_state_json IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(' . $prefix . 'publication_state_json, \'$.mode\')) <> \'discard\' THEN 7'
            . ' WHEN ' . $prefix . 'work_kind = \'adjustment\' THEN IF(' . $prefix . 'state = \'failed\', 4, 4 + 2 * (' . $prefix . 'source_position_id IS NOT NULL))'
            . ' ELSE (' . $prefix . 'source_position_id IS NOT NULL) END)';
    }

    private function jobEligibilitySql(string $alias = ''): string
    {
        $prefix = $alias === '' ? '' : $alias . '.';
        return '((' . $prefix . 'work_kind <> \'adjustment\' OR ' . $prefix . 'state <> \'failed\' OR ' . $prefix . 'publication_ready = 1 OR COALESCE(JSON_EXTRACT(' . $prefix . 'state_json, \'$.source_reservation_index\'), 0) > 0 OR ' . $prefix . 'updated_at <= ?) AND (' . $prefix . 'input_ready = 1 OR ' . $prefix . 'input_expires_at <= ?) OR ' . $prefix . 'publication_state_json IS NOT NULL)';
    }

    private function startRecomputeJob(int $jobId, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET state = \'running\', attempt_count = attempt_count + 1, error_message = NULL, updated_at = :updated WHERE id = :id');
        $statement->execute(['updated' => $this->format($now), 'id' => $jobId]);
    }

    /** @param RecomputeState $state */
    private function updateRecomputeJobProgress(int $jobId, ?DateTimeImmutable $cursorMeasuredAt, ?int $cursorPositionId, array $state, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET state = \'pending\', cursor_measured_at = :cursor_measured, cursor_position_id = :cursor_id, state_json = :state, error_message = NULL, updated_at = :updated WHERE id = :id');
        $statement->execute([
            'cursor_measured' => $cursorMeasuredAt === null ? null : $this->format($cursorMeasuredAt),
            'cursor_id' => $cursorPositionId,
            'state' => json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'updated' => $this->format($now),
            'id' => $jobId,
        ]);
    }

    private function finishRecomputeJob(int $jobId, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET state = \'published\', publication_ready = 0, publication_state_json = NULL, error_message = NULL, updated_at = :updated, published_at = :published WHERE id = :id');
        $statement->execute(['updated' => $this->format($now), 'published' => $this->format($now), 'id' => $jobId]);
    }

    private function recordRecomputeFailure(int $jobId, int $previousAttemptCount, string $reason, DateTimeImmutable $now): void
    {
        $statement = $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable
            . ' SET state = IF(attempt_count = :state_attempt AND state IN (\'pending\', \'running\', \'failed\'), \'failed\', state),'
            . ' error_message = IF(attempt_count = :error_attempt AND state IN (\'pending\', \'running\', \'failed\'), :reason, error_message),'
            . ' updated_at = IF(attempt_count = :time_attempt AND state IN (\'pending\', \'running\', \'failed\'), :updated, updated_at),'
            . ' attempt_count = attempt_count + 1 WHERE id = :id');
        $statement->execute(['state_attempt' => $previousAttemptCount, 'error_attempt' => $previousAttemptCount, 'reason' => $reason, 'time_attempt' => $previousAttemptCount, 'updated' => $this->format($now), 'id' => $jobId]);
    }

    private function corruptWorkReason(Throwable $failure): ?string
    {
        if ($failure instanceof \JsonException) {
            return 'recompute_state';
        }
        if (!$failure instanceof TrackException) {
            return null;
        }
        return in_array($failure->reason, ['recompute_configuration', 'recompute_state', 'track_field', 'track_date'], true)
            ? $failure->reason
            : null;
    }

    private function excludeCorruptJob(int $jobId, int $deviceId, int $previousAttemptCount, string $reason, DateTimeImmutable $now): bool
    {
        return $this->transactions->run($this->pdo, function () use ($jobId, $deviceId, $previousAttemptCount, $reason, $now): bool {
            $device = $this->pdo->prepare('SELECT id FROM ' . $this->devicesTable . ' WHERE id = ? FOR UPDATE');
            $device->execute([$deviceId]);
            if ($device->fetchColumn() === false) {
                return false;
            }
            $job = $this->pdo->prepare('SELECT attempt_count, state FROM ' . $this->recomputeJobsTable . ' WHERE id = ? AND device_id = ? FOR UPDATE');
            $job->execute([$jobId, $deviceId]);
            $current = $this->fetch($job);
            if ($current === null || $this->intValue($current['attempt_count']) !== $previousAttemptCount || !in_array($current['state'], ['pending', 'running', 'failed'], true)) {
                return false;
            }
            $this->pdo->prepare('DELETE FROM ' . $this->progressTable . ' WHERE device_id = ? AND build_job_id = ?')->execute([$deviceId, $jobId]);
            $this->pdo->prepare('DELETE FROM ' . $this->checkpointsTable . ' WHERE device_id = ? AND build_job_id = ?')->execute([$deviceId, $jobId]);
            $this->pdo->prepare('DELETE FROM ' . $this->motionEventsTable . ' WHERE device_id = ? AND build_job_id = ?')->execute([$deviceId, $jobId]);
            $this->pdo->prepare('UPDATE ' . $this->motionEventsTable . ' SET pending_delete_job_id = NULL WHERE device_id = ? AND pending_delete_job_id = ?')->execute([$deviceId, $jobId]);
            $this->pdo->prepare('UPDATE ' . $this->tracksTable . ' SET pending_supersede_job_id = NULL WHERE device_id = ? AND pending_supersede_job_id = ?')->execute([$deviceId, $jobId]);
            $this->pdo->prepare('UPDATE ' . $this->tracksTable . ' SET status = \'invalid\', build_job_id = NULL, pending_supersede_job_id = NULL, revision = revision + 1, updated_at = ? WHERE device_id = ? AND build_job_id = ?')->execute([$this->format($now), $deviceId, $jobId]);
            $result = json_encode(['success' => false, 'error' => $reason, 'excluded' => true], JSON_THROW_ON_ERROR);
            $update = $this->pdo->prepare('UPDATE ' . $this->recomputeJobsTable . ' SET state = \'published\', result_json = ?, error_message = ?, attempt_count = attempt_count + 1, publication_ready = 0, publication_state_json = NULL, updated_at = ?, published_at = ? WHERE id = ? AND device_id = ? AND attempt_count = ? AND state IN (\'pending\', \'running\', \'failed\')');
            $date = $this->format($now);
            $update->execute([$result, $reason, $date, $date, $jobId, $deviceId, $previousAttemptCount]);
            return $update->rowCount() === 1;
        });
    }

    private function configuration(mixed $value): TrackRecomputeConfiguration
    {
        if (!is_string($value)) {
            throw new TrackException('recompute_configuration');
        }
        try {
            $data = json_decode($value, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new TrackException('recompute_configuration');
        }
        if (!is_array($data)) {
            throw new TrackException('recompute_configuration');
        }
        try {
            return new TrackRecomputeConfiguration(
                maximumGapSeconds: $this->intValue($data['maximum_gap_seconds'] ?? null),
                minimumMovementMeters: $this->floatValue($data['minimum_movement_meters'] ?? null),
                stillnessRadiusMeters: $this->floatValue($data['stillness_radius_meters'] ?? null),
                confirmationPoints: $this->intValue($data['confirmation_points'] ?? null),
                stoppedSeconds: $this->intValue($data['stopped_seconds'] ?? null),
                algorithmVersion: $this->stringValue($data['algorithm_version'] ?? null),
            );
        } catch (TrackException) {
            throw new TrackException('recompute_configuration');
        }
    }

    /** @return RecomputeState */
    private function state(mixed $value): array
    {
        try {
            return $this->parseStateValues($value);
        } catch (TrackException $failure) {
            if (in_array($failure->reason, ['track_field', 'track_date'], true)) {
                throw new TrackException('recompute_state');
            }
            throw $failure;
        }
    }

    /** @return RecomputeState */
    private function parseStateValues(mixed $value): array
    {
        if (!is_string($value)) {
            throw new TrackException('recompute_state');
        }
        try {
            $data = json_decode($value, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new TrackException('recompute_state');
        }
        if (!is_array($data)) {
            throw new TrackException('recompute_state');
        }
        foreach (['previous', 'motion_state', 'movement_evidence_points', 'movement_anchor', 'stop_anchor', 'current_track_id', 'current_distance_meters', 'current_position_order', 'current_start_event_id', 'manual_signature', 'context_complete', 'context_cursor'] as $key) {
            if (!array_key_exists($key, $data)) {
                throw new TrackException('recompute_state');
            }
        }
        $previousData = $data['previous'];
        if ($previousData !== null && !is_array($previousData)) {
            throw new TrackException('recompute_state');
        }
        $previous = $previousData === null ? null : [
            'id' => $this->intValue($previousData['id'] ?? null),
            'measured_at' => $this->stringValue($previousData['measured_at'] ?? null),
            'latitude' => $this->floatValue($previousData['latitude'] ?? null),
            'longitude' => $this->floatValue($previousData['longitude'] ?? null),
        ];
        $trackId = $data['current_track_id'];
        $eventId = $data['current_start_event_id'];
        $trackId = $trackId === null ? null : $this->intValue($trackId);
        $eventId = $eventId === null ? null : $this->intValue($eventId);
        $distance = $this->floatValue($data['current_distance_meters'] ?? null);
        $order = $this->intValue($data['current_position_order'] ?? null);
        if ($distance < 0 || $order < 0 || ($eventId !== null && $trackId === null)) {
            throw new TrackException('recompute_state');
        }
        $motionState = $data['motion_state'];
        if (!is_string($motionState) || !in_array($motionState, ['stopped', 'possibly_moving', 'moving', 'possibly_stopped'], true)) {
            throw new TrackException('recompute_state');
        }
        $evidence = $this->intValue($data['movement_evidence_points'] ?? null);
        $anchorData = $data['stop_anchor'];
        if ($anchorData !== null && !is_array($anchorData)) {
            throw new TrackException('recompute_state');
        }
        $anchor = $anchorData === null ? null : [
            'id' => $this->intValue($anchorData['id'] ?? null),
            'measured_at' => $this->stringValue($anchorData['measured_at'] ?? null),
            'latitude' => $this->floatValue($anchorData['latitude'] ?? null),
            'longitude' => $this->floatValue($anchorData['longitude'] ?? null),
        ];
        $movementAnchorData = $data['movement_anchor'];
        if ($movementAnchorData !== null && !is_array($movementAnchorData)) {
            throw new TrackException('recompute_state');
        }
        $movementAnchor = $movementAnchorData === null ? null : [
            'id' => $this->intValue($movementAnchorData['id'] ?? null),
            'measured_at' => $this->stringValue($movementAnchorData['measured_at'] ?? null),
            'latitude' => $this->floatValue($movementAnchorData['latitude'] ?? null),
            'longitude' => $this->floatValue($movementAnchorData['longitude'] ?? null),
        ];
        if ($evidence < 0 || ($motionState === 'possibly_moving') !== ($evidence > 0) || ($motionState === 'possibly_stopped') !== ($anchor !== null)) {
            throw new TrackException('recompute_state');
        }
        if ($previous === null && ($movementAnchor !== null || $trackId !== null || $eventId !== null || $motionState !== 'stopped')) {
            throw new TrackException('recompute_state');
        }
        if ($previous !== null && ($motionState === 'stopped' || $motionState === 'possibly_moving') !== ($movementAnchor !== null)) {
            throw new TrackException('recompute_state');
        }
        if ($previous !== null && ($motionState === 'moving' || $motionState === 'possibly_stopped') !== ($movementAnchor === null)) {
            throw new TrackException('recompute_state');
        }
        if ($motionState === 'stopped' && ($trackId !== null || $eventId !== null || $anchor !== null || $evidence !== 0)) {
            throw new TrackException('recompute_state');
        }
        if ($motionState === 'possibly_moving' && ($trackId === null || $eventId !== null || $anchor !== null)) {
            throw new TrackException('recompute_state');
        }
        if ($motionState === 'moving' && ($trackId === null || $eventId === null || $anchor !== null || $evidence !== 0)) {
            throw new TrackException('recompute_state');
        }
        if ($motionState === 'possibly_stopped' && ($trackId === null || $eventId === null || $evidence !== 0)) {
            throw new TrackException('recompute_state');
        }
        $manualSignature = $data['manual_signature'];
        if ($manualSignature !== null && (!is_string($manualSignature) || preg_match('/^[a-f0-9]{64}$/D', $manualSignature) !== 1)) {
            throw new TrackException('recompute_state');
        }
        $contextComplete = $data['context_complete'];
        $contextData = $data['context_cursor'];
        if (!is_bool($contextComplete) || ($contextData !== null && (!is_array($contextData) || $contextComplete))) {
            throw new TrackException('recompute_state');
        }
        $contextCursor = $contextData === null ? null : [
            'id' => $this->intValue($contextData['id'] ?? null),
            'measured_at' => $this->stringValue($contextData['measured_at'] ?? null),
            'latitude' => $this->floatValue($contextData['latitude'] ?? null),
            'longitude' => $this->floatValue($contextData['longitude'] ?? null),
        ];
        if ($contextCursor !== null && $contextCursor['id'] < 1) {
            throw new TrackException('recompute_state');
        }
        return [
            'previous' => $previous,
            'motion_state' => $motionState,
            'movement_evidence_points' => $evidence,
            'movement_anchor' => $movementAnchor,
            'stop_anchor' => $anchor,
            'current_track_id' => $trackId,
            'current_distance_meters' => $distance,
            'current_position_order' => $order,
            'current_start_event_id' => $eventId,
            'manual_signature' => $manualSignature,
            'context_complete' => $contextComplete,
            'context_cursor' => $contextCursor,
        ];
    }

    /** @param array<string,mixed> $value */
    private function statePoint(array $value): PositionPoint
    {
        return new PositionPoint(
            $this->intValue($value['id'] ?? null),
            $this->dateValue($value['measured_at'] ?? null),
            $this->floatValue($value['latitude'] ?? null),
            $this->floatValue($value['longitude'] ?? null),
        );
    }

    /** @return array{id: int, measured_at: string, latitude: float, longitude: float} */
    private function pointState(PositionPoint $point): array
    {
        return [
            'id' => $point->id,
            'measured_at' => $this->format($point->measuredAt),
            'latitude' => $point->latitude,
            'longitude' => $point->longitude,
        ];
    }

    private function configurationForDevice(int $deviceId): TrackRecomputeConfiguration
    {
        $query = $this->pdo->prepare(
            'SELECT stopped_seconds, stillness_radius_meters, minimum_movement_meters FROM '
            . $this->deviceTrackConfigurationTable . ' WHERE device_id = ? LIMIT 1',
        );
        $query->execute([$deviceId]);
        $row = $this->fetch($query);
        if ($row === null) {
            return new TrackRecomputeConfiguration();
        }

        return new TrackRecomputeConfiguration(
            minimumMovementMeters: $this->floatValue($row['minimum_movement_meters'] ?? null),
            stillnessRadiusMeters: $this->floatValue($row['stillness_radius_meters'] ?? null),
            stoppedSeconds: $this->intValue($row['stopped_seconds'] ?? null),
        );
    }

    /** @param RecomputeState $state */
    private function processPoint(int $jobId, int $deviceId, PositionPoint $point, array &$state, TrackRecomputeConfiguration $configuration, DateTimeImmutable $now, int $sourcePositionId): void
    {
        $previousValue = $state['previous'];
        $previous = $previousValue === null ? null : $this->statePoint($previousValue);
        $gapSeconds = $previous === null ? 0.0 : $point->measuredAt->getTimestamp() - $previous->measuredAt->getTimestamp() + ((int) $point->measuredAt->format('v') - (int) $previous->measuredAt->format('v')) / 1000;
        if ($previous !== null && $gapSeconds > $configuration->maximumGapSeconds) {
            $this->finishSegment($jobId, $deviceId, $state, $configuration, $now, $previous, false);
            $this->insertMotionEvent($deviceId, $previous, 'uncertain', $configuration, $now, $jobId);
            $previous = null;
        }
        if ($previous === null) {
            $state['previous'] = $this->pointState($point);
            $state['motion_state'] = 'stopped';
            $state['movement_evidence_points'] = 0;
            $state['movement_anchor'] = $this->pointState($point);
            $state['stop_anchor'] = null;
            $this->insertMotionEvent($deviceId, $point, 'stopped', $configuration, $now, $jobId);
            return;
        }

        $distance = $this->distanceMeters($previous, $point);
        $movementAnchorValue = $state['movement_anchor'];
        $movementAnchor = $movementAnchorValue === null ? null : $this->statePoint($movementAnchorValue);
        $movementEvidence = $movementAnchor !== null && $this->distanceMeters($movementAnchor, $point) > $configuration->stillnessRadiusMeters;
        $motionState = $state['motion_state'];
        if ($motionState === 'stopped') {
            if ($movementEvidence) {
                $this->openCandidateTrack($jobId, $deviceId, $movementAnchor ?? $previous, $previous, $point, $state, $configuration, $now, $sourcePositionId);
                $state['motion_state'] = 'possibly_moving';
                $state['movement_evidence_points'] = 1;
            } elseif ($movementAnchor !== null) {
                $dwellSeconds = $point->measuredAt->getTimestamp() - $movementAnchor->measuredAt->getTimestamp()
                    + ((int) $point->measuredAt->format('v') - (int) $movementAnchor->measuredAt->format('v')) / 1000;
                if ($dwellSeconds >= $configuration->stoppedSeconds) {
                    $state['movement_anchor'] = $this->pointState($point);
                }
            }
        } elseif ($motionState === 'possibly_moving') {
            if (!$movementEvidence) {
                $this->discardCandidateTrack($jobId, $state);
                $state['motion_state'] = 'stopped';
                $state['movement_evidence_points'] = 0;
            } else {
                $this->appendTrackPoint($jobId, $deviceId, $state, $point, $distance, $now);
                $state['movement_evidence_points']++;
                if ($state['movement_evidence_points'] >= $configuration->confirmationPoints) {
                    $state['motion_state'] = 'moving';
                    $state['movement_evidence_points'] = 0;
                    $state['movement_anchor'] = null;
                    $state['current_start_event_id'] = $this->insertMotionEvent($deviceId, $point, 'moving', $configuration, $now, $jobId);
                }
            }
        } elseif ($motionState === 'moving') {
            $this->appendTrackPoint($jobId, $deviceId, $state, $point, $distance, $now);
            if ($distance <= $configuration->stillnessRadiusMeters) {
                $state['motion_state'] = 'possibly_stopped';
                $state['stop_anchor'] = $this->pointState($point);
            }
        } elseif ($motionState === 'possibly_stopped') {
            $this->appendTrackPoint($jobId, $deviceId, $state, $point, $distance, $now);
            $anchorValue = $state['stop_anchor'];
            if (!is_array($anchorValue)) {
                throw new TrackException('recompute_state');
            }
            $anchor = $this->statePoint($anchorValue);
            if ($this->distanceMeters($anchor, $point) <= $configuration->stillnessRadiusMeters) {
                $stoppedFor = $point->measuredAt->getTimestamp() - $anchor->measuredAt->getTimestamp() + ((int) $point->measuredAt->format('v') - (int) $anchor->measuredAt->format('v')) / 1000;
                if ($stoppedFor >= $configuration->stoppedSeconds) {
                    $stoppedEventWritten = $this->finishSegment($jobId, $deviceId, $state, $configuration, $now, $point);
                    $state['previous'] = $this->pointState($point);
                    $state['motion_state'] = 'stopped';
                    $state['movement_anchor'] = $this->pointState($point);
                    if (!$stoppedEventWritten) {
                        $this->insertMotionEvent($deviceId, $point, 'stopped', $configuration, $now, $jobId);
                    }
                    return;
                }
            } else {
                $state['motion_state'] = 'moving';
                $state['stop_anchor'] = null;
            }
        }
        $state['previous'] = $this->pointState($point);
    }

    /** @param RecomputeState $state */
    private function finishSegment(int $jobId, int $deviceId, array &$state, TrackRecomputeConfiguration $configuration, DateTimeImmutable $now, PositionPoint $last, bool $emitStoppedEvent = true): bool
    {
        $trackId = $state['current_track_id'];
        if ($trackId === null) {
            $state['motion_state'] = 'stopped';
            $state['movement_evidence_points'] = 0;
            $state['movement_anchor'] = $state['previous'];
            $state['stop_anchor'] = null;
            return false;
        }
        if ($state['current_start_event_id'] === null || $state['current_distance_meters'] < $configuration->minimumMovementMeters) {
            $this->discardCandidateTrack($jobId, $state);
            $stoppedEventWritten = false;
        } elseif ($emitStoppedEvent) {
            $eventId = $this->insertMotionEvent($deviceId, $last, 'stopped', $configuration, $now, $jobId);
            if ($eventId < 1) {
                throw new TrackException('recompute_event');
            }
            $stoppedEventWritten = true;
        } else {
            $stoppedEventWritten = false;
        }
        $state = [
            'previous' => $this->pointState($last),
            'motion_state' => 'stopped',
            'movement_evidence_points' => 0,
            'movement_anchor' => $this->pointState($last),
            'stop_anchor' => null,
            'current_track_id' => null,
            'current_distance_meters' => 0.0,
            'current_position_order' => 0,
            'current_start_event_id' => null,
            'manual_signature' => $state['manual_signature'],
            'context_complete' => $state['context_complete'],
            'context_cursor' => $state['context_cursor'],
        ];
        return $stoppedEventWritten;
    }

    /** @param RecomputeState $state */
    private function openCandidateTrack(
        int $jobId,
        int $deviceId,
        PositionPoint $anchor,
        PositionPoint $previous,
        PositionPoint $point,
        array &$state,
        TrackRecomputeConfiguration $configuration,
        DateTimeImmutable $now,
        int $sourcePositionId,
    ): void {
        $opening = [$anchor];
        if ($anchor->id !== $previous->id) {
            $cursorAt = $anchor->measuredAt;
            $cursorId = $anchor->id;
            do {
                $page = $this->positionReader->historyAfter($deviceId, $anchor->measuredAt, $point->measuredAt, $cursorAt, $cursorId, 500, $sourcePositionId);
                $this->assertMemoryReserve();
                $done = !$page->hasMore;
                foreach ($page->points as $candidate) {
                    $timeOrder = $candidate->measuredAt <=> $point->measuredAt;
                    if ($timeOrder > 0 || ($timeOrder === 0 && $candidate->id >= $point->id)) {
                        $done = true;
                        break;
                    }
                    $opening[] = $candidate;
                    $cursorAt = $candidate->measuredAt;
                    $cursorId = $candidate->id;
                }
            } while (!$done);
        }
        $opening[] = $point;

        $trackId = $this->insertTrack($deviceId, $anchor->id, $point->id, $anchor->measuredAt, $point->measuredAt, $configuration->algorithmVersion, $now, 'provisional', false, 'synthetic', $jobId);
        $this->jobOwnedTracks[$trackId] = true;
        $distance = 0.0;
        $lastOrder = 0;
        foreach ($opening as $order => $member) {
            $this->insertTrackPosition($trackId, $member, $order);
            if ($order > 0) {
                $distance += $this->distanceMeters($opening[$order - 1], $member);
            }
            $lastOrder = $order;
        }
        $state['current_track_id'] = $trackId;
        $state['current_distance_meters'] = $distance;
        $state['current_position_order'] = $lastOrder;
        $state['current_start_event_id'] = null;
        $state['movement_anchor'] = $state['movement_anchor'] ?? $this->pointState($anchor);
        $state['stop_anchor'] = null;
    }

    /** @param RecomputeState $state */
    private function appendTrackPoint(int $jobId, int $deviceId, array &$state, PositionPoint $point, float $distance, DateTimeImmutable $now): void
    {
        $trackId = $state['current_track_id'];
        if ($trackId === null) {
            throw new TrackException('recompute_state');
        }
        $state['current_distance_meters'] += $distance;
        $state['current_position_order']++;
        $this->insertTrackPosition($trackId, $point, $state['current_position_order']);
        $this->queueTrackUpdate($trackId, $deviceId, $point, $now, $jobId);
    }

    /** @param RecomputeState $state */
    private function discardCandidateTrack(int $jobId, array &$state): void
    {
        $trackId = $state['current_track_id'];
        if ($trackId === null) {
            return;
        }
        if (!isset($this->jobOwnedTracks[$trackId])) {
            $owned = $this->pdo->prepare('SELECT id FROM ' . $this->tracksTable . ' WHERE id = ? AND build_job_id = ? AND manually_edited = 0');
            $owned->execute([$trackId, $jobId]);
            if ($owned->fetchColumn() === false) {
                throw new TrackException('recompute_state');
            }
        }
        $this->pendingTrackInvalidations[$trackId] = $jobId;
        if ($state['current_start_event_id'] !== null) {
            $this->pendingEventDeletes[$state['current_start_event_id']] = $jobId;
        }
        $state['current_track_id'] = null;
        $state['current_distance_meters'] = 0.0;
        $state['current_position_order'] = 0;
        $state['current_start_event_id'] = null;
        $state['stop_anchor'] = null;
    }

    private function insertMotionEvent(int $deviceId, PositionPoint $point, string $state, TrackRecomputeConfiguration $configuration, DateTimeImmutable $now, ?int $buildJobId = null): int
    {
        $statement = $this->pdo->prepare('INSERT INTO ' . $this->motionEventsTable . ' (public_id, device_id, event_at, position_id, state, source, detection_method, algorithm_version, confidence, details_json, build_job_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $details = json_encode(['minimum_movement_meters' => $configuration->minimumMovementMeters, 'stillness_radius_meters' => $configuration->stillnessRadiusMeters, 'confirmation_points' => $configuration->confirmationPoints, 'stopped_seconds' => $configuration->stoppedSeconds], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $statement->execute([(new PublicIdGenerator())->generate('mve_'), $deviceId, $this->format($point->measuredAt), $point->id, $state, 'automatic', 'synthetic_hysteresis', $configuration->algorithmVersion, null, $details, $buildJobId, $this->format($now)]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string,mixed>|null */
    private function fetch(PDOStatement $statement): ?array
    {
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @param array<string,mixed> $row */
    private function record(array $row): TrackRecord
    {
        return new TrackRecord($this->intValue($row['id'] ?? null), $this->stringValue($row['public_id'] ?? null), $this->intValue($row['device_id'] ?? null), $row['start_position_id'] === null ? null : $this->intValue($row['start_position_id']), $row['end_position_id'] === null ? null : $this->intValue($row['end_position_id']), $row['start_at'] === null ? null : $this->dateValue($row['start_at']), $row['end_at'] === null ? null : $this->dateValue($row['end_at']), $this->stringValue($row['status'] ?? null), $this->stringValue($row['detection_method'] ?? null), $this->stringValue($row['algorithm_version'] ?? null), $this->intValue($row['revision'] ?? null), (bool) ($row['manually_edited'] ?? false));
    }

    private function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1) {
            return (int) $value;
        }
        throw new TrackException('track_field');
    }

    private function stringValue(mixed $value): string
    {
        if (!is_string($value)) {
            throw new TrackException('track_field');
        }
        return $value;
    }

    private function floatValue(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }
        throw new TrackException('track_field');
    }

    private function dateValue(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new TrackException('track_date');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new TrackException('track_date');
        }
        return $date;
    }

    private function format(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
