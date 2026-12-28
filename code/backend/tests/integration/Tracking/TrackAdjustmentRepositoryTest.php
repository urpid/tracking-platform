<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Tracking;

use DateTimeImmutable;
use PDO;
use TrackingPlatform\Positions\IngestService;
use TrackingPlatform\Positions\PdoPositionRepository;
use TrackingPlatform\Positions\PositionPoint;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tracking\PdoTrackRepository;
use TrackingPlatform\Tracking\TrackException;
use TrackingPlatform\Tracking\TrackRecord;
use TrackingPlatform\Tracking\TrackRecomputeConfiguration;
use TrackingPlatform\Tracking\TrackRecomputeProcessResult;

final class TrackAdjustmentRepositoryTest extends DatabaseTestCase
{
    private DateTimeImmutable $now;
    private int $ownerId;
    private int $deviceId;
    private TrackRecord $original;
    /** @var list<PositionPoint> */
    private array $points;

    protected function setUp(): void
    {
        parent::setUp();
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $this->now = new DateTimeImmutable('2026-10-26T10:00:00Z');
        $date = $this->now->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('users') . ' (public_id, email, password_hash, status, email_verified_at, preferred_locale, created_at, updated_at) VALUES (?, ?, \'synthetic\', \'active\', ?, \'de\', ?, ?)')->execute([(new PublicIdGenerator())->generate('usr_'), bin2hex(random_bytes(8)) . '@example.test', $date, $date, $date]);
        $this->ownerId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('devices') . ' (public_id, owner_user_id, name, created_at, updated_at) VALUES (?, ?, \'Adjustment fixture\', ?, ?)')->execute([(new PublicIdGenerator())->generate('dev_'), $this->ownerId, $date, $date]);
        $this->deviceId = (int) $this->pdo->lastInsertId();
        $token = (new TokenService())->generate('dvt_');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_tokens') . ' (device_id, generation_no, token_prefix, token_hash, status, created_at) VALUES (?, 1, ?, ?, \'active\', ?)')->execute([$this->deviceId, (new TokenService())->prefix($token), hash('sha256', $token, true), $date]);
        $items = [];
        for ($index = 0; $index < 12; ++$index) {
            $items[] = ['timestamp' => $this->now->modify('+' . $index . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $index * 0.001, 'longitude' => 12];
        }
        self::assertSame(200, (new IngestService(new PdoPositionRepository($this->pdo, $this->tables)))->ingest($token, self::positionBatch(json_encode($items, JSON_THROW_ON_ERROR)), $this->now)->status);
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $tracks->enqueueRange($this->deviceId, $this->now, $this->now->modify('+11 seconds'), new TrackRecomputeConfiguration(minimumMovementMeters: 1.0), $this->now);
        $this->finishAutomatic($tracks->processNextBatch(500, $this->now));
        $this->original = $tracks->list($this->deviceId)[0];
        $this->points = $tracks->positions($this->original->id);
        self::assertCount(12, $this->points);
    }

    public function testImmediateSplitIsVisibleAndTheOlderResultCanBeLogicallyDeleted(): void
    {
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $split = $tracks->applyAdjustment($this->original->id, $this->deviceId, $this->ownerId, 'split', ['position_id' => $this->points[5]->id], $this->now, $this->original->revision);
        self::assertCount(2, $split->createdTrackIds);
        self::assertSame(0, $this->adjustmentJobCount());
        $older = $tracks->find($this->deviceId, $split->createdTrackIds[0]);
        $latest = $tracks->find($this->deviceId, $split->createdTrackIds[1]);
        self::assertNotNull($older);
        self::assertNotNull($latest);
        $olderMembers = count($tracks->positions($older->id));

        $tracks->applyAdjustment($older->id, $this->deviceId, $this->ownerId, 'invalidate', [], $this->now, $older->revision);
        self::assertNull($tracks->find($this->deviceId, $older->publicId));
        self::assertSame('invalid', $this->pdo->query('SELECT status FROM ' . $this->tables->resolve('tracks') . ' WHERE id = ' . $older->id)->fetchColumn());
        self::assertSame($olderMembers, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('track_positions') . ' WHERE track_id = ' . $older->id)->fetchColumn());
        self::assertSame(2, $this->tableCount('track_adjustments'));
        $progress = $this->pdo->query('SELECT open_track_id, state_json FROM ' . $this->tables->resolve('tracking_device_progress') . ' WHERE device_id = ' . $this->deviceId)->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($progress);
        self::assertSame((string) $latest->id, (string) $progress['open_track_id']);
        $progressState = json_decode((string) $progress['state_json'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($this->manualSignature(), $progressState['manual_signature']);

        $tracks->enqueueRange($this->deviceId, $this->now, $this->now->modify('+11 seconds'), new TrackRecomputeConfiguration(minimumMovementMeters: 1.0), $this->now);
        $this->finishAutomatic($tracks->processNextBatch(500, $this->now));
        self::assertSame([$latest->publicId], array_map(static fn(TrackRecord $track): string => $track->publicId, $tracks->list($this->deviceId)));
    }

    public function testImmediateMergeIsVisibleAndRebindsAnOpenTrack(): void
    {
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $split = $tracks->applyAdjustment($this->original->id, $this->deviceId, $this->ownerId, 'split', ['position_id' => $this->points[5]->id], $this->now, $this->original->revision);
        $left = $tracks->find($this->deviceId, $split->createdTrackIds[0]);
        $right = $tracks->find($this->deviceId, $split->createdTrackIds[1]);
        self::assertNotNull($left);
        self::assertNotNull($right);
        $merged = $tracks->applyAdjustment($right->id, $this->deviceId, $this->ownerId, 'merge', ['track_sources' => [['id' => $left->publicId, 'revision' => $left->revision]]], $this->now, $right->revision);
        $visible = $tracks->list($this->deviceId);
        self::assertCount(1, $visible);
        self::assertSame($merged->createdTrackIds[0], $visible[0]->publicId);
        self::assertCount(12, $tracks->positions($visible[0]->id));
        $progress = $this->pdo->query('SELECT open_track_id, state_json FROM ' . $this->tables->resolve('tracking_device_progress') . ' WHERE device_id = ' . $this->deviceId)->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($progress);
        self::assertSame((string) $visible[0]->id, (string) $progress['open_track_id']);
        $state = json_decode((string) $progress['state_json'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($visible[0]->id, $state['current_track_id']);
    }

    public function testOpenMergedTrackRemainsDeleteProtectedWhenAnotherTrackStartsLater(): void
    {
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $firstSplit = $tracks->applyAdjustment($this->original->id, $this->deviceId, $this->ownerId, 'split', ['position_id' => $this->points[3]->id], $this->now, $this->original->revision);
        $older = $tracks->find($this->deviceId, $firstSplit->createdTrackIds[0]);
        $open = $tracks->find($this->deviceId, $firstSplit->createdTrackIds[1]);
        self::assertNotNull($older);
        self::assertNotNull($open);
        $secondSplit = $tracks->applyAdjustment($open->id, $this->deviceId, $this->ownerId, 'split', ['position_id' => $this->points[7]->id], $this->now, $open->revision);
        $middle = $tracks->find($this->deviceId, $secondSplit->createdTrackIds[0]);
        $latest = $tracks->find($this->deviceId, $secondSplit->createdTrackIds[1]);
        self::assertNotNull($middle);
        self::assertNotNull($latest);

        $merge = $tracks->applyAdjustment($latest->id, $this->deviceId, $this->ownerId, 'merge', ['track_sources' => [['id' => $older->publicId, 'revision' => $older->revision]]], $this->now, $latest->revision);
        $merged = $tracks->find($this->deviceId, $merge->createdTrackIds[0]);
        self::assertNotNull($merged);
        self::assertSame($middle->publicId, $tracks->list($this->deviceId)[0]->publicId, 'The list remains ordered by start time for display.');
        self::assertTrue($tracks->isLatestVisibleTrack($this->deviceId, $merged->id));
        self::assertFalse($tracks->isLatestVisibleTrack($this->deviceId, $middle->id));
        try {
            $tracks->applyAdjustment($merged->id, $this->deviceId, $this->ownerId, 'invalidate', [], $this->now, $merged->revision);
            self::fail('The open merged track was deleted.');
        } catch (TrackException $exception) {
            self::assertSame('last_track_protected', $exception->reason);
        }
        $tracks->applyAdjustment($middle->id, $this->deviceId, $this->ownerId, 'invalidate', [], $this->now, $middle->revision);
        self::assertSame([$merged->publicId], array_map(static fn(TrackRecord $track): string => $track->publicId, $tracks->list($this->deviceId)));
    }

    public function testLatestTrackCannotBeDeletedAndRemovedActionsAreRejected(): void
    {
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        foreach ([['invalidate', 'last_track_protected'], ['confirm', 'adjustment'], ['change_start', 'adjustment'], ['change_end', 'adjustment']] as [$action, $reason]) {
            try {
                $tracks->applyAdjustment($this->original->id, $this->deviceId, $this->ownerId, $action, [], $this->now, $this->original->revision);
                self::fail('Action was accepted: ' . $action);
            } catch (TrackException $exception) {
                self::assertSame($reason, $exception->reason);
            }
        }
        self::assertNotNull($tracks->find($this->deviceId, $this->original->publicId));
        self::assertSame(0, $this->tableCount('track_adjustments'));
    }

    public function testQueuedLegacyAdjustmentIsExcludedWithoutChangingThePublishedTrack(): void
    {
        $date = $this->now->format('Y-m-d H:i:s.v');
        $insert = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('tracking_recompute_jobs') . ' (device_id, from_at, to_at, state, algorithm_version, configuration_json, state_json, attempt_count, created_at, updated_at, work_kind, public_id, request_json, input_ready) VALUES (?, ?, ?, \'pending\', \'manual-v1\', \'{}\', \'{}\', 0, ?, ?, \'adjustment\', ?, ?, 1)');
        $insert->execute([$this->deviceId, $date, $date, $date, $date, (new PublicIdGenerator())->generate('tja_'), json_encode(['action' => 'confirm'], JSON_THROW_ON_ERROR)]);
        $jobId = (int) $this->pdo->lastInsertId();

        $result = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(500, $this->now);

        self::assertSame($jobId, $result->jobId);
        self::assertSame('excluded', $result->state);
        self::assertSame('adjustment_removed', $result->error);
        $raw = $this->pdo->query('SELECT result_json FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE id = ' . $jobId)->fetchColumn();
        self::assertIsString($raw);
        self::assertSame(['success' => false, 'error' => 'adjustment_removed'], json_decode($raw, true, flags: JSON_THROW_ON_ERROR));
        self::assertNotNull((new PdoTrackRepository($this->pdo, $this->tables))->find($this->deviceId, $this->original->publicId));
    }

    private function finishAutomatic(TrackRecomputeProcessResult $result): TrackRecomputeProcessResult
    {
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        for ($step = 0; $result->hasPendingWork() && $step < 100; ++$step) {
            $result = $tracks->processNextBatch(500, $this->now);
            self::assertNotSame('failed', $result->state);
        }
        self::assertSame('published', $result->state);
        return $result;
    }

    private function tableCount(string $table): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve($table))->fetchColumn();
    }

    private function adjustmentJobCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . " WHERE work_kind='adjustment'")->fetchColumn();
    }

    private function manualSignature(): string
    {
        $query = $this->pdo->query('SELECT id, revision FROM ' . $this->tables->resolve('tracks') . ' WHERE device_id = ' . $this->deviceId . ' AND build_job_id IS NULL AND pending_supersede_job_id IS NULL AND manually_edited = 1 AND status <> \'superseded\' ORDER BY id');
        self::assertNotFalse($query);
        $versions = array_map(static fn(array $row): array => [(int) $row['id'], (int) $row['revision']], $query->fetchAll(PDO::FETCH_ASSOC));
        return hash('sha256', json_encode($versions, JSON_THROW_ON_ERROR));
    }
}
