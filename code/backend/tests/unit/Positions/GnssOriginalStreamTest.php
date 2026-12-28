<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Positions;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Positions\GnssOriginalStream;
use TrackingPlatform\Positions\GnssOriginalRecord;

final class GnssOriginalStreamTest extends TestCase
{
    /** @param list<array{string, int, int, string, mixed}> $chunks */
    private function record(int $sequence, array $chunks, string $session = '1', string $lostBytes = '0', string $lostMessages = '0'): string
    {
        $tuples = [];
        foreach ($chunks as [$at, $transport, $flags, $bytes, $normalized]) {
            $parts = [];
            foreach (explode(',', $bytes) as $part) {
                $encoded = '';
                for ($i = 0; $i < strlen($part); ++$i) {
                    $byte = ord($part[$i]);
                    $encoded .= $byte < 128 ? $part[$i] : chr(0xc0 | ($byte >> 6)) . chr(0x80 | ($byte & 63));
                }
                $parts[] = $encoded;
            }
            $tuples[] = [$at, $transport, $flags, $parts, $normalized];
        }
        return json_encode(['capture_profile' => 'gnss-raw-v1', 'capture_uptime_ms' => (string) $sequence,
            'timestamp' => '2026-11-07T12:00:00.000Z', 'latitude' => null, 'longitude' => null,
            'telemetry' => ['tracker_voltage' => 0, 'gnss' => ['version' => 1, 'session' => $session,
                'captured_at_ms' => '1000', 'capture_utc_ms' => null, 'manual_contact' => false,
                'lost_bytes' => $lostBytes, 'lost_messages' => $lostMessages, 'chunks' => $tuples]]], JSON_THROW_ON_ERROR);
    }

    /** @param list<array<string, mixed>> $events @return list<array<string, mixed>> */
    private function events(array $events, string $kind): array
    {
        return array_values(array_filter($events, static fn(array $event): bool => $event['event'] === $kind));
    }

    /**
     * @param iterable<int|string, string> $rows
     * @return \Generator<int, array<string, mixed>>
     */
    private function stream(iterable $rows): \Generator
    {
        $input = static function () use ($rows): \Generator {
            foreach ($rows as $id => $raw) {
                $root = json_decode($raw);
                $measured = $root instanceof \stdClass && is_string($root->timestamp ?? null) ? $root->timestamp : null;
                $uptime = $root instanceof \stdClass && is_string($root->capture_uptime_ms ?? null)
                    ? $root->capture_uptime_ms : null;
                yield new GnssOriginalRecord($id, $raw, strlen($raw), $measured, $uptime);
            }
        };
        return (new GnssOriginalStream())->read($input());
    }

    public function testSplitMessageKeepsIdentityBytesTimesAndEveryOriginalFieldAcrossRecords(): void
    {
        $first = $this->record(7, [['1000', 0, 1, '$GNGSV,2,1,08,,0,', null]]);
        $second = $this->record(8, [['1001', 0, 0, 'unknown-extension,', null],
            ['1002', 0, 2, "*00\r\n", (object) ['untrusted_interpretation' => 'not-source']]]);
        $input = [17 => $first, 31 => $second];
        $events = iterator_to_array($this->stream($input), false);
        $bytes = $this->events($events, 'bytes');
        self::assertCount(3, $bytes);
        self::assertSame('$GNGSV,2,1,08,,0,unknown-extension,*00' . "\r\n", implode('', array_column($bytes, 'bytes')));
        self::assertSame(['1000', '1001', '1002'], array_column(array_column($bytes, 'source'), 'received_at_ms'));
        self::assertSame([0, 17, 35], array_column($bytes, 'offset'));
        self::assertSame($bytes[0]['message'], $bytes[2]['message']);
        self::assertSame(['session' => '1', 'capture_uptime_ms' => '7', 'chunk' => 0], $bytes[0]['message']);
        $ends = $this->events($events, 'message_end');
        self::assertCount(1, $ends);
        self::assertTrue($ends[0]['framing_complete']);
        self::assertSame([], $ends[0]['issues']);
        self::assertSame([17 => $first, 31 => $second], $input);
    }

    public function testAllByteValuesIncludingNulAndHighBytesAreRestoredAfterJsonCanonicalization(): void
    {
        $original = '';
        for ($byte = 0; $byte < 256; ++$byte) {
            $original .= chr($byte);
        }
        $raw = $this->record(1, [['18446744073709551615', 1, 3, $original, null]], '18446744073709551615');
        $canonical = json_encode(json_decode($raw, flags: JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $events = iterator_to_array($this->stream([$canonical]), false);
        $bytes = $this->events($events, 'bytes');
        self::assertCount(1, $bytes);
        self::assertSame($original, $bytes[0]['bytes']);
        self::assertSame('18446744073709551615', $bytes[0]['source']['received_at_ms']);
        self::assertTrue($this->events($events, 'message_end')[0]['framing_complete']);
        self::assertEquals($events, iterator_to_array($this->stream([$canonical]), false));
    }

    public function testNoFixUnknownMultipartAndUnfinishedMessagesAreNotFiltered(): void
    {
        $messages = ["+CGNSSINFO: ,,,,,,,,\r\n", "$" . "GPGSV,2,1,0*00\r\n", "$" . "GPGSV,2,2,0*00\r\n", '$PUNKNOWN,broken,,'];
        $chunks = [];
        foreach ($messages as $index => $message) {
            $chunks[] = [(string) (1000 + $index), 0, $index < 3 ? 3 : 1, $message, null];
        }
        $events = iterator_to_array($this->stream([$this->record(1, $chunks)]), false);
        self::assertSame(implode('', $messages), implode('', array_column($this->events($events, 'bytes'), 'bytes')));
        $ends = $this->events($events, 'message_end');
        self::assertCount(4, $ends);
        self::assertSame([true, true, true, false], array_column($ends, 'framing_complete'));
        self::assertSame(['end_of_input'], $ends[3]['issues']);
    }

    public function testLossAndInterruptedOrAmbiguousChunksNeverPretendToBeComplete(): void
    {
        $events = iterator_to_array($this->stream([
            $this->record(1, [['1000', 0, 1, '$OPEN,', null]]),
            $this->record(3, [['1001', 0, 0, 'orphan,', null]], lostBytes: '12', lostMessages: '1'),
            $this->record(4, [['1002', 0, 14, '', null]], lostBytes: '12', lostMessages: '1'),
        ]), false);
        self::assertCount(0, $this->events($events, 'record_gap'));
        self::assertCount(1, $this->events($events, 'loss_counters_changed'));
        $ends = $this->events($events, 'message_end');
        self::assertFalse($ends[0]['framing_complete']);
        self::assertContains('reported_loss', $ends[0]['issues']);
        self::assertContains('missing_start', $ends[1]['issues']);
        self::assertContains('loss_counter_changed_in_record', $ends[1]['issues']);
        self::assertContains('ambiguous_prefix', $ends[1]['issues']);
        self::assertContains('interrupted', $ends[1]['issues']);
        self::assertSame('$OPEN,orphan,', implode('', array_column($this->events($events, 'bytes'), 'bytes')));
    }

    public function testIndependentSourcesAndClockChangesPreserveEachMessageAcrossRecords(): void
    {
        $events = iterator_to_array($this->stream([
            $this->record(1, [['18446744073709551615', 0, 1, '$UART,', null],
                ['100', 1, 1, '$AT,', null], ['101', 2, 1, '$SIDE,', null]]),
            $this->record(2, [['0', 0, 2, 'uart-end', null], ['99', 1, 2, 'at-end', null],
                ['102', 2, 2, 'side-end', null]]),
            $this->record(3, [['103', 1, 1, '$OLD-SESSION', null]]),
            $this->record(4, [['104', 1, 2, 'new-session-tail', null]], session: '2'),
        ]), false);
        self::assertCount(2, $this->events($events, 'receive_time_reversed'));
        self::assertSame([], $this->events($events, 'transport_changed'));
        $bytes = $this->events($events, 'bytes');
        self::assertSame($bytes[0]['message'], $bytes[3]['message']);
        self::assertSame($bytes[1]['message'], $bytes[4]['message']);
        self::assertSame($bytes[2]['message'], $bytes[5]['message']);
        self::assertNotSame($bytes[0]['message'], $bytes[1]['message']);
        self::assertNotSame($bytes[1]['message'], $bytes[2]['message']);
        self::assertSame([0, 0, 0, 6, 4, 6, 0, 0], array_column($bytes, 'offset'));
        $ends = $this->events($events, 'message_end');
        self::assertSame([true, true, true, false, false], array_column($ends, 'framing_complete'));
        self::assertContains('capture_changed', $ends[3]['issues']);
        self::assertContains('missing_start', $ends[4]['issues']);
        self::assertSame(
            '$UART,$AT,$SIDE,uart-endat-endside-end$OLD-SESSIONnew-session-tail',
            implode('', array_column($bytes, 'bytes')),
        );
    }

    public function testUptimeMaySkipWithoutBreakingOpenSourceFraming(): void
    {
        $events = iterator_to_array($this->stream([
            $this->record(1, [['1', 0, 1, '$UART', null], ['2', 1, 1, '$AT', null], ['3', 2, 1, '$SIDE', null]]),
            $this->record(3, [['4', 2, 2, 'orphan-tail', null]]),
        ]), false);
        $ends = $this->events($events, 'message_end');
        self::assertCount(3, $ends);
        self::assertSame([true, false, false], array_column($ends, 'framing_complete'));
        self::assertSame([[], ['end_of_input'], ['end_of_input']], array_column($ends, 'issues'));
        self::assertCount(0, $this->events($events, 'record_gap'));
        $bytes = $this->events($events, 'bytes');
        self::assertSame($bytes[2]['message'], $bytes[3]['message']);
        self::assertSame('$UART$AT$SIDEorphan-tail', implode('', array_column($bytes, 'bytes')));
    }

    public function testSourceFaultClosesOnlyItsSourceAndNeverFabricatesOriginalBytes(): void
    {
        $events = iterator_to_array($this->stream([
            $this->record(1, [['1', 0, 1, '$UART', null], ['2', 1, 1, '$AT', null], ['3', 2, 1, '$SIDE', null]]),
            $this->record(2, [['4', 1, 22, '', null], ['5', 2, 2, 'side-end', null], ['6', 0, 2, 'uart-end', null]]),
            $this->record(3, [['7', 1, 22, '', null]]),
        ]), false);
        self::assertCount(2, $this->events($events, 'source_error'));
        $ends = $this->events($events, 'message_end');
        self::assertSame([false, true, true, false], array_column($ends, 'framing_complete'));
        self::assertContains('source_error', $ends[0]['issues']);
        self::assertContains('interrupted', $ends[0]['issues']);
        self::assertContains('source_error', $ends[3]['issues']);
        self::assertSame(0, $ends[3]['bytes']);
        self::assertSame(
            '$UART$AT$SIDEside-enduart-end',
            implode('', array_column($this->events($events, 'bytes'), 'bytes')),
        );
    }

    public function testCompletedClassifiedPrefixResolvesEarlierCaptureAmbiguity(): void
    {
        $events = iterator_to_array($this->stream([
            $this->record(1, [['1', 1, 9, '+C', null]]),
            $this->record(2, [['2', 1, 2, "GNSSINFO: ,,,,,,,,\r\n", null]]),
        ]), false);
        $bytes = $this->events($events, 'bytes');
        self::assertSame(9, $bytes[0]['source']['flags']);
        self::assertSame($bytes[0]['message'], $bytes[1]['message']);
        self::assertSame("+CGNSSINFO: ,,,,,,,,\r\n", implode('', array_column($bytes, 'bytes')));
        $ends = $this->events($events, 'message_end');
        self::assertCount(1, $ends);
        self::assertTrue($ends[0]['framing_complete']);
        self::assertSame([], $ends[0]['issues']);
    }

    public function testConsecutiveRetriesDoNotDuplicateBytesAndConflictsRetainTheUnmodifiedWire(): void
    {
        $first = $this->record(1, [['1000', 0, 1, '$ORIGINAL,', null]]);
        $conflict = $this->record(1, [['1000', 0, 1, '$CHANGED,', null]]);
        $events = iterator_to_array($this->stream([$first, $first, $conflict]), false);
        self::assertCount(1, $this->events($events, 'duplicate_record'));
        self::assertSame('$ORIGINAL,', implode('', array_column($this->events($events, 'bytes'), 'bytes')));
        self::assertSame($conflict, $this->events($events, 'record_order_or_conflict')[0]['wire']);
        self::assertContains('record_order_or_conflict', $this->events($events, 'message_end')[0]['issues']);
    }

    public function testMalformedWireIsExplicitAndCannotEmitAnApparentlyValidPrefix(): void
    {
        $base = json_decode($this->record(1, [['1000', 0, 1, '$PREFIX,', null], ['1001', 0, 2, 'tail', null]]), flags: JSON_THROW_ON_ERROR);
        $changes = [
            static function (object $value): void {
                $value->telemetry->gnss->chunks[1][3] = ["\u{0100}"];
            },
            static function (object $value): void {
                $value->telemetry->gnss->chunks[1][0] = '01';
            },
            static function (object $value): void {
                $value->telemetry->gnss->chunks[1][1] = 3;
            },
            static function (object $value): void {
                $value->telemetry->gnss->chunks[1][2] = 4;
            },
            static function (object $value): void {
                $value->telemetry->gnss->chunks[1][3] = ['bad,part'];
            },
            static function (object $value): void {
                $value->telemetry->gnss->chunks[1][3] = [str_repeat('x', 8192)];
            },
            static function (object $value): void {
                $value->telemetry->gnss->version = 2;
            },
            static function (object $value): void {
                $value->telemetry->gnss->capture_utc_ms = '-9223372036854775809';
            },
            static function (object $value): void {
                unset($value->telemetry->gnss->manual_contact);
            },
            static function (object $value): void {
                $value->telemetry->tracker_voltage = -1;
            },
        ];
        foreach ($changes as $change) {
            $value = unserialize(serialize($base));
            $change($value);
            $raw = json_encode($value, JSON_THROW_ON_ERROR);
            $events = iterator_to_array($this->stream([91 => $raw]), false);
            self::assertSame([], $this->events($events, 'bytes'));
            $invalid = $this->events($events, 'invalid_record');
            self::assertCount(1, $invalid);
            self::assertSame(91, $invalid[0]['row_id']);
            self::assertSame($raw, $invalid[0]['wire']);
        }
        $oversized = str_repeat(' ', GnssOriginalStream::MAX_WIRE_BYTES + 1);
        $events = iterator_to_array($this->stream([$oversized]), false);
        self::assertSame('record_too_large', $events[0]['error']);
        self::assertNull($events[0]['wire']);
        self::assertSame(hash('sha256', $oversized), $events[0]['wire_sha256']);
    }

    public function testUnavailableOversizedRowsAndLengthMismatchRemainExplicitWithoutBlockingFollowingData(): void
    {
        $wire = $this->record(1, [['1000', 0, 3, '$AFTER-ERROR', null]]);
        $events = iterator_to_array((new GnssOriginalStream())->read([
            new GnssOriginalRecord(71, null, 4000000000, '2026-11-07 12:00:00.000', '7'),
            new GnssOriginalRecord(72, $wire, 1, '2026-11-07 12:00:00.000', '1'),
            new GnssOriginalRecord(73, $wire, strlen($wire), '2026-11-07 12:00:00.000', '1'),
        ]), false);
        $invalid = $this->events($events, 'invalid_record');
        self::assertCount(2, $invalid);
        self::assertSame('record_too_large', $invalid[0]['error']);
        self::assertSame(71, $invalid[0]['row_id']);
        self::assertSame(4000000000, $invalid[0]['wire_bytes']);
        self::assertNull($invalid[0]['wire']);
        self::assertSame('wire_unavailable_or_length_mismatch', $invalid[1]['error']);
        self::assertSame($wire, $invalid[1]['wire']);
        self::assertSame('$AFTER-ERROR', $this->events($events, 'bytes')[0]['bytes']);
    }

    public function testDatabaseIdentityIsRetainedForOversizeAndMustMatchTheWireBeforeAnyBytesAreEmitted(): void
    {
        $wire = $this->record(1, [['1000', 0, 3, '$SOURCE', null]]);
        $events = iterator_to_array((new GnssOriginalStream())->read([
            new GnssOriginalRecord(91, $wire, strlen($wire), '2026-11-07 12:00:00.000', '9'),
            new GnssOriginalRecord(92, $wire, strlen($wire), '2026-11-07 12:00:00.000', '2'),
            new GnssOriginalRecord(93, null, 1000000, '2026-11-07 12:00:00.000', '3'),
        ]), false);
        self::assertSame([], $this->events($events, 'bytes'));
        $invalid = $this->events($events, 'invalid_record');
        self::assertCount(3, $invalid);
        self::assertSame('source_identity_mismatch', $invalid[0]['error']);
        self::assertSame('9', $invalid[0]['source']['capture_uptime_ms']);
        self::assertSame('2', $invalid[1]['source']['capture_uptime_ms']);
        self::assertSame('3', $invalid[2]['source']['capture_uptime_ms']);
        self::assertSame($wire, $invalid[0]['wire']);
    }

    public function testConcurrentReadersOfTheSameInstanceDoNotShareMessageState(): void
    {
        $stream = new GnssOriginalStream();
        $a = $this->record(1, [['1000', 0, 1, '$A,', null]]);
        $b = $this->record(1, [['1000', 0, 3, '$B', null]], session: '2');
        $left = $stream->read([new GnssOriginalRecord(1, $a, strlen($a), '2026-11-07 12:00:00.000', '1')]);
        $right = $stream->read([new GnssOriginalRecord(2, $b, strlen($b), '2026-11-07 12:00:00.000', '1')]);
        $left->rewind();
        $rightEvents = iterator_to_array($right, false);
        $leftEvents = iterator_to_array($left, false);
        self::assertSame('$A,', $this->events($leftEvents, 'bytes')[0]['bytes']);
        self::assertSame('$B', $this->events($rightEvents, 'bytes')[0]['bytes']);
        self::assertFalse($this->events($leftEvents, 'message_end')[0]['framing_complete']);
        self::assertTrue($this->events($rightEvents, 'message_end')[0]['framing_complete']);
        self::assertSame('1', $this->events($leftEvents, 'message_start')[0]['message']['session']);
        self::assertSame('2', $this->events($rightEvents, 'message_start')[0]['message']['session']);
    }

    public function testMessageStorageRemainsBoundedWhileStreamingMoreThanOneMegabyte(): void
    {
        $records = function (): \Generator {
            for ($sequence = 1; $sequence <= 2048; ++$sequence) {
                yield $sequence => $this->record(
                    $sequence,
                    [[(string) $sequence, 0, ($sequence === 1 ? 1 : 0) | ($sequence === 2048 ? 2 : 0), str_repeat('x', 512), null]],
                );
            }
        };
        $initial = memory_get_usage(true);
        $peak = $initial;
        $count = $bytes = 0;
        $hash = hash_init('sha256');
        $last = [];
        foreach ($this->stream($records()) as $event) {
            if ($event['event'] === 'bytes') {
                hash_update($hash, $event['bytes']);
                $bytes += strlen($event['bytes']);
                ++$count;
            }
            $last = $event;
            $peak = max($peak, memory_get_usage(true));
        }
        self::assertSame(2048, $count);
        self::assertSame(1048576, $bytes);
        self::assertSame(hash('sha256', str_repeat('x', 1048576)), hash_final($hash));
        self::assertSame('message_end', $last['event']);
        self::assertTrue($last['framing_complete']);
        self::assertLessThanOrEqual(4 * 1024 * 1024, $peak - $initial);
    }
}
