<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Positions;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Devices\PdoDeviceTrackConfigurationRepository;
use TrackingPlatform\Positions\GnssOriginalStream;
use TrackingPlatform\Positions\PdoGnssOriginalReadRepository;
use TrackingPlatform\Positions\IngestException;
use TrackingPlatform\Positions\IngestService;
use TrackingPlatform\Positions\PdoPositionRepository;
use TrackingPlatform\Positions\PdoPositionReadRepository;
use TrackingPlatform\Positions\PositionHistoryPage;
use TrackingPlatform\Positions\PositionValidationResult;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Database\PdoConnectionFactory;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Sharing\PdoSharingRepository;
use TrackingPlatform\Tracking\PdoTrackRepository;
use TrackingPlatform\Tracking\TrackRecord;
use TrackingPlatform\Tracking\TrackRecomputeConfiguration;
use TrackingPlatform\Tracking\TrackRecomputeProcessResult;
use TrackingPlatform\Tracking\TrackException;
use TrackingPlatform\Tracking\TrackService;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class PositionIngestRepositoryTest extends DatabaseTestCase
{
    private int $ownerId;

    private int $deviceId;

    private int $tokenId;

    private string $token;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $this->now = new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC'));
        $users = $this->tables->resolve('users');
        $this->pdo->prepare(
            'INSERT INTO ' . $users . ' (public_id, email, password_hash, status, email_verified_at, preferred_locale, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        )->execute([
            (new PublicIdGenerator())->generate('usr_'),
            'ingest-' . bin2hex(random_bytes(4)) . '@example.test',
            'test-hash',
            'active',
            $this->now->format('Y-m-d H:i:s.v'),
            'de',
            $this->now->format('Y-m-d H:i:s.v'),
            $this->now->format('Y-m-d H:i:s.v'),
        ]);
        $this->ownerId = (int) $this->pdo->lastInsertId();
        $devices = $this->tables->resolve('devices');
        $this->pdo->prepare(
            'INSERT INTO ' . $devices . ' (public_id, owner_user_id, device_type_id, name, description, created_at, updated_at) VALUES (?, ?, NULL, ?, NULL, ?, ?)',
        )->execute([
            (new PublicIdGenerator())->generate('dev_'),
            $this->ownerId,
            'Ingest test device',
            $this->now->format('Y-m-d H:i:s.v'),
            $this->now->format('Y-m-d H:i:s.v'),
        ]);
        $this->deviceId = (int) $this->pdo->lastInsertId();
        $this->token = (new TokenService())->generate('dvt_');
        $tokens = $this->tables->resolve('device_tokens');
        $this->pdo->prepare(
            'INSERT INTO ' . $tokens . ' (device_id, generation_no, token_prefix, token_hash, status, created_at) VALUES (?, 1, ?, ?, ?, ?)',
        )->execute([
            $this->deviceId,
            (new TokenService())->prefix($this->token),
            hash('sha256', $this->token, true),
            'active',
            $this->now->format('Y-m-d H:i:s.v'),
        ]);
        $this->tokenId = (int) $this->pdo->lastInsertId();
    }

    public function testGnssCaptureKeepsRepeatedTimesRetriesConflictsAndTimeCommandsConsistent(): void
    {
        $needsTimeCalls = [];
        $repository = new PdoPositionRepository(
            $this->pdo,
            $this->tables,
            commandHook: static function (int $deviceId, bool $needsTime) use (&$needsTimeCalls): ?array {
                $needsTimeCalls[] = $needsTime;
                return null;
            },
        );
        $service = new IngestService($repository, clock: new FrozenClock($this->now));
        $capture = ['capture_profile' => 'gnss-raw-v1', 'capture_uptime_ms' => '7000',
            'timestamp' => '2026-10-15T12:00:00.000Z', 'latitude' => 47, 'longitude' => 12,
            'gnss' => ['messages' => [['fields' => ['', '0', 'bad', 'unknown-extension']]]]];
        $legacy = ['timestamp' => $capture['timestamp'], 'latitude' => 47, 'longitude' => 12];
        $batch = [$capture, array_replace($capture, ['capture_uptime_ms' => '7001']), $legacy];
        $body = json_encode($batch, JSON_THROW_ON_ERROR);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch($body), $this->now)->status);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch($body), $this->now)->status);
        self::assertSame(3, $this->tableCount('positions'));
        self::assertSame([false, false], $needsTimeCalls);
        $stored = $this->pdo->query('SELECT recording_id, sequence, capture_uptime_ms, measured_at, raw_payload FROM '
            . $this->tables->resolve('positions') . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame($stored[0]['measured_at'], $stored[1]['measured_at']);
        self::assertSame($capture['gnss'], json_decode($stored[0]['raw_payload'], true, flags: JSON_THROW_ON_ERROR)['gnss']);
        self::assertNull($stored[0]['recording_id']);
        self::assertNull($stored[0]['sequence']);
        self::assertSame('7000', (string) $stored[0]['capture_uptime_ms']);
        self::assertNull($stored[2]['recording_id']);

        $reader = new PdoPositionReadRepository($this->pdo, $this->tables);
        $first = $reader->historyAfter($this->deviceId, $this->now, $this->now->modify('+1 minute'), limit: 1);
        self::assertCount(1, $first->points);
        self::assertTrue($first->hasMore);
        $next = $reader->historyAfter(
            $this->deviceId,
            $this->now,
            $this->now->modify('+1 minute'),
            $first->points[0]->measuredAt,
            $first->points[0]->id,
        );
        self::assertCount(2, $next->points);
        self::assertGreaterThan($first->points[0]->id, $next->points[0]->id);

        $changed = $capture;
        $changed['gnss']['messages'][0]['fields'][2] = 'changed';
        self::assertSame(409, $service->ingest($this->token, self::positionBatch(json_encode([$changed], JSON_THROW_ON_ERROR)), $this->now)->status);
        self::assertSame(3, $this->tableCount('positions'));
        self::assertSame(1, $this->tableCount('position_conflicts'));

        $timeless = array_replace($capture, ['timestamp' => null, 'latitude' => null, 'longitude' => null,
            'capture_uptime_ms' => '9000']);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode([$timeless], JSON_THROW_ON_ERROR)), $this->now)->status);
        self::assertSame([false, false, true], $needsTimeCalls);
        self::assertSame(4, $this->tableCount('positions'));
    }

    public function testSummaryCaptureStoresReducedTelemetryWithTimestampUptimeIdentity(): void
    {
        $summary = [
            'capture_profile' => 'gnss-summary-v1',
            'capture_uptime_ms' => '7100',
            'timestamp' => '2026-10-15T12:00:01.000Z',
            'latitude' => 47.1,
            'longitude' => 12.1,
            'satellites' => 9,
            'hdop' => 0.8,
            'altitude_m' => 500.0,
            'speed_mps' => 1.25,
            'course_deg' => 90.0,
            'telemetry' => ['tracker_voltage' => 3.7, 'gnss_fix' => true],
        ];
        self::assertSame(200, $this->service()->ingest(
            $this->token,
            self::positionBatch(json_encode([$summary], JSON_THROW_ON_ERROR)),
            $this->now,
        )->status);
        $row = $this->pdo->query('SELECT identity_kind,capture_uptime_ms,raw_payload,validation_status FROM '
            . $this->tables->resolve('positions') . ' WHERE device_id=' . $this->deviceId)->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('timestamp_uptime', $row['identity_kind']);
        self::assertSame('7100', (string) $row['capture_uptime_ms']);
        self::assertSame('valid_position', $row['validation_status']);
        self::assertEquals($summary, json_decode((string) $row['raw_payload'], true, flags: JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('gnss', $summary['telemetry']);
    }

    public function testGnssCaptureConflictRetainsTimestampUptimeBaselineMetadata(): void
    {
        $service = $this->service();
        $baseline = ['capture_profile' => 'gnss-raw-v1', 'capture_uptime_ms' => '17000',
            'timestamp' => '2026-10-15T12:00:00.000Z', 'latitude' => 47, 'longitude' => 12];
        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode([$baseline], JSON_THROW_ON_ERROR)), $this->now)->status);
        $capture = array_replace($baseline, ['longitude' => 12.1]);
        self::assertSame(409, $service->ingest($this->token, self::positionBatch(json_encode([$capture], JSON_THROW_ON_ERROR)), $this->now)->status);
        self::assertSame(1, $this->tableCount('positions'));
        self::assertSame(1, $this->tableCount('position_conflicts'));
        $conflict = $this->pdo->query('SELECT measured_at, capture_uptime_ms, baseline_raw_payload, conflicting_raw_payload FROM '
            . $this->tables->resolve('position_conflicts'))->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($conflict);
        self::assertSame('2026-10-15 12:00:00.000', $conflict['measured_at']);
        self::assertSame('17000', (string) $conflict['capture_uptime_ms']);
        self::assertEquals($baseline, json_decode($conflict['baseline_raw_payload'], true, flags: JSON_THROW_ON_ERROR));
        self::assertEquals($capture, json_decode($conflict['conflicting_raw_payload'], true, flags: JSON_THROW_ON_ERROR));
    }

    public function testGnssOriginalReadReconstructsFirmwareBytesInSourceOrderWithoutWrites(): void
    {
        $fixturePath = getenv('TRACKING_GNSS_ORIGINAL_FIXTURE');
        if (!is_string($fixturePath) || $fixturePath === '') {
            $fixturePath = dirname(__DIR__, 2) . '/fixtures/gnss-originals.json';
        }
        $fixture = json_decode((string) file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(3, $fixture['records']);
        $expected = hex2bin($fixture['original_hex']);
        self::assertIsString($expected);
        $service = $this->service();
        $devices = $this->tables->resolve('devices');
        $this->pdo->prepare('INSERT INTO ' . $devices
            . ' (public_id, owner_user_id, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')->execute([
                (new PublicIdGenerator())->generate('dev_'), $this->ownerId, 'Other GNSS source',
                $this->now->format('Y-m-d H:i:s.v'), $this->now->format('Y-m-d H:i:s.v'),
            ]);
        $otherDevice = (int) $this->pdo->lastInsertId();
        $otherToken = (new TokenService())->generate('dvt_');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_tokens')
            . ' (device_id, generation_no, token_prefix, token_hash, status, created_at) VALUES (?, 1, ?, ?, ?, ?)')->execute([
                $otherDevice, (new TokenService())->prefix($otherToken), hash('sha256', $otherToken, true),
                'active', $this->now->format('Y-m-d H:i:s.v'),
            ]);
        $other = $fixture['records'][0];
        $other['telemetry']['gnss']['chunks'] = [['1000', 0, 3, ['$OTHER', "device-only\r\n"], null]];
        self::assertSame(200, $service->ingest($otherToken, self::positionBatch(json_encode([$other], JSON_THROW_ON_ERROR)), $this->now)->status);
        // Source order is preserved; the reader does not reconstruct or sort captures.
        foreach ([0, 1, 2] as $index) {
            $wire = json_encode([$fixture['records'][$index]], JSON_THROW_ON_ERROR);
            self::assertSame(200, $service->ingest($this->token, self::positionBatch($wire), $this->now)->status);
            self::assertSame(200, $service->ingest($this->token, self::positionBatch($wire), $this->now)->status);
        }
        $malformed = $fixture['records'][0];
        unset($malformed['capture_uptime_ms']);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode([$malformed], JSON_THROW_ON_ERROR)), $this->now)->status);
        $oversized = $fixture['records'][0];
        $oversized['capture_uptime_ms'] = '1004';
        $oversized['extra'] = str_repeat('x', GnssOriginalStream::MAX_WIRE_BYTES);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode([$oversized], JSON_THROW_ON_ERROR)), $this->now)->status);
        $anotherRecording = $fixture['records'][0];
        $anotherRecording['capture_uptime_ms'] = '2000';
        $anotherRecording['telemetry']['gnss']['session'] = '18';
        $anotherRecording['telemetry']['gnss']['captured_at_ms'] = '2000';
        $anotherRecording['telemetry']['gnss']['chunks'] = [['2000', 0, 3, ['$SECOND-RECORDING', "boundary\r\n"], null]];
        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode([$anotherRecording], JSON_THROW_ON_ERROR)), $this->now)->status);
        $expected .= "$" . "SECOND-RECORDING,boundary\r\n";
        $reader = new PdoGnssOriginalReadRepository($this->pdo, $this->tables, pageSize: 1);
        $records = $reader->records($this->deviceId);
        $records->rewind();
        self::assertTrue($records->valid()); // Establish the export's insertion frontier.
        $later = $fixture['records'][0];
        $later['capture_uptime_ms'] = '2100';
        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode([$later], JSON_THROW_ON_ERROR)), $this->now)->status);
        $positions = $this->tables->resolve('positions');
        $before = $this->pdo->query('SELECT id, raw_payload, validation_status FROM ' . $positions . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $jobsBefore = $this->pdo->query('SELECT * FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $events = iterator_to_array((new GnssOriginalStream())->read($records), false);
        $bytes = array_values(array_filter($events, static fn(array $event): bool => $event['event'] === 'bytes'));
        self::assertSame($expected, implode('', array_column($bytes, 'bytes')));
        self::assertSame(['1000', '1012', '1015', '2000'], array_values(array_unique(array_map(static fn(array $event): string => $event['source']['capture_uptime_ms'], $bytes))));
        $first = $bytes[11]; // This message starts in record 1 and finishes in record 2.
        self::assertSame('1000', $first['message']['capture_uptime_ms']);
        self::assertSame($first['message'], $bytes[12]['message']);
        self::assertSame('1012', $bytes[12]['source']['capture_uptime_ms']);
        $invalid = array_values(array_filter($events, static fn(array $event): bool => $event['event'] === 'invalid_record'));
        self::assertCount(1, $invalid);
        self::assertSame('record_too_large', $invalid[0]['error']);
        self::assertGreaterThan(GnssOriginalStream::MAX_WIRE_BYTES, $invalid[0]['wire_bytes']);
        self::assertNull($invalid[0]['wire']);
        self::assertNull($invalid[0]['wire_sha256']);
        self::assertSame('1004', $invalid[0]['source']['capture_uptime_ms']);
        $sourceRecords = array_values(array_filter($events, static fn(array $event): bool => $event['event'] === 'record'));
        self::assertSame(
            ['17', '17', '17', '18'],
            array_column(array_column($sourceRecords, 'source'), 'session'),
        );
        self::assertSame($before, $this->pdo->query('SELECT id, raw_payload, validation_status FROM ' . $positions . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
        self::assertSame($jobsBefore, $this->pdo->query('SELECT * FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
        $otherRows = iterator_to_array($reader->records($otherDevice), false);
        self::assertCount(1, $otherRows);
        self::assertStringContainsString('$OTHER', (string) $otherRows[0]->wire);
        self::assertSame([], iterator_to_array($reader->records($otherDevice + 999), false));
        $allCurrent = iterator_to_array($reader->records($this->deviceId), false);
        self::assertCount(6, $allCurrent); // The later arrival is included only in a new export.
    }

    public function testGnssOriginalCorpusSurvivesCanonicalStorageAndRetriesByteExactly(): void
    {
        $path = getenv('TRACKING_GNSS_CORPUS_FIXTURE');
        if (!is_string($path) || $path === '') {
            $path = dirname(__DIR__, 2) . '/fixtures/gnss-originals.json';
        }
        $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertNotEmpty($fixture['records']);
        $expected = hex2bin($fixture['original_hex']);
        self::assertIsString($expected);
        $received = isset($fixture['received_at']) ? new DateTimeImmutable($fixture['received_at']) : $this->now;
        $service = new IngestService(new PdoPositionRepository($this->pdo, $this->tables), clock: new FrozenClock($received));
        // Eight one-second records per batch. Preserve the ordinary request
        // quota while simulating source-paced arrival and identical retries.
        foreach (array_chunk($fixture['records'], 8) as $batch) {
            $wire = json_encode($batch, JSON_THROW_ON_ERROR);
            self::assertSame(200, $service->ingest($this->token, self::positionBatch($wire), $received)->status);
            self::assertSame(200, $service->ingest($this->token, self::positionBatch($wire), $received)->status);
            $received = $received->modify('+8 seconds');
        }
        self::assertSame(count($fixture['records']), $this->tableCount('positions'));
        // Storage fidelity covers every submitted capture, including those without UTC.
        $stored = $this->pdo->prepare('SELECT raw_payload FROM ' . $this->tables->resolve('positions')
            . ' WHERE device_id = ? ORDER BY id');
        $stored->execute([$this->deviceId]);
        $canonical = new \TrackingPlatform\Shared\Json\CanonicalJson();
        $actual = '';
        foreach ($fixture['records'] as $original) {
            $raw = $stored->fetchColumn();
            self::assertIsString($raw);
            $submitted = $canonical->decode(json_encode($original, JSON_THROW_ON_ERROR));
            self::assertSame($canonical->encode($submitted), $raw);
            $record = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            foreach ($record['telemetry']['gnss']['chunks'] as $chunk) {
                $text = implode(',', $chunk[3]);
                $bytes = mb_convert_encoding($text, 'ISO-8859-1', 'UTF-8');
                self::assertSame($text, mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1'));
                $actual .= $bytes;
            }
        }
        self::assertFalse($stored->fetchColumn());
        self::assertSame($expected, $actual);
    }

    public function testGnssQualitySurvivesStorageHistoryAndTrackReads(): void
    {
        $service = $this->service(new TrackRecomputeConfiguration());
        $points = [
            ['timestamp' => '2026-10-15T12:00:00.000Z', 'latitude' => 47, 'longitude' => 12],
            ['timestamp' => '2026-10-15T12:00:10.000Z', 'latitude' => 47.001, 'longitude' => 12, 'satellites' => null, 'hdop' => null],
            ['timestamp' => '2026-10-15T12:00:20.000Z', 'latitude' => 47.002, 'longitude' => 12, 'satellites' => 14, 'hdop' => 0.812345],
        ];
        $body = json_encode($points, JSON_THROW_ON_ERROR);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch($body), $this->now)->status);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch($body), $this->now)->status);
        self::assertSame(3, $this->tableCount('positions'));
        $reader = new PdoPositionReadRepository($this->pdo, $this->tables);
        $last = $reader->latestValid($this->deviceId);
        self::assertNotNull($last);
        self::assertSame(14, $last->satellites);
        self::assertSame(0.812345, $last->hdop);
        $history = $reader->historyPage($this->deviceId, $this->now, $this->now->modify('+1 minute'));
        self::assertSame([null, null, 14], array_map(static fn($point) => $point->satellites, $history->points));
        self::assertSame([null, null, 0.812345], array_map(static fn($point) => $point->hdop, $history->points));
        $after = $reader->historyAfter($this->deviceId, $this->now, $this->now->modify('+1 minute'));
        self::assertSame(0.812345, $after->points[2]->hdop);
        $before = $reader->historyBefore($this->deviceId, $this->now->modify('+1 minute'), PHP_INT_MAX);
        self::assertSame(14, $before->points[0]->satellites);
        $map = $reader->historyForMap($this->deviceId, $this->now, $this->now->modify('+1 minute'), 2);
        self::assertSame(0.812345, $map->points[count($map->points) - 1]->hdop);
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $this->finishCurrentJob($tracks->processNextBatch(500, $this->now));
        $visible = $tracks->list($this->deviceId);
        self::assertCount(1, $visible);
        $members = $tracks->positions($visible[0]->id);
        self::assertSame([null, null, 14], array_map(static fn($point) => $point->satellites, $members));
        self::assertSame([null, null, 0.812345], array_map(static fn($point) => $point->hdop, $members));
        $points[2]['hdop'] = 1.5;
        self::assertSame(409, $service->ingest($this->token, self::positionBatch(json_encode($points, JSON_THROW_ON_ERROR)), $this->now)->status);
        self::assertSame(0.812345, $reader->latestValid($this->deviceId)?->hdop);
    }

    public function testIdenticalRetryIsNoOpAndUpdatesContactOnly(): void
    {
        $service = $this->service();
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47.8561,"longitude":12.3468}]';

        self::assertSame(200, $service->ingest($this->token, self::positionBatch($body), $this->now)->status);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch($body), $this->now->modify('+1 minute'))->status);
        self::assertSame(1, $this->tableCount('positions'));
        self::assertSame(0, $this->tableCount('position_conflicts'));
        self::assertSame('2026-10-15 12:01:00.000', $this->scalar('devices', 'last_contact_at'));
        self::assertSame('2026-10-15 12:01:00.000', $this->scalar('device_tokens', 'last_used_at'));
    }

    public function testDelayedRequestDoesNotRewindContactTokenOrRefillTime(): void
    {
        $service = $this->service();
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12}]';
        $later = $this->now->modify('+10 seconds');
        self::assertSame(200, $service->ingest($this->token, self::positionBatch($body), $later)->status);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch($body), $this->now)->status);
        $contact = $this->scalar('devices', 'last_contact_at');
        $tokenUsed = $this->scalar('device_tokens', 'last_used_at');
        self::assertSame(200, $service->ingest($this->token, self::positionBatch($body), $later)->status);
        $bucket = $this->pdo->prepare('SELECT token_balance FROM ' . $this->tables->resolve('rate_limit_buckets') . ' WHERE bucket_class = ? AND scope_hash = ?');
        $bucket->execute(['positions_device', hash('sha256', $this->token, true)]);
        self::assertSame(['2026-10-15 12:00:10.000', '2026-10-15 12:00:10.000', 57.0], [$contact, $tokenUsed, (float) $bucket->fetchColumn()]);

        $newerMeasurement = '[{"timestamp":"2026-10-15T12:01:00.000Z","latitude":48,"longitude":12}]';
        self::assertSame(200, $service->ingest($this->token, self::positionBatch($newerMeasurement), $this->now)->status);
        self::assertSame('2026-10-15 12:00:10.000', $this->scalar('devices', 'last_contact_at'));
        $latest = (new PdoPositionReadRepository($this->pdo, $this->tables))->latestValid($this->deviceId);
        self::assertNotNull($latest);
        self::assertSame((string) $latest->id, (string) $this->scalar('devices', 'last_valid_position_id'));
    }

    public function testRepeatedRequestAtTheSameInstantDoesNotRefillTheSameFractionTwice(): void
    {
        $date = $this->now->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('rate_limit_buckets') . ' (bucket_class, scope_hash, token_balance, capacity, refill_per_second, last_refilled_at, updated_at) VALUES (?, ?, 0.9998, 60, 0.166667, ?, ?)')->execute(['positions_device', hash('sha256', $this->token, true), $date, $date]);
        $service = $this->service();
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12}]';
        $receivedAt = $this->now->modify('+900 microseconds');
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                $service->ingest($this->token, self::positionBatch($body), $receivedAt);
                self::fail('The same fractional millisecond was refilled twice.');
            } catch (IngestException $error) {
                self::assertSame(429, $error->status);
            }
        }
        self::assertSame(200, $service->ingest($this->token, self::positionBatch($body), $this->now->modify('+2 milliseconds'))->status);
    }

    public function testDeniedRequestsDoNotRoundPartialBudgetIntoAnEarlyToken(): void
    {
        $date = $this->now->format('Y-m-d H:i:s.v');
        $scope = hash('sha256', $this->token, true);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('rate_limit_buckets') . ' (bucket_class, scope_hash, token_balance, capacity, refill_per_second, last_refilled_at, updated_at) VALUES (?, ?, 0.999666, 60, 0.166667, ?, ?)')->execute(['positions_device', $scope, $date, $date]);
        $service = $this->service();
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12}]';
        foreach ([1, 2, 2] as $milliseconds) {
            try {
                $service->ingest($this->token, self::positionBatch($body), $this->now->modify('+' . $milliseconds . ' milliseconds'));
                self::fail('Repeated denials created an early token.');
            } catch (IngestException $exception) {
                self::assertSame(429, $exception->status);
                self::assertSame('1', $exception->headers['Retry-After']);
            }
        }
        $stored = $this->pdo->prepare('SELECT token_balance, last_refilled_at, updated_at FROM ' . $this->tables->resolve('rate_limit_buckets') . ' WHERE bucket_class = ? AND scope_hash = ?');
        $stored->execute(['positions_device', $scope]);
        self::assertSame(['token_balance' => '0.999666', 'last_refilled_at' => $date, 'updated_at' => $date], $stored->fetch(PDO::FETCH_ASSOC));
        self::assertSame(0, $this->tableCount('positions'));
        self::assertSame(200, $service->ingest($this->token, self::positionBatch($body), $this->now->modify('+3 milliseconds'))->status);
    }

    public function testUnexpectedIdentityFieldsArePreservedInRawDataWithoutViolatingSqlConstraints(): void
    {
        $service = $this->service();
        $known = '[{"timestamp":"2026-10-15T12:00:00.000Z","recording_id":"0123456789abcdef0123456789abcdef","sequence":7,"latitude":47,"longitude":12}]';
        self::assertSame(200, $service->ingest($this->token, self::positionBatch($known), $this->now)->status);
        $query = $this->pdo->query('SELECT identity_kind, recording_id, sequence, measured_at, raw_payload, validation_status FROM ' . $this->tables->resolve('positions'));
        self::assertNotFalse($query);
        $first = $query->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($first);
        self::assertSame('measured_at', $first['identity_kind']);
        self::assertNull($first['recording_id']);
        self::assertNull($first['sequence']);
        self::assertSame('invalid_position', $first['validation_status']);
        self::assertIsString($first['raw_payload']);
        self::assertStringContainsString('"recording_id":"0123456789abcdef0123456789abcdef"', $first['raw_payload']);
        self::assertSame(409, $service->ingest($this->token, self::positionBatch(str_replace('"sequence":7', '"sequence":8', $known)), $this->now)->status);

        foreach ([
            '[{"timestamp":"not-a-time","recording_id":"0123456789abcdef0123456789abcdef","sequence":7,"latitude":47,"longitude":12}]',
            '[{"timestamp":null,"recording_id":"0123456789abcdef0123456789abcdef","sequence":0,"latitude":47,"longitude":12}]',
            '[{"timestamp":null,"sequence":7,"latitude":47,"longitude":12}]',
        ] as $broken) {
            self::assertSame(200, $service->ingest($this->token, self::positionBatch($broken), $this->now)->status);
            $query = $this->pdo->query('SELECT identity_kind, recording_id, sequence, measured_at FROM ' . $this->tables->resolve('positions') . ' ORDER BY id DESC LIMIT 1');
            self::assertNotFalse($query);
            $fallback = $query->fetch(PDO::FETCH_ASSOC);
            self::assertSame(['identity_kind' => 'fallback', 'recording_id' => null, 'sequence' => null, 'measured_at' => null], $fallback);
        }
    }

    public function testOlderBacklogPositionCannotMoveDevicePointerBackwards(): void
    {
        $service = $this->service();
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:01:00.000Z","latitude":47.001,"longitude":12}]'), $this->now)->status);
        $newerPointer = (int) $this->scalar('devices', 'last_valid_position_id');
        self::assertGreaterThan(0, $newerPointer);

        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T11:59:00.000Z","latitude":46.999,"longitude":12}]'), $this->now->modify('+1 minute'))->status);
        self::assertSame((string) $newerPointer, (string) $this->scalar('devices', 'last_valid_position_id'));
        $latest = (new PdoPositionReadRepository($this->pdo, $this->tables))->latestValid($this->deviceId);
        self::assertNotNull($latest);
        self::assertSame('2026-10-15 12:01:00.000', $latest->measuredAt->format('Y-m-d H:i:s.v'));
        $shareToken = (new TokenService())->generate('shr_');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_share_links') . ' (public_id, device_id, name, token_prefix, token_hash, created_at, last_used_at, revoked_at) VALUES (?, ?, ?, ?, ?, ?, NULL, NULL)')->execute([
            (new PublicIdGenerator())->generate('shr_'),
            $this->deviceId,
            'Backlog regression',
            (new TokenService())->prefix($shareToken),
            hash('sha256', $shareToken, true),
            $this->now->format('Y-m-d H:i:s.v'),
        ]);
        $public = (new PdoSharingRepository($this->pdo, $this->tables))->findPublicPosition(hash('sha256', $shareToken, true), $this->now);
        self::assertNotNull($public);
        self::assertSame(47.001, $public->latitude);
    }

    public function testTimestampUptimeIdentityAndOriginalTokenProvenanceSurviveRealTokenRotation(): void
    {
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","capture_profile":"gnss-raw-v1","capture_uptime_ms":"7000","latitude":47.001,"longitude":12}]';
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch($body), $this->now)->status);
        $passwords = new PasswordService(str_repeat('p', 32), false);
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('users') . ' SET password_hash = ? WHERE id = ?')->execute([$passwords->hash('owner password 12'), $this->ownerId]);
        $deviceRepository = new PdoDeviceRepository($this->pdo, $this->tables);
        $deviceService = new DeviceService($deviceRepository, new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), new PdoAccountStore($this->pdo, $this->tables), new DeviceDeletionService($deviceRepository), new LimitsConfig(10, 100), new FrozenClock($this->now), new TokenService());
        $rotatedToken = (new TokenService())->generate('dvt_');
        $deviceService->importToken($this->ownerId, $this->deviceId, $rotatedToken);

        self::assertSame(200, $this->service()->ingest($rotatedToken, self::positionBatch($body), $this->now->modify('+1 minute'))->status);
        self::assertSame(1, $this->tableCount('positions'));
        $query = $this->pdo->query('SELECT device_token_id, identity_kind, recording_id, sequence, capture_uptime_ms, measured_at FROM ' . $this->tables->resolve('positions') . ' WHERE device_id = ' . $this->deviceId . ' LIMIT 1');
        self::assertNotFalse($query);
        $position = $query->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($position);
        self::assertContains($position['device_token_id'], [$this->tokenId, (string) $this->tokenId]);
        self::assertSame('timestamp_uptime', $position['identity_kind']);
        self::assertNull($position['recording_id']);
        self::assertNull($position['sequence']);
        self::assertSame('7000', (string) $position['capture_uptime_ms']);
        self::assertSame('2026-10-15 12:00:00.000', $position['measured_at']);
        self::assertSame(1, $this->scalarCount('positions', 'usable_position', 1));
    }

    public function testMalformedJsonReturns400AndInvalidTokenReturns401WithRetryHint(): void
    {
        try {
            $this->service()->ingest($this->token, self::positionBatch('{'), $this->now);
            self::fail('Malformed JSON was accepted.');
        } catch (IngestException $exception) {
            self::assertSame(400, $exception->status);
        }

        try {
            $this->service()->ingest('dvt_' . str_repeat('a', 43), self::positionBatch('[]'), $this->now);
            self::fail('An unknown token was accepted.');
        } catch (IngestException $exception) {
            self::assertSame(401, $exception->status);
            self::assertSame('60', $exception->headers['Retry-After']);
        }
    }

    public function testNonObjectBatchElementReturns422(): void
    {
        try {
            $this->service()->ingest($this->token, self::positionBatch('[1]'), $this->now);
            self::fail('A non-object batch element was accepted.');
        } catch (IngestException $exception) {
            self::assertSame(422, $exception->status);
        }
    }

    public function testDifferentPayloadForSameIdentityAuditsConflictAndDoesNotInsert(): void
    {
        $service = $this->service();
        $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47.8561,"longitude":12.3468}]'), $this->now);
        $result = $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":48.8561,"longitude":12.3468}]'), $this->now->modify('+1 minute'));

        self::assertSame(409, $result->status);
        self::assertSame([0], $result->conflictBatchIndices);
        self::assertSame($result->payload(), [
            'success' => false,
            'error' => 'position_identity_conflict',
            'conflict_batch_indices' => [0],
        ]);
        self::assertSame(1, $this->tableCount('positions'));
        self::assertSame(1, $this->tableCount('position_conflicts'));
        $query = $this->pdo->query('SELECT baseline_payload_hash, conflicting_payload_hash, first_ingest_request_hash, last_ingest_request_hash, occurrence_count FROM ' . $this->tables->resolve('position_conflicts') . ' WHERE device_id = ' . $this->deviceId);
        self::assertNotFalse($query);
        $audit = $query->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($audit);
        self::assertIsString($audit['baseline_payload_hash']);
        self::assertIsString($audit['conflicting_payload_hash']);
        self::assertSame(32, strlen($audit['baseline_payload_hash']));
        self::assertSame(32, strlen($audit['conflicting_payload_hash']));
        self::assertNotSame($audit['baseline_payload_hash'], $audit['conflicting_payload_hash']);
        self::assertContains($audit['occurrence_count'], [1, '1']);
        self::assertIsString($audit['first_ingest_request_hash']);
        self::assertSame(32, strlen($audit['first_ingest_request_hash']));
        self::assertIsString($audit['last_ingest_request_hash']);
        self::assertSame(32, strlen($audit['last_ingest_request_hash']));
    }

    public function testConflictAuditFailureRollsBackAuditContactAndRateTransaction(): void
    {
        $service = $this->service();
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47.8561,"longitude":12.3468}]'), $this->now)->status);
        $trigger = $this->tables->prefix() . 'conflict_fail';
        $conflicts = $this->tables->resolve('position_conflicts');
        $this->pdo->exec("CREATE TRIGGER `{$trigger}` BEFORE INSERT ON `{$conflicts}` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test conflict audit failure'");

        $this->expectException(\PDOException::class);
        try {
            $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":48.8561,"longitude":12.3468}]'), $this->now->modify('+1 minute'));
        } finally {
            self::assertSame(1, $this->tableCount('positions'));
            self::assertSame(0, $this->tableCount('position_conflicts'));
            self::assertSame('2026-10-15 12:00:00.000', $this->scalar('devices', 'last_contact_at'));
        }
    }

    public function testDelayedConflictRetryDoesNotFailTheAuditTransaction(): void
    {
        $service = $this->service();
        $original = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12}]';
        $conflict = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":48,"longitude":12}]';
        self::assertSame(200, $service->ingest($this->token, self::positionBatch($original), $this->now)->status);
        self::assertSame(409, $service->ingest($this->token, self::positionBatch($conflict), $this->now->modify('+10 seconds'))->status);
        self::assertSame(409, $service->ingest($this->token, self::positionBatch(' ' . $conflict), $this->now->modify('+5 seconds'))->status);
        self::assertSame(2, (int) $this->scalar('position_conflicts', 'occurrence_count'));
        $query = $this->pdo->query('SELECT * FROM ' . $this->tables->resolve('position_conflicts'));
        self::assertNotFalse($query);
        $first = $query->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($first);
        self::assertSame('2026-10-15 12:00:10.000', $first['first_received_at']);
        self::assertSame($first['first_received_at'], $first['last_received_at']);
        self::assertSame(hash('sha256', self::positionBatch($conflict), true), $first['last_ingest_request_hash']);

        $newerBatch = '[' . substr($original, 1, -1) . ',' . substr($conflict, 1, -1) . ']';
        self::assertSame(409, $service->ingest($this->token, self::positionBatch($newerBatch), $this->now->modify('+20 seconds'))->status);
        self::assertSame(409, $service->ingest($this->token, self::positionBatch('  ' . $conflict), $this->now->modify('+15 seconds'))->status);
        $query = $this->pdo->query('SELECT * FROM ' . $this->tables->resolve('position_conflicts'));
        self::assertNotFalse($query);
        $last = $query->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($last);
        self::assertSame('2026-10-15 12:00:20.000', $last['last_received_at']);
        self::assertSame(hash('sha256', self::positionBatch($newerBatch), true), $last['last_ingest_request_hash']);
        self::assertContains($last['last_batch_index'], [1, '1']);
        self::assertContains($last['occurrence_count'], [4, '4']);
        foreach (['first_received_at', 'first_device_token_id', 'first_ingest_request_hash', 'first_batch_index'] as $key) {
            self::assertSame($first[$key], $last[$key]);
        }

        self::assertSame(409, $service->ingest($this->token, self::positionBatch('   ' . $conflict), $this->now->modify('+20 seconds'))->status);
        self::assertSame(hash('sha256', self::positionBatch('   ' . $conflict), true), $this->scalar('position_conflicts', 'last_ingest_request_hash'));
        self::assertSame(0, (int) $this->scalar('position_conflicts', 'last_batch_index'));
        self::assertSame(5, (int) $this->scalar('position_conflicts', 'occurrence_count'));
    }

    public function testParallelDifferentPayloadsProduceOnePositionAndOneConflictAudit(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for the parallel identity test.');
        }
        $database = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($database) || !is_string($database['dsn'] ?? null) || !is_string($database['user'] ?? null) || !is_string($database['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $barrier = sys_get_temp_dir() . '/tracking-position-barrier-' . bin2hex(random_bytes(8));
        $outputs = [
            sys_get_temp_dir() . '/tracking-position-child-a-' . bin2hex(random_bytes(8)),
            sys_get_temp_dir() . '/tracking-position-child-b-' . bin2hex(random_bytes(8)),
        ];
        $bodies = [
            '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47.001,"longitude":12}]',
            '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":48.001,"longitude":12}]',
        ];
        $children = [];
        foreach ($outputs as $index => $output) {
            $child = pcntl_fork();
            if ($child === -1) {
                self::fail('Could not fork the parallel identity worker.');
            }
            if ($child === 0) {
                try {
                    $childPdo = (new PdoConnectionFactory())->connect($database['dsn'], $database['user'], $database['password']);
                    while (!is_file($barrier)) {
                        usleep(1000);
                    }
                    $childService = new IngestService(new PdoPositionRepository($childPdo, $this->tables), clock: new FrozenClock($this->now));
                    $result = $childService->ingest($this->token, self::positionBatch($bodies[$index]), $this->now);
                    file_put_contents($output, json_encode(['status' => $result->status], JSON_THROW_ON_ERROR), LOCK_EX);
                    exit(0);
                } catch (\Throwable $exception) {
                    file_put_contents($output, json_encode(['error' => get_class($exception), 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR), LOCK_EX);
                    exit(1);
                }
            }
            $children[] = $child;
        }
        touch($barrier);
        foreach ($children as $child) {
            pcntl_waitpid($child, $status);
        }
        $statuses = [];
        foreach ($outputs as $output) {
            $decoded = json_decode((string) file_get_contents($output), true, 8, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertArrayHasKey('status', $decoded);
            $statuses[] = $decoded['status'];
            unlink($output);
        }
        unlink($barrier);
        $this->pdo = (new PdoConnectionFactory())->connect($database['dsn'], $database['user'], $database['password']);
        sort($statuses);
        self::assertSame([200, 409], $statuses);
        self::assertSame(1, $this->tableCount('positions'));
        self::assertSame(1, $this->tableCount('position_conflicts'));
    }

    public function testBatchInternalConflictStoresNoNormalPositionAndReportsAllIndices(): void
    {
        $result = $this->service()->ingest(
            $this->token,
            self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47.8561,"longitude":12.3468},{"timestamp":"2026-10-15T12:00:00.000Z","latitude":48.8561,"longitude":12.3468}]'),
            $this->now,
        );

        self::assertSame(409, $result->status);
        self::assertSame([0, 1], $result->conflictBatchIndices);
        self::assertSame(0, $this->tableCount('positions'));
        self::assertSame(1, $this->tableCount('position_conflicts'));
        self::assertNull($this->scalar('position_conflicts', 'position_id'));
    }

    public function testInvalidFieldIsStoredAndMarkedWithout422(): void
    {
        $result = $this->service()->ingest(
            $this->token,
            self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":"47.8561","longitude":12.3468}]'),
            $this->now,
        );

        self::assertSame(200, $result->status);
        self::assertSame(1, $this->tableCount('positions'));
        self::assertSame('invalid_position', $this->scalar('positions', 'validation_status'));
        self::assertNull($this->scalar('positions', 'latitude'));
        $rawPayload = $this->scalar('positions', 'raw_payload');
        self::assertIsString($rawPayload);
        self::assertStringContainsString('47.8561', $rawPayload);
    }

    public function testMixedValidContactInvalidAndTimelessBatchKeepsReadModelRules(): void
    {
        $body = '[
            {"timestamp":"2026-10-15T12:00:00.000Z","latitude":47.001,"longitude":12},
            {"timestamp":"2026-10-15T12:01:00.000Z","latitude":null,"longitude":null,"telemetry":{"tracker_voltage":3.42}},
            {"timestamp":"2026-10-15T12:02:00.000Z","latitude":"47.003","longitude":12},
            {"timestamp":null,"recording_id":"0123456789abcdef0123456789abcdef","sequence":1,"latitude":47.004,"longitude":12}
        ]';
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch($body), $this->now)->status);
        self::assertSame(4, $this->tableCount('positions'));
        $query = $this->pdo->query('SELECT validation_status FROM ' . $this->tables->resolve('positions') . ' WHERE device_id = ' . $this->deviceId . ' ORDER BY id');
        self::assertNotFalse($query);
        $statuses = $query->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(['valid_position', 'contact_without_fix', 'invalid_position', 'invalid_position'], $statuses);
        $lastValidId = $this->scalar('devices', 'last_valid_position_id');
        self::assertNotNull($lastValidId);
        $latest = $this->pdo->prepare('SELECT measured_at FROM ' . $this->tables->resolve('positions') . ' WHERE id = ?');
        $latest->execute([$lastValidId]);
        self::assertSame('2026-10-15 12:00:00.000', $latest->fetchColumn());
        self::assertSame('2026-10-15 12:00:00.000', $this->scalar('devices', 'last_contact_at'));
        $query = $this->pdo->query("SELECT JSON_EXTRACT(raw_payload, '$.telemetry') FROM " . $this->tables->resolve('positions') . ' WHERE device_id = ' . $this->deviceId . ' ORDER BY id LIMIT 1 OFFSET 1');
        self::assertNotFalse($query);
        $telemetry = $query->fetchColumn();
        self::assertIsString($telemetry);
        self::assertStringContainsString('tracker_voltage', $telemetry);
    }

    public function testSuspendedOwnerIsForbiddenAndRateLimitCanRejectWithoutWritingPositions(): void
    {
        $users = $this->tables->resolve('users');
        $this->pdo->exec('UPDATE ' . $users . ' SET status = \'suspended\', suspended_at = \'2026-10-15 12:00:00.000\' WHERE id = (SELECT owner_user_id FROM ' . $this->tables->resolve('devices') . ' WHERE id = ' . $this->deviceId . ')');
        $this->expectException(IngestException::class);
        try {
            $this->service()->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12}]'), $this->now);
        } catch (IngestException $exception) {
            self::assertSame(403, $exception->status);
            throw $exception;
        }
    }

    public function testRateLimitReturnsRetryable429BeforePositionStorage(): void
    {
        $rateLimits = $this->tables->resolve('rate_limit_buckets');
        $this->pdo->prepare(
            'INSERT INTO ' . $rateLimits . ' (bucket_class, scope_hash, token_balance, capacity, refill_per_second, last_refilled_at, updated_at) VALUES (?, ?, 0, 60, 0.166667, ?, ?)',
        )->execute([
            'positions_device',
            hash('sha256', $this->token, true),
            $this->now->format('Y-m-d H:i:s.v'),
            $this->now->format('Y-m-d H:i:s.v'),
        ]);

        try {
            $this->service()->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12}]'), $this->now);
            self::fail('The rate-limited request was accepted.');
        } catch (IngestException $exception) {
            self::assertSame(429, $exception->status);
            self::assertSame('6', $exception->headers['Retry-After']);
        }
        self::assertSame(0, $this->tableCount('positions'));
    }

    public function testOnlyNewUsablePositionsEnqueueWithoutProcessingAnyJob(): void
    {
        $queue = new PdoTrackRepository($this->pdo, $this->tables);
        $enqueueCalls = 0;
        $enqueue = function (int $deviceId, array $items, DateTimeImmutable $receivedAt) use ($queue, &$enqueueCalls): void {
            $enqueueCalls++;
            $typed = [];
            foreach ($items as $item) {
                if (!$item instanceof PositionValidationResult) {
                    throw new \LogicException('Unexpected test item.');
                }
                $typed[] = $item;
            }
            $queue->enqueueForIngest($deviceId, $typed, $receivedAt);
        };
        $repository = new PdoPositionRepository(
            $this->pdo,
            $this->tables,
            recomputeEnqueueHook: $enqueue,
        );
        $service = new IngestService(
            $repository,
            clock: new FrozenClock($this->now),
        );
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47.8561,"longitude":12.3468}]';

        self::assertSame(200, $service->ingest($this->token, self::positionBatch($body), $this->now)->status);
        self::assertSame(1, $enqueueCalls);
        self::assertSame(1, $this->tableCount('positions'));
        self::assertSame(1, $this->jobCount());
        $readJobs = function (): array {
            $statement = $this->pdo->query('SELECT * FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' ORDER BY id');
            self::assertNotFalse($statement);
            return $statement->fetchAll(PDO::FETCH_ASSOC);
        };
        $jobs = $readJobs();
        self::assertIsArray($jobs[0]);
        self::assertSame('pending', $jobs[0]['state']);
        self::assertContains($jobs[0]['attempt_count'], [0, '0']);
        self::assertNull($jobs[0]['cursor_position_id']);
        self::assertSame('ingest', $jobs[0]['work_kind']);
        self::assertSame('2026-10-15 12:00:00.000', $jobs[0]['input_from_at']);
        self::assertSame('2026-10-15 12:00:00.000', $jobs[0]['input_to_at']);

        self::assertSame(200, $service->ingest($this->token, self::positionBatch($body), $this->now->modify('+1 minute'))->status);
        self::assertSame(1, $enqueueCalls);
        self::assertSame($jobs, $readJobs());

        $conflict = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":48.8561,"longitude":12.3468}]';
        self::assertSame(409, $service->ingest($this->token, self::positionBatch($conflict), $this->now->modify('+2 minutes'))->status);
        self::assertSame(1, $enqueueCalls);
        self::assertSame($jobs, $readJobs());
        self::assertSame(1, $this->jobCount());

        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:01:00.000Z","latitude":47,"longitude":12}]'), $this->now->modify('+3 minutes'))->status);
        self::assertSame(2, $this->tableCount('positions'));
        self::assertSame(1, $this->jobCount());
        $merged = $readJobs()[0];
        self::assertIsArray($merged);
        self::assertSame($jobs[0]['id'], $merged['id']);
        self::assertSame($jobs[0]['created_at'], $merged['created_at']);
        self::assertSame($jobs[0]['updated_at'], $merged['updated_at']);
        self::assertSame('2026-10-15 12:00:00.000', $merged['input_from_at']);
        self::assertSame('2026-10-15 12:01:00.000', $merged['input_to_at']);
        self::assertContains($merged['attempt_count'], [0, '0']);
        self::assertSame(0, $this->tableCount('tracks'));
    }

    public function testWaitingRangeMergeBridgesOverlapsButPreservesOtherConfigurationsAndStartedJobs(): void
    {
        $queue = new PdoTrackRepository($this->pdo, $this->tables);
        $configuration = new TrackRecomputeConfiguration();
        $queue->enqueueRange($this->deviceId, $this->now, $this->now->modify('+10 seconds'), $configuration, $this->now);
        $jobs = $this->tables->resolve('tracking_recompute_jobs');
        // Existing waiting jobs from the previous catalog have no fingerprint.
        $this->pdo->exec('UPDATE ' . $jobs . ' SET configuration_sha256 = NULL');
        $queue->enqueueRange($this->deviceId, $this->now->modify('+20 seconds'), $this->now->modify('+30 seconds'), $configuration, $this->now);
        self::assertSame(2, $this->jobCount());
        $queue->enqueueRange($this->deviceId, $this->now->modify('+9 seconds'), $this->now->modify('+21 seconds'), $configuration, $this->now);
        self::assertSame(1, $this->jobCount());
        $query = $this->pdo->query('SELECT from_at, to_at, HEX(configuration_sha256) AS fingerprint, attempt_count FROM ' . $jobs);
        self::assertNotFalse($query);
        $merged = $query->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($merged);
        self::assertSame('2026-10-15 12:00:00.000', $merged['from_at']);
        self::assertSame('2026-10-15 12:00:30.000', $merged['to_at']);
        self::assertIsString($merged['fingerprint']);
        self::assertMatchesRegularExpression('/^[A-F0-9]{64}$/D', $merged['fingerprint']);
        self::assertContains($merged['attempt_count'], [0, '0']);
        $queue->enqueueRange($this->deviceId, $this->now, $this->now->modify('+30 seconds'), new TrackRecomputeConfiguration(stoppedSeconds: 20), $this->now);
        self::assertSame(2, $this->jobCount());
        $this->pdo->exec('UPDATE ' . $jobs . ' SET attempt_count = 1');
        $query = $this->pdo->query('SELECT * FROM ' . $jobs . ' ORDER BY id');
        self::assertNotFalse($query);
        $started = $query->fetchAll(PDO::FETCH_ASSOC);
        $queue->enqueueRange($this->deviceId, $this->now, $this->now->modify('+1 minute'), $configuration, $this->now);
        self::assertSame(3, $this->jobCount());
        $query = $this->pdo->query('SELECT * FROM ' . $jobs . ' WHERE attempt_count = 1 ORDER BY id');
        self::assertNotFalse($query);
        self::assertSame($started, $query->fetchAll(PDO::FETCH_ASSOC));
    }

    public function testRepairAndIngestWorkMergeWithoutDroppingTheRepairScope(): void
    {
        $queue = new PdoTrackRepository($this->pdo, $this->tables);
        $queue->enqueueRange($this->deviceId, $this->now, $this->now->modify('+30 seconds'), new TrackRecomputeConfiguration(), $this->now);
        $service = new IngestService(new PdoPositionRepository($this->pdo, $this->tables, recomputeEnqueueHook: $queue->enqueueForIngest(...)));
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:10.000Z","latitude":47,"longitude":12}]'), $this->now)->status);
        self::assertSame(1, $this->jobCount());
        $query = $this->pdo->query('SELECT * FROM ' . $this->tables->resolve('tracking_recompute_jobs'));
        self::assertNotFalse($query);
        $job = $query->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($job);
        self::assertSame('repair', $job['work_kind']);
        self::assertSame('2026-10-15 11:00:10.000', $job['from_at']);
        self::assertSame('2026-10-15 13:00:10.000', $job['to_at']);
        self::assertNull($job['input_from_at']);
        self::assertNull($job['input_to_at']);
        self::assertContains($job['attempt_count'], [0, '0']);
        self::assertSame(1, $this->tableCount('positions'));
        self::assertSame(0, $this->tableCount('tracks'));
    }

    public function testLargeLegacyQueueCoalescesInBoundedWorkerBatchesBeforeCalculation(): void
    {
        $queue = new PdoTrackRepository($this->pdo, $this->tables);
        $configuration = new TrackRecomputeConfiguration();
        $queue->enqueueRange($this->deviceId, $this->now, $this->now->modify('+1 minute'), $configuration, $this->now);
        $jobs = $this->tables->resolve('tracking_recompute_jobs');
        $columns = 'device_id, from_at, to_at, state, algorithm_version, configuration_json, state_json, attempt_count, created_at, updated_at';
        for ($round = 0; $round < 10; ++$round) {
            $this->pdo->exec('INSERT INTO ' . $jobs . ' (' . $columns . ') SELECT ' . $columns . ' FROM ' . $jobs);
        }
        self::assertSame(1024, $this->jobCount());
        $queue->enqueueRange($this->deviceId, $this->now, $this->now->modify('+1 minute'), $configuration, $this->now);
        self::assertSame(526, $this->jobCount(), 'An upload may merge at most 500 waiting rows.');
        $first = $queue->processNextBatch(500, $this->now);
        self::assertSame('pending', $first->state);
        self::assertSame(0, $first->processedPoints);
        self::assertSame(27, $this->jobCount());
        $second = $queue->processNextBatch(500, $this->now);
        self::assertSame('pending', $second->state);
        self::assertSame(0, $second->processedPoints);
        self::assertSame(1, $this->jobCount());
        $this->finishCurrentJob($queue->processNextBatch(500, $this->now));
        self::assertSame('idle', $queue->processNextBatch(500, $this->now)->state);
        self::assertSame(0, $this->tableCount('tracks'));
        self::assertSame(0, $this->tableCount('positions'));
    }

    public function testForwardCheckpointKeepsCandidateAndGrowsTheSameVisibleTrackAcrossUploads(): void
    {
        $service = $this->service(new TrackRecomputeConfiguration(minimumMovementMeters: 1.0));
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12},{"timestamp":"2026-10-15T12:00:10.000Z","latitude":47.001,"longitude":12}]'), $this->now)->status);
        $first = $tracks->processNextBatch(500, $this->now);
        $finished = $this->finishCurrentJob($first);
        self::assertSame(2, $finished['processed']);
        self::assertSame([], $tracks->list($this->deviceId));
        $progress = $this->progress();
        self::assertIsString($progress['state_json']);
        $state = json_decode($progress['state_json'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertSame('possibly_moving', $state['motion_state']);
        $candidate = $progress['open_track_id'];
        self::assertNotNull($candidate);

        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:20.000Z","latitude":47.002,"longitude":12}]'), $this->now)->status);
        $next = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(500, $this->now);
        $finished = $this->finishCurrentJob($next);
        self::assertSame(1, $finished['processed']);
        $visible = $tracks->list($this->deviceId);
        self::assertCount(1, $visible);
        self::assertSame($candidate, $visible[0]->id);
        self::assertSame('provisional', $visible[0]->status);
        self::assertCount(3, $tracks->positions($visible[0]->id));
        $publicId = $visible[0]->publicId;
        $revision = $visible[0]->revision;

        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:30.000Z","latitude":47.003,"longitude":12}]'), $this->now)->status);
        $next = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(500, $this->now);
        $finished = $this->finishCurrentJob($next);
        self::assertSame(1, $finished['processed']);
        $visible = $tracks->list($this->deviceId);
        self::assertCount(1, $visible);
        self::assertSame($publicId, $visible[0]->publicId);
        self::assertGreaterThan($revision, $visible[0]->revision);
        self::assertSame('2026-10-15 12:00:30.000', $visible[0]->endAt?->format('Y-m-d H:i:s.v'));
        self::assertCount(4, $tracks->positions($visible[0]->id));
        $progress = $this->progress();
        self::assertIsString($progress['state_json']);
        $state = json_decode($progress['state_json'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertSame('moving', $state['motion_state']);
        self::assertSame($visible[0]->id, $progress['open_track_id']);
        self::assertSame($visible[0]->revision, $progress['open_track_revision']);
        self::assertSame('idle', $tracks->processNextBatch(500, $this->now)->state);
    }

    public function testAutomaticForwardPublicationUsesDurableBoundedPhases(): void
    {
        $service = $this->service(new TrackRecomputeConfiguration(minimumMovementMeters: 1.0));
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12},{"timestamp":"2026-10-15T12:00:10.000Z","latitude":47.001,"longitude":12},{"timestamp":"2026-10-15T12:00:20.000Z","latitude":47.002,"longitude":12}]'), $this->now)->status);
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $first = $tracks->processNextBatch(500, $this->now);
        self::assertSame('pending', $first->state);
        self::assertSame(3, $first->processedPoints);
        self::assertSame([], $tracks->list($this->deviceId));
        $job = $this->pdo->prepare('SELECT state, publication_ready, publication_state_json FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE id = ?');
        $sawGate = false;
        for ($step = 0; $step < 20; ++$step) {
            $result = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(500, $this->now);
            self::assertSame($first->jobId, $result->jobId);
            self::assertNotSame('failed', $result->state);
            $job->execute([$first->jobId]);
            $row = $job->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray($row);
            if (in_array($row['publication_ready'], [1, '1'], true)) {
                $sawGate = true;
                self::assertCount(1, $tracks->list($this->deviceId));
            }
            if ($result->state === 'published') {
                break;
            }
        }
        self::assertTrue($sawGate);
        self::assertSame('published', $result->state);
        $job->execute([$first->jobId]);
        self::assertSame(['state' => 'published', 'publication_ready' => 0, 'publication_state_json' => null], $job->fetch(PDO::FETCH_ASSOC));
        $visible = $tracks->list($this->deviceId);
        self::assertCount(1, $visible);
        self::assertCount(3, $tracks->positions($visible[0]->id));
        self::assertSame(3, $this->tableCount('positions'));
    }

    public function testAutomaticPublicationGateAllowsImmediateSplitBeforePhysicalFinalization(): void
    {
        $service = $this->service(new TrackRecomputeConfiguration(minimumMovementMeters: 1.0));
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12},{"timestamp":"2026-10-15T12:00:10.000Z","latitude":47.001,"longitude":12},{"timestamp":"2026-10-15T12:00:20.000Z","latitude":47.002,"longitude":12}]'), $this->now)->status);
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $result = $tracks->processNextBatch(500, $this->now);
        $automaticJobId = $result->jobId;
        self::assertNotNull($automaticJobId);
        $job = $this->pdo->prepare('SELECT publication_ready FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE id = ?');
        $created = [];
        for ($step = 0; $step < 20; ++$step) {
            $result = $tracks->processNextBatch(500, $this->now);
            self::assertSame($automaticJobId, $result->jobId);
            $job->execute([$automaticJobId]);
            if (!in_array($job->fetchColumn(), [1, '1'], true)) {
                continue;
            }
            $visible = $tracks->list($this->deviceId);
            self::assertCount(1, $visible);
            $points = $tracks->positions($visible[0]->id);
            self::assertCount(3, $points);
            $adjustment = $tracks->applyAdjustment($visible[0]->id, $this->deviceId, $this->ownerId, 'split', ['position_id' => $points[1]->id], $this->now, $visible[0]->revision);
            $created = $adjustment->createdTrackIds;
            break;
        }
        self::assertCount(2, $created);
        self::assertSame($created, array_reverse(array_map(static fn(TrackRecord $track): string => $track->publicId, $tracks->list($this->deviceId))));
        self::assertSame('published', $this->finishCurrentJob($result)['result']->state);
        self::assertSame($created, array_reverse(array_map(static fn(TrackRecord $track): string => $track->publicId, $tracks->list($this->deviceId))));
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . " WHERE work_kind = 'adjustment'")->fetchColumn());
    }

    public function testAutomaticPublicationGateKeepsOpenCandidateUnavailableToManualAdjustment(): void
    {
        $service = $this->service(new TrackRecomputeConfiguration(minimumMovementMeters: 1.0));
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12},{"timestamp":"2026-10-15T12:00:10.000Z","latitude":47.001,"longitude":12}]'), $this->now)->status);
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $result = $tracks->processNextBatch(500, $this->now);
        $jobId = $result->jobId;
        self::assertNotNull($jobId);
        $job = $this->pdo->prepare('SELECT publication_ready, publication_state_json FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE id = ?');
        $hiddenTrackId = null;
        for ($step = 0; $step < 20; ++$step) {
            $result = $tracks->processNextBatch(500, $this->now);
            self::assertSame($jobId, $result->jobId);
            $job->execute([$jobId]);
            $row = $job->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray($row);
            if (!in_array($row['publication_ready'], [1, '1'], true)) {
                continue;
            }
            self::assertSame([], $tracks->list($this->deviceId));
            self::assertIsString($row['publication_state_json']);
            $state = json_decode($row['publication_state_json'], true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($state);
            self::assertIsInt($state['hidden_track_id']);
            $hiddenTrackId = $state['hidden_track_id'];
            break;
        }
        self::assertIsInt($hiddenTrackId);
        self::assertGreaterThan(0, $hiddenTrackId);
        $revision = $this->pdo->prepare('SELECT revision FROM ' . $this->tables->resolve('tracks') . ' WHERE id = ?');
        $revision->execute([$hiddenTrackId]);
        $expectedRevision = $revision->fetchColumn();
        self::assertIsInt($expectedRevision);
        try {
            $tracks->applyAdjustment($hiddenTrackId, $this->deviceId, $this->ownerId, 'invalidate', [], $this->now, $expectedRevision);
            self::fail('The hidden open candidate must not become a manual source at the gate.');
        } catch (TrackException $error) {
            self::assertSame('track_not_found', $error->reason);
        }
        self::assertSame('published', $this->finishCurrentJob($result)['result']->state);
        self::assertSame([], $tracks->list($this->deviceId));
        $adjustments = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE device_id = ? AND work_kind = \'adjustment\'');
        $adjustments->execute([$this->deviceId]);
        self::assertSame(0, (int) $adjustments->fetchColumn());
    }

    public function testAutomaticRepairDeletesAndPublishesCheckpointSetsInBoundedPages(): void
    {
        $configuration = new TrackRecomputeConfiguration(maximumGapSeconds: 1);
        $service = $this->service();
        $points = [];
        for ($number = 0; $number < 501; ++$number) {
            $points[] = ['timestamp' => $this->now->modify('+' . (2 * $number) . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47, 'longitude' => 12];
        }
        foreach (array_chunk($points, 100) as $batch) {
            self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode($batch, JSON_THROW_ON_ERROR)), $this->now)->status);
        }
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $tracks->enqueueRange($this->deviceId, $this->now, $this->now->modify('+1000 seconds'), $configuration, $this->now);
        self::assertSame('published', $this->finishCurrentJob($tracks->processNextBatch(500, $this->now))['result']->state);
        self::assertSame(501, $this->checkpointCount());

        $tracks->enqueueRange($this->deviceId, $this->now, $this->now->modify('+1000 seconds'), $configuration, $this->now);
        $result = $tracks->processNextBatch(500, $this->now);
        $jobId = $result->jobId;
        self::assertNotNull($jobId);
        $job = $this->pdo->prepare('SELECT publication_state_json FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE id = ?');
        $sawDeletePage = $sawPublishPage = false;
        for ($step = 0; $result->hasPendingWork() && $step < 100; ++$step) {
            $result = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(500, $this->now);
            self::assertSame($jobId, $result->jobId);
            self::assertNotSame('failed', $result->state);
            $job->execute([$jobId]);
            $rawState = $job->fetchColumn();
            $state = is_string($rawState) ? json_decode($rawState, true, flags: JSON_THROW_ON_ERROR) : null;
            $phase = is_array($state) ? ($state['phase'] ?? null) : null;
            $published = $this->checkpointCount();
            $staged = $this->checkpointCount($jobId);
            if ($phase === 'delete_checkpoints' && $published === 1) {
                $sawDeletePage = true;
            }
            if ($phase === 'publish_checkpoints' && $published === 500 && $staged === 1) {
                $sawPublishPage = true;
            }
        }
        self::assertSame('published', $result->state);
        self::assertTrue($sawDeletePage);
        self::assertTrue($sawPublishPage);
        self::assertSame(501, $this->checkpointCount());
        self::assertSame(501, $this->tableCount('tracking_motion_checkpoints'));
        self::assertSame(501, $this->tableCount('positions'));
    }

    public function testAutomaticRepairReservesAndFinalizesLargeTrackAndEventSetsInPages(): void
    {
        $date = $this->now->format('Y-m-d H:i:s.v');
        $tracksTable = $this->tables->resolve('tracks');
        $eventsTable = $this->tables->resolve('motion_events');
        $insertTrack = $this->pdo->prepare('INSERT INTO ' . $tracksTable . " (public_id, device_id, start_at, end_at, status, detection_method, algorithm_version, revision, manually_edited, created_at, updated_at) VALUES (?, ?, ?, ?, 'provisional', 'synthetic', 'synthetic-v1', 1, 0, ?, ?)");
        $insertEvent = $this->pdo->prepare('INSERT INTO ' . $eventsTable . " (public_id, device_id, event_at, state, source, detection_method, algorithm_version, confidence, details_json, created_at) VALUES (?, ?, ?, 'stopped', 'automatic', 'synthetic_hysteresis', 'synthetic-v1', NULL, '{}', ?)");
        $firstPublicId = null;
        foreach (array_chunk(range(0, 500), 100) as $chunk) {
            $this->pdo->beginTransaction();
            foreach ($chunk as $index) {
                $publicId = sprintf('trp_bounded_%03d', $index);
                $firstPublicId ??= $publicId;
                $insertTrack->execute([$publicId, $this->deviceId, $date, $date, $date, $date]);
                $insertEvent->execute([sprintf('mve_bounded_%03d', $index), $this->deviceId, $date, $date]);
            }
            $this->pdo->commit();
        }
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $tracks->enqueueRange($this->deviceId, $this->now->modify('-1 second'), $this->now->modify('+1 second'), new TrackRecomputeConfiguration(), $this->now);
        $result = $tracks->processNextBatch(500, $this->now);
        self::assertSame('pending', $result->state);
        self::assertNotNull($tracks->find($this->deviceId, $firstPublicId));
        $job = $this->pdo->prepare('SELECT publication_ready, publication_state_json FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE id = ?');
        $sawTrackPage = $sawEventPage = $sawGate = $sawTrackFinalization = false;
        for ($step = 0; $result->hasPendingWork() && $step < 50; ++$step) {
            $result = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(500, $this->now);
            self::assertNotSame('failed', $result->state);
            $job->execute([$result->jobId]);
            $row = $job->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray($row);
            $state = is_string($row['publication_state_json'] ?? null) ? json_decode($row['publication_state_json'], true, flags: JSON_THROW_ON_ERROR) : null;
            $phase = is_array($state) ? ($state['phase'] ?? null) : null;
            $trackMarkers = $this->scalarCount('tracks', 'pending_supersede_job_id', $result->jobId);
            $eventMarkers = $this->scalarCount('motion_events', 'pending_delete_job_id', $result->jobId);
            if ($phase === 'reserve_tracks' && $trackMarkers === 500) {
                $sawTrackPage = true;
                self::assertNotNull($tracks->find($this->deviceId, $firstPublicId));
            }
            if ($phase === 'mark_events' && $eventMarkers === 500) {
                $sawEventPage = true;
            }
            if (in_array($row['publication_ready'], [1, '1'], true)) {
                $sawGate = true;
                self::assertNull($tracks->find($this->deviceId, $firstPublicId));
            }
            if ($phase === 'finalize_tracks' && $trackMarkers === 1) {
                $sawTrackFinalization = true;
            }
        }
        self::assertSame('published', $result->state);
        self::assertTrue($sawTrackPage);
        self::assertTrue($sawEventPage);
        self::assertTrue($sawGate);
        self::assertTrue($sawTrackFinalization);
        self::assertSame(501, $this->scalarCount('tracks', 'status', 'superseded'));
        self::assertSame(0, $this->tableCount('motion_events'));
        self::assertSame(0, $this->tableCount('positions'));
    }

    public function testForwardSnapshotFinishesWhileEarlierDatedUploadsWaitForRepair(): void
    {
        $service = $this->service(new TrackRecomputeConfiguration(minimumMovementMeters: 1.0));
        $points = [];
        for ($number = 0; $number < 6; ++$number) {
            $points[] = ['timestamp' => $this->now->modify('+' . (10 * $number) . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $number * 0.001, 'longitude' => 12];
        }
        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode($points, JSON_THROW_ON_ERROR)), $this->now)->status);
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $first = $tracks->processNextBatch(3, $this->now);
        $cycle = $this->finishPublicationCycle($first, 3);
        self::assertSame('pending', $cycle['result']->state);
        self::assertSame(3, $cycle['processed']);
        $visible = $tracks->list($this->deviceId);
        self::assertCount(1, $visible);
        self::assertCount(3, $tracks->positions($visible[0]->id));
        $originalId = $visible[0]->id;
        $jobs = $this->tables->resolve('tracking_recompute_jobs');
        $source = $this->pdo->prepare('SELECT source_position_id FROM ' . $jobs . ' WHERE id = ?');
        $source->execute([$first->jobId]);
        $snapshot = $source->fetchColumn();

        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T11:59:55.000Z","latitude":46.9995,"longitude":12},{"timestamp":"2026-10-15T12:01:00.000Z","latitude":47.007,"longitude":12}]'), $this->now->modify('-1 second'))->status);
        $last = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(3, $this->now);
        self::assertSame($first->jobId, $last->jobId, 'A captured job keeps its device ahead of a backdated enqueue.');
        $finished = $this->finishCurrentJob($last, 3);
        self::assertSame(3, $finished['processed']);
        $source->execute([$first->jobId]);
        self::assertSame($snapshot, $source->fetchColumn());
        self::assertSame($snapshot, $this->progress()['source_position_id']);
        self::assertCount(6, $tracks->positions($originalId));

        $repair = $tracks->processNextBatch(3, $this->now);
        self::assertSame('pending', $repair->state);
        self::assertSame($originalId, $tracks->list($this->deviceId)[0]->id, 'Repair must preserve the published view.');
        for ($steps = 0; $repair->hasPendingWork() && $steps < 100; ++$steps) {
            $repair = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(3, $this->now);
            self::assertNotSame('failed', $repair->state);
        }
        self::assertSame('published', $repair->state);
        $visible = $tracks->list($this->deviceId);
        self::assertCount(1, $visible);
        self::assertCount(8, $tracks->positions($visible[0]->id));
        self::assertSame(8, $this->tableCount('positions'));
    }

    /** @return array<string, array{bool, int}> */
    public static function lateRepairRanges(): array
    {
        return ['one changed segment' => [false, 7], 'two changed segments' => [true, 13]];
    }

    #[DataProvider('lateRepairRanges')]
    public function testLateRepairReusesStoppedPrefixAndConvergedTailWhileIncludingEveryLatePoint(bool $earlierLatePoint, int $expectedProcessed): void
    {
        $service = $this->service(new TrackRecomputeConfiguration(minimumMovementMeters: 1.0, stoppedSeconds: 20));
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $items = [];
        foreach ([0 => 0, 10 => 1, 20 => 2, 30 => 3, 40 => 3, 60 => 3, 70 => 4, 80 => 5, 90 => 6, 100 => 6, 120 => 6, 130 => 7, 140 => 8, 150 => 9] as $second => $offset) {
            $items[] = ['timestamp' => $this->now->modify('+' . $second . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $offset * 0.001, 'longitude' => 12];
        }
        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode($items, JSON_THROW_ON_ERROR)), $this->now)->status);
        $finished = $this->finishCurrentJob($tracks->processNextBatch(500, $this->now));
        self::assertSame('published', $finished['result']->state);
        $original = $tracks->list($this->deviceId);
        self::assertCount(3, $original);
        $tailId = $original[0]->id;
        $middleId = $original[1]->id;
        $firstId = $original[2]->id;
        $checkpointTable = $this->tables->resolve('tracking_motion_checkpoints');
        $before = $this->pdo->query('SELECT cursor_measured_at, id FROM ' . $checkpointTable . ' WHERE build_job_id IS NULL ORDER BY cursor_measured_at');
        self::assertNotFalse($before);
        $oldCheckpoints = $before->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertCount(3, $oldCheckpoints);
        $otherConfiguration = '{"maximum_gap_seconds":3600,"minimum_movement_meters":2,"stillness_radius_meters":50,"confirmation_points":2,"stopped_seconds":20,"algorithm_version":"synthetic-v1"}';
        $copy = $this->pdo->prepare('INSERT INTO ' . $checkpointTable . ' (device_id, checkpoint_version, configuration_sha256, configuration_json, source_position_id, cursor_measured_at, cursor_position_id, state_json, build_job_id, publication_key, updated_at) SELECT device_id, checkpoint_version, ?, ?, source_position_id, cursor_measured_at, cursor_position_id, state_json, NULL, 0, updated_at FROM ' . $checkpointTable . ' WHERE id = ?');
        $copy->execute([hash('sha256', $otherConfiguration, true), $otherConfiguration, $oldCheckpoints[$this->now->modify('+120 seconds')->format('Y-m-d H:i:s.v')]]);
        $otherId = (int) $this->pdo->lastInsertId();
        $other = $this->pdo->prepare('SELECT * FROM ' . $checkpointTable . ' WHERE id = ?');
        $other->execute([$otherId]);
        $otherSnapshot = $other->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($otherSnapshot);

        $late = [
            ['timestamp' => $this->now->modify('+75 seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47.0045, 'longitude' => 12],
            ['timestamp' => $this->now->modify('+160 seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47.010, 'longitude' => 12],
        ];
        if ($earlierLatePoint) {
            $late[] = ['timestamp' => $this->now->modify('+15 seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47.0015, 'longitude' => 12];
        }
        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode($late, JSON_THROW_ON_ERROR)), $this->now)->status);
        $step = $tracks->processNextBatch(2, $this->now);
        self::assertSame('pending', $step->state);
        self::assertEquals($original, $tracks->list($this->deviceId), 'A partially staged repair keeps every published track.');
        $job = $this->pdo->prepare('SELECT from_at, request_json FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE id = ?');
        $started = null;
        for ($prepare = 0; $prepare < 20; ++$prepare) {
            $job->execute([$step->jobId]);
            $started = $job->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray($started);
            if (is_string($started['request_json'] ?? null)) {
                break;
            }
            $step = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(2, $this->now);
            self::assertSame('pending', $step->state);
            self::assertSame(0, $step->processedPoints);
            self::assertEquals($original, $tracks->list($this->deviceId), 'Bounded replay cleanup keeps every published track.');
        }
        self::assertSame($this->now->modify($earlierLatePoint ? '+0 seconds' : '+60 seconds')->format('Y-m-d H:i:s.v'), $started['from_at']);
        self::assertIsString($started['request_json']);
        $metadata = json_decode($started['request_json'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($metadata);
        self::assertSame($this->now->modify('+75 seconds')->format('Y-m-d H:i:s.v'), $metadata['dirty_to_at']);
        $processed = $step->processedPoints;
        for ($count = 0; $step->hasPendingWork() && $count < 100; ++$count) {
            $step = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(2, $this->now);
            self::assertNotSame('failed', $step->state);
            $processed += $step->processedPoints;
        }
        self::assertSame('published', $step->state);
        self::assertSame($expectedProcessed, $processed, 'Only the dirty span plus the new tail point is replayed.');
        $visible = $tracks->list($this->deviceId);
        self::assertCount(3, $visible);
        self::assertSame($tailId, $visible[0]->id, 'The converged open tail retains its public identity.');
        self::assertCount(5, $tracks->positions($tailId));
        self::assertNotSame($middleId, $visible[1]->id);
        self::assertSame(!$earlierLatePoint, $visible[2]->id === $firstId);
        self::assertCount(7, $tracks->positions($visible[1]->id));
        self::assertCount($earlierLatePoint ? 7 : 6, $tracks->positions($visible[2]->id));
        self::assertSame(16 + (int) $earlierLatePoint, $this->tableCount('positions'));
        $after = $this->pdo->query('SELECT cursor_measured_at, id FROM ' . $checkpointTable . ' WHERE build_job_id IS NULL ORDER BY cursor_measured_at');
        self::assertNotFalse($after);
        $currentCheckpoints = $after->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertCount(3, $currentCheckpoints);
        self::assertSame($oldCheckpoints[$this->now->format('Y-m-d H:i:s.v')], $currentCheckpoints[$this->now->format('Y-m-d H:i:s.v')]);
        $other->execute([$otherId]);
        self::assertSame($otherSnapshot, $other->fetch(PDO::FETCH_ASSOC), 'Repairing one configuration retains the other checkpoint generation.');
        $staged = $this->pdo->query('SELECT COUNT(*) FROM ' . $checkpointTable . ' WHERE build_job_id IS NOT NULL');
        self::assertNotFalse($staged);
        self::assertSame(0, (int) $staged->fetchColumn());
        self::assertSame($this->now->modify('+160 seconds')->format('Y-m-d H:i:s.v'), $this->progress()['cursor_measured_at']);
        self::assertSame('idle', $tracks->processNextBatch(500, $this->now)->state);
    }

    public function testForwardCandidateCanBeDiscardedWithoutLosingItsDeviceCheckpoint(): void
    {
        $service = $this->service(new TrackRecomputeConfiguration(minimumMovementMeters: 1.0));
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12},{"timestamp":"2026-10-15T12:00:10.000Z","latitude":47.001,"longitude":12}]'), $this->now)->status);
        $finished = $this->finishCurrentJob($tracks->processNextBatch(500, $this->now));
        self::assertSame('published', $finished['result']->state);
        self::assertNotNull($this->progress()['open_track_id']);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:20.000Z","latitude":47.00001,"longitude":12}]'), $this->now)->status);
        $step = $this->finishCurrentJob($tracks->processNextBatch(500, $this->now));
        self::assertSame(1, $step['processed']);
        self::assertSame(0, $this->tableCount('tracks'));
        self::assertSame(3, $this->tableCount('positions'));
        $progress = $this->progress();
        self::assertNull($progress['open_track_id']);
        self::assertSame('2026-10-15 12:00:20.000', $progress['cursor_measured_at']);
        self::assertIsString($progress['state_json']);
        $state = json_decode($progress['state_json'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertSame('stopped', $state['motion_state']);
    }

    public function testHistoricalFinalizationFailureKeepsTheNewGateAndTailProgressUntilImmediateRetry(): void
    {
        $service = $this->service(new TrackRecomputeConfiguration(minimumMovementMeters: 1.0, stoppedSeconds: 20));
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $items = [];
        foreach ([0 => 0, 10 => 1, 20 => 2, 30 => 3, 40 => 3, 60 => 3, 70 => 4, 80 => 5, 90 => 6] as $second => $offset) {
            $items[] = ['timestamp' => $this->now->modify('+' . $second . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $offset * 0.001, 'longitude' => 12];
        }
        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode($items, JSON_THROW_ON_ERROR)), $this->now)->status);
        $finished = $this->finishCurrentJob($tracks->processNextBatch(500, $this->now));
        self::assertSame('published', $finished['result']->state);
        $original = $tracks->list($this->deviceId);
        $map = new PdoPositionReadRepository($this->pdo, $this->tables);
        $mapFrom = $this->now->modify('-1 minute');
        $mapTo = $this->now->modify('+2 minutes');
        $originalBoundaries = $this->boundaryTrackIds($map->historyForMap($this->deviceId, $mapFrom, $mapTo, 2));
        $originalTrackIds = array_map(static fn(TrackRecord $track): int => $track->id, $original);
        sort($originalTrackIds, SORT_NUMERIC);
        self::assertSame($originalTrackIds, $originalBoundaries);
        $progress = $this->progress();
        $checkpointTable = $this->tables->resolve('tracking_motion_checkpoints');
        $before = $this->pdo->query('SELECT * FROM ' . $checkpointTable . ' WHERE build_job_id IS NULL ORDER BY id');
        self::assertNotFalse($before);
        $published = $before->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:15.000Z","latitude":47.0015,"longitude":12}]'), $this->now)->status);
        $first = $tracks->processNextBatch(3, $this->now);
        self::assertSame('pending', $first->state);
        $jobs = $this->tables->resolve('tracking_recompute_jobs');
        $publication = $this->pdo->prepare('SELECT cursor_position_id, state_json, publication_ready, publication_state_json FROM ' . $jobs . ' WHERE id = ?');
        $saved = null;
        for ($step = 0; $step < 100; ++$step) {
            $result = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(500, $this->now);
            self::assertSame($first->jobId, $result->jobId);
            self::assertNotSame('failed', $result->state);
            $publication->execute([$first->jobId]);
            $saved = $publication->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray($saved);
            $publicationState = is_string($saved['publication_state_json'] ?? null) ? json_decode($saved['publication_state_json'], true, flags: JSON_THROW_ON_ERROR) : null;
            if (in_array($saved['publication_ready'], [1, '1'], true) && is_array($publicationState) && ($publicationState['phase'] ?? null) === 'finalize_tracks') {
                break;
            }
        }
        if (!is_array($publicationState)) {
            self::fail('The historical publication did not reach its visible gate.');
        }
        self::assertSame('finalize_tracks', $publicationState['phase'] ?? null);
        $gated = $tracks->list($this->deviceId);
        self::assertNotEquals($original, $gated);
        $gatedBoundaries = $this->boundaryTrackIds($map->historyForMap($this->deviceId, $mapFrom, $mapTo, 2));
        $gatedTrackIds = array_map(static fn(TrackRecord $track): int => $track->id, $gated);
        sort($gatedTrackIds, SORT_NUMERIC);
        self::assertSame($gatedTrackIds, $gatedBoundaries);
        self::assertNotSame($originalBoundaries, $gatedBoundaries);
        self::assertSame($progress, $this->progress());
        $afterGate = $this->pdo->query('SELECT * FROM ' . $checkpointTable . ' WHERE build_job_id IS NULL ORDER BY id');
        self::assertNotFalse($afterGate);
        self::assertSame($published, $afterGate->fetchAll(PDO::FETCH_ASSOC));
        $trigger = $this->tables->prefix() . 'repair_publication_failure';
        $this->pdo->exec('CREATE TRIGGER ' . $trigger . ' BEFORE UPDATE ON ' . $this->tables->resolve('tracks') . " FOR EACH ROW BEGIN IF OLD.status <> 'superseded' AND NEW.status = 'superseded' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic publication failure'; END IF; END");
        try {
            self::assertSame('failed', $tracks->processNextBatch(500, $this->now)->state);
            self::assertEquals($gated, $tracks->list($this->deviceId));
            self::assertSame($gatedBoundaries, $this->boundaryTrackIds($map->historyForMap($this->deviceId, $mapFrom, $mapTo, 2)));
            self::assertSame($progress, $this->progress());
            $after = $this->pdo->query('SELECT * FROM ' . $checkpointTable . ' WHERE build_job_id IS NULL ORDER BY id');
            self::assertNotFalse($after);
            self::assertSame($published, $after->fetchAll(PDO::FETCH_ASSOC));
            $publication->execute([$first->jobId]);
            $failed = $publication->fetch(PDO::FETCH_ASSOC);
            self::assertIsArray($failed);
            self::assertSame($saved['cursor_position_id'], $failed['cursor_position_id']);
            self::assertSame($saved['state_json'], $failed['state_json']);
            self::assertSame($saved['publication_ready'], $failed['publication_ready']);
            self::assertSame($saved['publication_state_json'], $failed['publication_state_json']);
        } finally {
            $this->pdo->exec('DROP TRIGGER ' . $trigger);
        }
        $retry = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(500, $this->now);
        self::assertSame($first->jobId, $retry->jobId);
        self::assertSame('pending', $retry->state, 'A converged repair hands the fixed snapshot back to forward processing.');
        $finished = $this->finishCurrentJob($retry);
        self::assertSame('published', $finished['result']->state);
        $visible = $tracks->list($this->deviceId);
        self::assertCount(2, $visible);
        self::assertSame($original[0]->publicId, $visible[0]->publicId);
        self::assertNotSame($original[1]->publicId, $visible[1]->publicId);
        self::assertCount(7, $tracks->positions($visible[1]->id));
        self::assertSame(10, $this->tableCount('positions'));
        self::assertSame('idle', $tracks->processNextBatch(500, $this->now)->state);
    }

    public function testRecordedOutdoorRouteMatchesForOfflineStreamingAndLateReplay(): void
    {
        $path = getenv('TRACKING_OUTDOOR_FIXTURE');
        if (!is_string($path) || $path === '') {
            self::markTestSkipped('Set TRACKING_OUTDOOR_FIXTURE to the private 204-point outdoor replay input.');
        }
        $raw = file_get_contents($path);
        self::assertIsString($raw);
        $points = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($points);
        self::assertCount(204, $points);
        $last = $points[203];
        self::assertIsArray($last);
        self::assertIsString($last['timestamp']);
        $this->now = new DateTimeImmutable($last['timestamp']);
        $this->now = $this->now->modify('+1 minute');
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $drain = function () use ($tracks): void {
            for ($step = 0; $step < 1000; ++$step) {
                $result = $tracks->processNextBatch(13, $this->now);
                self::assertNotSame('failed', $result->state);
                self::assertLessThanOrEqual(13, $result->processedPoints);
                if ($result->state === 'idle') {
                    return;
                }
            }
            self::fail('Outdoor replay did not drain its queued work.');
        };
        $expected = null;
        foreach (['offline', 'streaming', 'late'] as $mode) {
            $date = $this->now->format('Y-m-d H:i:s.v');
            $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('devices') . ' (public_id, owner_user_id, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')->execute([(new PublicIdGenerator())->generate('dev_'), $this->ownerId, 'Private outdoor replay ' . $mode, $date, $date]);
            $this->deviceId = (int) $this->pdo->lastInsertId();
            $this->token = (new TokenService())->generate('dvt_');
            $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_tokens') . ' (device_id, generation_no, token_prefix, token_hash, status, created_at) VALUES (?, 1, ?, ?, \'active\', ?)')->execute([$this->deviceId, (new TokenService())->prefix($this->token), hash('sha256', $this->token, true), $date]);
            $service = $this->service(new TrackRecomputeConfiguration());
            $ordered = $points;
            if ($mode === 'late') {
                $ordered = array_merge(array_values(array_filter($points, static fn(int $index): bool => $index % 2 === 0, ARRAY_FILTER_USE_KEY)), array_values(array_filter($points, static fn(int $index): bool => $index % 2 === 1, ARRAY_FILTER_USE_KEY)));
            }
            foreach (array_chunk($ordered, $mode === 'offline' ? 100 : 7) as $batch) {
                self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode($batch, JSON_THROW_ON_ERROR)), $this->now)->status);
                if ($mode !== 'offline') {
                    $drain();
                }
            }
            $drain();
            self::assertSame(204, $this->tableCount('positions'));
            self::assertNull($tracks->pendingForDevice($this->deviceId));
            $snapshot = $this->routeDerivationSnapshot($tracks);
            self::assertNotEmpty($snapshot['tracks']);
            $digest = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
            $expected ??= $digest;
            self::assertSame($expected, $digest, 'The complete normalized route, events and motion state must agree for ' . $mode . '.');
        }
    }

    public function testForwardProcessingExtendsTheLatestManualSplitTrack(): void
    {
        $service = $this->service(new TrackRecomputeConfiguration(minimumMovementMeters: 1.0));
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12},{"timestamp":"2026-10-15T12:00:10.000Z","latitude":47.001,"longitude":12},{"timestamp":"2026-10-15T12:00:20.000Z","latitude":47.002,"longitude":12},{"timestamp":"2026-10-15T12:00:30.000Z","latitude":47.003,"longitude":12}]'), $this->now)->status);
        $this->finishCurrentJob($tracks->processNextBatch(500, $this->now));
        $original = $tracks->list($this->deviceId)[0];
        $originalPoints = $tracks->positions($original->id);
        $split = $tracks->applyAdjustment($original->id, $this->deviceId, $this->ownerId, 'split', ['position_id' => $originalPoints[1]->id], $this->now, $original->revision);
        self::assertCount(2, $split->createdTrackIds);
        $older = $tracks->find($this->deviceId, $split->createdTrackIds[0]);
        $open = $tracks->find($this->deviceId, $split->createdTrackIds[1]);
        self::assertNotNull($older);
        self::assertNotNull($open);
        self::assertSame('confirmed', $older->status);
        self::assertSame('provisional', $open->status);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:40.000Z","latitude":47.004,"longitude":12}]'), $this->now)->status);
        $this->finishCurrentJob($tracks->processNextBatch(500, $this->now));
        self::assertCount(2, $tracks->positions($older->id));
        self::assertCount(3, $tracks->positions($open->id));
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:50.000Z","latitude":47.005,"longitude":12},{"timestamp":"2026-10-15T12:01:00.000Z","latitude":47.006,"longitude":12}]'), $this->now)->status);
        $this->finishCurrentJob($tracks->processNextBatch(500, $this->now));
        $visible = $tracks->list($this->deviceId);
        self::assertCount(2, $visible);
        self::assertSame($open->publicId, $visible[0]->publicId);
        self::assertSame($older->publicId, $visible[1]->publicId);
        self::assertCount(5, $tracks->positions($open->id));
        self::assertSame(7, $this->tableCount('positions'));
    }

    public function testFailedForwardAppendRollsBackVisibleTrackAndCheckpointTogether(): void
    {
        $service = $this->service(new TrackRecomputeConfiguration(minimumMovementMeters: 1.0));
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12},{"timestamp":"2026-10-15T12:00:10.000Z","latitude":47.001,"longitude":12},{"timestamp":"2026-10-15T12:00:20.000Z","latitude":47.002,"longitude":12}]'), $this->now)->status);
        $this->finishCurrentJob($tracks->processNextBatch(500, $this->now));
        $visible = $tracks->list($this->deviceId)[0];
        $progress = $this->progress();
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:30.000Z","latitude":47.003,"longitude":12}]'), $this->now)->status);
        $trigger = $this->tables->prefix() . 'forward_append_failure';
        $this->pdo->exec('CREATE TRIGGER ' . $trigger . ' BEFORE INSERT ON ' . $this->tables->resolve('track_positions') . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic append failure'");
        try {
            self::assertSame('failed', $tracks->processNextBatch(500, $this->now)->state);
            self::assertSame($progress, $this->progress());
            self::assertEquals($visible, $tracks->find($this->deviceId, $visible->publicId));
            self::assertCount(3, $tracks->positions($visible->id));
        } finally {
            $this->pdo->exec('DROP TRIGGER ' . $trigger);
        }
        $retry = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(500, $this->now);
        $finished = $this->finishCurrentJob($retry);
        self::assertSame(1, $finished['processed']);
        self::assertCount(4, $tracks->positions($visible->id));
        self::assertSame('idle', $tracks->processNextBatch(500, $this->now)->state);
    }

    public function testPartialJobWithoutSourceBoundaryIsExcludedWithoutReplay(): void
    {
        $service = $this->service();
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12},{"timestamp":"2026-10-15T12:00:10.000Z","latitude":47.001,"longitude":12},{"timestamp":"2026-10-15T12:00:20.000Z","latitude":47.002,"longitude":12},{"timestamp":"2026-10-15T12:00:30.000Z","latitude":47.003,"longitude":12}]'), $this->now)->status);
        $tracks->enqueueRange($this->deviceId, $this->now, $this->now->modify('+1 minute'), new TrackRecomputeConfiguration(minimumMovementMeters: 1.0), $this->now);
        $first = $tracks->processNextBatch(3, $this->now);
        self::assertSame('pending', $first->state);
        self::assertSame([], $tracks->list($this->deviceId));
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('tracking_recompute_jobs') . ' SET source_position_id = NULL, configuration_sha256 = NULL WHERE id = ?')->execute([$first->jobId]);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:05.000Z","latitude":47.0005,"longitude":12}]'), $this->now)->status);
        $excluded = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(500, $this->now);
        self::assertSame('excluded', $excluded->state);
        self::assertSame('recompute_state', $excluded->error);
        self::assertSame(5, $this->tableCount('positions'));
        self::assertSame([], $tracks->list($this->deviceId));
        $job = $this->pdo->query('SELECT state, result_json FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE id = ' . $first->jobId)->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($job);
        self::assertSame('published', $job['state']);
        self::assertSame(['success' => false, 'error' => 'recompute_state', 'excluded' => true], json_decode((string) $job['result_json'], true, flags: JSON_THROW_ON_ERROR));
    }

    public function testFarApartJobsRemainSeparateAndIngestDoesNotProcessTheBacklog(): void
    {
        $queue = new PdoTrackRepository($this->pdo, $this->tables);
        $configuration = new TrackRecomputeConfiguration(minimumMovementMeters: 1.0);
        $firstFrom = $this->now->modify('-2 years');
        $firstTo = $firstFrom->modify('+1 hour');
        $secondFrom = $this->now->modify('+2 years');
        $secondTo = $secondFrom->modify('+1 hour');
        $queue->enqueueRange($this->deviceId, $firstFrom, $firstTo, $configuration, $this->now);
        $queue->enqueueRange($this->deviceId, $secondFrom, $secondTo, $configuration, $this->now);

        /** @var Closure(int, array<mixed>, DateTimeImmutable): void $enqueue */
        $enqueue = function (int $deviceId, array $items, DateTimeImmutable $receivedAt) use ($queue): void {
            $typed = [];
            foreach ($items as $item) {
                if (!$item instanceof PositionValidationResult) {
                    throw new \LogicException('Unexpected test item.');
                }
                $typed[] = $item;
            }
            $queue->enqueueForIngest($deviceId, $typed, $receivedAt);
        };
        $service = new IngestService(
            new PdoPositionRepository($this->pdo, $this->tables, recomputeEnqueueHook: $enqueue),
            clock: new FrozenClock($this->now),
        );

        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12}]'), $this->now)->status);
        self::assertSame(3, $this->jobCount());
        $pending = $queue->pendingForDevice($this->deviceId);
        self::assertNotNull($pending);
        self::assertSame($firstFrom->format('Y-m-d H:i:s.v'), $pending->from->format('Y-m-d H:i:s.v'));
        $attempts = $this->pdo->query('SELECT SUM(attempt_count) FROM ' . $this->tables->resolve('tracking_recompute_jobs'));
        self::assertNotFalse($attempts);
        self::assertContains($attempts->fetchColumn(), [0, '0']);
    }

    public function testDeviceDeletionRemovesHiddenBuildRowsAndRecomputeJob(): void
    {
        $this->insertHiddenBuild();
        (new DeviceDeletionService(new PdoDeviceRepository($this->pdo, $this->tables)))->delete($this->deviceId);
        self::assertSame(0, $this->deviceCount());
        self::assertSame(0, $this->tableCount('positions'));
        self::assertSame(0, $this->tableCount('tracks'));
        self::assertSame(0, $this->tableCount('motion_events'));
        self::assertSame(0, $this->tableCount('tracking_recompute_jobs'));
    }

    public function testAccountDeletionRemovesHiddenBuildRowsThroughAggregatePurge(): void
    {
        $this->insertHiddenBuild();
        (new PdoAccountStore($this->pdo, $this->tables))->deleteUserAggregate($this->ownerId);
        $user = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('users') . ' WHERE id = ?');
        $user->execute([$this->ownerId]);
        self::assertSame(0, (int) $user->fetchColumn());
        self::assertSame(0, $this->deviceCount());
        self::assertSame(0, $this->tableCount('tracking_recompute_jobs'));
    }

    public function testRecomputeProcessesDenseHistoryBeyondOneThousandPointsWithoutDroppingRows(): void
    {
        $positions = $this->tables->resolve('positions');
        $insert = $this->pdo->prepare(
            'INSERT INTO ' . $positions . ' (device_id, device_token_id, identity_kind, recording_id, identity_hash, measured_at, sequence, received_at, latitude, longitude, raw_payload, payload_hash, ingest_request_hash, batch_index, validation_status, validation_errors, usable_position, created_at)'
            . ' VALUES (?, ?, \'measured_at\', NULL, ?, ?, NULL, ?, ?, ?, ?, ?, ?, 0, \'valid_position\', \'[]\', 1, ?)',
        );
        for ($index = 0; $index <= 1000; $index++) {
            $measured = $this->now->modify('+' . $index . ' seconds');
            $timestamp = $measured->format('Y-m-d\TH:i:s.v\Z');
            $latitude = 47.0 + ($index * 0.001);
            $raw = json_encode(['timestamp' => $timestamp, 'latitude' => $latitude, 'longitude' => 12.0], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $sqlDate = $measured->format('Y-m-d H:i:s.v');
            $insert->execute([
                $this->deviceId,
                $this->tokenId,
                hash('sha256', 'dense-identity-' . $index, true),
                $sqlDate,
                $this->now->format('Y-m-d H:i:s.v'),
                $latitude,
                12.0,
                $raw,
                hash('sha256', $raw, true),
                hash('sha256', 'dense-request-' . $index, true),
                $this->now->format('Y-m-d H:i:s.v'),
            ]);
        }

        $access = new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables));
        $deviceRepository = new PdoDeviceRepository($this->pdo, $this->tables);
        $devices = new DeviceService(
            $deviceRepository,
            $access,
            new PdoAccountStore($this->pdo, $this->tables),
            new DeviceDeletionService($deviceRepository),
            new LimitsConfig(100, 100),
            new FrozenClock($this->now),
        );
        $trackRepository = new PdoTrackRepository($this->pdo, $this->tables);
        $service = new TrackService(
            $devices,
            $access,
            $trackRepository,
        );

        $from = $this->now->modify('-1 second');
        $to = $this->now->modify('+1001 seconds');
        $configuration = new TrackRecomputeConfiguration(minimumMovementMeters: 1.0);
        $service->enqueueRecompute($this->ownerId, $this->deviceId, $from, $to, $configuration, $this->now);
        $first = $trackRepository->processNextBatch(500, $this->now);
        self::assertSame('pending', $first->state);
        self::assertSame(500, $first->processedPoints);
        self::assertSame(0, $this->visibleTrackCount());
        $second = $trackRepository->processNextBatch(500, $this->now);
        self::assertSame('pending', $second->state);
        self::assertSame(500, $second->processedPoints);
        $third = $trackRepository->processNextBatch(500, $this->now);
        $finished = $this->finishCurrentJob($third);
        self::assertSame(1, $finished['processed']);
        self::assertNull($service->pendingForUser($this->ownerId, $this->deviceId));
        self::assertSame(1001, $this->tableCount('positions'));
        self::assertSame(1001, $this->scalarCount('positions', 'usable_position', 1));
        self::assertSame(1, $this->visibleTrackCount());

        $manualInsert = $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('tracks') . ' (public_id, device_id, start_position_id, end_position_id, start_at, end_at, status, detection_method, algorithm_version, revision, manually_edited, superseded_by_track_id, created_at, updated_at) VALUES (?, ?, NULL, NULL, NULL, NULL, \'confirmed\', \'manual\', \'manual-v1\', 1, 1, NULL, ?, ?)',
        );
        $manualInsert->execute([
            (new PublicIdGenerator())->generate('trp_'),
            $this->deviceId,
            $this->now->format('Y-m-d H:i:s.v'),
            $this->now->format('Y-m-d H:i:s.v'),
        ]);
        $manualId = (int) $this->pdo->lastInsertId();

        $service->enqueueRecompute($this->ownerId, $this->deviceId, $from, $to, $configuration, $this->now);
        self::assertGreaterThanOrEqual(1, $this->visibleTrackCount());
        $published = $trackRepository->processNextBatch(500, $this->now);
        if ($published->state === 'pending') {
            self::assertGreaterThanOrEqual(1, $this->visibleTrackCount());
        }
        $published = $this->finishCurrentJob($published)['result'];
        $manualStatus = $this->pdo->prepare('SELECT status FROM ' . $this->tables->resolve('tracks') . ' WHERE id = ?');
        $manualStatus->execute([$manualId]);
        self::assertSame('confirmed', $manualStatus->fetchColumn());

        self::assertSame(1, $this->visibleTrackCount());
    }

    public function testCorruptRecomputeStateIsReportedAndExcludedWithoutRecovery(): void
    {
        $service = $this->service(new TrackRecomputeConfiguration(minimumMovementMeters: 1.0));
        self::assertSame(200, $service->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12},{"timestamp":"2026-10-15T12:00:10.000Z","latitude":47.001,"longitude":12},{"timestamp":"2026-10-15T12:00:20.000Z","latitude":47.002,"longitude":12},{"timestamp":"2026-10-15T12:00:30.000Z","latitude":47.003,"longitude":12}]'), $this->now)->status);
        $repository = new PdoTrackRepository($this->pdo, $this->tables);
        $first = $repository->processNextBatch(2, $this->now);
        self::assertSame('pending', $first->state);
        self::assertNotNull($first->jobId);
        $jobs = $this->tables->resolve('tracking_recompute_jobs');
        $this->pdo->prepare('UPDATE ' . $jobs . ' SET state_json = \'{}\' WHERE id = ?')->execute([$first->jobId]);

        $excluded = $repository->processNextBatch(2, $this->now);

        self::assertSame('excluded', $excluded->state);
        self::assertSame('recompute_state', $excluded->error);
        $stored = $this->pdo->query('SELECT state, error_message, result_json FROM ' . $jobs . ' WHERE id = ' . $first->jobId)->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($stored);
        self::assertSame('published', $stored['state']);
        self::assertSame('recompute_state', $stored['error_message']);
        self::assertSame(['success' => false, 'error' => 'recompute_state', 'excluded' => true], json_decode((string) $stored['result_json'], true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(4, $this->tableCount('positions'));
        self::assertSame(0, $this->visibleTrackCount());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracks') . ' WHERE device_id = ' . $this->deviceId . ' AND build_job_id IS NOT NULL')->fetchColumn());
        self::assertSame('idle', $repository->processNextBatch(2, $this->now)->state);
    }

    public function testSyntheticSegmentationUsesMovementConfirmationAndStopHysteresis(): void
    {
        $body = '[
            {"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12},
            {"timestamp":"2026-10-15T12:00:10.000Z","latitude":47.0001,"longitude":12},
            {"timestamp":"2026-10-15T12:00:20.000Z","latitude":47.0006,"longitude":12},
            {"timestamp":"2026-10-15T12:00:30.000Z","latitude":47.0012,"longitude":12},
            {"timestamp":"2026-10-15T12:00:40.000Z","latitude":47.00125,"longitude":12},
            {"timestamp":"2026-10-15T12:00:50.000Z","latitude":47.00125,"longitude":12},
            {"timestamp":"2026-10-15T12:01:20.000Z","latitude":47.00125,"longitude":12}
        ]';
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch($body), $this->now)->status);
        $repository = new PdoTrackRepository($this->pdo, $this->tables);
        $configuration = new TrackRecomputeConfiguration(minimumMovementMeters: 1.0, stoppedSeconds: 20);
        $repository->enqueueRange($this->deviceId, $this->now->modify('-1 hour'), $this->now->modify('+2 hours'), $configuration, $this->now);
        $this->finishCurrentJob($repository->processNextBatch(500, $this->now));

        $query = $this->pdo->query('SELECT state FROM ' . $this->tables->resolve('motion_events') . ' WHERE device_id = ' . $this->deviceId . ' ORDER BY event_at, id');

        self::assertNotFalse($query);

        $events = $query->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(['stopped', 'moving', 'stopped'], $events);
        self::assertSame(1, $this->visibleTrackCount());
        $history = (new PdoPositionReadRepository($this->pdo, $this->tables))->historyForMap($this->deviceId, $this->now->modify('-1 minute'), $this->now->modify('+2 minutes'), 2);
        self::assertSame(['track_start', 'track_end'], array_column($history->boundaries, 'role'));
    }

    public function testMapHistoryReturnsSingleStartAndEndBoundaryAcrossAdjacentAndMultiTrackRanges(): void
    {
        $service = $this->service(new TrackRecomputeConfiguration(minimumMovementMeters: 1.0, stoppedSeconds: 20));
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        // Track 1: 0..60s (stops at 60s), Track 2: 60..120s (shares endpoint with Track 1, stops at 120s),
        // Track 3: 150..180s (separate third track after dwell).
        $items = [];
        foreach ([
            0 => 0,
            10 => 1,
            20 => 2,
            30 => 3,
            40 => 3,
            60 => 3,
            70 => 4,
            80 => 5,
            90 => 6,
            100 => 6,
            120 => 6,
            150 => 7,
            160 => 8,
            170 => 9,
        ] as $second => $offset) {
            $items[] = [
                'timestamp' => $this->now->modify('+' . $second . ' seconds')->format('Y-m-d\TH:i:s.v\Z'),
                'latitude' => 47 + $offset * 0.001,
                'longitude' => 12,
            ];
        }
        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode($items, JSON_THROW_ON_ERROR)), $this->now)->status);
        $finished = $this->finishCurrentJob($tracks->processNextBatch(500, $this->now));
        self::assertSame('published', $finished['result']->state);

        $list = array_reverse($tracks->listPage($this->deviceId)->tracks);
        self::assertCount(3, $list);
        [$t1, $t2, $t3] = $list;
        self::assertNotNull($t1->startAt);
        self::assertNotNull($t1->endAt);
        self::assertNotNull($t2->startAt);
        self::assertNotNull($t2->endAt);
        self::assertNotNull($t3->startAt);
        self::assertNotNull($t3->endAt);
        self::assertSame($t1->endPositionId, $t2->startPositionId);
        self::assertEquals($t1->endAt, $t2->startAt);

        $map = new PdoPositionReadRepository($this->pdo, $this->tables);

        // Single track view of T1 must not include T2's touching track_start at T1.endAt.
        $h1 = $map->historyForMap($this->deviceId, $t1->startAt, $t1->endAt, 50);
        self::assertSame([
            ['position_id' => $t1->startPositionId, 'track_id' => $t1->id, 'role' => 'track_start'],
            ['position_id' => $t1->endPositionId, 'track_id' => $t1->id, 'role' => 'track_end'],
        ], $h1->boundaries);

        // Single track view of T2 must not include T1's touching track_end at T2.startAt.
        $h2 = $map->historyForMap($this->deviceId, $t2->startAt, $t2->endAt, 50);
        self::assertSame([
            ['position_id' => $t2->startPositionId, 'track_id' => $t2->id, 'role' => 'track_start'],
            ['position_id' => $t2->endPositionId, 'track_id' => $t2->id, 'role' => 'track_end'],
        ], $h2->boundaries);

        // Multi-track range covering T1, T2, and T3 returns strictly one earliest start and one latest end.
        $hAll = $map->historyForMap($this->deviceId, $t1->startAt->modify('-1 minute'), $t3->endAt->modify('+1 minute'), 50);
        self::assertSame([
            ['position_id' => $t1->startPositionId, 'track_id' => $t1->id, 'role' => 'track_start'],
            ['position_id' => $t3->endPositionId, 'track_id' => $t3->id, 'role' => 'track_end'],
        ], $hAll->boundaries);
    }

    public function testRecomputingPartOfAnAutomaticTrackKeepsItsEarlierHistory(): void
    {
        $items = [];
        for ($index = 0; $index < 7; ++$index) {
            $items[] = ['timestamp' => $this->now->modify('+' . ($index * 20) . ' minutes')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $index * 0.01, 'longitude' => 12];
        }
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch(json_encode($items, JSON_THROW_ON_ERROR)), $this->now)->status);
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $configuration = new TrackRecomputeConfiguration();
        $tracks->enqueueRange($this->deviceId, $this->now, $this->now->modify('+2 hours'), $configuration, $this->now);
        $tracks->enqueueRange($this->deviceId, $this->now->modify('+1 hour'), $this->now->modify('+2 hours'), $configuration, $this->now);
        $this->finishCurrentJob($tracks->processNextBatch(500, $this->now));
        self::assertSame($this->now->format('c'), $tracks->listPage($this->deviceId)->tracks[0]->startAt?->format('c'));

        self::assertSame('idle', $tracks->processNextBatch(500, $this->now)->state);
        $current = $tracks->listPage($this->deviceId)->tracks;
        self::assertCount(1, $current);
        self::assertSame($this->now->format('c'), $current[0]->startAt?->format('c'));
        self::assertCount(7, $tracks->positions($current[0]->id));
    }

    /** @return iterable<string, array{int}> */
    public static function slowMovementPrefixes(): iterable
    {
        yield 'short movement' => [0];
        yield 'ten-hour slow approach before movement' => [600];
    }

    #[DataProvider('slowMovementPrefixes')]
    public function testSmallStepTrackStartDoesNotDriftAcrossRepeatedRecomputations(int $slowPrefixMinutes): void
    {
        $items = [];
        for ($index = 0; $index < $slowPrefixMinutes; ++$index) {
            $items[] = ['timestamp' => $this->now->modify('+' . $index . ' minutes')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $index * 0.0000007, 'longitude' => 12];
        }
        $movementStart = $this->now->modify('+' . $slowPrefixMinutes . ' minutes');
        for ($index = 0; $index < 60; ++$index) {
            $items[] = ['timestamp' => $movementStart->modify('+' . ($index * 10) . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $slowPrefixMinutes * 0.0000007 + $index * 0.0001, 'longitude' => 12];
        }
        foreach (array_chunk($items, 100) as $batch) {
            self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch(json_encode($batch, JSON_THROW_ON_ERROR)), $this->now)->status);
        }
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $expectedIds = null;
        for ($round = 0; $round < 5; ++$round) {
            $tracks->enqueueRange($this->deviceId, $round === 0 ? $this->now : $movementStart->modify('+5 minutes'), $movementStart->modify('+590 seconds'), new TrackRecomputeConfiguration(), $this->now);
            $result = $tracks->processNextBatch(500, $this->now);
            for ($step = 0; $result->state === 'pending' && $step < 20; ++$step) {
                self::assertLessThanOrEqual(500, $result->processedPoints);
                $result = $tracks->processNextBatch(500, $this->now);
            }
            self::assertSame('published', $result->state);
            $current = $tracks->listPage($this->deviceId)->tracks;
            self::assertCount(1, $current);
            self::assertSame($movementStart->format('c'), $current[0]->startAt?->format('c'));
            $ids = array_map(static fn($point): int => $point->id, $tracks->positions($current[0]->id));
            self::assertCount(60, $ids);
            $expectedIds ??= $ids;
            self::assertSame($expectedIds, $ids);
        }
        self::assertSame($slowPrefixMinutes + 60, $this->tableCount('positions'));
    }

    public function testRecomputeFindsEarlierContextInBoundedStepsAndStopsAtARealGap(): void
    {
        $items = [['timestamp' => $this->now->modify('-2 hours')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 46, 'longitude' => 12]];
        for ($index = 0; $index < 601; ++$index) {
            $items[] = ['timestamp' => $this->now->modify('+' . ($index * 10) . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $index * 0.0001, 'longitude' => 12];
        }
        foreach (array_chunk($items, 100) as $batch) {
            self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch(json_encode($batch, JSON_THROW_ON_ERROR)), $this->now)->status);
        }
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $tracks->enqueueRange($this->deviceId, $this->now->modify('+6000 seconds'), $this->now->modify('+6000 seconds'), new TrackRecomputeConfiguration(), $this->now);
        $first = $tracks->processNextBatch(500, $this->now);
        self::assertSame('pending', $first->state);
        self::assertSame(500, $first->processedPoints);
        self::assertSame(0, $this->tableCount('tracks'));
        $query = $this->pdo->query('SELECT state_json FROM ' . $this->tables->resolve('tracking_recompute_jobs'));
        self::assertNotFalse($query);
        $state = json_decode((string) $query->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertIsArray($state['context_cursor']);
        self::assertFalse($state['context_complete']);
        self::assertSame($this->now->modify('+1000 seconds')->format('Y-m-d H:i:s.v'), $state['context_cursor']['measured_at']);
        $result = $first;
        for ($step = 0; $result->state === 'pending' && $step < 20; ++$step) {
            self::assertLessThanOrEqual(500, $result->processedPoints);
            $result = $tracks->processNextBatch(500, $this->now);
        }
        self::assertSame('published', $result->state);
        $current = $tracks->listPage($this->deviceId)->tracks;
        self::assertCount(1, $current);
        self::assertSame($this->now->format('c'), $current[0]->startAt?->format('c'));
        self::assertCount(601, $tracks->positions($current[0]->id));
        $query = $this->pdo->query('SELECT from_at FROM ' . $this->tables->resolve('tracking_recompute_jobs'));
        self::assertNotFalse($query);
        self::assertSame($this->now->format('Y-m-d H:i:s.v'), $query->fetchColumn());
        self::assertSame(602, $this->tableCount('positions'));
    }

    public function testIncompleteLegacyStateIsExcludedWithoutSupplementingMissingFields(): void
    {
        $items = [];
        for ($index = 0; $index < 4; ++$index) {
            $items[] = ['timestamp' => $this->now->modify('+' . ($index * 10) . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $index * 0.001, 'longitude' => 12];
        }
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch(json_encode($items, JSON_THROW_ON_ERROR)), $this->now)->status);
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $tracks->enqueueRange($this->deviceId, $this->now, $this->now->modify('+30 seconds'), new TrackRecomputeConfiguration(), $this->now);
        $first = $tracks->processNextBatch(2, $this->now);
        self::assertSame('pending', $first->state);
        self::assertNotNull($first->jobId);
        $jobs = $this->tables->resolve('tracking_recompute_jobs');
        $query = $this->pdo->query('SELECT state_json FROM ' . $jobs . ' WHERE id = ' . $first->jobId);
        self::assertNotFalse($query);
        $state = json_decode((string) $query->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        unset($state['context_complete'], $state['context_cursor']);
        $this->pdo->prepare('UPDATE ' . $jobs . ' SET state_json = ? WHERE id = ?')->execute([json_encode($state, JSON_THROW_ON_ERROR), $first->jobId]);

        $excluded = $tracks->processNextBatch(500, $this->now);

        self::assertSame('excluded', $excluded->state);
        self::assertSame('recompute_state', $excluded->error);
        self::assertSame([], $tracks->list($this->deviceId));
        self::assertSame(4, $this->tableCount('positions'));
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracks') . ' WHERE device_id = ' . $this->deviceId . ' AND build_job_id IS NOT NULL')->fetchColumn());
        self::assertSame('idle', $tracks->processNextBatch(500, $this->now)->state);
    }

    public function testStartedSnapshotFinishesBeforeAnOlderReceivedWaitingRequest(): void
    {
        $items = [];
        for ($index = 0; $index < 5; ++$index) {
            $items[] = ['timestamp' => $this->now->modify('+' . ($index * 20) . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $index * 0.001, 'longitude' => 12];
        }
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch(json_encode($items, JSON_THROW_ON_ERROR)), $this->now)->status);
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $configuration = new TrackRecomputeConfiguration();
        $tracks->enqueueRange($this->deviceId, $this->now->modify('+20 seconds'), $this->now->modify('+60 seconds'), $configuration, $this->now);
        $started = $tracks->processNextBatch(2, $this->now);
        self::assertSame('pending', $started->state);
        $tracks->enqueueRange($this->deviceId, $this->now, $this->now->modify('+80 seconds'), $configuration, $this->now->modify('-1 second'));
        $resumed = $tracks->processNextBatch(500, $this->now);
        self::assertSame($started->jobId, $resumed->jobId);
        $resumed = $this->finishCurrentJob($resumed)['result'];
        $published = $tracks->listPage($this->deviceId)->tracks;
        self::assertCount(1, $published);
        self::assertCount(4, $tracks->positions($published[0]->id));
        self::assertSame($this->now->modify('+60 seconds')->format('c'), $published[0]->endAt?->format('c'));

        $waiting = $tracks->processNextBatch(500, $this->now);
        self::assertNotSame($started->jobId, $waiting->jobId);
        $waiting = $this->finishCurrentJob($waiting)['result'];
        $current = $tracks->listPage($this->deviceId)->tracks;
        self::assertCount(1, $current);
        self::assertSame($this->now->format('c'), $current[0]->startAt?->format('c'));
        self::assertCount(5, $tracks->positions($current[0]->id));
    }

    public function testMovingStateStartsItsStopWindowOnlyAfterAStillPoint(): void
    {
        $points = [];
        foreach ([47.0, 47.001, 47.002, 47.003, 47.003, 47.003, 47.003] as $index => $latitude) {
            $points[] = ['timestamp' => $this->now->modify('+' . ($index * 10) . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => $latitude, 'longitude' => 12];
        }
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch(json_encode($points, JSON_THROW_ON_ERROR)), $this->now)->status);
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $tracks->enqueueRange($this->deviceId, $this->now, $this->now->modify('+1 minute'), new TrackRecomputeConfiguration(stoppedSeconds: 20), $this->now);
        $query = $this->pdo->prepare('SELECT state_json FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE id = ?');
        foreach ([[3, 'moving'], [1, 'moving'], [1, 'possibly_stopped'], [1, 'possibly_stopped']] as [$batchSize, $motionState]) {
            $result = $tracks->processNextBatch($batchSize, $this->now);
            self::assertSame('pending', $result->state);
            $query->execute([$result->jobId]);
            $raw = $query->fetchColumn();
            self::assertIsString($raw);
            $state = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            self::assertIsArray($state);
            self::assertSame($motionState, $state['motion_state']);
        }
        $this->finishCurrentJob($tracks->processNextBatch(500, $this->now));
        $query = $this->pdo->query('SELECT state, event_at FROM ' . $this->tables->resolve('motion_events') . ' ORDER BY event_at, id');
        self::assertNotFalse($query);
        self::assertSame([
            ['state' => 'stopped', 'event_at' => '2026-10-15 12:00:00.000'],
            ['state' => 'moving', 'event_at' => '2026-10-15 12:00:20.000'],
            ['state' => 'stopped', 'event_at' => '2026-10-15 12:01:00.000'],
        ], $query->fetchAll(PDO::FETCH_ASSOC));
        self::assertSame(1, $this->visibleTrackCount());
    }

    public function testEndOfAvailableMovingDataDoesNotInventAStoppedEvent(): void
    {
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12},{"timestamp":"2026-10-15T12:00:10.000Z","latitude":47.01,"longitude":12},{"timestamp":"2026-10-15T12:00:20.000Z","latitude":47.02,"longitude":12}]';
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch($body), $this->now)->status);
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $tracks->enqueueRange($this->deviceId, $this->now, $this->now->modify('+1 minute'), new TrackRecomputeConfiguration(), $this->now);
        $this->finishCurrentJob($tracks->processNextBatch(500, $this->now));
        $events = $this->pdo->query('SELECT state FROM ' . $this->tables->resolve('motion_events') . ' WHERE build_job_id IS NULL ORDER BY event_at, id');
        self::assertNotFalse($events);
        self::assertSame(['stopped', 'moving'], $events->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testMeasurementsBefore1970UseTheirActualMillisecondSpacing(): void
    {
        $body = '[{"timestamp":"1969-12-31T23:59:58.999Z","latitude":47,"longitude":12},{"timestamp":"1969-12-31T23:59:59.000Z","latitude":47.01,"longitude":12},{"timestamp":"1969-12-31T23:59:59.001Z","latitude":47.02,"longitude":12}]';
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch($body), $this->now)->status);
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $tracks->enqueueRange($this->deviceId, new DateTimeImmutable('1969-12-31T23:59:58.000Z'), new DateTimeImmutable('1970-01-01T00:00:00.000Z'), new TrackRecomputeConfiguration(maximumGapSeconds: 1), $this->now);
        $this->finishCurrentJob($tracks->processNextBatch(500, $this->now));
        self::assertCount(1, $tracks->listPage($this->deviceId)->tracks);
        $events = $this->pdo->query('SELECT state FROM ' . $this->tables->resolve('motion_events') . ' WHERE build_job_id IS NULL ORDER BY event_at, id');
        self::assertNotFalse($events);
        self::assertSame(['stopped', 'moving'], $events->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function boundaryMeasurementTimes(): iterable
    {
        yield 'first representable year' => ['0000-01-01T00:00:00.000Z', '0000-01-01 00:00:00.000', '0000-01-01 01:00:00.000'];
        yield 'last representable year' => ['9999-12-31T23:59:59.999Z', '9999-12-31 22:59:59.999', '9999-12-31 23:59:59.999'];
    }

    #[DataProvider('boundaryMeasurementTimes')]
    public function testRecomputeBufferCannotRejectAStorableMeasurement(string $timestamp, string $expectedFrom, string $expectedTo): void
    {
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $service = new IngestService(new PdoPositionRepository($this->pdo, $this->tables, recomputeEnqueueHook: $tracks->enqueueForIngest(...)));
        $body = json_encode([['timestamp' => $timestamp, 'latitude' => 47, 'longitude' => 12]], JSON_THROW_ON_ERROR);
        self::assertSame(200, $service->ingest($this->token, self::positionBatch($body), $this->now)->status);
        self::assertSame(1, $this->tableCount('positions'));
        $query = $this->pdo->query('SELECT from_at, to_at FROM ' . $this->tables->resolve('tracking_recompute_jobs'));
        self::assertNotFalse($query);
        self::assertSame(['from_at' => $expectedFrom, 'to_at' => $expectedTo], $query->fetch(PDO::FETCH_ASSOC));
    }

    public function testRecomputeDoesNotDeadlockWithOwnerDeletion(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for the recompute concurrency test.');
        }
        $config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12},{"timestamp":"2026-10-15T12:00:10.000Z","latitude":47.01,"longitude":12},{"timestamp":"2026-10-15T12:00:20.000Z","latitude":47.02,"longitude":12}]';
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch($body), $this->now)->status);
        (new PdoTrackRepository($this->pdo, $this->tables))->enqueueRange($this->deviceId, $this->now, $this->now->modify('+1 minute'), new TrackRecomputeConfiguration(), $this->now);
        $resultFile = tempnam(sys_get_temp_dir(), 'tracking-recompute-concurrency-');
        self::assertIsString($resultFile);
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $this->pdo->beginTransaction();
        $accounts->lockUserForUpdate($this->ownerId);
        $deviceLock = $this->pdo->prepare('SELECT id FROM ' . $this->tables->resolve('devices') . ' WHERE id = ? FOR UPDATE');
        $deviceLock->execute([$this->deviceId]);
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->pdo->rollBack();
            unlink($resultFile);
            throw new \RuntimeException('Could not fork recompute worker.');
        }
        if ($pid === 0) {
            try {
                $pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
                $result = (new PdoTrackRepository($pdo, $this->tables))->processNextBatch(500, $this->now);
                file_put_contents($resultFile, $result->state);
            } catch (\Throwable $error) {
                file_put_contents($resultFile, $error::class . ':' . $error->getMessage());
            }
            $deadline = microtime(true) + 30;
            while (!is_file($resultFile . '.release') && microtime(true) < $deadline) {
                usleep(1000);
            }
            exit(0);
        }
        try {
            $waiting = false;
            $deadline = microtime(true) + 15;
            do {
                $query = $this->pdo->query('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID()');
                self::assertNotFalse($query);
                foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $sql) {
                    if (is_string($sql) && (str_contains($sql, $this->tables->resolve('devices')) || str_contains($sql, 'INSERT INTO ' . $this->tables->resolve('motion_events')) || str_contains($sql, 'INSERT INTO ' . $this->tables->resolve('tracks')))) {
                        $waiting = true;
                        break;
                    }
                }
                if (!$waiting) {
                    usleep(10000);
                }
            } while (!$waiting && microtime(true) < $deadline);
            self::assertTrue($waiting, 'Recompute must reach the held device lock.');
            $accounts->deleteUserAggregate($this->ownerId);
            $this->pdo->commit();
            $deadline = microtime(true) + 15;
            do {
                $completed = file_get_contents($resultFile);
                if ($completed === '') {
                    usleep(10000);
                }
            } while ($completed === '' && microtime(true) < $deadline);
            self::assertSame('skipped', $completed);
            $database = $this->pdo->query('SELECT DATABASE()');
            self::assertNotFalse($database);
            $scope = $database->fetchColumn();
            self::assertIsString($scope);
            $name = 'tracking-device:' . substr(hash('sha256', $scope . "\0" . $this->tables->resolve('devices') . "\0" . $this->deviceId), 0, 48);
            $lock = $this->pdo->prepare('SELECT IS_FREE_LOCK(?)');
            $lock->execute([$name]);
            self::assertSame(1, (int) $lock->fetchColumn(), 'Early return must release the claim while the child session is still alive.');
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            touch($resultFile . '.release');
            $status = 0;
            pcntl_waitpid($pid, $status);
            $result = file_get_contents($resultFile);
            unlink($resultFile);
            unlink($resultFile . '.release');
            $this->pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
        }
        self::assertSame('skipped', $result);
        self::assertNull((new PdoAccountStore($this->pdo, $this->tables))->findUserById($this->ownerId));
    }

    public function testExcludedDeviceHeadDoesNotBlockAnotherDeviceAndLaterJobsStayOrdered(): void
    {
        $devices = $this->tables->resolve('devices');
        $this->pdo->prepare('INSERT INTO ' . $devices . ' (public_id, owner_user_id, device_type_id, name, description, created_at, updated_at) VALUES (?, ?, NULL, ?, NULL, ?, ?)')->execute([
            (new PublicIdGenerator())->generate('dev_'),
            $this->ownerId,
            'Second queue device',
            $this->now->format('Y-m-d H:i:s.v'),
            $this->now->format('Y-m-d H:i:s.v'),
        ]);
        $otherDeviceId = (int) $this->pdo->lastInsertId();
        $repository = new PdoTrackRepository($this->pdo, $this->tables);
        $configuration = new TrackRecomputeConfiguration();
        $repository->enqueueRange($this->deviceId, $this->now->modify('-3 hours'), $this->now->modify('-2 hours'), $configuration, $this->now);
        $repository->enqueueRange($this->deviceId, $this->now->modify('-1 hour'), $this->now, $configuration, $this->now);
        $repository->enqueueRange($otherDeviceId, $this->now->modify('-2 hours'), $this->now->modify('-1 hour'), $configuration, $this->now);
        $jobs = $this->tables->resolve('tracking_recompute_jobs');
        $firstJob = $this->pdo->query('SELECT id FROM ' . $jobs . ' WHERE device_id = ' . $this->deviceId . ' ORDER BY created_at, id LIMIT 1');
        self::assertNotFalse($firstJob);
        $firstJobId = (int) $firstJob->fetchColumn();
        $this->pdo->prepare('UPDATE ' . $jobs . ' SET state = \'pending\', state_json = \'{}\' WHERE id = ?')->execute([$firstJobId]);

        self::assertSame('excluded', $repository->processNextBatch(500, $this->now->modify('+1 second'))->state);
        $other = $repository->processNextBatch(500, $this->now->modify('+2 seconds'), [$this->deviceId]);
        $this->finishCurrentJob($other, now: $this->now->modify('+2 seconds'), skipDeviceIds: [$this->deviceId]);
        $otherState = $this->pdo->prepare('SELECT state FROM ' . $jobs . ' WHERE device_id = ?');
        $otherState->execute([$otherDeviceId]);
        self::assertSame('published', $otherState->fetchColumn());
        $laterState = $this->pdo->prepare('SELECT state FROM ' . $jobs . ' WHERE device_id = ? ORDER BY created_at DESC, id DESC LIMIT 1');
        $laterState->execute([$this->deviceId]);
        self::assertSame('pending', $laterState->fetchColumn());
    }

    /** @return iterable<string,array{int}> */
    public static function retryBatchSizes(): iterable
    {
        yield 'large retry batch' => [500];
        yield 'small retry batch' => [1];
    }

    #[DataProvider('retryBatchSizes')]
    public function testFailedBatchKeepsDeviceClaimThroughFailureRecordingAndAllowsRetryAfterRelease(int $retryBatchSize): void
    {
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12},{"timestamp":"2026-10-15T12:00:10.000Z","latitude":47.01,"longitude":12},{"timestamp":"2026-10-15T12:00:20.000Z","latitude":47.02,"longitude":12}]';
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch($body), $this->now)->status);
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $tracks->enqueueRange($this->deviceId, $this->now, $this->now->modify('+1 minute'), new TrackRecomputeConfiguration(), $this->now);
        $jobs = $this->tables->resolve('tracking_recompute_jobs');
        $trigger = $this->tables->prefix() . 'retryable_track_write_failure';
        $this->pdo->exec('CREATE TRIGGER ' . $trigger . ' BEFORE INSERT ON ' . $this->tables->resolve('track_positions') . " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic retryable failure'");
        $config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $failingConnection = new class ($config['dsn'], $config['user'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]) extends PDO {
            public ?Closure $afterRollback = null;

            public function rollBack(): bool
            {
                $result = parent::rollBack();
                if ($this->afterRollback !== null) {
                    $callback = $this->afterRollback;
                    $this->afterRollback = null;
                    $callback();
                }
                return $result;
            }
        };
        $failingConnection->exec("SET time_zone = '+00:00'");
        $failingConnection->afterRollback = function () use ($trigger, $tracks, $retryBatchSize): void {
            // The device claim also covers failure recording after rollback.
            try {
                self::assertSame('idle', $tracks->processNextBatch($retryBatchSize, $this->now->modify('+1 second'))->state);
            } finally {
                $this->pdo->exec('DROP TRIGGER ' . $trigger);
            }
        };
        self::assertSame('failed', (new PdoTrackRepository($failingConnection, $this->tables))->processNextBatch(500, $this->now)->state);
        $retry = $tracks->processNextBatch($retryBatchSize, $this->now->modify('+1 second'));
        self::assertSame('pending', $retry->state);
        self::assertSame(min(3, $retryBatchSize), $retry->processedPoints);
        $query = $this->pdo->query('SELECT state, error_message, attempt_count, updated_at FROM ' . $jobs);
        self::assertNotFalse($query);
        self::assertSame(['state' => 'pending', 'error_message' => null, 'attempt_count' => 2, 'updated_at' => $this->now->modify('+1 second')->format('Y-m-d H:i:s.v')], $query->fetch(PDO::FETCH_ASSOC));
        $finished = $this->finishCurrentJob($retry, $retryBatchSize, $this->now->modify('+2 seconds'));
        self::assertSame(3, $finished['processed']);
        self::assertSame(1, $this->visibleTrackCount());
    }

    public function testUnavailableDeviceClaimIsAnInfrastructureErrorWithoutJobMutation(): void
    {
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $tracks->enqueueRange($this->deviceId, $this->now, $this->now->modify('+1 minute'), new TrackRecomputeConfiguration(), $this->now);
        $jobs = $this->tables->resolve('tracking_recompute_jobs');
        $query = $this->pdo->query('SELECT * FROM ' . $jobs);
        self::assertNotFalse($query);
        $before = $query->fetchAll(PDO::FETCH_ASSOC);
        $config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $connection = new class ($config['dsn'], $config['user'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]) extends PDO {
            /** @param array<int, mixed> $options */
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                return parent::prepare($query === 'SELECT GET_LOCK(:name, 0)' ? 'SELECT NULL WHERE :name IS NOT NULL' : $query, $options);
            }
        };
        try {
            (new PdoTrackRepository($connection, $this->tables))->processNextBatch(500, $this->now);
            self::fail('Unavailable lock must not be reported as a processed or failed job.');
        } catch (TrackException $error) {
            self::assertSame('recompute_lock', $error->reason);
        }
        $query = $this->pdo->query('SELECT * FROM ' . $jobs);
        self::assertNotFalse($query);
        self::assertSame($before, $query->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return iterable<string,array{string,string}> */
    public static function invalidMergeTargets(): iterable
    {
        yield 'unpublished build' => ['hidden', 'track_not_found'];
        yield 'same track again' => ['self', 'merge_tracks'];
    }

    #[DataProvider('invalidMergeTargets')]
    public function testMergeRequiresAnotherVisibleTrack(string $target, string $reason): void
    {
        $this->insertHiddenBuild();
        $tracks = $this->tables->resolve('tracks');
        $query = $this->pdo->query('SELECT id, public_id FROM ' . $tracks . ' LIMIT 1');
        self::assertNotFalse($query);
        $hidden = $query->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($hidden);
        $visiblePublicId = (new PublicIdGenerator())->generate('trp_');
        $this->pdo->prepare('INSERT INTO ' . $tracks . ' (public_id, device_id, start_position_id, end_position_id, start_at, end_at, status, detection_method, algorithm_version, revision, manually_edited, build_job_id, created_at, updated_at) SELECT ?, device_id, start_position_id, end_position_id, start_at, end_at, status, detection_method, algorithm_version, revision, manually_edited, NULL, created_at, updated_at FROM ' . $tracks . ' WHERE id = ?')->execute([$visiblePublicId, $hidden['id']]);
        $visibleId = (int) $this->pdo->lastInsertId();
        $trackPositions = $this->tables->resolve('track_positions');
        $this->pdo->prepare('INSERT INTO ' . $trackPositions . ' (track_id, position_id, position_order) SELECT ?, position_id, position_order FROM ' . $trackPositions . ' WHERE track_id = ?')->execute([$visibleId, $hidden['id']]);
        try {
            $this->applyAdjustment(new PdoTrackRepository($this->pdo, $this->tables), $visibleId, $this->deviceId, $this->ownerId, 'merge', ['track_ids' => [$target === 'hidden' ? $hidden['public_id'] : $visiblePublicId]], $this->now, 1);
            self::fail('A merge without another visible track must be rejected.');
        } catch (TrackException $error) {
            self::assertSame($reason, $error->reason);
        }
        self::assertSame(2, $this->tableCount('tracks'));
        self::assertSame(0, $this->tableCount('track_adjustments'));
        self::assertSame(2, $this->scalarCount('tracks', 'status', 'provisional'));
    }

    /** @return iterable<string,array{string}> */
    public static function unavailableAdjustmentTracks(): iterable
    {
        yield 'hidden' => ['hidden'];
        yield 'invalid' => ['invalid'];
        yield 'superseded' => ['superseded'];
    }

    #[DataProvider('unavailableAdjustmentTracks')]
    public function testAdjustmentRechecksThatTheLockedTrackIsStillCurrent(string $state): void
    {
        $this->insertHiddenBuild();
        $tracks = $this->tables->resolve('tracks');
        if ($state !== 'hidden') {
            $this->pdo->prepare('UPDATE ' . $tracks . ' SET build_job_id = NULL, status = ?')->execute([$state]);
        }
        $id = $this->scalar('tracks', 'id');
        self::assertIsInt($id);
        try {
            $this->applyAdjustment(new PdoTrackRepository($this->pdo, $this->tables), $id, $this->deviceId, $this->ownerId, 'invalidate', [], $this->now, 1);
            self::fail('A no-longer-current track must not be changed.');
        } catch (TrackException $error) {
            self::assertSame('track_not_found', $error->reason);
        }
        self::assertSame(0, $this->tableCount('track_adjustments'));
        self::assertSame(1, $this->scalar('tracks', 'revision'));
    }

    public function testWaitingTrackAdjustmentRejectsARevokedGrant(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required for the track permission concurrency test.');
        }
        $config = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database fixture.');
        }
        $this->insertHiddenBuild();
        $this->pdo->exec('UPDATE ' . $this->tables->resolve('tracks') . ' SET build_job_id = NULL');
        $publicId = $this->scalar('tracks', 'public_id');
        self::assertIsString($publicId);
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $grantee = $accounts->createPendingUser('track-editor@example.test', 'test-hash', 'de', $this->now);
        $accounts->activateUser($grantee->id, $this->now);
        $sharing = new PdoSharingRepository($this->pdo, $this->tables);
        $grant = $sharing->insertGrant($this->ownerId, $grantee->id, 'device', $this->deviceId, 'manage', $this->now);
        $resultFile = tempnam(sys_get_temp_dir(), 'tracking-adjustment-concurrency-');
        self::assertIsString($resultFile);
        $this->pdo->beginTransaction();
        $accounts->lockUserForUpdate($this->ownerId);
        $accounts->lockUserForUpdate($grantee->id);
        $pid = pcntl_fork();
        if ($pid === -1) {
            $this->pdo->rollBack();
            unlink($resultFile);
            throw new \RuntimeException('Could not fork track adjustment worker.');
        }
        if ($pid === 0) {
            try {
                $pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
                $access = new AccessPolicy(new PdoAccessRepository($pdo, $this->tables));
                $deviceRepository = new PdoDeviceRepository($pdo, $this->tables);
                $devices = new DeviceService($deviceRepository, $access, new PdoAccountStore($pdo, $this->tables), new DeviceDeletionService($deviceRepository), new LimitsConfig(100, 100), new FrozenClock($this->now));
                (new TrackService($devices, $access, new PdoTrackRepository($pdo, $this->tables)))->applyAdjustment($grantee->id, $this->deviceId, $publicId, 'invalidate', [], $this->now, 1);
                file_put_contents($resultFile, 'accepted');
            } catch (TrackException $error) {
                file_put_contents($resultFile, $error->reason);
            } catch (\Throwable $error) {
                file_put_contents($resultFile, $error::class);
            }
            $deadline = microtime(true) + 30;
            while (!is_file($resultFile . '.release') && microtime(true) < $deadline) {
                usleep(1000);
            }
            exit(0);
        }
        try {
            $waiting = false;
            $deadline = microtime(true) + 15;
            do {
                $query = $this->pdo->query('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID()');
                self::assertNotFalse($query);
                foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $sql) {
                    if (is_string($sql) && str_contains($sql, $this->tables->resolve('users')) && str_contains($sql, 'FOR UPDATE')) {
                        $waiting = true;
                        break;
                    }
                }
                if (!$waiting) {
                    usleep(10000);
                }
            } while (!$waiting && microtime(true) < $deadline);
            self::assertTrue($waiting, 'Adjustment must reach the held user lock after its initial permission check.');
            $sharing->revokeGrant($grant->id, $this->ownerId, $this->now);
            $this->pdo->commit();
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            touch($resultFile . '.release');
            $status = 0;
            pcntl_waitpid($pid, $status);
            $result = file_get_contents($resultFile);
            unlink($resultFile);
            unlink($resultFile . '.release');
            $this->pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
        }
        self::assertSame('forbidden', $result);
        self::assertSame(0, $this->tableCount('track_adjustments'));
        self::assertSame(1, $this->scalar('tracks', 'revision'));
    }

    public function testMapHistoryUsesARepeatableReadSnapshotAndReturnsReductionMetadata(): void
    {
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12}]'), $this->now)->status);
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:01:00.000Z","latitude":47.001,"longitude":12}]'), $this->now)->status);
        $limitedReader = new PdoPositionReadRepository($this->pdo, $this->tables, 1);
        $this->expectException(\TrackingPlatform\Positions\PositionReadException::class);
        $limitedReader->historyForMap($this->deviceId, $this->now->modify('-1 minute'), $this->now->modify('+2 minutes'), 2);
    }

    public function testMapHistoryUsesARepeatableReadSnapshotAndReturnsReductionMetadataWithDefaultLimit(): void
    {
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12}]'), $this->now)->status);
        $reader = new PdoPositionReadRepository($this->pdo, $this->tables);
        $page = $reader->historyForMap($this->deviceId, $this->now->modify('-1 minute'), $this->now->modify('+1 minute'), 2);
        self::assertSame(1, $page->sourceCount);
        self::assertFalse($page->reduced);
        self::assertFalse($this->pdo->inTransaction());
    }

    /** @param array<string, mixed> $details */
    private function applyAdjustment(PdoTrackRepository $tracks, int $trackId, int $deviceId, int $userId, string $action, array $details, DateTimeImmutable $now, ?int $expectedRevision = null): ?TrackRecord
    {
        $query = $this->pdo->prepare('SELECT public_id, revision FROM ' . $this->tables->resolve('tracks') . ' WHERE id = ?');
        $query->execute([$trackId]);
        $source = $query->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($source);
        self::assertIsString($source['public_id']);
        self::assertIsInt($source['revision']);
        if ($action === 'merge' && isset($details['track_ids'])) {
            $ids = $details['track_ids'];
            self::assertIsArray($ids);
            $details['track_sources'] = [];
            foreach ($ids as $id) {
                if (!is_int($id) && !is_string($id)) {
                    self::fail('Expected a synthetic source identifier.');
                }
                $numeric = is_int($id) || preg_match('/^[1-9][0-9]*$/D', $id) === 1;
                $query = $this->pdo->prepare('SELECT revision FROM ' . $this->tables->resolve('tracks') . ' WHERE ' . ($numeric ? 'id' : 'public_id') . ' = ?');
                $query->execute([$id]);
                $revision = $query->fetchColumn();
                if ($revision !== false) {
                    self::assertIsInt($revision);
                }
                $details['track_sources'][] = ['id' => $id, 'revision' => $revision === false ? 1 : $revision];
            }
            unset($details['track_ids']);
        }
        $result = $tracks->applyAdjustment($trackId, $deviceId, $userId, $action, $details, $now, $expectedRevision ?? $source['revision']);
        if ($result->createdTrackIds === []) {
            return null;
        }
        $track = $tracks->find($deviceId, $result->createdTrackIds[0]);
        self::assertNotNull($track);
        return $track;
    }

    public function testStartAnchorIsPreservedAndLongStationaryDwellRefreshesAnchor(): void
    {
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $ingestNow = $this->now->modify('+2 hours');
        $service = new IngestService(
            new PdoPositionRepository($this->pdo, $this->tables, recomputeEnqueueHook: $tracks->enqueueForIngest(...)),
            clock: new FrozenClock($ingestNow),
        );

        $items = [];
        for ($seconds = 0; $seconds <= 1200; $seconds += 60) {
            $items[] = [
                'timestamp' => $this->now->modify('+' . $seconds . ' seconds')->format('Y-m-d\TH:i:s.v\Z'),
                'latitude' => 47.0,
                'longitude' => 12.0,
            ];
        }
        foreach ([1210 => 47.0001, 1220 => 47.0002, 1230 => 47.0003, 1240 => 47.0004, 1250 => 47.0005, 1260 => 47.0006, 1270 => 47.0007, 1280 => 47.0008, 1290 => 47.0009, 1300 => 47.0010, 1950 => 47.0010] as $seconds => $latitude) {
            $items[] = [
                'timestamp' => $this->now->modify('+' . $seconds . ' seconds')->format('Y-m-d\TH:i:s.v\Z'),
                'latitude' => $latitude,
                'longitude' => 12.0,
            ];
        }

        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode($items, JSON_THROW_ON_ERROR)), $ingestNow)->status);
        $finished = $this->finishCurrentJob($tracks->processNextBatch(500, $ingestNow), now: $ingestNow);
        self::assertSame('published', $finished['result']->state);

        $visible = $tracks->list($this->deviceId);
        self::assertCount(1, $visible);
        self::assertSame('provisional', $visible[0]->status);
        self::assertNull($this->progress()['open_track_id']);
        self::assertSame($this->now->modify('+1200 seconds')->format('c'), $visible[0]->startAt?->format('c'));
        self::assertSame($this->now->modify('+1950 seconds')->format('c'), $visible[0]->endAt?->format('c'));
        self::assertCount(12, $tracks->positions($visible[0]->id));
    }

    public function testPerDeviceTrackConfigurationAppliesForwardOnlyWithoutRetroactiveRecompute(): void
    {
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $configRepo = new PdoDeviceTrackConfigurationRepository($this->pdo, $this->tables);
        $ingestNow = $this->now->modify('+2 hours');
        $service = new IngestService(
            new PdoPositionRepository($this->pdo, $this->tables, recomputeEnqueueHook: $tracks->enqueueForIngest(...)),
            clock: new FrozenClock($ingestNow),
        );

        $track1Points = [];
        for ($index = 0; $index <= 12; ++$index) {
            $track1Points[] = [
                'timestamp' => $this->now->modify('+' . ($index * 10) . ' seconds')->format('Y-m-d\TH:i:s.v\Z'),
                'latitude' => 47.0 + $index * 0.0001,
                'longitude' => 12.0,
            ];
        }
        foreach ([130 => 47.0013, 370 => 47.0013, 380 => 47.0018, 390 => 47.0023, 400 => 47.0028, 410 => 47.0028, 1100 => 47.0028] as $seconds => $latitude) {
            $track1Points[] = [
                'timestamp' => $this->now->modify('+' . $seconds . ' seconds')->format('Y-m-d\TH:i:s.v\Z'),
                'latitude' => $latitude,
                'longitude' => 12.0,
            ];
        }

        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode($track1Points, JSON_THROW_ON_ERROR)), $ingestNow)->status);
        $this->finishCurrentJob($tracks->processNextBatch(500, $ingestNow), now: $ingestNow);

        $afterTrack1 = $tracks->list($this->deviceId);
        self::assertCount(1, $afterTrack1);
        $track1Id = $afterTrack1[0]->id;
        $track1Positions = $tracks->positions($track1Id);
        self::assertCount(20, $track1Positions);
        self::assertSame('provisional', $afterTrack1[0]->status);
        self::assertNull($this->progress()['open_track_id']);

        $configRepo->save($this->deviceId, 120, 25.0, 150.0, $ingestNow);
        self::assertSame(1, $this->jobCount(), 'Updating track configuration must not enqueue a recompute job.');

        $track2Points = [];
        foreach ([1200 => 47.0032, 1210 => 47.0036, 1220 => 47.0046, 1230 => 47.0046, 1380 => 47.0046, 1390 => 47.0056, 1400 => 47.0066, 1410 => 47.0076] as $seconds => $latitude) {
            $track2Points[] = [
                'timestamp' => $this->now->modify('+' . $seconds . ' seconds')->format('Y-m-d\TH:i:s.v\Z'),
                'latitude' => $latitude,
                'longitude' => 12.0,
            ];
        }
        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode($track2Points, JSON_THROW_ON_ERROR)), $ingestNow)->status);
        $this->finishCurrentJob($tracks->processNextBatch(500, $ingestNow), now: $ingestNow);

        $afterTrack2 = $tracks->list($this->deviceId);
        self::assertCount(3, $afterTrack2);
        self::assertSame($track1Id, $afterTrack2[2]->id);
        self::assertCount(20, $tracks->positions($track1Id));
        self::assertSame('provisional', $afterTrack2[1]->status);
        self::assertCount(6, $tracks->positions($afterTrack2[1]->id));
        self::assertSame($afterTrack2[0]->id, $this->progress()['open_track_id']);

        $configRepo->save($this->deviceId, 60, 25.0, 150.0, $ingestNow);
        $closeOpenTrack = [
            ['timestamp' => $this->now->modify('+1420 seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47.0076, 'longitude' => 12.0],
            ['timestamp' => $this->now->modify('+1490 seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47.0076, 'longitude' => 12.0],
        ];
        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode($closeOpenTrack, JSON_THROW_ON_ERROR)), $ingestNow)->status);
        $this->finishCurrentJob($tracks->processNextBatch(500, $ingestNow), now: $ingestNow);

        $afterOpenClose = $tracks->list($this->deviceId);
        self::assertCount(3, $afterOpenClose);
        self::assertNull($this->progress()['open_track_id']);
        self::assertSame($track1Id, $afterOpenClose[2]->id);
        self::assertCount(20, $tracks->positions($track1Id));

        $latePoint = [
            ['timestamp' => $this->now->modify('+1215 seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47.0041, 'longitude' => 12.0],
        ];
        self::assertSame(200, $service->ingest($this->token, self::positionBatch(json_encode($latePoint, JSON_THROW_ON_ERROR)), $ingestNow)->status);
        $this->finishCurrentJob($tracks->processNextBatch(500, $ingestNow), now: $ingestNow);

        $afterLateRepair = $tracks->list($this->deviceId);
        self::assertCount(3, $afterLateRepair);
        self::assertNull($this->progress()['open_track_id']);
        self::assertSame($track1Id, $afterLateRepair[2]->id);
        self::assertCount(20, $tracks->positions($track1Id));
        self::assertCount(7, $tracks->positions($afterLateRepair[1]->id));
    }

    private function service(?TrackRecomputeConfiguration $configuration = null): IngestService
    {
        $enqueue = null;
        if ($configuration !== null) {
            $tracks = new PdoTrackRepository($this->pdo, $this->tables);
            $enqueue = function (int $deviceId, array $items, DateTimeImmutable $receivedAt) use ($tracks, $configuration): void {
                $typed = [];
                foreach ($items as $item) {
                    if (!$item instanceof PositionValidationResult) {
                        throw new \LogicException('Unexpected test position.');
                    }
                    $typed[] = $item;
                }
                $tracks->enqueueForIngest($deviceId, $typed, $receivedAt, $configuration);
            };
        }
        return new IngestService(new PdoPositionRepository($this->pdo, $this->tables, recomputeEnqueueHook: $enqueue), clock: new FrozenClock($this->now));
    }

    /** @return array<string, mixed> */
    private function routeDerivationSnapshot(PdoTrackRepository $tracks): array
    {
        $derived = [];
        foreach ($tracks->list($this->deviceId) as $track) {
            $derived[] = ['start' => $track->startAt?->format('c'), 'end' => $track->endAt?->format('c'), 'status' => $track->status, 'points' => array_map(static fn($point): string => $point->measuredAt->format('Y-m-d H:i:s.v'), $tracks->positions($track->id))];
        }
        $events = $this->pdo->prepare('SELECT event_at, state, source, detection_method, algorithm_version, details_json FROM ' . $this->tables->resolve('motion_events') . ' WHERE device_id = ? AND build_job_id IS NULL ORDER BY event_at, state');
        $events->execute([$this->deviceId]);
        $progress = $this->progress();
        self::assertIsString($progress['state_json']);
        $state = json_decode($progress['state_json'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        $state['has_open_track'] = $state['current_track_id'] !== null;
        $state['has_start_event'] = $state['current_start_event_id'] !== null;
        unset($state['current_track_id'], $state['current_start_event_id']);
        foreach (['previous', 'movement_anchor', 'stop_anchor'] as $key) {
            if (is_array($state[$key])) {
                unset($state[$key]['id']);
            }
        }
        return ['tracks' => $derived, 'events' => $events->fetchAll(PDO::FETCH_ASSOC), 'motion' => $state];
    }

    /** @return array<string, mixed> */
    private function progress(): array
    {
        $query = $this->pdo->prepare('SELECT * FROM ' . $this->tables->resolve('tracking_device_progress') . ' WHERE device_id = ?');
        $query->execute([$this->deviceId]);
        $progress = $query->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($progress);
        return $progress;
    }

    /** @param list<int> $skipDeviceIds
     *  @return array{result:TrackRecomputeProcessResult,processed:int}
     */
    private function finishCurrentJob(TrackRecomputeProcessResult $initial, int $limit = 500, ?DateTimeImmutable $now = null, array $skipDeviceIds = []): array
    {
        $result = $initial;
        $processed = $result->processedPoints;
        $jobId = $result->jobId;
        self::assertNotNull($jobId);
        for ($step = 0; $result->hasPendingWork() && $step < 200; ++$step) {
            $result = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch($limit, $now ?? $this->now, $skipDeviceIds);
            self::assertSame($jobId, $result->jobId);
            if ($result->state === 'failed') {
                $failure = $this->pdo->prepare('SELECT state, error_message, publication_ready, publication_state_json FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE id = ?');
                $failure->execute([$jobId]);
                self::fail('Job failed while draining: ' . json_encode($failure->fetch(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR));
            }
            $processed += $result->processedPoints;
        }
        self::assertSame('published', $result->state);
        return ['result' => $result, 'processed' => $processed];
    }

    /** @return array{result:TrackRecomputeProcessResult,processed:int} */
    private function finishPublicationCycle(TrackRecomputeProcessResult $initial, int $limit = 500, ?DateTimeImmutable $now = null): array
    {
        $result = $initial;
        $processed = $result->processedPoints;
        $jobId = $result->jobId;
        self::assertNotNull($jobId);
        $publication = $this->pdo->prepare('SELECT publication_state_json FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE id = ?');
        for ($step = 0; $result->hasPendingWork() && $step < 100; ++$step) {
            $publication->execute([$jobId]);
            if ($publication->fetchColumn() === null) {
                return ['result' => $result, 'processed' => $processed];
            }
            $result = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch($limit, $now ?? $this->now);
            self::assertSame($jobId, $result->jobId);
            if ($result->state === 'failed') {
                $failure = $this->pdo->prepare('SELECT state, error_message, publication_ready, publication_state_json FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE id = ?');
                $failure->execute([$jobId]);
                self::fail('Publication failed while draining: ' . json_encode($failure->fetch(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR));
            }
            $processed += $result->processedPoints;
        }
        $publication->execute([$jobId]);
        self::assertNull($publication->fetchColumn());
        return ['result' => $result, 'processed' => $processed];
    }

    private function tableCount(string $table): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve($table) . ' WHERE device_id = ' . $this->deviceId);
        if ($statement === false) {
            self::fail('The count query failed.');
        }
        return (int) $statement->fetchColumn();
    }

    private function scalar(string $table, string $column): string|int|bool|null
    {
        $statement = $this->pdo->query('SELECT ' . $column . ' FROM ' . $this->tables->resolve($table) . ($table === 'devices' ? ' WHERE id = ' . $this->deviceId : ($table === 'device_tokens' ? ' WHERE id = ' . $this->tokenId : ' WHERE device_id = ' . $this->deviceId)) . ' ORDER BY id DESC LIMIT 1');
        self::assertNotFalse($statement);
        $value = $statement->fetchColumn();
        if ($value !== null && !is_scalar($value)) {
            self::fail('The database value is not scalar.');
        }
        return $value;
    }

    private function scalarCount(string $table, string $column, mixed $value): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve($table) . ' WHERE device_id = ? AND ' . $column . ' = ?');
        $statement->execute([$this->deviceId, $value]);
        return (int) $statement->fetchColumn();
    }

    private function checkpointCount(?int $buildJobId = null): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_motion_checkpoints') . ' WHERE device_id = ? AND build_job_id ' . ($buildJobId === null ? 'IS NULL' : '= ?'));
        $statement->execute($buildJobId === null ? [$this->deviceId] : [$this->deviceId, $buildJobId]);
        return (int) $statement->fetchColumn();
    }

    /** @return list<int> */
    private function boundaryTrackIds(PositionHistoryPage $history): array
    {
        $ids = array_values(array_unique(array_column($history->boundaries, 'track_id')));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    private function visibleTrackCount(): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracks') . ' WHERE device_id = ? AND build_job_id IS NULL AND status = \'provisional\'');
        $statement->execute([$this->deviceId]);
        return (int) $statement->fetchColumn();
    }

    private function insertHiddenBuild(): void
    {
        self::assertSame(200, $this->service()->ingest($this->token, self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12}]'), $this->now)->status);
        $position = $this->pdo->query('SELECT id FROM ' . $this->tables->resolve('positions') . ' WHERE device_id = ' . $this->deviceId . ' ORDER BY id DESC LIMIT 1');
        self::assertNotFalse($position);
        $positionId = (int) $position->fetchColumn();
        (new PdoTrackRepository($this->pdo, $this->tables))->enqueueRange($this->deviceId, $this->now->modify('-1 minute'), $this->now->modify('+1 minute'), new TrackRecomputeConfiguration(minimumMovementMeters: 1.0), $this->now);
        $job = $this->pdo->query('SELECT id FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE device_id = ' . $this->deviceId . ' ORDER BY id DESC LIMIT 1');
        self::assertNotFalse($job);
        $jobId = (int) $job->fetchColumn();
        $date = $this->now->format('Y-m-d H:i:s.v');
        $tracks = $this->tables->resolve('tracks');
        $this->pdo->prepare('INSERT INTO ' . $tracks . ' (public_id, device_id, start_position_id, end_position_id, start_at, end_at, status, detection_method, algorithm_version, revision, manually_edited, build_job_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, \'provisional\', \'synthetic\', \'synthetic-v1\', 1, 0, ?, ?, ?)')->execute([
            (new PublicIdGenerator())->generate('trp_'),
            $this->deviceId,
            $positionId,
            $positionId,
            $date,
            $date,
            $jobId,
            $date,
            $date,
        ]);
        $trackId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('track_positions') . ' (track_id, position_id, position_order) VALUES (?, ?, 0)')->execute([$trackId, $positionId]);
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('motion_events') . ' (public_id, device_id, event_at, position_id, state, source, detection_method, algorithm_version, confidence, details_json, build_job_id, created_at) VALUES (?, ?, ?, ?, \'moving\', \'automatic\', \'synthetic_hysteresis\', \'synthetic-v1\', NULL, \'{}\', ?, ?)')->execute([
            (new PublicIdGenerator())->generate('mve_'),
            $this->deviceId,
            $date,
            $positionId,
            $jobId,
            $date,
        ]);
    }

    private function jobCount(): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE device_id = ?');
        $statement->execute([$this->deviceId]);
        return (int) $statement->fetchColumn();
    }

    private function deviceCount(): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve('devices') . ' WHERE id = ?');
        $statement->execute([$this->deviceId]);
        return (int) $statement->fetchColumn();
    }
}
