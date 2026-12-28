<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Tracking;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoSessionStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Positions\PdoPositionReadRepository;
use TrackingPlatform\Positions\PositionReadService;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Time\Clock;
use TrackingPlatform\Sharing\PdoSharingRepository;
use TrackingPlatform\Telemetry\HardwareReadService;
use TrackingPlatform\Telemetry\PdoHardwareReadRepository;
use TrackingPlatform\Telemetry\PdoTelemetryReadRepository;
use TrackingPlatform\Telemetry\TelemetryModuleRegistry;
use TrackingPlatform\Telemetry\TelemetryService;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;
use TrackingPlatform\Tracking\PdoTrackRepository;
use TrackingPlatform\Tracking\TrackService;
use TrackingPlatform\Tracking\TrackingController;

final class TrackBrowserHttpTest extends DatabaseTestCase
{
    private FrozenClock $clock;
    private PdoAccountStore $accounts;
    private PasswordService $passwords;
    private PdoDeviceRepository $deviceRepository;
    private Router $router;
    private string $positionPrefix;
    /** @var array<int,int> */
    private array $deviceTokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-11-14T12:00:00.000Z'));
        $this->accounts = new PdoAccountStore($this->pdo, $this->tables);
        $this->passwords = new PasswordService(str_repeat('p', 32), false);
        $this->deviceRepository = new PdoDeviceRepository($this->pdo, $this->tables);
        $access = new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables));
        $devices = new DeviceService(
            $this->deviceRepository,
            $access,
            $this->accounts,
            new DeviceDeletionService($this->deviceRepository),
            new LimitsConfig(10, 100),
            $this->clock,
        );
        $positionReader = new PdoPositionReadRepository($this->pdo, $this->tables);
        $positions = new PositionReadService($devices, $positionReader);
        $telemetry = new TelemetryService($devices, new PdoTelemetryReadRepository($this->pdo, $this->tables), new TelemetryModuleRegistry(), $access);
        $hardware = new HardwareReadService($devices, new PdoHardwareReadRepository($this->pdo, $this->tables));
        $trackService = new TrackService($devices, $access, new PdoTrackRepository($this->pdo, $this->tables, positionReader: $positionReader));
        $sessionConfig = new SessionConfig('track_browser_test', false, true, 'Lax', 43200, 2592000);
        $sessions = new SessionService(new PdoSessionStore($this->pdo, $this->tables), $this->clock, $sessionConfig, new TokenService(), str_repeat('s', 32), userStatus: $this->accounts);
        $controller = new TrackingController($devices, $positions, $telemetry, $hardware, $trackService, $this->clock, $sessions, new CsrfService(), $sessionConfig, dirname(__DIR__, 3) . '/source/templates', $access);
        $this->router = new Router();
        $controller->registerRoutes($this->router);
        $this->positionPrefix = bin2hex(random_bytes(8));
    }

    public function testMapReadScopesByDeviceAndReaderCannotEdit(): void
    {
        $owner = $this->user('track-http-owner@example.test');
        $reader = $this->user('track-http-reader@example.test');
        $stranger = $this->user('track-http-stranger@example.test');
        $otherOwner = $this->user('track-http-other-owner@example.test');
        $device = $this->deviceRepository->insert($owner, null, 'Track API device', null, $this->clock->now());
        $foreignDevice = $this->deviceRepository->insert($otherOwner, null, 'Foreign device', null, $this->clock->now());
        (new PdoSharingRepository($this->pdo, $this->tables))->insertGrant($owner, $reader, 'device', $device->id, 'read', $this->clock->now());
        [$track, $positionIds] = $this->trackFixture($device->id, '2026-11-14T08:00:00Z', 2);

        $mapRoute = 'api/v1/web/devices/' . $device->publicId . '/tracks/' . $track['public_id'] . '/map';
        $mapBody = ['revision' => 1, 'target' => 128, 'known_ids' => []];
        $readerToken = $this->sessionToken($reader);
        $read = $this->router->dispatch($this->mapRequest($mapRoute, $readerToken, $this->csrf($readerToken), $mapBody));
        self::assertSame(200, $read->status);
        $readPayload = $this->json($read);
        self::assertFalse($readPayload['can_manage']);
        self::assertSame($positionIds, $readPayload['order']);

        $this->expectHttp(401, fn(): Response => $this->router->dispatch($this->mapRequest($mapRoute, null, null, $mapBody)));

        $strangerToken = $this->sessionToken($stranger);
        $foreignRoute = 'api/v1/web/devices/' . $foreignDevice->publicId . '/tracks/' . $track['public_id'] . '/map';
        $this->expectHttp(403, fn(): Response => $this->router->dispatch($this->mapRequest($foreignRoute, $strangerToken, $this->csrf($strangerToken), $mapBody)));

        $this->expectHttp(403, fn(): Response => $this->router->dispatch($this->mapRequest($mapRoute, $readerToken, null, $mapBody)));

        $editRoute = 'api/v1/web/devices/' . $device->publicId . '/tracks/' . $track['public_id'] . '/edit';
        $editBody = ['action' => 'split', 'expected_revision' => 1, 'position_id' => $positionIds[0]];
        $forbidden = $this->router->dispatch($this->jsonRequest($editRoute, $readerToken, $this->csrf($readerToken), $editBody));
        self::assertSame(403, $forbidden->status);
        self::assertSame('forbidden', $this->json($forbidden)['error']);
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('track_adjustments')));
    }

    public function testMapApiEnforcesTargetKnownIdAndBodyLimits(): void
    {
        $owner = $this->user('track-http-limits@example.test');
        $device = $this->deviceRepository->insert($owner, null, 'Track API limits', null, $this->clock->now());
        [$track] = $this->trackFixture($device->id, '2026-11-14T09:00:00Z', 2);
        $token = $this->sessionToken($owner);
        $csrf = $this->csrf($token);
        $route = 'api/v1/web/devices/' . $device->publicId . '/tracks/' . $track['public_id'] . '/map';

        $tooManyPoints = $this->router->dispatch($this->mapRequest($route, $token, $csrf, ['revision' => 1, 'target' => 5001, 'known_ids' => []]));
        self::assertSame(422, $tooManyPoints->status);
        self::assertSame('track_map_request', $this->json($tooManyPoints)['error']);

        $knownIdsOverLimit = range(1, 5001);
        $tooManyKnownIds = $this->router->dispatch($this->mapRequest($route, $token, $csrf, ['revision' => 1, 'target' => 5000, 'known_ids' => $knownIdsOverLimit]));
        self::assertSame(422, $tooManyKnownIds->status);
        self::assertSame('track_map_request', $this->json($tooManyKnownIds)['error']);

        $oversizedBody = '{"revision":1,"target":128,"known_ids":[],"extra":"' . str_repeat('x', 120000) . '"}';
        $this->expectHttp(413, fn(): Response => $this->router->dispatch(new Request(
            'POST',
            $route,
            headers: ['content-type' => 'application/json', 'x-csrf-token' => $csrf],
            cookies: ['track_browser_test' => $token],
            rawBody: $oversizedBody,
        )));
    }

    public function testMergeApiRechecksTargetAndCrossDayPreviousRevisionsBeforeImmediateMutation(): void
    {
        $owner = $this->user('track-http-merge@example.test');
        $device = $this->deviceRepository->insert($owner, null, 'Track API merge', null, $this->clock->now());
        [$previous, $previousPoints] = $this->trackFixture($device->id, '2026-11-13T23:59:00Z', 2);
        [$current, $currentPoints] = $this->trackFixture($device->id, '2026-11-14T00:01:00Z', 2);
        $token = $this->sessionToken($owner);
        $csrf = $this->csrf($token);
        $route = 'api/v1/web/devices/' . $device->publicId . '/tracks/' . $current['public_id'] . '/edit';
        $body = static fn(int $targetRevision, int $previousRevision): array => [
            'action' => 'merge',
            'expected_revision' => $targetRevision,
            'previous_id' => $previous['public_id'],
            'previous_revision' => $previousRevision,
        ];

        $staleTarget = $this->router->dispatch($this->jsonRequest($route, $token, $csrf, $body(2, 1)));
        self::assertSame(409, $staleTarget->status);
        self::assertSame('revision_conflict', $this->json($staleTarget)['error']);

        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('tracks') . ' SET revision = revision + 1 WHERE id = ?')->execute([$previous['id']]);
        $stalePrevious = $this->router->dispatch($this->jsonRequest($route, $token, $csrf, $body(1, 1)));
        self::assertSame(409, $stalePrevious->status);
        self::assertSame('revision_conflict', $this->json($stalePrevious)['error']);
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('track_adjustments')));
        self::assertSame(2, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracks') . ' WHERE device_id = ' . $device->id . ' AND status = \'confirmed\''));

        $success = $this->router->dispatch($this->jsonRequest($route, $token, $csrf, $body(1, 2)));
        self::assertSame(200, $success->status);
        $created = $this->json($success)['created_track_ids'];
        self::assertCount(1, $created);
        $listed = $this->router->dispatch(new Request('GET', 'api/v1/web/devices/' . $device->publicId . '/tracks', cookies: ['track_browser_test' => $token]));
        self::assertSame(200, $listed->status);
        $tracks = $this->json($listed)['tracks'];
        self::assertCount(1, $tracks);
        self::assertSame($created[0], $tracks[0]['id']);
        $detail = $this->router->dispatch(new Request('GET', 'api/v1/web/devices/' . $device->publicId . '/tracks/' . $created[0], cookies: ['track_browser_test' => $token]));
        self::assertSame(200, $detail->status);
        $detailPayload = $this->json($detail);
        self::assertCount(4, $detailPayload['positions']);
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('track_adjustments') . ' WHERE action = \'merge\''));
        self::assertSame(0, $this->scalar('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' WHERE work_kind = \'adjustment\''));
        self::assertCount(2, $previousPoints);
        self::assertCount(2, $currentPoints);
    }

    public function testTelemetryApiAndPageExposePerMetricTimestampsAndHardwareReportedAt(): void
    {
        $owner = $this->user('telemetry-http-owner@example.test');
        $device = $this->deviceRepository->insert($owner, null, 'Telemetry HTTP device', null, $this->clock->now());
        $tokenId = $this->deviceToken($device->id);
        $insertPosition = $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('positions')
            . ' (device_id, device_token_id, identity_kind, identity_hash, measured_at, received_at, recording_id, sequence, latitude, longitude, raw_payload, payload_hash, ingest_request_hash, batch_index, validation_status, validation_errors, usable_position, created_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, ?, ?, ?, 0, \'valid\', \'[]\', 0, ?)',
        );
        $insertPosition->execute([
            $device->id,
            $tokenId,
            'measured_at',
            hash('sha256', $this->positionPrefix . ':tel-1', true),
            '2026-11-14 11:55:00.000',
            '2026-11-14 11:56:00.000',
            null,
            null,
            '{"telemetry":{"tracker_voltage":4.05}}',
            hash('sha256', $this->positionPrefix . ':tel-payload-1', true),
            hash('sha256', $this->positionPrefix . ':tel-req-1', true),
            '2026-11-14 11:56:00.000',
        ]);
        $insertPosition->execute([
            $device->id,
            $tokenId,
            'recording_sequence',
            hash('sha256', $this->positionPrefix . ':tel-2', true),
            null,
            '2026-11-14 11:40:00.000',
            str_repeat("\xdd", 16),
            1,
            '{"telemetry":{"signal_dbm":-83}}',
            hash('sha256', $this->positionPrefix . ':tel-payload-2', true),
            hash('sha256', $this->positionPrefix . ':tel-req-2', true),
            '2026-11-14 11:40:00.000',
        ]);
        $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('device_hardware_state')
            . ' (device_id, hardware_instance, board_target, reported_at, updated_at) VALUES (?, ?, ?, ?, ?)',
        )->execute([$device->id, 'http-hw-instance', 'h707', '2026-11-14 11:30:00.000', '2026-11-14 11:30:00.000']);

        $session = $this->sessionToken($owner);
        $api = $this->router->dispatch(new Request('GET', 'api/v1/web/devices/' . $device->publicId . '/telemetry', query: ['lang' => 'de'], cookies: ['track_browser_test' => $session]));
        self::assertSame(200, $api->status);
        $payload = $this->json($api);
        self::assertIsArray($payload['telemetry'] ?? null);
        $byKey = [];
        foreach ($payload['telemetry'] as $item) {
            self::assertIsArray($item);
            $byKey[$item['key']] = $item;
        }
        self::assertSame(['signal_dbm', 'tracker_voltage'], array_keys($byKey));
        self::assertSame('2026-11-14T11:55:00.000Z', $byKey['tracker_voltage']['measured_at']);
        self::assertSame('2026-11-14T11:56:00.000Z', $byKey['tracker_voltage']['received_at']);
        self::assertNull($byKey['signal_dbm']['measured_at']);
        self::assertSame('2026-11-14T11:40:00.000Z', $byKey['signal_dbm']['received_at']);

        foreach (['de' => ['de/geraete/' . $device->publicId . '/telemetrie', 'Empfangen: ', 'Berichtet am'], 'en' => ['en/devices/' . $device->publicId . '/telemetry', 'Received: ', 'Reported at']] as $locale => [$route, $fallbackPrefix, $reportedLabel]) {
            $page = $this->router->dispatch(new Request('GET', $route, cookies: ['track_browser_test' => $session]));
            self::assertSame(200, $page->status, $locale);
            self::assertIsString($page->body);
            self::assertStringContainsString('data-local-time="2026-11-14T11:55:00.000Z"', $page->body);
            self::assertStringContainsString($fallbackPrefix . '<time datetime="2026-11-14T11:40:00.000Z"', $page->body);
            self::assertStringContainsString('<dt>' . $reportedLabel . '</dt><dd><time datetime="2026-11-14T11:30:00.000Z"', $page->body);
        }
    }

    private function user(string $email): int
    {
        $now = $this->clock->now();
        $pending = $this->accounts->createPendingUser($email, $this->passwords->hash('test password 123'), 'de', $now);
        $userId = $this->accounts->activateUser($pending->id, $now)->id;
        $this->accounts->addLegalConsent($userId, 'terms', 'terms-v1', 'test', $now);
        $this->accounts->addLegalConsent($userId, 'privacy', 'privacy-v1', 'test', $now);
        return $userId;
    }

    private function sessionToken(int $userId): string
    {
        $session = new SessionService(new PdoSessionStore($this->pdo, $this->tables), $this->clock, new SessionConfig('track_browser_test', false, true, 'Lax', 43200, 2592000), new TokenService(), str_repeat('s', 32), userStatus: $this->accounts);
        return $session->create($userId)->token;
    }

    private function csrf(string $token): string
    {
        return (new CsrfService())->issue($token);
    }

    /** @param array<string,mixed> $body */
    private function mapRequest(string $route, ?string $token, ?string $csrf, array $body): Request
    {
        return $this->jsonRequest($route, $token, $csrf, $body, 'POST');
    }

    /** @param array<string,mixed> $body */
    private function jsonRequest(string $route, ?string $token, ?string $csrf, array $body, string $method = 'POST'): Request
    {
        $headers = ['content-type' => 'application/json'];
        if ($csrf !== null) {
            $headers['x-csrf-token'] = $csrf;
        }
        return new Request($method, $route, headers: $headers, cookies: $token === null ? [] : ['track_browser_test' => $token], rawBody: json_encode($body, JSON_THROW_ON_ERROR));
    }

    /** @return array{0:array{id:int,public_id:string,revision:int},1:list<int>} */
    private function trackFixture(int $deviceId, string $startAt, int $count): array
    {
        $tokenId = $this->deviceToken($deviceId);
        $start = new DateTimeImmutable($startAt);
        $positionIds = [];
        for ($index = 0; $index < $count; ++$index) {
            $at = $start->modify('+' . $index . ' seconds');
            $date = $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
            $identity = hash('sha256', $this->positionPrefix . ':' . $deviceId . ':' . $date, true);
            $payload = hash('sha256', $this->positionPrefix . ':payload:' . $deviceId . ':' . $date, true);
            $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('positions') . ' (device_id, device_token_id, identity_kind, identity_hash, measured_at, received_at, latitude, longitude, raw_payload, payload_hash, ingest_request_hash, batch_index, validation_status, validation_errors, usable_position, created_at) VALUES (?, ?, \'measured_at\', ?, ?, ?, ?, ?, \'{\"test\":true}\', ?, ?, 0, \'valid\', \'[]\', 1, ?)')->execute([
                $deviceId, $tokenId, $identity, $date, $date, 47.0 + $index / 10000, 12.0, $payload, hash('sha256', $this->positionPrefix . ':request:' . $date, true), $date,
            ]);
            $positionIds[] = (int) $this->pdo->lastInsertId();
        }
        $end = $start->modify('+' . ($count - 1) . ' seconds');
        $startDate = $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
        $endDate = $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
        $publicId = (new PublicIdGenerator())->generate('trp_');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('tracks') . ' (public_id, device_id, start_position_id, end_position_id, start_at, end_at, status, detection_method, algorithm_version, revision, manually_edited, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, \'confirmed\', \'test\', \'test-v1\', 1, 0, ?, ?)')->execute([
            $publicId, $deviceId, $positionIds[0], $positionIds[array_key_last($positionIds)], $startDate, $endDate, $startDate, $endDate,
        ]);
        $trackId = (int) $this->pdo->lastInsertId();
        $member = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('track_positions') . ' (track_id, position_id, position_order) VALUES (?, ?, ?)');
        foreach ($positionIds as $order => $positionId) {
            $member->execute([$trackId, $positionId, $order]);
        }
        return [['id' => $trackId, 'public_id' => $publicId, 'revision' => 1], $positionIds];
    }

    private function deviceToken(int $deviceId): int
    {
        if (isset($this->deviceTokens[$deviceId])) {
            return $this->deviceTokens[$deviceId];
        }
        $tokens = new TokenService();
        $token = $tokens->generate('dvt_');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_tokens') . ' (device_id, generation_no, token_prefix, token_hash, status, created_at) VALUES (?, 1, ?, ?, \'active\', ?)')->execute([
            $deviceId, $tokens->prefix($token), $tokens->hash($token), $this->clock->now()->format('Y-m-d H:i:s.v'),
        ]);
        return $this->deviceTokens[$deviceId] = (int) $this->pdo->lastInsertId();
    }

    /** @return array<string,mixed> */
    private function json(Response $response): array
    {
        self::assertIsString($response->body);
        $decoded = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }

    private function expectHttp(int $status, callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected HTTP exception ' . $status . '.');
        } catch (HttpException $exception) {
            self::assertSame($status, $exception->status);
        }
    }

    private function scalar(string $sql): int
    {
        $statement = $this->pdo->query($sql);
        self::assertNotFalse($statement);
        return (int) $statement->fetchColumn();
    }
}
