<?php

declare(strict_types=1);

namespace TrackingPlatform\Positions;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final class PositionHistoryReducer
{
    /**
     * Largest-triangle-three-buckets reduction. The input is already ordered
     * by measured time and id, so equal input and target values produce equal
     * output without changing the stored raw positions.
     *
     * @param list<PositionPoint> $points
     * @return list<PositionPoint>
     */
    public function reduce(array $points, int $target): array
    {
        return $this->reduceStream(static function () use ($points): iterable {
            yield from $points;
        }, count($points), $target);
    }

    /**
     * The source factory is called twice. Each pass must return the same
     * measured-time/id ordered points. Only bucket averages, selected points,
     * and requested mandatory points remain in memory.
     *
     * @param callable():iterable<PositionPoint> $source
     * @param list<int> $mandatoryPointIds
     * @return list<PositionPoint>
     */
    public function reduceStream(callable $source, int $sourceCount, int $target, array $mandatoryPointIds = []): array
    {
        if ($target < 2 || $sourceCount < 0) {
            throw new PositionReadException('history_target');
        }
        if ($sourceCount === 0) {
            return [];
        }
        $mandatory = array_fill_keys($mandatoryPointIds, true);
        if ($sourceCount <= $target) {
            $points = [];
            foreach ($source() as $point) {
                $points[] = $point;
            }
            return $points;
        }
        if ($target === 2) {
            $first = null;
            $last = null;
            $boundaryPoints = [];
            $mandatory = array_fill_keys($mandatoryPointIds, true);
            foreach ($source() as $point) {
                $first ??= $point;
                $last = $point;
                if (isset($mandatory[$point->id])) {
                    $boundaryPoints[$point->id] = $point;
                }
            }
            if ($first === null || $last === null) {
                return [];
            }
            $selectedById = [$first->id => $first, $last->id => $last] + $boundaryPoints;
            $result = array_values($selectedById);
            usort($result, static fn(PositionPoint $left, PositionPoint $right): int => $left->measuredAt <=> $right->measuredAt ?: $left->id <=> $right->id);
            return $result;
        }
        $bucketSize = ($sourceCount - 2) / ($target - 2);
        $ranges = [];
        $averageLatitudes = [];
        $averageLongitudes = [];
        $averageCounts = [];
        for ($bucket = 0; $bucket < $target - 2; $bucket++) {
            $start = (int) floor(($bucket + 1) * $bucketSize) + 1;
            $end = min($sourceCount - 1, (int) floor(($bucket + 2) * $bucketSize) + 1);
            $ranges[] = [$start, $end];
            $averageLatitudes[] = 0.0;
            $averageLongitudes[] = 0.0;
            $averageCounts[] = 0;
        }

        $boundaryPoints = [];
        $lastPoint = null;
        $averageBucket = 0;
        $index = 0;
        foreach ($source() as $point) {
            $lastPoint = $point;
            if (isset($mandatory[$point->id])) {
                $boundaryPoints[$point->id] = $point;
            }
            while ($averageBucket < count($ranges) && $index >= $ranges[$averageBucket][1]) {
                $averageBucket++;
            }
            if ($averageBucket < count($ranges) && $index >= $ranges[$averageBucket][0]) {
                $averageLatitudes[$averageBucket] += $point->latitude;
                $averageLongitudes[$averageBucket] += $point->longitude;
                $averageCounts[$averageBucket]++;
            }
            $index++;
        }
        if ($lastPoint === null) {
            return [];
        }
        $averagePoints = [];
        foreach ($averageLatitudes as $bucket => $latitude) {
            $longitude = $averageLongitudes[$bucket];
            $count = $averageCounts[$bucket];
            $averagePoints[] = $count === 0 ? $lastPoint : new PositionPoint(0, $lastPoint->measuredAt, $latitude / $count, $longitude / $count);
        }

        $selectionRanges = [];
        for ($bucket = 0; $bucket < $target - 2; $bucket++) {
            $start = (int) floor($bucket * $bucketSize) + 1;
            $end = min($sourceCount - 1, (int) floor(($bucket + 1) * $bucketSize) + 1);
            $selectionRanges[] = [$start, $end];
        }
        $selected = [];
        $bucket = 0;
        $index = 0;
        $anchor = null;
        $bestArea = -1.0;
        $bestPoint = null;
        foreach ($source() as $point) {
            if ($index === 0) {
                $anchor = $point;
                $selected[] = $point;
                $index++;
                continue;
            }
            if ($index === $sourceCount - 1) {
                break;
            }
            while ($bucket < count($selectionRanges) && $index >= $selectionRanges[$bucket][1]) {
                if ($bestPoint !== null) {
                    $selected[] = $bestPoint;
                    $anchor = $bestPoint;
                }
                $bucket++;
                $bestArea = -1.0;
                $bestPoint = null;
            }
            if ($bucket >= count($selectionRanges)) {
                break;
            }
            if ($index >= $selectionRanges[$bucket][0] && $index < $selectionRanges[$bucket][1]) {
                $average = $averagePoints[$bucket];
                if ($anchor === null) {
                    throw new PositionReadException('history_reduction');
                }
                $area = abs(
                    ($anchor->latitude - $average->latitude) * ($point->longitude - $anchor->longitude)
                    - ($anchor->latitude - $point->latitude) * ($average->longitude - $anchor->longitude),
                );
                if ($area > $bestArea) {
                    $bestArea = $area;
                    $bestPoint = $point;
                }
            }
            $index++;
        }
        if ($bestPoint !== null) {
            $selected[] = $bestPoint;
        }
        $selected[] = $lastPoint;
        $selectedById = [];
        foreach ($selected as $point) {
            $selectedById[$point->id] = $point;
        }
        foreach ($boundaryPoints as $point) {
            $selectedById[$point->id] = $point;
        }
        $result = array_values($selectedById);
        usort($result, static fn(PositionPoint $left, PositionPoint $right): int => $left->measuredAt <=> $right->measuredAt ?: $left->id <=> $right->id);
        return $result;
    }
}
