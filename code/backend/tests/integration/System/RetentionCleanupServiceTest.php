<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\System;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\PdoConnectionFactory;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\System\RetentionCleanupService;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tracking\PdoTrackRepository;
use TrackingPlatform\Tracking\TrackRecomputeConfiguration;

final class RetentionCleanupServiceTest extends DatabaseTestCase
{
    private DateTimeImmutable $now;
    private RetentionCleanupService $cleanup;

    protected function setUp(): void
    {
        parent::setUp();
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $this->now = new DateTimeImmutable('2026-12-27 12:00:00.000', new DateTimeZone('UTC'));
        $this->cleanup = new RetentionCleanupService($this->pdo, $this->tables);
    }

    public function testInvalidTrackCleanupRemovesOrphanPositionsUpdatesManualSignatureAndAllowsRecompute(): void
    {
        [$owner, $device, $tokenId] = $this->createDevice('invalid-main');
        $old = $this->now->modify('-120 days');
        $recent = $this->now->modify('-10 days');

        $posOld1 = $this->insertPosition($device, $tokenId, $old, 1);
        $posOld2 = $this->insertPosition($device, $tokenId, $old->modify('+10 seconds'), 2);
        $posRecent = $this->insertPosition($device, $tokenId, $recent, 3);
        $posActive = $this->insertPosition($device, $tokenId, $old->modify('-50 days'), 4);

        $invalidOld = $this->insertTrack($device, [$posOld1, $posOld2], 'invalid', true, $old);
        $invalidRecent = $this->insertTrack($device, [$posRecent], 'invalid', true, $recent);
        $activeOld = $this->insertTrack($device, [$posActive], 'confirmed', false, $old->modify('-50 days'));

        $this->insertAdjustment($device, $invalidOld, $owner, 'invalidate', $old);
        $this->insertMotionEvent($device, $posOld1, $old);
        $this->insertConflict($device, $tokenId, $posOld1, $old);
        $this->insertProgress($device, $activeOld, $posActive, [$invalidOld => 2, $invalidRecent => 2], $old);

        self::assertSame(0, $this->cleanup->run(0, $this->now)->totalDeleted());

        $result = $this->cleanup->run(90, $this->now);
        self::assertSame(1, $result->deletedTracks);
        self::assertSame(2, $result->deletedTrackPositions);
        self::assertSame(2, $result->deletedPositions);
        self::assertSame(1, $result->deletedTrackAdjustments);
        self::assertSame(1, $result->deletedPositionConflicts);

        self::assertSame(0, $this->countWhere('tracks', 'id = ?', [$invalidOld]));
        self::assertSame(1, $this->countWhere('tracks', 'id = ?', [$invalidRecent]));
        self::assertSame(1, $this->countWhere('tracks', 'id = ?', [$activeOld]));
        self::assertSame(0, $this->countWhere('positions', 'id IN (?, ?)', [$posOld1, $posOld2]));
        self::assertSame(1, $this->countWhere('positions', 'id = ?', [$posRecent]));
        self::assertSame(1, $this->countWhere('positions', 'id = ?', [$posActive]));
        self::assertNull($this->scalar('SELECT position_id FROM ' . $this->tables->resolve('motion_events') . ' WHERE device_id = ? LIMIT 1', [$device]));

        $rawState = $this->scalar('SELECT state_json FROM ' . $this->tables->resolve('tracking_device_progress') . ' WHERE device_id = ?', [$device]);
        self::assertIsString($rawState);
        $state = json_decode($rawState, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertSame($this->expectedManualSignature($device), $state['manual_signature'] ?? null);

        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $tracks->enqueueRange($device, $recent->modify('-1 hour'), $this->now, new TrackRecomputeConfiguration(), $this->now);
        $processed = $tracks->processNextBatch(50, $this->now);
        self::assertNotSame('failed', $processed->state);
        self::assertNotSame('excluded', $processed->state);
    }

    public function testProtectedPositionsAndSupersededReplacementPositionsArePreserved(): void
    {
        [$owner, $device, $tokenId] = $this->createDevice('protected');
        $old = $this->now->modify('-120 days');

        $posLastValid = $this->insertPosition($device, $tokenId, $old, 1);
        $posCursor = $this->insertPosition($device, $tokenId, $old->modify('+1 second'), 2);
        $posCheckpoint = $this->insertPosition($device, $tokenId, $old->modify('+2 seconds'), 3);
        $posActivity = $this->insertPosition($device, $tokenId, $old->modify('+3 seconds'), 4);
        $posShared = $this->insertPosition($device, $tokenId, $old->modify('+4 seconds'), 5);
        $posOrphan = $this->insertPosition($device, $tokenId, $old->modify('+5 seconds'), 6);

        $invalidTrack = $this->insertTrack($device, [$posLastValid, $posCursor, $posCheckpoint, $posActivity, $posShared, $posOrphan], 'invalid', true, $old);
        $supersededTrack = $this->insertTrack($device, [$posShared], 'superseded', false, $old);
        $replacementTrack = $this->insertTrack($device, [$posShared], 'confirmed', false, $old);
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('tracks') . ' SET superseded_by_track_id = ? WHERE id = ?')->execute([$replacementTrack, $supersededTrack]);
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('tracks') . ' SET superseded_by_track_id = ? WHERE id = ?')->execute([$invalidTrack, $replacementTrack]);
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('devices') . ' SET last_valid_position_id = ? WHERE id = ?')->execute([$posLastValid, $device]);

        $this->insertProgress($device, $replacementTrack, $posCursor, [$invalidTrack => 2], $old);
        $config = $this->configurationJson(new TrackRecomputeConfiguration());
        $configHash = hash('sha256', $config, true);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('tracking_motion_checkpoints') . ' (device_id, checkpoint_version, configuration_sha256, configuration_json, source_position_id, cursor_measured_at, cursor_position_id, state_json, publication_key, updated_at) VALUES (?, 1, ?, ?, 0, ?, ?, ?, 0, ?)')
            ->execute([$device, $configHash, $config, $old->format('Y-m-d H:i:s.v'), $posCheckpoint, '{}', $old->format('Y-m-d H:i:s.v')]);

        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('activities') . " (public_id, device_id, created_by_user_id, activity_type, status, created_at, updated_at) VALUES (?, ?, ?, 'walk', 'completed', ?, ?)")
            ->execute([(new PublicIdGenerator())->generate('act_'), $device, $owner, $old->format('Y-m-d H:i:s.v'), $old->format('Y-m-d H:i:s.v')]);
        $activityId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('activity_positions') . ' (activity_id, position_id, created_at) VALUES (?, ?, ?)')
            ->execute([$activityId, $posActivity, $old->format('Y-m-d H:i:s.v')]);

        $result = $this->cleanup->run(90, $this->now);
        self::assertSame(2, $result->deletedTracks);
        self::assertSame(1, $result->deletedPositions);
        self::assertSame(0, $this->countWhere('positions', 'id = ?', [$posOrphan]));
        self::assertSame(5, $this->countWhere('positions', 'id IN (?, ?, ?, ?, ?)', [$posLastValid, $posCursor, $posCheckpoint, $posActivity, $posShared]));
        self::assertSame(1, $this->countWhere('tracking_device_progress', 'device_id = ?', [$device]));
        self::assertSame(1, $this->countWhere('tracks', 'id = ?', [$replacementTrack]));
        self::assertNull($this->scalar('SELECT superseded_by_track_id FROM ' . $this->tables->resolve('tracks') . ' WHERE id = ?', [$replacementTrack]));
    }

    public function testInvalidTrackDeletesInChunksAndHandlesGlobalAndDeviceTables(): void
    {
        [$owner, $device, $tokenId] = $this->createDevice('chunked');
        $old = $this->now->modify('-120 days');
        $oldSql = $old->format('Y-m-d H:i:s.v');
        $freshSql = $this->now->modify('-5 days')->format('Y-m-d H:i:s.v');

        $positionIds = [];
        for ($i = 1; $i <= 5; ++$i) {
            $positionIds[] = $this->insertPosition($device, $tokenId, $old->modify('+' . $i . ' seconds'), $i);
        }
        $trackId = $this->insertTrack($device, $positionIds, 'invalid', true, $old);

        $firstRun = $this->cleanup->run(90, $this->now, batchLimit: 2);
        self::assertSame(2, $firstRun->deletedTrackPositions);
        self::assertSame(2, $firstRun->deletedPositions);
        self::assertSame(0, $firstRun->deletedTracks);
        self::assertSame(1, $this->countWhere('tracks', 'id = ?', [$trackId]));

        $secondRun = $this->cleanup->run(90, $this->now, batchLimit: 2);
        self::assertSame(2, $secondRun->deletedTrackPositions);
        self::assertSame(2, $secondRun->deletedPositions);
        self::assertSame(0, $secondRun->deletedTracks);

        $thirdRun = $this->cleanup->run(90, $this->now, batchLimit: 2);
        self::assertSame(1, $thirdRun->deletedTrackPositions);
        self::assertSame(1, $thirdRun->deletedPositions);
        self::assertSame(1, $thirdRun->deletedTracks);
        self::assertSame(0, $this->countWhere('tracks', 'id = ?', [$trackId]));
        self::assertSame(0, $this->countWhere('positions', 'device_id = ?', [$device]));

        // Global tables
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_sessions') . ' (user_id, token_hash, created_at, last_used_at, idle_expires_at, absolute_expires_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$owner, hash('sha256', 'expired-session', true), $oldSql, $oldSql, $oldSql, $oldSql]);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_sessions') . ' (user_id, token_hash, created_at, last_used_at, idle_expires_at, absolute_expires_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$owner, hash('sha256', 'active-session', true), $freshSql, $freshSql, $this->now->modify('+5 days')->format('Y-m-d H:i:s.v'), $this->now->modify('+10 days')->format('Y-m-d H:i:s.v')]);
        foreach (['user_email_verification_tokens', 'user_password_reset_tokens'] as $table) {
            $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve($table) . ' (user_id, token_hash, created_at, expires_at) VALUES (?, ?, ?, ?)')
                ->execute([$owner, hash('sha256', $table . '-old', true), $oldSql, $oldSql]);
        }
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_email_change_tokens') . ' (user_id, new_email, token_hash, created_at, expires_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$owner, 'new@example.test', hash('sha256', 'email-change-old', true), $oldSql, $oldSql]);
        $scope = hash('sha256', 'old-scope', true);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('rate_limit_buckets') . ' (bucket_class, scope_hash, token_balance, capacity, refill_per_second, last_refilled_at, updated_at) VALUES (?, ?, 1, 10, 1, ?, ?)')
            ->execute(['login', $scope, $oldSql, $oldSql]);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('rate_limit_events') . ' (bucket_class, scope_hash, occurred_at) VALUES (?, ?, ?)')
            ->execute(['login', $scope, $oldSql]);

        // Device commands & recompute jobs (one expired unreferenced, one protected)
        $oldCmd = $this->insertCommand($device, 'successful', $old);
        $openCmd = $this->insertCommand($device, 'successful', $old);
        $debugCmd = $this->insertCommand($device, 'successful', $old);
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('devices') . ' SET open_command_id = ? WHERE id = ?')->execute([$openCmd, $device]);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_debug_configuration') . ' (device_id, last_command_id, updated_at) VALUES (?, ?, ?)')
            ->execute([$device, $debugCmd, $freshSql]);
        $oldJob = $this->insertPublishedJob($device, $old);
        $refJob = $this->insertPublishedJob($device, $old);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('tracks') . " (public_id, device_id, status, detection_method, algorithm_version, revision, manually_edited, build_job_id, created_at, updated_at) VALUES (?, ?, 'confirmed', 'automatic', 'v1', 1, 0, ?, ?, ?)")
            ->execute([(new PublicIdGenerator())->generate('trp_'), $device, $refJob, $oldSql, $oldSql]);

        $cleanup = $this->cleanup->run(90, $this->now);
        self::assertSame(1, $cleanup->deletedSessions);
        self::assertSame(3, $cleanup->deletedAuthTokens);
        self::assertSame(1, $cleanup->deletedRateLimits);
        self::assertSame(1, $cleanup->deletedDeviceCommands);
        self::assertSame(1, $cleanup->deletedRecomputeJobs);
        self::assertSame(1, $this->countWhere('user_sessions', '1 = 1', []));
        self::assertSame(0, $this->countWhere('device_commands', 'id = ?', [$oldCmd]));
        self::assertSame(1, $this->countWhere('device_commands', 'id = ?', [$openCmd]));
        self::assertSame(1, $this->countWhere('device_commands', 'id = ?', [$debugCmd]));
        self::assertSame(0, $this->countWhere('tracking_recompute_jobs', 'id = ?', [$oldJob]));
        self::assertSame(1, $this->countWhere('tracking_recompute_jobs', 'id = ?', [$refJob]));
    }

    public function testConcurrentAdvisoryLocksAndOpenRecomputeJobsAreSkippedCleanly(): void
    {
        [$lockedOwner, $lockedDevice, $lockedToken] = $this->createDevice('locked');
        [, $freeDevice, $freeToken] = $this->createDevice('free');
        [, $busyDevice, $busyToken] = $this->createDevice('busy');
        $old = $this->now->modify('-120 days');
        $oldSql = $old->format('Y-m-d H:i:s.v');

        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_sessions') . ' (user_id, token_hash, created_at, last_used_at, idle_expires_at, absolute_expires_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$lockedOwner, hash('sha256', 'locked-global-session', true), $oldSql, $oldSql, $oldSql, $oldSql]);

        $posBusy = $this->insertPosition($busyDevice, $busyToken, $old, 1);
        $busyTrack = $this->insertTrack($busyDevice, [$posBusy], 'invalid', true, $old);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('tracking_recompute_jobs') . " (device_id, from_at, to_at, state, algorithm_version, configuration_json, state_json, attempt_count, created_at, updated_at, work_kind) VALUES (?, ?, ?, 'pending', 'v1', '{}', '{}', 0, ?, ?, 'repair')")
            ->execute([$busyDevice, $oldSql, $this->now->format('Y-m-d H:i:s.v'), $oldSql, $oldSql]);

        $database = $this->scalar('SELECT DATABASE()', []);
        self::assertIsString($database);
        $connection = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        self::assertIsArray($connection);
        self::assertIsString($connection['dsn'] ?? null);
        self::assertIsString($connection['user'] ?? null);
        self::assertIsString($connection['password'] ?? null);
        $otherPdo = (new PdoConnectionFactory())->connect($connection['dsn'], $connection['user'], $connection['password']);
        $otherPdo->exec('USE `' . str_replace('`', '``', $database) . '`');

        $globalLock = 'tracking-cleanup:' . substr(hash('sha256', $database . "\0" . $this->tables->prefix()), 0, 46);
        $deviceLock = 'tracking-device:' . substr(hash('sha256', $database . "\0" . $this->tables->resolve('devices') . "\0" . $lockedDevice), 0, 48);

        $otherPdo->prepare('SELECT GET_LOCK(?, 0)')->execute([$globalLock]);
        try {
            $result = $this->cleanup->run(90, $this->now);
            self::assertTrue($result->globalLockSkipped);
            self::assertSame(1, $this->countWhere('user_sessions', '1 = 1', []));
            self::assertSame(1, $this->countWhere('tracks', 'id = ?', [$busyTrack]));
        } finally {
            $otherPdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$globalLock]);
        }

        $posLocked = $this->insertPosition($lockedDevice, $lockedToken, $old, 1);
        $lockedTrack = $this->insertTrack($lockedDevice, [$posLocked], 'invalid', true, $old);
        $posFree = $this->insertPosition($freeDevice, $freeToken, $old, 1);
        $freeTrack = $this->insertTrack($freeDevice, [$posFree], 'invalid', true, $old);

        $otherPdo->prepare('SELECT GET_LOCK(?, 0)')->execute([$deviceLock]);
        try {
            $result = $this->cleanup->run(90, $this->now);
            self::assertFalse($result->globalLockSkipped);
            self::assertSame(1, $result->deletedSessions);
            self::assertSame(0, $this->countWhere('user_sessions', '1 = 1', []));
            self::assertSame(1, $result->skippedLockedDevices);
            self::assertSame(1, $result->deletedTracks);
            self::assertSame(1, $this->countWhere('tracks', 'id = ?', [$lockedTrack]));
            self::assertSame(0, $this->countWhere('tracks', 'id = ?', [$freeTrack]));
            self::assertSame(1, $this->countWhere('tracks', 'id = ?', [$busyTrack]));
        } finally {
            $otherPdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$deviceLock]);
        }

        $final = $this->cleanup->run(90, $this->now);
        self::assertSame(0, $final->skippedLockedDevices);
        self::assertSame(1, $final->deletedTracks);
        self::assertSame(0, $this->countWhere('tracks', 'id = ?', [$lockedTrack]));
        self::assertSame(1, $this->countWhere('tracks', 'id = ?', [$busyTrack]));
    }

    /** @return array{int, int, int} */
    private function createDevice(string $suffix): array
    {
        $date = $this->now->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('users') . ' (public_id,email,password_hash,status,email_verified_at,preferred_locale,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([(new PublicIdGenerator())->generate('usr_'), $suffix . '-' . bin2hex(random_bytes(4)) . '@example.test', 'synthetic-hash', 'active', $date, 'de', $date, $date]);
        $owner = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('devices') . ' (public_id,owner_user_id,name,created_at,updated_at) VALUES (?,?,?,?,?)')
            ->execute([(new PublicIdGenerator())->generate('dev_'), $owner, 'Cleanup ' . $suffix, $date, $date]);
        $device = (int) $this->pdo->lastInsertId();
        $token = (new TokenService())->generate('dvt_');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_tokens') . ' (device_id,generation_no,token_prefix,token_hash,status,created_at) VALUES (?,1,?,?,?,?)')
            ->execute([$device, (new TokenService())->prefix($token), hash('sha256', $token, true), 'active', $date]);
        return [$owner, $device, (int) $this->pdo->lastInsertId()];
    }

    private function insertPosition(int $deviceId, int $tokenId, DateTimeImmutable $measuredAt, int $index): int
    {
        $ts = $measuredAt->format('Y-m-d H:i:s.v');
        $raw = json_encode(['index' => $index], JSON_THROW_ON_ERROR);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('positions') . " (device_id, device_token_id, identity_kind, identity_hash, measured_at, received_at, latitude, longitude, raw_payload, payload_hash, ingest_request_hash, batch_index, validation_status, validation_errors, usable_position, created_at) VALUES (?, ?, 'measured_at', ?, ?, ?, 47.1, 12.1, ?, ?, ?, 0, 'valid', '[]', 1, ?)")
            ->execute([$deviceId, $tokenId, hash('sha256', $deviceId . ':' . $index, true), $ts, $ts, $raw, hash('sha256', $raw, true), hash('sha256', 'req:' . $index, true), $ts]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @param list<int> $positionIds */
    private function insertTrack(int $deviceId, array $positionIds, string $status, bool $manual, DateTimeImmutable $updatedAt): int
    {
        $ts = $updatedAt->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('tracks') . " (public_id, device_id, start_position_id, end_position_id, start_at, end_at, status, detection_method, algorithm_version, revision, manually_edited, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'manual', 'manual-v1', 2, ?, ?, ?)")
            ->execute([(new PublicIdGenerator())->generate('trp_'), $deviceId, $positionIds[0], $positionIds[count($positionIds) - 1], $ts, $ts, $status, $manual ? 1 : 0, $ts, $ts]);
        $trackId = (int) $this->pdo->lastInsertId();
        $insert = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('track_positions') . ' (track_id, position_id, position_order) VALUES (?, ?, ?)');
        foreach ($positionIds as $order => $positionId) {
            $insert->execute([$trackId, $positionId, $order]);
        }
        return $trackId;
    }

    private function insertAdjustment(int $deviceId, int $trackId, int $userId, string $action, DateTimeImmutable $at): void
    {
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('track_adjustments') . ' (device_id, track_id, performed_by_user_id, action, created_at, details_json) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$deviceId, $trackId, $userId, $action, $at->format('Y-m-d H:i:s.v'), '{}']);
    }

    private function insertMotionEvent(int $deviceId, int $positionId, DateTimeImmutable $at): void
    {
        $ts = $at->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('motion_events') . " (public_id, device_id, event_at, position_id, state, source, detection_method, algorithm_version, created_at) VALUES (?, ?, ?, ?, 'moving', 'auto', 'm', 'v1', ?)")
            ->execute([(new PublicIdGenerator())->generate('mev_'), $deviceId, $ts, $positionId, $ts]);
    }

    private function insertConflict(int $deviceId, int $tokenId, int $positionId, DateTimeImmutable $at): void
    {
        $ts = $at->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('position_conflicts') . " (position_id, device_id, first_device_token_id, last_device_token_id, identity_kind, identity_hash, measured_at, baseline_payload_hash, conflicting_payload_hash, conflicting_raw_payload, first_ingest_request_hash, first_batch_index, first_received_at, last_ingest_request_hash, last_batch_index, last_received_at) VALUES (?, ?, ?, ?, 'measured_at', ?, ?, ?, ?, '{}', ?, 0, ?, ?, 0, ?)")
            ->execute([$positionId, $deviceId, $tokenId, $tokenId, hash('sha256', 'c:' . $positionId, true), $ts, hash('sha256', 'b', true), hash('sha256', 'c', true), hash('sha256', 'r1', true), $ts, hash('sha256', 'r2', true), $ts]);
    }

    /** @param array<int, int> $manualTracks */
    private function insertProgress(int $deviceId, int $openTrackId, int $cursorPositionId, array $manualTracks, DateTimeImmutable $at): void
    {
        ksort($manualTracks, SORT_NUMERIC);
        $pairs = [];
        foreach ($manualTracks as $id => $rev) {
            $pairs[] = [$id, $rev];
        }
        $config = $this->configurationJson(new TrackRecomputeConfiguration());
        $state = [
            'previous' => null,
            'motion_state' => 'stopped',
            'movement_evidence_points' => 0,
            'movement_anchor' => null,
            'stop_anchor' => null,
            'current_track_id' => $openTrackId,
            'current_distance_meters' => 0.0,
            'current_position_order' => 0,
            'current_start_event_id' => null,
            'manual_signature' => hash('sha256', json_encode($pairs, JSON_THROW_ON_ERROR)),
            'context_complete' => true,
            'context_cursor' => null,
        ];
        $ts = $at->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('tracking_device_progress') . ' (device_id, checkpoint_version, configuration_sha256, configuration_json, source_position_id, cursor_measured_at, cursor_position_id, state_json, open_track_id, open_track_revision, updated_at) VALUES (?, 1, ?, ?, 0, ?, ?, ?, ?, 1, ?)')
            ->execute([$deviceId, hash('sha256', $config, true), $config, $ts, $cursorPositionId, json_encode($state, JSON_THROW_ON_ERROR), $openTrackId, $ts]);
    }

    private function insertCommand(int $deviceId, string $status, DateTimeImmutable $at): int
    {
        $ts = $at->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_commands') . ' (public_id, device_id, command_type, status, created_at, completed_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([(new PublicIdGenerator())->generate('cmd_'), $deviceId, 'set_time', $status, $ts, $ts, $ts]);
        return (int) $this->pdo->lastInsertId();
    }

    private function insertPublishedJob(int $deviceId, DateTimeImmutable $at): int
    {
        $ts = $at->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('tracking_recompute_jobs') . " (device_id, from_at, to_at, state, algorithm_version, configuration_json, state_json, attempt_count, created_at, updated_at, published_at, work_kind) VALUES (?, ?, ?, 'published', 'v1', '{}', '{}', 1, ?, ?, ?, 'repair')")
            ->execute([$deviceId, $ts, $ts, $ts, $ts, $ts]);
        return (int) $this->pdo->lastInsertId();
    }

    private function expectedManualSignature(int $deviceId): string
    {
        $query = $this->pdo->prepare('SELECT id, revision FROM ' . $this->tables->resolve('tracks') . " WHERE device_id = ? AND build_job_id IS NULL AND pending_supersede_job_id IS NULL AND manually_edited = 1 AND status <> 'superseded' ORDER BY id");
        $query->execute([$deviceId]);
        $pairs = [];
        while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
            self::assertIsArray($row);
            $id = $row['id'] ?? null;
            $rev = $row['revision'] ?? null;
            self::assertTrue(is_int($id) || is_string($id));
            self::assertTrue(is_int($rev) || is_string($rev));
            $pairs[] = [(int) $id, (int) $rev];
        }
        return hash('sha256', json_encode($pairs, JSON_THROW_ON_ERROR));
    }

    /** @param list<int|string> $params */
    private function countWhere(string $table, string $where, array $params): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve($table) . ' WHERE ' . $where);
        $statement->execute($params);
        return (int) $statement->fetchColumn();
    }

    private function configurationJson(TrackRecomputeConfiguration $configuration): string
    {
        return json_encode([
            'maximum_gap_seconds' => $configuration->maximumGapSeconds,
            'minimum_movement_meters' => $configuration->minimumMovementMeters,
            'stillness_radius_meters' => $configuration->stillnessRadiusMeters,
            'confirmation_points' => $configuration->confirmationPoints,
            'stopped_seconds' => $configuration->stoppedSeconds,
            'algorithm_version' => $configuration->algorithmVersion,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @param list<int|string> $params */
    private function scalar(string $sql, array $params): mixed
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement->fetchColumn();
    }
}
