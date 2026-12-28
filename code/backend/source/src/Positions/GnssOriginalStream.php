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

use Generator;
use InvalidArgumentException;
use JsonException;
use stdClass;

/**
 * Read-only, bounded reconstruction of GNSS originals. Messages are streamed
 * as chunks; even an arbitrarily long unfinished message is never accumulated.
 * Input is the immutable database insertion stream. Row IDs remain in events.
 * Plain UART, CMUX AT (DLCI 1) and unframed CMUX sideband have independent framing.
 * The fifth wire-tuple member is an interpretation, never the source of bytes.
 *
 * @phpstan-type Chunk array{at: string, transport: int, flags: int, bytes: string, normalized: mixed}
 * @phpstan-type Capture array{session: string, uptime: string, bytes_lost: string, messages_lost: string, metadata: stdClass, chunks: list<Chunk>}
 * @phpstan-type OpenMessage array{identity: array<string, int|string>, bytes: int, issues: array<string, true>, at: string}
 */
final class GnssOriginalStream
{
    public const MAX_WIRE_BYTES = 65536;
    private const MAX_RECORD_BYTES = 8192;
    private const RECORD_HEADER_BYTES = 72;
    private const CHUNK_HEADER_BYTES = 12;

    /**
     * No database writes or jobs. A bytes event carries raw binary and must be
     * encoded (e.g. base64) by a JSON/HTTP exporter, not passed as UTF-8 text.
     *
     * @param iterable<GnssOriginalRecord> $records
     * @return Generator<int, array<string, mixed>>
     */
    public function read(iterable $records): Generator
    {
        $open = [null, null, null];
        $scope = null;
        $lastUptime = null;
        $lastHash = null;
        $lostBytes = $lostMessages = '0';
        foreach ($records as $input) {
            $rowId = $input->rowId;
            $raw = $input->wire;
            $origin = ['row_id' => $rowId, 'measured_at' => $input->measuredAt,
                'capture_uptime_ms' => $input->captureUptimeMs];
            try {
                if ($input->wireBytes > self::MAX_WIRE_BYTES) {
                    throw new InvalidArgumentException('record_too_large');
                }
                if ($raw === null || strlen($raw) !== $input->wireBytes) {
                    throw new InvalidArgumentException('wire_unavailable_or_length_mismatch');
                }
                $record = $this->capture($raw);
                if ($record['uptime'] !== $input->captureUptimeMs) {
                    throw new InvalidArgumentException('source_identity_mismatch');
                }
            } catch (InvalidArgumentException|JsonException $error) {
                yield from $this->finishAll($open, 'invalid_record');
                yield ['event' => 'invalid_record', 'row_id' => $rowId, 'source' => $origin, 'error' => $error->getMessage(),
                    'wire_bytes' => $input->wireBytes, 'wire_sha256' => $raw === null ? null : hash('sha256', $raw),
                    'wire' => $input->wireBytes <= self::MAX_WIRE_BYTES ? $raw : null];
                continue;
            }
            $source = ['row_id' => $rowId, 'session' => $record['session'],
                'capture_uptime_ms' => $record['uptime']];
            $recordScope = $record['session'];
            $hash = hash('sha256', $raw);
            if ($recordScope !== $scope) {
                yield from $this->finishAll($open, 'capture_changed');
                $scope = $recordScope;
                $lastUptime = null;
                $lostBytes = $lostMessages = '0';
            } elseif ($lastUptime !== null && !$this->less($lastUptime, $record['uptime'])) {
                $duplicate = $record['uptime'] === $lastUptime && $hash === $lastHash;
                if (!$duplicate) {
                    yield from $this->finishAll($open, 'record_order_or_conflict');
                }
                yield ['event' => $duplicate ? 'duplicate_record' : 'record_order_or_conflict', 'source' => $source,
                    'wire_sha256' => $hash, 'wire' => $duplicate ? null : $raw];
                continue;
            }
            $lossChanged = $record['bytes_lost'] !== $lostBytes || $record['messages_lost'] !== $lostMessages;
            if ($lossChanged) {
                yield from $this->finishAll($open, 'reported_loss');
                yield ['event' => 'loss_counters_changed', 'source' => $source,
                    'previous_bytes' => $lostBytes, 'bytes' => $record['bytes_lost'],
                    'previous_messages' => $lostMessages, 'messages' => $record['messages_lost']];
            }
            $lastUptime = $record['uptime'];
            $lastHash = $hash;
            $lostBytes = $record['bytes_lost'];
            $lostMessages = $record['messages_lost'];
            yield ['event' => 'record', 'source' => $source, 'metadata' => $record['metadata']];
            foreach ($record['chunks'] as $index => $chunk) {
                $message = &$open[$chunk['transport']];
                $chunkSource = $source + ['chunk' => $index, 'received_at_ms' => $chunk['at'],
                    'transport' => $chunk['transport'], 'flags' => $chunk['flags']];
                if (($chunk['flags'] & 1) !== 0 && ($ended = $this->finish($message, 'next_message_started')) !== null) {
                    yield $ended;
                }
                if ($message === null) {
                    $identity = ['session' => $record['session'], 'capture_uptime_ms' => $record['uptime'],
                        'chunk' => $index];
                    $message = ['identity' => $identity, 'bytes' => 0,
                        'issues' => ($chunk['flags'] & 1) === 0 ? ['missing_start' => true] : [],
                        'at' => $chunk['at']];
                    yield ['event' => 'message_start', 'message' => $identity, 'source' => $chunkSource];
                }
                if ($lossChanged) {
                    $message['issues']['loss_counter_changed_in_record'] = true;
                }
                if ($this->less($chunk['at'], $message['at'])) {
                    yield ['event' => 'receive_time_reversed', 'message' => $message['identity'],
                        'source' => $chunkSource, 'previous_at_ms' => $message['at']];
                }
                if (($chunk['flags'] & 8) !== 0) {
                    $message['issues']['ambiguous_prefix'] = true;
                }
                if (($chunk['flags'] & 16) !== 0) {
                    $message['issues']['source_error'] = true;
                    yield ['event' => 'source_error', 'message' => $message['identity'], 'source' => $chunkSource];
                }
                yield ['event' => 'bytes', 'message' => $message['identity'], 'source' => $chunkSource,
                    'offset' => $message['bytes'], 'bytes' => $chunk['bytes'], 'normalized' => $chunk['normalized']];
                $message['bytes'] += strlen($chunk['bytes']);
                $message['at'] = $chunk['at'];
                if (($chunk['flags'] & 2) !== 0 && ($chunk['flags'] & 8) === 0) {
                    // A candidate prefix may have been flushed before its
                    // complete GNSS family became known. Its original flags
                    // remain in the byte events; the final classified chunk
                    // resolves that particular uncertainty.
                    unset($message['issues']['ambiguous_prefix']);
                }
                if (($chunk['flags'] & 2) !== 0 &&
                    ($ended = $this->finish($message, ($chunk['flags'] & 4) !== 0 ? 'interrupted' : null)) !== null) {
                    yield $ended;
                }
            }
            unset($message);
        }
        yield from $this->finishAll($open, 'end_of_input');
    }

    /** @return Capture */
    private function capture(string $raw): array
    {
        if (strlen($raw) > self::MAX_WIRE_BYTES) {
            throw new InvalidArgumentException('record_too_large');
        }
        $root = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
        $uptime = $root instanceof stdClass ? $this->unsigned($root->capture_uptime_ms ?? null) : null;
        if (!$root instanceof stdClass || ($root->capture_profile ?? null) !== 'gnss-raw-v1'
            || $uptime === null
            || !($root->telemetry ?? null) instanceof stdClass || !($root->telemetry->gnss ?? null) instanceof stdClass) {
            throw new InvalidArgumentException('capture_identity_or_shape');
        }
        $gnss = $root->telemetry->gnss;
        $session = $this->unsigned($gnss->session ?? null);
        $lostBytes = $this->unsigned($gnss->lost_bytes ?? null);
        $lostMessages = $this->unsigned($gnss->lost_messages ?? null);
        if (($gnss->version ?? null) !== 1 || $session === null || $session === '0'
            || $this->unsigned($gnss->captured_at_ms ?? null) === null || $lostBytes === null
            || $lostMessages === null || !property_exists($gnss, 'capture_utc_ms')
            || ($gnss->capture_utc_ms !== null && !$this->signed($gnss->capture_utc_ms))
            || !is_bool($gnss->manual_contact ?? null) || !is_array($gnss->chunks ?? null)
            || !array_is_list($gnss->chunks) || count($gnss->chunks) > 676) {
            throw new InvalidArgumentException('capture_metadata');
        }
        if (property_exists($root->telemetry, 'tracker_voltage')) {
            $voltage = $root->telemetry->tracker_voltage;
            if ((!is_int($voltage) && !is_float($voltage)) || !is_finite((float) $voltage) || $voltage < 0) {
                throw new InvalidArgumentException('capture_voltage');
            }
        }
        $bytes = self::RECORD_HEADER_BYTES;
        $chunks = [];
        foreach ($gnss->chunks as $chunk) {
            $at = is_array($chunk) ? $this->unsigned($chunk[0] ?? null) : null;
            if (!is_array($chunk) || !array_is_list($chunk) || count($chunk) !== 5 || $at === null
                || !is_int($chunk[1]) || $chunk[1] < 0 || $chunk[1] > 2
                || !is_int($chunk[2]) || $chunk[2] < 0 || ($chunk[2] & ~31) !== 0
                || (($chunk[2] & 4) !== 0 && ($chunk[2] & 2) === 0)
                || (($chunk[2] & 16) !== 0 && ($chunk[2] & 4) === 0)
                || !is_array($chunk[3]) || !array_is_list($chunk[3]) || count($chunk[3]) < 1 || count($chunk[3]) > 8193) {
                throw new InvalidArgumentException('chunk_shape');
            }
            $original = '';
            foreach ($chunk[3] as $index => $part) {
                if (!is_string($part) || strlen($part) > self::MAX_RECORD_BYTES * 2 || str_contains($part, ',')) {
                    throw new InvalidArgumentException('chunk_parts');
                }
                if ($index !== 0) {
                    $original .= ',';
                }
                $original .= $this->bytes($part);
                if (strlen($original) > self::MAX_RECORD_BYTES) {
                    throw new InvalidArgumentException('chunk_too_large');
                }
            }
            $bytes += self::CHUNK_HEADER_BYTES + strlen($original);
            if ($bytes > self::MAX_RECORD_BYTES || ($original === '' && ($chunk[2] & ~(8 | 16)) !== 6)) {
                throw new InvalidArgumentException('record_or_empty_chunk');
            }
            $chunks[] = ['at' => $at, 'transport' => $chunk[1], 'flags' => $chunk[2],
                'bytes' => $original, 'normalized' => $chunk[4]];
        }
        unset($gnss->chunks);
        return ['session' => $session, 'uptime' => $uptime,
            'bytes_lost' => $lostBytes, 'messages_lost' => $lostMessages,
            'metadata' => $root, 'chunks' => $chunks];
    }

    private function unsigned(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A(?:0|[1-9][0-9]{0,19})\z/D', $value) === 1
            && (strlen($value) < 20 || strcmp($value, '18446744073709551615') <= 0) ? $value : null;
    }

    private function less(string $left, string $right): bool
    {
        return strlen($left) < strlen($right) || (strlen($left) === strlen($right) && strcmp($left, $right) < 0);
    }

    private function signed(mixed $value): bool
    {
        if (!is_string($value) || preg_match('/\A(?:0|-?[1-9][0-9]{0,18})\z/D', $value) !== 1) {
            return false;
        }
        $negative = $value[0] === '-';
        $digits = $negative ? substr($value, 1) : $value;
        return strlen($digits) < 19 || strcmp($digits, $negative ? '9223372036854775808' : '9223372036854775807') <= 0;
    }

    private function bytes(string $text): string
    {
        $bytes = '';
        for ($i = 0, $length = strlen($text); $i < $length; ++$i) {
            $first = ord($text[$i]);
            if ($first < 128) {
                $bytes .= $text[$i];
            } elseif (($first === 0xc2 || $first === 0xc3) && $i + 1 < $length
                && ord($text[$i + 1]) >= 0x80 && ord($text[$i + 1]) <= 0xbf) {
                $bytes .= chr((($first & 3) << 6) | (ord($text[++$i]) & 63));
            } else {
                throw new InvalidArgumentException('non_byte_codepoint');
            }
        }
        return $bytes;
    }

    /**
     * Record-wide boundaries close each independently framed source.
     *
     * @param array<int, OpenMessage|null> $messages
     * @return Generator<int, array<string, mixed>>
     */
    private function finishAll(array &$messages, string $issue): Generator
    {
        foreach ($messages as &$message) {
            if (($ended = $this->finish($message, $issue)) !== null) {
                yield $ended;
            }
        }
        unset($message);
    }

    /**
     * @param OpenMessage|null $open
     * @param-out null $open
     * @return array<string, mixed>|null
     */
    private function finish(?array &$open, ?string $issue): ?array
    {
        if ($open === null) {
            return null;
        }
        $message = $open;
        $open = null;
        if ($issue !== null) {
            $message['issues'][$issue] = true;
        }
        return ['event' => 'message_end', 'message' => $message['identity'], 'bytes' => $message['bytes'],
            'framing_complete' => $message['issues'] === [], 'issues' => array_keys($message['issues'])];
    }
}
