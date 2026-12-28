<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Tracking;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tracking\PdoTrackRepository;
use TrackingPlatform\Tracking\TrackException;
use TrackingPlatform\Tracking\TrackRecord;

final class TrackBrowserRepositoryTest extends DatabaseTestCase
{
    private int $ownerId;
    private int $deviceId;
    private int $tokenId;
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $now = new DateTimeImmutable('2026-11-14T12:00:00Z');
        $date = $now->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('users') . ' (public_id, email, password_hash, status, email_verified_at, preferred_locale, created_at, updated_at) VALUES (?, ?, \'synthetic\', \'active\', ?, \'de\', ?, ?)')->execute([
            (new PublicIdGenerator())->generate('usr_'),
            bin2hex(random_bytes(8)) . '@example.test',
            $date,
            $date,
            $date,
        ]);
        $this->ownerId = (int) $this->pdo->lastInsertId();
        $this->prefix = bin2hex(random_bytes(5));
        $this->deviceId = $this->createDevice('Browser tracks');
        $this->tokenId = $this->createToken($this->deviceId, $date);
    }

    public function testDayPageUsesLocalStartDayAcrossMidnightAndDaylightSavingTime(): void
    {
        $tracks = $this->repository();
        $beforeMidnight = $this->insertTrackAt('2026-03-28T22:59:00Z');
        $afterMidnight = $this->insertTrackAt('2026-03-28T23:01:00Z');
        $springBeforeJump = $this->insertTrackAt('2026-03-29T00:59:59Z');
        $springAfterJump = $this->insertTrackAt('2026-03-29T01:00:00Z');

        $march28 = $tracks->dayPage($this->deviceId, '2026-03-28', 'Europe/Berlin');
        $march29 = $tracks->dayPage($this->deviceId, '2026-03-29', 'Europe/Berlin');

        self::assertSame('2026-03-28', $march28['date']);
        self::assertSame([$beforeMidnight->publicId], $this->publicIds($march28['tracks']));
        self::assertSame('2026-03-29', $march29['date']);
        self::assertSame([$springAfterJump->publicId, $springBeforeJump->publicId, $afterMidnight->publicId], $this->publicIds($march29['tracks']));
    }

    public function testDayPageDefaultsToLatestAvailableDayAndSkipsEmptyDates(): void
    {
        $this->insertTrackAt('2026-11-01T10:00:00Z');
        $latest = $this->insertTrackAt('2026-11-04T10:00:00Z');
        $tracks = $this->repository();

        $latestPage = $tracks->dayPage($this->deviceId, null, 'Europe/Berlin');
        self::assertSame('2026-11-04', $latestPage['date']);
        self::assertSame('2026-11-01', $latestPage['previous_day']);
        self::assertNull($latestPage['next_day']);
        self::assertSame([$latest->publicId], $this->publicIds($latestPage['tracks']));

        $emptyMiddle = $tracks->dayPage($this->deviceId, '2026-11-03', 'Europe/Berlin');
        self::assertSame('2026-11-01', $emptyMiddle['date'], 'An empty requested date resolves to the previous available day first.');

        $beforeAll = $tracks->dayPage($this->deviceId, '2026-10-30', 'Europe/Berlin');
        self::assertSame('2026-11-01', $beforeAll['date'], 'When no earlier day exists, an empty requested date resolves to the next available day.');
    }

    public function testDayPageShowsOnlyPublishedVisibleTracksAndPagesInDescendingStartOrder(): void
    {
        $at = new DateTimeImmutable('2026-11-05T08:00:00Z');
        $first = $this->insertTrackAt($at->format(DATE_ATOM));
        $last = $first;
        for ($index = 1; $index < 101; ++$index) {
            $last = $this->insertTrackAt($at->modify('+' . $index . ' minutes')->format(DATE_ATOM));
        }
        $hiddenInvalid = $this->insertTrackAt('2026-11-05T10:00:00Z', 'invalid');
        $hiddenSuperseded = $this->insertTrackAt('2026-11-05T10:01:00Z', 'superseded');
        $unpublished = $this->insertUnpublishedTrackAt('2026-11-05T10:02:00Z');

        $tracks = $this->repository();
        $firstPage = $tracks->dayPage($this->deviceId, '2026-11-05', 'Europe/Berlin');
        self::assertCount(100, $firstPage['tracks']);
        self::assertTrue($firstPage['has_more']);
        self::assertSame($last->publicId, $firstPage['tracks'][0]->publicId);
        self::assertSame('2026-11-05T09:40:00.000+00:00', $firstPage['tracks'][0]->startAt?->format('Y-m-d\TH:i:s.vP'));

        $secondPage = $tracks->dayPage($this->deviceId, '2026-11-05', 'Europe/Berlin', 100);
        self::assertCount(1, $secondPage['tracks']);
        self::assertFalse($secondPage['has_more']);
        self::assertSame(100, $secondPage['offset']);
        self::assertSame($first->publicId, $secondPage['tracks'][0]->publicId);
        self::assertSame('2026-11-05T08:00:00.000+00:00', $secondPage['tracks'][0]->startAt?->format('Y-m-d\TH:i:s.vP'));
        self::assertNotContains($hiddenInvalid->publicId, $this->publicIds($firstPage['tracks']));
        self::assertNotContains($hiddenSuperseded->publicId, $this->publicIds($firstPage['tracks']));
        self::assertNotContains($unpublished->publicId, $this->publicIds($firstPage['tracks']));
    }

    public function testCalendarDaysListsOnlyVisibleDaysWithinTheRequestedMonth(): void
    {
        $this->insertTrackAt('2025-12-31T22:30:00Z');
        $firstMarchTrack = $this->insertTrackAt('2026-03-04T08:00:00Z');
        $this->insertTrackAt('2026-03-29T20:30:00Z');
        $this->insertTrackAt('2026-03-30T08:00:00Z', 'invalid');
        $nextMonthTrack = $this->insertTrackAt('2026-04-01T08:00:00Z');
        $tracks = $this->repository();

        $march = $tracks->calendarDays($this->deviceId, '2026-03', 'Europe/Berlin');
        self::assertSame('2026-03', $march['month']);
        self::assertSame(['2026-03-04', '2026-03-29'], $march['days']);
        self::assertSame('2025-12', $march['previous_month']);
        self::assertSame('2026-04', $march['next_month']);

        self::assertNotSame($firstMarchTrack->publicId, $nextMonthTrack->publicId);
    }

    public function testMapForTrackReturnsOnlyTrackMembersAndSeparatesViewportReentry(): void
    {
        $base = new DateTimeImmutable('2026-11-10T10:00:00Z');
        $points = [
            $this->insertPosition($this->deviceId, $base, 0.0, 0.0),
            $this->insertPosition($this->deviceId, $base->modify('+1 minute'), 0.0, 2.0),
            $this->insertPosition($this->deviceId, $base->modify('+2 minutes'), 0.0, 4.0),
            $this->insertPosition($this->deviceId, $base->modify('+3 minutes'), 0.0, 4.0),
            $this->insertPosition($this->deviceId, $base->modify('+4 minutes'), 0.0, 0.5),
            $this->insertPosition($this->deviceId, $base->modify('+5 minutes'), 0.0, 0.4),
        ];
        $track = $this->insertTrack('2026-11-10T10:00:00Z', '2026-11-10T10:05:00Z', $points);
        $bounds = ['south' => -1.0, 'west' => -1.0, 'north' => 1.0, 'east' => 1.0];

        $map = $this->repository()->mapForTrack($this->deviceId, $track->publicId, $track->revision, 128, $bounds);

        self::assertSame($track->publicId, $map['track']->publicId);
        self::assertSame($track->revision, $map['revision']);
        self::assertSame(['south' => 0.0, 'west' => 0.0, 'north' => 0.0, 'east' => 4.0], $map['bounds']);
        self::assertSame(5, $map['source_count']);
        self::assertSame([$points[0], $points[1], $points[3], $points[4], $points[5]], $map['order']);
        self::assertSame([[$points[0], $points[1]], [$points[3], $points[4], $points[5]]], $map['segments']);
        self::assertSame($map['order'], array_column($map['points'], 'id'));
        foreach ($map['points'] as $point) {
            self::assertArrayHasKey('latitude', $point);
            self::assertArrayHasKey('longitude', $point);
            self::assertArrayHasKey('measured_at', $point);
        }
    }

    public function testMapForTrackIncludesAViewportCrossingEvenWhenBothEndpointsAreOutside(): void
    {
        $base = new DateTimeImmutable('2026-11-10T10:30:00Z');
        $ids = [
            $this->insertPosition($this->deviceId, $base, 0.0, -2.0),
            $this->insertPosition($this->deviceId, $base->modify('+1 minute'), 0.0, 2.0),
        ];
        $track = $this->insertTrack('2026-11-10T10:30:00Z', '2026-11-10T10:31:00Z', $ids);
        $bounds = ['south' => -1.0, 'west' => -1.0, 'north' => 1.0, 'east' => 1.0];

        $map = $this->repository()->mapForTrack($this->deviceId, $track->publicId, $track->revision, 128, $bounds);

        self::assertSame(2, $map['source_count']);
        self::assertSame($ids, $map['order']);
        self::assertSame([$ids], $map['segments']);
        self::assertSame($ids, array_column($map['points'], 'id'));
    }

    public function testMapForTrackKeepsDistinctIdsForPositionsAtTheSameCoordinates(): void
    {
        $base = new DateTimeImmutable('2026-11-10T10:40:00Z');
        $ids = [
            $this->insertPosition($this->deviceId, $base, 47.5, 12.5),
            $this->insertPosition($this->deviceId, $base->modify('+1 second'), 47.5, 12.5),
        ];
        $track = $this->insertTrack('2026-11-10T10:40:00Z', '2026-11-10T10:40:01Z', $ids);

        $map = $this->repository()->mapForTrack($this->deviceId, $track->publicId, $track->revision, 128, null);

        self::assertSame($ids, $map['order']);
        self::assertSame([$ids], $map['segments']);
        self::assertSame($ids, array_column($map['points'], 'id'));
        self::assertSame([47.5, 47.5], array_column($map['points'], 'latitude'));
        self::assertSame([12.5, 12.5], array_column($map['points'], 'longitude'));
    }

    public function testMapForTrackKeepsDateLinePointsInTheSmallViewportExtent(): void
    {
        $base = new DateTimeImmutable('2026-11-10T10:50:00Z');
        $ids = [
            $this->insertPosition($this->deviceId, $base, 0.0, 179.9),
            $this->insertPosition($this->deviceId, $base->modify('+1 second'), 0.0, -179.9),
        ];
        $track = $this->insertTrack('2026-11-10T10:50:00Z', '2026-11-10T10:50:01Z', $ids);
        $bounds = ['south' => -1.0, 'west' => 179.0, 'north' => 1.0, 'east' => 181.0];

        $map = $this->repository()->mapForTrack($this->deviceId, $track->publicId, $track->revision, 128, $bounds);

        self::assertSame(2, $map['source_count']);
        self::assertSame($ids, $map['order']);
        self::assertSame([$ids], $map['segments']);
        self::assertSame($ids, array_column($map['points'], 'id'));
        self::assertLessThan(1.0, $map['bounds']['east'] - $map['bounds']['west']);
    }

    public function testMapForTrackReusesKnownPointsAndReturnsOnlyMissingPointPayloads(): void
    {
        $base = new DateTimeImmutable('2026-11-10T11:00:00Z');
        $ids = [];
        for ($index = 0; $index < 10; ++$index) {
            $ids[] = $this->insertPosition($this->deviceId, $base->modify('+' . $index . ' seconds'), 47.0 + $index / 10000, 12.0);
        }
        $track = $this->insertTrack('2026-11-10T11:00:00Z', '2026-11-10T11:00:09Z', $ids);
        $tracks = $this->repository();
        $first = $tracks->mapForTrack($this->deviceId, $track->publicId, $track->revision, 128, null);
        self::assertSame($ids, $first['order']);
        self::assertSame($ids, array_column($first['points'], 'id'));

        $sameView = $tracks->mapForTrack($this->deviceId, $track->publicId, $track->revision, 128, null, $ids);
        self::assertSame($ids, $sameView['order'], 'Known points remain in the requested drawing order.');
        self::assertSame([], $sameView['points'], 'When the target selection is unchanged, no point payload is retransmitted.');

        try {
            $tracks->mapForTrack($this->deviceId, $track->publicId, $track->revision + 1, 128, null, $ids);
            self::fail('A stale track revision was accepted.');
        } catch (TrackException $exception) {
            self::assertSame('revision_conflict', $exception->reason);
        }
    }

    public function testMapForTrackAppliesTheHardFiveThousandPointOutputCap(): void
    {
        $base = new DateTimeImmutable('2026-11-10T12:00:00Z');
        $ids = $this->insertPositions($this->deviceId, $base, 5005);
        $track = $this->insertTrack('2026-11-10T12:00:00Z', '2026-11-10T13:23:24Z', $ids);

        $map = $this->repository()->mapForTrack($this->deviceId, $track->publicId, $track->revision, 5000, null);

        self::assertSame(5005, $map['source_count']);
        self::assertCount(5000, $map['order']);
        self::assertLessThanOrEqual(5000, count($map['points']));
        self::assertSame($ids[0], $map['order'][0], 'Track start remains selected.');
        self::assertSame($ids[array_key_last($ids)], $map['order'][array_key_last($map['order'])], 'Track end remains selected.');
        self::assertCount(count($map['order']), array_unique($map['order']));
    }

    public function testMapForTrackKeepsSelectedPositionAndIgnoresMembersOutsideTrackEndpoints(): void
    {
        $base = new DateTimeImmutable('2026-11-10T14:00:00Z');
        $ids = [];
        for ($index = 0; $index < 320; ++$index) {
            $ids[] = $this->insertPosition($this->deviceId, $base->modify('+' . $index . ' seconds'), 47.0 + $index / 10000, 12.0);
        }
        $track = $this->insertTrack('2026-11-10T14:00:10Z', '2026-11-10T14:05:09Z', $ids, 'confirmed', $ids[10], $ids[309]);
        $trackIds = array_slice($ids, 10, 300);
        $selectedId = $trackIds[63];

        $map = $this->repository()->mapForTrack($this->deviceId, $track->publicId, $track->revision, 128, null, [], $selectedId);

        self::assertSame(300, $map['source_count']);
        self::assertCount(128, $map['order']);
        self::assertContains($selectedId, $map['order']);
        self::assertSame($map['order'], array_column($map['points'], 'id'));
        self::assertSame($trackIds[0], $map['order'][0]);
        self::assertSame($trackIds[array_key_last($trackIds)], $map['order'][array_key_last($map['order'])]);
        self::assertNotContains($ids[0], $map['order']);
        self::assertNotContains($ids[319], $map['order']);
    }

    public function testMapForTrackRejectsSelectedPositionOutsideTheTrack(): void
    {
        $base = new DateTimeImmutable('2026-11-10T15:00:00Z');
        $trackIds = [
            $this->insertPosition($this->deviceId, $base, 47.0, 12.0),
            $this->insertPosition($this->deviceId, $base->modify('+1 second'), 47.001, 12.0),
        ];
        $outsideId = $this->insertPosition($this->deviceId, $base->modify('+2 seconds'), 47.002, 12.0);
        $track = $this->insertTrack('2026-11-10T15:00:00Z', '2026-11-10T15:00:01Z', $trackIds);

        try {
            $this->repository()->mapForTrack($this->deviceId, $track->publicId, $track->revision, 128, null, [], $outsideId);
            self::fail('A selected position outside the track was accepted.');
        } catch (TrackException $exception) {
            self::assertSame('track_position', $exception->reason);
        }
    }

    public function testMapForTrackRejectsMissingEndpointMembershipAndNullEndpointOrderAsIncomplete(): void
    {
        $base = new DateTimeImmutable('2026-11-10T16:00:00Z');
        $ids = [
            $this->insertPosition($this->deviceId, $base, 47.0, 12.0),
            $this->insertPosition($this->deviceId, $base->modify('+1 second'), 47.001, 12.0),
        ];
        $track = $this->insertTrack('2026-11-10T16:00:00Z', '2026-11-10T16:00:01Z', $ids);
        $members = $this->tables->resolve('track_positions');
        $this->pdo->prepare('DELETE FROM ' . $members . ' WHERE track_id = ? AND position_id = ?')->execute([$track->id, $ids[1]]);

        try {
            $this->repository()->mapForTrack($this->deviceId, $track->publicId, $track->revision, 128, null);
            self::fail('A missing endpoint membership was accepted.');
        } catch (TrackException $exception) {
            self::assertSame('track_incomplete', $exception->reason);
        }

        $this->pdo->prepare('INSERT INTO ' . $members . ' (track_id, position_id, position_order) VALUES (?, ?, 1)')->execute([$track->id, $ids[1]]);
        $this->pdo->prepare('UPDATE ' . $members . ' SET position_order = NULL WHERE track_id = ? AND position_id = ?')->execute([$track->id, $ids[0]]);
        try {
            $this->repository()->mapForTrack($this->deviceId, $track->publicId, $track->revision, 128, null);
            self::fail('A null endpoint order was accepted.');
        } catch (TrackException $exception) {
            self::assertSame('track_incomplete', $exception->reason);
        }

        $middleBase = new DateTimeImmutable('2026-11-10T16:10:00Z');
        $middleIds = [];
        for ($index = 0; $index < 3; ++$index) {
            $middleIds[] = $this->insertPosition($this->deviceId, $middleBase->modify('+' . $index . ' seconds'), 47.1 + $index / 10000, 12.0);
        }
        $middleTrack = $this->insertTrack('2026-11-10T16:10:00Z', '2026-11-10T16:10:02Z', $middleIds);
        $this->pdo->prepare('UPDATE ' . $members . ' SET position_order = NULL WHERE track_id = ? AND position_id = ?')->execute([$middleTrack->id, $middleIds[1]]);
        try {
            $this->repository()->mapForTrack($this->deviceId, $middleTrack->publicId, $middleTrack->revision, 128, null);
            self::fail('A null middle position order was accepted.');
        } catch (TrackException $exception) {
            self::assertSame('track_incomplete', $exception->reason);
        }
    }

    public function testMapMarksLatestTrackProtectedAndFindsPreviousTrackAcrossLocalDayBoundary(): void
    {
        $previous = $this->insertTrackAt('2026-11-13T22:30:00Z');
        $latest = $this->insertTrackAt('2026-11-14T08:00:00Z');
        $tracks = $this->repository();

        $latestMap = $tracks->mapForTrack($this->deviceId, $latest->publicId, $latest->revision, 128, null);
        self::assertTrue($latestMap['delete_protected']);
        self::assertInstanceOf(TrackRecord::class, $latestMap['previous']);
        self::assertSame($previous->publicId, $latestMap['previous']->publicId);

        $previousMap = $tracks->mapForTrack($this->deviceId, $previous->publicId, $previous->revision, 128, null);
        self::assertFalse($previousMap['delete_protected']);
        self::assertNull($previousMap['previous']);
    }

    private function repository(): PdoTrackRepository
    {
        return new PdoTrackRepository($this->pdo, $this->tables);
    }

    private function createDevice(string $name): int
    {
        $date = '2026-11-14 12:00:00.000';
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('devices') . ' (public_id, owner_user_id, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')->execute([
            (new PublicIdGenerator())->generate('dev_'), $this->ownerId, $name, $date, $date,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function createToken(int $deviceId, string $date): int
    {
        $tokenService = new TokenService();
        $token = $tokenService->generate('dvt_');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_tokens') . ' (device_id, generation_no, token_prefix, token_hash, status, created_at) VALUES (?, 1, ?, ?, \'active\', ?)')->execute([
            $deviceId, $tokenService->prefix($token), hash('sha256', $token, true), $date,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function insertTrackAt(string $utcAt, string $status = 'confirmed'): TrackRecord
    {
        $at = new DateTimeImmutable($utcAt);
        $positionId = $this->insertPosition($this->deviceId, $at, 47.0, 12.0);
        return $this->insertTrack($utcAt, $utcAt, [$positionId], $status);
    }

    private function insertUnpublishedTrackAt(string $utcAt): TrackRecord
    {
        $at = new DateTimeImmutable($utcAt);
        $positionId = $this->insertPosition($this->deviceId, $at, 47.0, 12.0);
        $date = $this->sqlDate($at);
        $job = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('tracking_recompute_jobs') . ' (device_id, from_at, to_at, state, algorithm_version, configuration_json, state_json, created_at, updated_at) VALUES (?, ?, ?, \'pending\', \'test-v1\', \'{}\', \'{}\', ?, ?)');
        $job->execute([$this->deviceId, $date, $date, $date, $date]);
        $jobId = (int) $this->pdo->lastInsertId();
        $track = $this->insertTrack($utcAt, $utcAt, [$positionId]);
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('tracks') . ' SET build_job_id = ? WHERE id = ?')->execute([$jobId, $track->id]);
        return $track;
    }

    /** @param list<int> $positionIds */
    private function insertTrack(string $startAt, string $endAt, array $positionIds, string $status = 'confirmed', ?int $startPositionId = null, ?int $endPositionId = null): TrackRecord
    {
        $start = $this->sqlDate(new DateTimeImmutable($startAt));
        $end = $this->sqlDate(new DateTimeImmutable($endAt));
        $startPositionId ??= $positionIds[0] ?? null;
        $endPositionId ??= $positionIds === [] ? null : $positionIds[array_key_last($positionIds)];
        $publicId = (new PublicIdGenerator())->generate('trp_');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('tracks') . ' (public_id, device_id, start_position_id, end_position_id, start_at, end_at, status, detection_method, algorithm_version, revision, manually_edited, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, \'test\', \'test-v1\', 1, 0, ?, ?)')->execute([
            $publicId,
            $this->deviceId,
            $startPositionId,
            $endPositionId,
            $start,
            $end,
            $status,
            $start,
            $end,
        ]);
        $trackId = (int) $this->pdo->lastInsertId();
        $members = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('track_positions') . ' (track_id, position_id, position_order) VALUES (?, ?, ?)');
        foreach ($positionIds as $order => $positionId) {
            $members->execute([$trackId, $positionId, $order]);
        }
        return new TrackRecord($trackId, $publicId, $this->deviceId, $startPositionId, $endPositionId, new DateTimeImmutable($startAt), new DateTimeImmutable($endAt), $status, 'test', 'test-v1', 1, false);
    }

    private function insertPosition(int $deviceId, DateTimeImmutable $at, float $latitude, float $longitude): int
    {
        $date = $this->sqlDate($at);
        $identity = hash('sha256', $this->prefix . ':' . $deviceId . ':' . $date, true);
        $payloadHash = hash('sha256', $this->prefix . ':payload:' . $deviceId . ':' . $date, true);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('positions') . ' (device_id, device_token_id, identity_kind, identity_hash, measured_at, received_at, latitude, longitude, raw_payload, payload_hash, ingest_request_hash, batch_index, validation_status, validation_errors, usable_position, created_at) VALUES (?, ?, \'measured_at\', ?, ?, ?, ?, ?, \'{\"test\":true}\', ?, ?, 0, \'valid\', \'[]\', 1, ?)')->execute([
            $deviceId,
            $this->tokenId,
            $identity,
            $date,
            $date,
            $latitude,
            $longitude,
            $payloadHash,
            hash('sha256', $this->prefix . ':request:' . $date, true),
            $date,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<int> */
    private function insertPositions(int $deviceId, DateTimeImmutable $base, int $count): array
    {
        $rows = [];
        $rowWidth = 10;
        $insertPrefix = 'INSERT INTO ' . $this->tables->resolve('positions') . ' (device_id, device_token_id, identity_kind, identity_hash, measured_at, received_at, latitude, longitude, raw_payload, payload_hash, ingest_request_hash, batch_index, validation_status, validation_errors, usable_position, created_at) VALUES ';
        for ($start = 0; $start < $count; $start += 100) {
            $batchCount = min(100, $count - $start);
            $values = [];
            $parameters = [];
            for ($index = $start; $index < $start + $batchCount; ++$index) {
                $at = $base->modify('+' . $index . ' seconds');
                $date = $this->sqlDate($at);
                $identity = hash('sha256', $this->prefix . ':' . $deviceId . ':' . $index, true);
                $payloadHash = hash('sha256', $this->prefix . ':payload:' . $deviceId . ':' . $index, true);
                $values[] = '(?, ?, \'measured_at\', ?, ?, ?, ?, ?, \'{\"test\":true}\', ?, ?, 0, \'valid\', \'[]\', 1, ?)';
                array_push($parameters, $deviceId, $this->tokenId, $identity, $date, $date, 47.0 + ($index % 1000) / 100000, 12.0 + ($index % 500) / 100000, $payloadHash, hash('sha256', $this->prefix . ':request:' . $index, true), $date);
            }
            self::assertSame($batchCount * $rowWidth, count($parameters));
            $this->pdo->prepare($insertPrefix . implode(', ', $values))->execute($parameters);
            unset($parameters);
        }
        $from = $this->sqlDate($base);
        $to = $this->sqlDate($base->modify('+' . ($count - 1) . ' seconds'));
        $query = $this->pdo->prepare('SELECT id FROM ' . $this->tables->resolve('positions') . ' WHERE device_id = ? AND measured_at >= ? AND measured_at <= ? ORDER BY measured_at, id');
        $query->execute([$deviceId, $from, $to]);
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $rows[] = (int) $id;
        }
        self::assertCount($count, $rows);
        return $rows;
    }

    private function sqlDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    /** @param list<TrackRecord> $tracks @return list<string> */
    private function publicIds(array $tracks): array
    {
        return array_map(static fn(TrackRecord $track): string => $track->publicId, $tracks);
    }
}
