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
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Database\TransactionRunner;
use TrackingPlatform\Shared\Id\PublicIdGenerator;

/** Synchronous manual split, merge and logical deletion. */
final class PdoTrackAdjustmentRepository
{
    private readonly string $jobs;
    private readonly string $tracks;
    private readonly string $members;
    private readonly string $positions;
    private readonly string $progress;
    private readonly string $copyMembers;
    private readonly string $sourceManifest;
    private readonly string $inputSources;
    private readonly string $devices;
    private readonly string $users;
    private readonly string $adjustments;
    private readonly string $events;
    private readonly string $checkpoints;
    private readonly AccessPolicy $access;

    public function __construct(private readonly PDO $pdo, private readonly TableNameResolver $tables, private readonly TransactionRunner $transactions = new TransactionRunner())
    {
        $this->jobs = $tables->resolve('tracking_recompute_jobs');
        $this->tracks = $tables->resolve('tracks');
        $this->members = $tables->resolve('track_positions');
        $this->positions = $tables->resolve('positions');
        $this->progress = $tables->resolve('tracking_device_progress');
        $this->copyMembers = $tables->resolve('tracking_adjustment_members');
        $this->sourceManifest = $tables->resolve('tracking_adjustment_sources');
        $this->inputSources = $tables->resolve('tracking_adjustment_inputs');
        $this->devices = $tables->resolve('devices');
        $this->users = $tables->resolve('users');
        $this->adjustments = $tables->resolve('track_adjustments');
        $this->events = $tables->resolve('motion_events');
        $this->checkpoints = $tables->resolve('tracking_motion_checkpoints');
        $this->access = new AccessPolicy(new PdoAccessRepository($pdo, $tables));
    }

    /** @param array<string, mixed> $details */
    public function applyImmediate(int $deviceId, int $actorId, string $trackPublicId, string $action, array $details, int $expectedRevision, DateTimeImmutable $now): TrackAdjustmentResult
    {
        if ($this->pdo->inTransaction()) {
            throw new TrackException('adjustment_transaction');
        }
        if (!in_array($action, ['invalidate', 'split', 'merge'], true)) {
            throw new TrackException('adjustment');
        }
        $mergeInputs = $action === 'merge' ? $this->mergeInputs($details) : [];
        $owner = $this->pdo->prepare('SELECT owner_user_id FROM ' . $this->devices . ' WHERE id = ?');
        $owner->execute([$deviceId]);
        $ownerId = $owner->fetchColumn();
        if ($ownerId === false) {
            throw new TrackException('track_not_found');
        }
        $ownerId = $this->integer($ownerId);
        return $this->transactions->run($this->pdo, function () use ($deviceId, $actorId, $ownerId, $trackPublicId, $action, $details, $mergeInputs, $expectedRevision, $now): TrackAdjustmentResult {
            $target = $this->lockManagedTarget($deviceId, $actorId, $ownerId, $trackPublicId, $expectedRevision);
            $date = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
            if ($action === 'invalidate') {
                return $this->invalidate($deviceId, $actorId, $target, $expectedRevision, $date);
            }
            if ($action === 'split') {
                return $this->split($deviceId, $actorId, $target, $details, $date);
            }
            if (($details['previous_only'] ?? false) === true) {
                $previous = (new PdoTrackRepository($this->pdo, $this->tables))->adjacent($deviceId, $this->string($target['public_id']), 'older');
                if ($previous === null || count($mergeInputs) !== 1 || $mergeInputs[0]['id'] !== $previous->publicId || $mergeInputs[0]['revision'] !== $previous->revision) {
                    throw new TrackException('revision_conflict');
                }
            }
            return $this->merge($deviceId, $actorId, $target, $mergeInputs, $date);
        });
    }

    /** Excludes an obsolete queued manual job without reconstructing it.
     *  @param array<string, mixed> $job
     */
    public function excludeQueuedJob(array $job, DateTimeImmutable $now): TrackRecomputeProcessResult
    {
        $jobId = $this->integer($job['id'] ?? null);
        $deviceId = $this->integer($job['device_id'] ?? null);
        $publicationReady = $this->integer($job['publication_ready'] ?? 0, allowZero: true);
        if ($publicationReady === 0) {
            $deleteMembers = $this->pdo->prepare('DELETE tp FROM ' . $this->members . ' tp INNER JOIN ' . $this->tracks . ' t ON t.id = tp.track_id WHERE t.device_id = ? AND t.build_job_id = ?');
            $deleteMembers->execute([$deviceId, $jobId]);
            $this->pdo->prepare('DELETE FROM ' . $this->events . ' WHERE device_id = ? AND build_job_id = ?')->execute([$deviceId, $jobId]);
            $this->pdo->prepare('DELETE FROM ' . $this->checkpoints . ' WHERE device_id = ? AND build_job_id = ?')->execute([$deviceId, $jobId]);
            $this->pdo->prepare('DELETE FROM ' . $this->tracks . ' WHERE device_id = ? AND build_job_id = ?')->execute([$deviceId, $jobId]);
            $this->pdo->prepare('UPDATE ' . $this->tracks . ' SET pending_supersede_job_id = NULL WHERE device_id = ? AND pending_supersede_job_id = ?')->execute([$deviceId, $jobId]);
        }
        foreach ([$this->copyMembers, $this->sourceManifest, $this->inputSources] as $table) {
            $this->pdo->prepare('DELETE FROM ' . $table . ' WHERE job_id = ?')->execute([$jobId]);
        }
        $date = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
        $result = ['success' => false, 'error' => $publicationReady === 0 ? 'adjustment_removed' : 'adjustment_removed_visible'];
        $update = $this->pdo->prepare('UPDATE ' . $this->jobs . ' SET state = \'published\', result_json = ?, error_message = NULL, published_at = ?, updated_at = ? WHERE id = ?');
        $update->execute([json_encode($result, JSON_THROW_ON_ERROR), $date, $date, $jobId]);
        return new TrackRecomputeProcessResult($jobId, 'excluded', 0, $result['error'], $deviceId, false);
    }

    public function find(int $deviceId, string $publicId): ?TrackAdjustmentJob
    {
        $query = $this->pdo->prepare('SELECT id, public_id, device_id, state, result_json FROM ' . $this->jobs . ' WHERE device_id = ? AND public_id = ? AND work_kind = \'adjustment\'');
        $query->execute([$deviceId, $publicId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        try {
            $result = $row['result_json'] === null ? null : json_decode($this->string($row['result_json']), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new TrackException('adjustment_state');
        }
        if ($result !== null && !is_array($result)) {
            throw new TrackException('adjustment_state');
        }
        if ($result !== null) {
            $normalized = [];
            foreach ($result as $key => $value) {
                if (!is_string($key)) {
                    throw new TrackException('adjustment_state');
                }
                $normalized[$key] = $value;
            }
            $result = $normalized;
        }
        return new TrackAdjustmentJob($this->integer($row['id']), $this->string($row['public_id']), $this->integer($row['device_id']), $this->string($row['state']), $result);
    }

    /** @param array<string, mixed> $details
     *  @return list<array{id: string, revision: int}>
     */
    private function mergeInputs(array $details): array
    {
        $raw = $details['track_sources'] ?? null;
        if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
            throw new TrackException('merge_tracks');
        }
        $inputs = [];
        foreach ($raw as $input) {
            if (!is_array($input) || (!is_string($input['id'] ?? null) && !is_int($input['id'] ?? null))) {
                throw new TrackException('merge_tracks');
            }
            $id = (string) $input['id'];
            $revision = $this->integer($input['revision'] ?? null, 'revision_conflict');
            if (preg_match('/\A.{1,64}\z/usD', $id) !== 1 || $revision > 4294967295) {
                throw new TrackException('merge_tracks');
            }
            $inputs[] = ['id' => $id, 'revision' => $revision];
        }
        return $inputs;
    }

    /** @param array<string, mixed> $target */
    private function invalidate(int $deviceId, int $actorId, array $target, int $expectedRevision, string $date): TrackAdjustmentResult
    {
        $latest = $this->pdo->prepare('SELECT t.id FROM ' . $this->tracks . ' t LEFT JOIN ' . $this->progress . ' progress ON progress.device_id = t.device_id WHERE t.device_id = ? AND t.status NOT IN (\'superseded\', \'invalid\') AND ' . $this->publishedTrackSql('t') . ' ORDER BY (progress.open_track_id = t.id) DESC, t.end_at DESC, t.start_at DESC, t.id DESC LIMIT 1');
        $latest->execute([$deviceId]);
        if ($this->integer($latest->fetchColumn()) === $this->integer($target['id'])) {
            throw new TrackException('last_track_protected');
        }
        $update = $this->pdo->prepare('UPDATE ' . $this->tracks . ' SET status = \'invalid\', manually_edited = 1, revision = revision + 1, updated_at = ? WHERE id = ? AND device_id = ? AND revision = ?');
        $update->execute([$date, $target['id'], $deviceId, $expectedRevision]);
        if ($update->rowCount() !== 1) {
            throw new TrackException('revision_conflict');
        }
        $manualSignature = $this->manualSignature($deviceId);
        $this->rebindAutomaticJobs($deviceId, [$this->integer($target['id'])], null, $date, $manualSignature);
        $this->updateProgressAfterAdjustment($deviceId, [$this->integer($target['id'])], null, $date, false, $manualSignature);
        $this->audit($deviceId, $this->integer($target['id']), $actorId, 'invalidate', [], $date);
        return new TrackAdjustmentResult([]);
    }

    /** @param array<string, mixed> $target
     *  @param array<string, mixed> $details
     */
    private function split(int $deviceId, int $actorId, array $target, array $details, string $date): TrackAdjustmentResult
    {
        $positionId = $this->integer($details['position_id'] ?? null, 'position_id');
        $sourceId = $this->integer($target['id']);
        $this->member($sourceId, $positionId);
        $this->validateSplitInterior($sourceId, $positionId);
        [$leftId, $leftPublic] = $this->insertTrack($deviceId, $date);
        [$rightId, $rightPublic] = $this->insertTrack($deviceId, $date);
        $this->copySplit($sourceId, $positionId, $leftId, $rightId, $date);
        $this->supersedeSources($deviceId, [$sourceId], $leftId, $date);
        $manualSignature = $this->manualSignature($deviceId);
        $targetOpen = $this->rebindAutomaticJobs($deviceId, [$sourceId], $rightId, $date, $manualSignature);
        $this->updateProgressAfterAdjustment($deviceId, [$sourceId], $rightId, $date, $targetOpen, $manualSignature);
        $this->audit($deviceId, $sourceId, $actorId, 'split', ['position_id' => $positionId, 'new_track_ids' => [$leftId, $rightId]], $date);
        return new TrackAdjustmentResult([$leftPublic, $rightPublic]);
    }

    /** @param array<string, mixed> $target
     *  @param list<array{id: string, revision: int}> $inputs
     */
    private function merge(int $deviceId, int $actorId, array $target, array $inputs, string $date): TrackAdjustmentResult
    {
        $sources = [$this->integer($target['id']) => $target];
        foreach ($inputs as $input) {
            $source = $this->source($deviceId, $input['id']);
            if ($this->integer($source['revision']) !== $input['revision']) {
                throw new TrackException('revision_conflict');
            }
            $sources[$this->integer($source['id'])] = $source;
        }
        if (count($sources) < 2) {
            throw new TrackException('merge_tracks');
        }
        ksort($sources, SORT_NUMERIC);
        [$mergedId, $mergedPublic] = $this->insertTrack($deviceId, $date);
        $sourceIds = array_keys($sources);
        $this->copyMerge($sourceIds, $mergedId, $date);
        $this->supersedeSources($deviceId, $sourceIds, $mergedId, $date);
        $manualSignature = $this->manualSignature($deviceId);
        $targetOpen = $this->rebindAutomaticJobs($deviceId, $sourceIds, $mergedId, $date, $manualSignature);
        $this->updateProgressAfterAdjustment($deviceId, $sourceIds, $mergedId, $date, $targetOpen, $manualSignature);
        $this->audit($deviceId, $this->integer($target['id']), $actorId, 'merge', ['new_track_id' => $mergedId, 'source_count' => count($sourceIds)], $date);
        return new TrackAdjustmentResult([$mergedPublic]);
    }

    /** @return array{int, string} */
    private function insertTrack(int $deviceId, string $date): array
    {
        $publicId = (new PublicIdGenerator())->generate('trp_');
        $insert = $this->pdo->prepare('INSERT INTO ' . $this->tracks . ' (public_id, device_id, status, detection_method, algorithm_version, revision, manually_edited, created_at, updated_at) VALUES (?, ?, \'confirmed\', \'manual\', \'manual-v1\', 1, 1, ?, ?)');
        $insert->execute([$publicId, $deviceId, $date, $date]);
        return [(int) $this->pdo->lastInsertId(), $publicId];
    }

    private function visibleMembersSql(): string
    {
        return 'SELECT p.id AS position_id, p.measured_at, COALESCE(tp.position_order, 18446744073709551615) AS source_order FROM ' . $this->members . ' tp INNER JOIN ' . $this->tracks . ' t ON t.id = tp.track_id LEFT JOIN ' . $this->members . ' start_tp ON start_tp.track_id = t.id AND start_tp.position_id = t.start_position_id LEFT JOIN ' . $this->members . ' end_tp ON end_tp.track_id = t.id AND end_tp.position_id = t.end_position_id INNER JOIN ' . $this->positions . ' p ON p.id = tp.position_id WHERE tp.track_id = ? AND p.usable_position = 1 AND (t.start_position_id IS NULL OR tp.position_order >= start_tp.position_order) AND (t.end_position_id IS NULL OR tp.position_order <= end_tp.position_order)';
    }

    private function publishedTrackSql(string $alias): string
    {
        return '((' . $alias . '.build_job_id IS NULL AND (' . $alias . '.pending_supersede_job_id IS NULL OR NOT EXISTS (SELECT 1 FROM ' . $this->jobs . ' source_publication WHERE source_publication.id = ' . $alias . '.pending_supersede_job_id AND source_publication.device_id = ' . $alias . '.device_id AND source_publication.publication_ready = 1))) OR (' . $alias . '.build_job_id IS NOT NULL AND EXISTS (SELECT 1 FROM ' . $this->jobs . ' target_publication WHERE target_publication.id = ' . $alias . '.build_job_id AND target_publication.device_id = ' . $alias . '.device_id AND target_publication.publication_ready = 1 AND target_publication.publication_state_json IS NOT NULL AND CAST(JSON_UNQUOTE(JSON_EXTRACT(target_publication.publication_state_json, \'$.hidden_track_id\')) AS UNSIGNED) <> ' . $alias . '.id)))';
    }

    private function validateSplitInterior(int $trackId, int $positionId): void
    {
        $first = $this->pdo->prepare('SELECT position_id FROM (' . $this->visibleMembersSql() . ') visible ORDER BY source_order ASC, measured_at ASC, position_id ASC LIMIT 1');
        $first->execute([$trackId]);
        $last = $this->pdo->prepare('SELECT position_id FROM (' . $this->visibleMembersSql() . ') visible ORDER BY source_order DESC, measured_at DESC, position_id DESC LIMIT 1');
        $last->execute([$trackId]);
        $firstId = $first->fetchColumn();
        $lastId = $last->fetchColumn();
        if ($firstId === false || $lastId === false || $this->integer($firstId) === $positionId || $this->integer($lastId) === $positionId) {
            throw new TrackException('split_position');
        }
    }

    private function copySplit(int $sourceId, int $splitPositionId, int $leftId, int $rightId, string $date): void
    {
        $selected = $this->pdo->prepare('SELECT source_order, measured_at FROM (' . $this->visibleMembersSql() . ') visible WHERE position_id = ?');
        $selected->execute([$sourceId, $splitPositionId]);
        $boundary = $selected->fetch(PDO::FETCH_ASSOC);
        $order = is_array($boundary) ? ($boundary['source_order'] ?? null) : null;
        if ((!is_int($order) && !is_string($order)) || !is_array($boundary)) {
            throw new TrackException('split_position');
        }
        $time = $this->string($boundary['measured_at'] ?? null);
        $left = '(source_order < ? OR (source_order = ? AND (measured_at < ? OR (measured_at = ? AND position_id <= ?))))';
        $right = '(source_order > ? OR (source_order = ? AND (measured_at > ? OR (measured_at = ? AND position_id > ?))))';
        $this->insertMembers($leftId, $this->visibleMembersSql(), $left, [$sourceId, $order, $order, $time, $time, $splitPositionId]);
        $this->insertMembers($rightId, $this->visibleMembersSql(), $right, [$sourceId, $order, $order, $time, $time, $splitPositionId]);
        $this->finalizeTrack($leftId, $date);
        $this->finalizeTrack($rightId, $date);
    }

    /** @param list<int> $sourceIds */
    private function copyMerge(array $sourceIds, int $targetId, string $date): void
    {
        $placeholders = implode(',', array_fill(0, count($sourceIds), '?'));
        $source = 'SELECT DISTINCT p.id AS position_id, p.measured_at FROM ' . $this->members . ' tp INNER JOIN ' . $this->tracks . ' t ON t.id = tp.track_id LEFT JOIN ' . $this->members . ' start_tp ON start_tp.track_id = t.id AND start_tp.position_id = t.start_position_id LEFT JOIN ' . $this->members . ' end_tp ON end_tp.track_id = t.id AND end_tp.position_id = t.end_position_id INNER JOIN ' . $this->positions . ' p ON p.id = tp.position_id WHERE tp.track_id IN (' . $placeholders . ') AND p.usable_position = 1 AND (t.start_position_id IS NULL OR tp.position_order >= start_tp.position_order) AND (t.end_position_id IS NULL OR tp.position_order <= end_tp.position_order)';
        $insert = $this->pdo->prepare('INSERT INTO ' . $this->members . ' (track_id, position_id, position_order) SELECT ?, ordered.position_id, ROW_NUMBER() OVER (ORDER BY ordered.measured_at, ordered.position_id) - 1 FROM (' . $source . ') ordered');
        $insert->execute([$targetId, ...$sourceIds]);
        if ($insert->rowCount() < 1) {
            throw new TrackException('merge_tracks');
        }
        $this->finalizeTrack($targetId, $date);
    }

    /** @param list<int|string> $parameters */
    private function insertMembers(int $targetId, string $sourceSql, string $condition, array $parameters): void
    {
        $insert = $this->pdo->prepare('INSERT INTO ' . $this->members . ' (track_id, position_id, position_order) SELECT ?, ordered.position_id, ROW_NUMBER() OVER (ORDER BY ordered.source_order, ordered.measured_at, ordered.position_id) - 1 FROM (' . $sourceSql . ') ordered WHERE ' . $condition);
        $insert->execute([$targetId, ...$parameters]);
        if ($insert->rowCount() < 1) {
            throw new TrackException('split_position');
        }
    }

    private function finalizeTrack(int $trackId, string $date): void
    {
        $firstQuery = $this->pdo->prepare('SELECT tp.position_id, p.measured_at FROM ' . $this->members . ' tp INNER JOIN ' . $this->positions . ' p ON p.id = tp.position_id WHERE tp.track_id = ? ORDER BY tp.position_order ASC, p.measured_at ASC, p.id ASC LIMIT 1');
        $lastQuery = $this->pdo->prepare('SELECT tp.position_id, p.measured_at FROM ' . $this->members . ' tp INNER JOIN ' . $this->positions . ' p ON p.id = tp.position_id WHERE tp.track_id = ? ORDER BY tp.position_order DESC, p.measured_at DESC, p.id DESC LIMIT 1');
        $firstQuery->execute([$trackId]);
        $lastQuery->execute([$trackId]);
        $first = $firstQuery->fetch(PDO::FETCH_ASSOC);
        $last = $lastQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($first) || !is_array($last)) {
            throw new TrackException('adjustment_state');
        }
        $update = $this->pdo->prepare('UPDATE ' . $this->tracks . ' SET start_position_id = ?, end_position_id = ?, start_at = ?, end_at = ?, updated_at = ? WHERE id = ?');
        $update->execute([$first['position_id'], $last['position_id'], $first['measured_at'], $last['measured_at'], $date, $trackId]);
        if ($update->rowCount() !== 1) {
            throw new TrackException('adjustment_state');
        }
    }

    /** @param list<int> $sourceIds */
    private function supersedeSources(int $deviceId, array $sourceIds, int $replacementId, string $date): void
    {
        $placeholders = implode(',', array_fill(0, count($sourceIds), '?'));
        $update = $this->pdo->prepare('UPDATE ' . $this->tracks . ' SET status = \'superseded\', superseded_by_track_id = ?, revision = revision + 1, updated_at = ? WHERE device_id = ? AND id IN (' . $placeholders . ') AND status NOT IN (\'superseded\', \'invalid\')');
        $update->execute([$replacementId, $date, $deviceId, ...$sourceIds]);
        if ($update->rowCount() !== count($sourceIds)) {
            throw new TrackException('revision_conflict');
        }
    }

    /** @param list<int> $sourceIds */
    private function updateProgressAfterAdjustment(int $deviceId, array $sourceIds, ?int $targetId, string $date, bool $targetOpen, string $manualSignature): void
    {
        $query = $this->pdo->prepare('SELECT open_track_id, state_json FROM ' . $this->progress . ' WHERE device_id = ? FOR UPDATE');
        $query->execute([$deviceId]);
        $progress = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($progress)) {
            return;
        }
        try {
            $state = json_decode($this->string($progress['state_json']), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new TrackException('recompute_state');
        }
        if (!is_array($state)) {
            throw new TrackException('recompute_state');
        }
        $this->assertRecomputeStateKeys($state);
        $rebind = $progress['open_track_id'] !== null && in_array($this->integer($progress['open_track_id']), $sourceIds, true);
        if ($rebind) {
            if ($targetId === null || !is_array($state['previous'] ?? null)) {
                throw new TrackException('recompute_state');
            }
            $order = $this->pdo->prepare('SELECT position_order FROM ' . $this->members . ' WHERE track_id = ? AND position_id = ?');
            $order->execute([$targetId, $state['previous']['id'] ?? null]);
            $positionOrder = $order->fetchColumn();
            if ($positionOrder === false) {
                throw new TrackException('recompute_state');
            }
            $state['current_track_id'] = $targetId;
            $state['current_position_order'] = $this->integer($positionOrder, allowZero: true);
        }
        $state['manual_signature'] = $manualSignature;
        if ($rebind && !$targetOpen) {
            $open = $this->pdo->prepare('UPDATE ' . $this->tracks . ' SET status = \'provisional\', updated_at = ? WHERE id = ? AND device_id = ? AND manually_edited = 1 AND status = \'confirmed\'');
            $open->execute([$date, $targetId, $deviceId]);
            if ($open->rowCount() !== 1) {
                throw new TrackException('recompute_state');
            }
        }
        $stateJson = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $update = $this->pdo->prepare('UPDATE ' . $this->progress . ' SET ' . ($rebind ? 'open_track_id = ?, open_track_revision = 1, ' : '') . 'state_json = ?, updated_at = ? WHERE device_id = ?');
        $parameters = $rebind ? [$targetId, $stateJson, $date, $deviceId] : [$stateJson, $date, $deviceId];
        $update->execute($parameters);
        if ($update->rowCount() !== 1) {
            throw new TrackException('recompute_state');
        }
    }

    /** @param list<int> $sourceIds */
    private function rebindAutomaticJobs(int $deviceId, array $sourceIds, ?int $targetId, string $date, string $manualSignature): bool
    {
        $placeholders = implode(',', array_fill(0, count($sourceIds), '?'));
        $query = $this->pdo->prepare('SELECT DISTINCT build_job_id FROM ' . $this->tracks . ' WHERE device_id = ? AND id IN (' . $placeholders . ') AND build_job_id IS NOT NULL ORDER BY build_job_id');
        $query->execute([$deviceId, ...$sourceIds]);
        $jobIds = $query->fetchAll(PDO::FETCH_COLUMN);
        if ($jobIds === []) {
            return false;
        }
        $job = $this->pdo->prepare('SELECT state_json FROM ' . $this->jobs . ' WHERE id = ? AND device_id = ? AND publication_ready = 1 AND publication_state_json IS NOT NULL FOR UPDATE');
        $member = $this->pdo->prepare('SELECT position_order FROM ' . $this->members . ' WHERE track_id = ? AND position_id = ?');
        $update = $this->pdo->prepare('UPDATE ' . $this->jobs . ' SET state_json = ?, updated_at = ? WHERE id = ? AND device_id = ?');
        $targetOpen = false;
        foreach ($jobIds as $rawJobId) {
            $jobId = $this->integer($rawJobId);
            $job->execute([$jobId, $deviceId]);
            $rawState = $job->fetchColumn();
            if (!is_string($rawState)) {
                throw new TrackException('recompute_state');
            }
            try {
                $state = json_decode($rawState, true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new TrackException('recompute_state');
            }
            if (!is_array($state)) {
                throw new TrackException('recompute_state');
            }
            $this->assertRecomputeStateKeys($state);
            $currentTrackId = $state['current_track_id'] ?? null;
            if ($currentTrackId !== null && (!is_int($currentTrackId) || $currentTrackId < 1)) {
                throw new TrackException('recompute_state');
            }
            if ($currentTrackId !== null && in_array($currentTrackId, $sourceIds, true)) {
                if ($targetId === null || !is_array($state['previous'] ?? null)) {
                    throw new TrackException('recompute_state');
                }
                $previousId = $this->integer($state['previous']['id'] ?? null, 'recompute_state');
                $member->execute([$targetId, $previousId]);
                $positionOrder = $member->fetchColumn();
                if ($positionOrder === false) {
                    throw new TrackException('recompute_state');
                }
                $state['current_track_id'] = $targetId;
                $state['current_position_order'] = $this->integer($positionOrder, 'recompute_state', true);
                $targetOpen = true;
            }
            $state['manual_signature'] = $manualSignature;
            $update->execute([json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $date, $jobId, $deviceId]);
            if ($update->rowCount() !== 1) {
                throw new TrackException('recompute_state');
            }
        }
        if ($targetOpen && $targetId !== null) {
            $open = $this->pdo->prepare('UPDATE ' . $this->tracks . ' SET status = \'provisional\', updated_at = ? WHERE id = ? AND device_id = ? AND manually_edited = 1 AND status = \'confirmed\'');
            $open->execute([$date, $targetId, $deviceId]);
            if ($open->rowCount() !== 1) {
                throw new TrackException('recompute_state');
            }
        }
        return $targetOpen;
    }

    private function manualSignature(int $deviceId): string
    {
        $query = $this->pdo->prepare('SELECT id, revision FROM ' . $this->tracks . ' WHERE device_id = ? AND build_job_id IS NULL AND pending_supersede_job_id IS NULL AND manually_edited = 1 AND status <> \'superseded\' ORDER BY id');
        $query->execute([$deviceId]);
        $hash = hash_init('sha256');
        hash_update($hash, '[');
        $first = true;
        while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!$first) {
                hash_update($hash, ',');
            }
            hash_update($hash, json_encode([$this->integer($row['id']), $this->integer($row['revision'])], JSON_THROW_ON_ERROR));
            $first = false;
        }
        hash_update($hash, ']');
        return hash_final($hash);
    }

    /** @param array<mixed, mixed> $state */
    private function assertRecomputeStateKeys(array $state): void
    {
        foreach (['previous', 'motion_state', 'movement_evidence_points', 'movement_anchor', 'stop_anchor', 'current_track_id', 'current_distance_meters', 'current_position_order', 'current_start_event_id', 'manual_signature', 'context_complete', 'context_cursor'] as $key) {
            if (!array_key_exists($key, $state)) {
                throw new TrackException('recompute_state');
            }
        }
    }

    /** @param array<string, mixed> $details */
    private function audit(int $deviceId, int $trackId, int $actorId, string $action, array $details, string $date): void
    {
        $audit = $this->pdo->prepare('INSERT INTO ' . $this->adjustments . ' (device_id, track_id, performed_by_user_id, action, created_at, details_json, source_job_id) VALUES (?, ?, ?, ?, ?, ?, NULL)');
        $audit->execute([$deviceId, $trackId, $actorId, $action, $date, json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    }

    /** @return array<string, mixed> */
    private function lockManagedTarget(int $deviceId, int $actorId, int $ownerId, string $identifier, int $expectedRevision): array
    {
        $userIds = array_values(array_unique([$actorId, $ownerId]));
        sort($userIds, SORT_NUMERIC);
        $users = $this->pdo->prepare('SELECT id FROM ' . $this->users . ' WHERE id = ? FOR UPDATE');
        foreach ($userIds as $userId) {
            $users->execute([$userId]);
            if ($users->fetchColumn() === false) {
                throw new TrackException('forbidden');
            }
        }
        $device = $this->pdo->prepare('SELECT owner_user_id FROM ' . $this->devices . ' WHERE id = ? FOR UPDATE');
        $device->execute([$deviceId]);
        $currentOwner = $device->fetchColumn();
        if ($currentOwner === false || $this->integer($currentOwner) !== $ownerId) {
            throw new TrackException('track_not_found');
        }
        if (!$this->access->canManageDevice($actorId, $ownerId, $deviceId)) {
            throw new TrackException('forbidden');
        }
        $target = $this->source($deviceId, $identifier);
        if ($expectedRevision < 1 || $this->integer($target['revision']) !== $expectedRevision) {
            throw new TrackException('revision_conflict');
        }
        return $target;
    }

    /** @return array<string, mixed> */
    private function source(int $deviceId, int|string $id): array
    {
        $numeric = is_int($id) || preg_match('/^[1-9][0-9]*$/D', $id) === 1;
        $query = $this->pdo->prepare('SELECT id, public_id, revision, status, build_job_id, pending_supersede_job_id FROM ' . $this->tracks . ' WHERE device_id = ? AND ' . ($numeric ? 'id' : 'public_id') . ' = ?');
        $query->execute([$deviceId, $id]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || in_array($row['status'], ['invalid', 'superseded'], true)) {
            throw new TrackException('track_not_found');
        }
        if ($row['build_job_id'] !== null) {
            $publication = $this->pdo->prepare('SELECT publication_ready, publication_state_json FROM ' . $this->jobs . ' WHERE id = ? AND device_id = ?');
            $publication->execute([$row['build_job_id'], $deviceId]);
            $published = $publication->fetch(PDO::FETCH_ASSOC);
            try {
                $state = !is_array($published) || !is_string($published['publication_state_json'] ?? null) ? null : json_decode($published['publication_state_json'], true, flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new TrackException('recompute_state');
            }
            if (!is_array($published) || !in_array($published['publication_ready'] ?? null, [1, '1'], true) || !is_array($state) || ($state['hidden_track_id'] ?? null) === $row['id']) {
                throw new TrackException('track_not_found');
            }
        }
        if ($row['pending_supersede_job_id'] !== null) {
            throw new TrackException('revision_conflict');
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private function member(int $trackId, int $positionId): array
    {
        $query = $this->pdo->prepare('SELECT p.id, p.measured_at, tp.position_order FROM ' . $this->members . ' tp INNER JOIN ' . $this->positions . ' p ON p.id = tp.position_id WHERE tp.track_id = ? AND tp.position_id = ? AND p.usable_position = 1');
        $query->execute([$trackId, $positionId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new TrackException('track_position');
        }
        return $row;
    }

    private function integer(mixed $value, string $reason = 'adjustment_state', bool $allowZero = false): int
    {
        if (is_int($value)) {
            $integer = $value;
        } elseif (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1 && strlen($value) < 19) {
            $integer = (int) $value;
        } else {
            throw new TrackException($reason);
        }
        if ($integer < ($allowZero ? 0 : 1)) {
            throw new TrackException($reason);
        }
        return $integer;
    }

    private function string(mixed $value): string
    {
        if (!is_string($value)) {
            throw new TrackException('adjustment_state');
        }
        return $value;
    }
}
