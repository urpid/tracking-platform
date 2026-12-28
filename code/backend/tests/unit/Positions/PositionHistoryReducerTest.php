<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Positions;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Positions\PositionHistoryReducer;
use TrackingPlatform\Positions\PositionPoint;

final class PositionHistoryReducerTest extends TestCase
{
    public function testReductionKeepsEndpointsAndChronologicalOrder(): void
    {
        $points = $this->points(20);
        $reduced = (new PositionHistoryReducer())->reduce($points, 6);

        self::assertCount(6, $reduced);
        self::assertSame(1, $reduced[0]->id);
        self::assertSame(20, $reduced[5]->id);
        for ($index = 1; $index < count($reduced); $index++) {
            self::assertGreaterThan($reduced[$index - 1]->id, $reduced[$index]->id);
        }
    }

    public function testIdenticalInputAndTargetProduceIdenticalDirectionSensitiveSelection(): void
    {
        $points = $this->points(40);
        $reducer = new PositionHistoryReducer();

        $first = $reducer->reduce($points, 8);
        $second = $reducer->reduce($points, 8);

        self::assertSame(array_map(static fn(PositionPoint $point): int => $point->id, $first), array_map(static fn(PositionPoint $point): int => $point->id, $second));
        self::assertContains(20, array_map(static fn(PositionPoint $point): int => $point->id, $first));
    }

    public function testMandatoryTrackBoundaryPointsAreKeptEvenWhenTargetIsSmaller(): void
    {
        $points = $this->points(40);
        $reducer = new PositionHistoryReducer();
        $calls = 0;
        $reduced = $reducer->reduceStream(static function () use ($points, &$calls): iterable {
            $calls++;
            yield from $points;
        }, count($points), 4, [10, 30]);
        $ids = array_map(static fn(PositionPoint $point): int => $point->id, $reduced);

        self::assertSame(2, $calls);
        self::assertContains(1, $ids);
        self::assertContains(40, $ids);
        self::assertContains(10, $ids);
        self::assertContains(30, $ids);
        self::assertSame($ids, array_values(array_unique($ids)));
    }

    public function testTwoPointTargetDoesNotDuplicateMandatoryEndpoints(): void
    {
        $points = $this->points(40);
        $reduced = (new PositionHistoryReducer())->reduceStream(static function () use ($points): iterable {
            yield from $points;
        }, count($points), 2, [1, 10, 30, 40]);

        self::assertSame([1, 10, 30, 40], array_map(static fn(PositionPoint $point): int => $point->id, $reduced));
    }

    public function testReducedMapRetainsQualityOfSelectedOriginalMeasurements(): void
    {
        $points = array_map(static fn(PositionPoint $point): PositionPoint => new PositionPoint($point->id, $point->measuredAt, $point->latitude, $point->longitude, $point->id, $point->id / 10), $this->points(20));
        $reduced = (new PositionHistoryReducer())->reduce($points, 6);
        foreach ($reduced as $point) {
            self::assertSame($points[$point->id - 1], $point);
            self::assertSame($point->id, $point->satellites);
            self::assertSame((float) ($point->id / 10), $point->hdop);
        }
    }

    /** @return list<PositionPoint> */
    private function points(int $count): array
    {
        $points = [];
        $time = new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC'));
        for ($index = 0; $index < $count; $index++) {
            $turn = $index < ($count / 2) ? $index : $count - $index;
            $points[] = new PositionPoint($index + 1, $time->modify('+' . $index . ' seconds'), 47.0 + ($turn * 0.001), 12.0 + ($index * 0.001));
        }
        return $points;
    }
}
