<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Positions;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Positions\IngestService;
use TrackingPlatform\Positions\PdoPositionRepository;
use TrackingPlatform\Positions\PositionApiController;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class PositionApiControllerHttpTest extends DatabaseTestCase
{
    private DateTimeImmutable $now;
    private string $token;
    private int $deviceId;
    private Router $router;

    protected function setUp(): void
    {
        parent::setUp();
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $this->now = new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC'));
        $users = $this->tables->resolve('users');
        $this->pdo->prepare('INSERT INTO ' . $users . ' (public_id, email, password_hash, status, email_verified_at, preferred_locale, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            (new PublicIdGenerator())->generate('usr_'), 'api-http-' . bin2hex(random_bytes(4)) . '@example.test', 'test-hash', 'active', $this->now->format('Y-m-d H:i:s.v'), 'de', $this->now->format('Y-m-d H:i:s.v'), $this->now->format('Y-m-d H:i:s.v'),
        ]);
        $ownerId = (int) $this->pdo->lastInsertId();
        $devices = $this->tables->resolve('devices');
        $this->pdo->prepare('INSERT INTO ' . $devices . ' (public_id, owner_user_id, device_type_id, name, description, created_at, updated_at) VALUES (?, ?, NULL, ?, NULL, ?, ?)')->execute([
            (new PublicIdGenerator())->generate('dev_'), $ownerId, 'API HTTP test device', $this->now->format('Y-m-d H:i:s.v'), $this->now->format('Y-m-d H:i:s.v'),
        ]);
        $this->deviceId = (int) $this->pdo->lastInsertId();
        $this->token = (new TokenService())->generate('dvt_');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_tokens') . ' (device_id, generation_no, token_prefix, token_hash, status, created_at) VALUES (?, 1, ?, ?, ?, ?)')->execute([
            $this->deviceId, (new TokenService())->prefix($this->token), hash('sha256', $this->token, true), 'active', $this->now->format('Y-m-d H:i:s.v'),
        ]);
        $controller = new PositionApiController(new IngestService(new PdoPositionRepository($this->pdo, $this->tables), clock: new FrozenClock($this->now)), 1_000_000);
        $this->router = new Router();
        $this->router->add('POST', 'api/v1/positions', $controller->ingest(...));
    }

    public function testContentTypeAndActualByteLimitStatuses(): void
    {
        try {
            $this->dispatch('[]', ['authorization' => 'Bearer ' . $this->token]);
            self::fail('Missing content type was accepted.');
        } catch (HttpException $exception) {
            self::assertSame(415, $exception->status);
        }
        try {
            $this->dispatch('[]', ['content-type' => 'application/problem+json', 'authorization' => 'Bearer ' . $this->token]);
            self::fail('Wrong content type was accepted.');
        } catch (HttpException $exception) {
            self::assertSame(415, $exception->status);
        }
        $limited = new Router();
        $limitedController = new PositionApiController(new IngestService(new PdoPositionRepository($this->pdo, $this->tables), clock: new FrozenClock($this->now)), 100);
        $limited->add('POST', 'api/v1/positions', $limitedController->ingest(...));
        try {
            $limited->dispatch(new Request('POST', 'api/v1/positions', $this->headers(), rawBody: str_repeat('x', 101)));
            self::fail('Oversized body was accepted.');
        } catch (HttpException $exception) {
            self::assertSame(413, $exception->status);
        }
    }

    public function testMalformedJsonDuplicateKeysUtf8AndUnsafeIntegerReturn400(): void
    {
        foreach (['{', '[{"timestamp":"2026-10-15T12:00:00.000Z","timestamp":"2026-10-15T12:00:00.000Z"}]', "[\"\xFF\"]", '[{"timestamp":null,"recording_id":"0123456789abcdef0123456789abcdef","sequence":9007199254740992,"latitude":null,"longitude":null}]', '[{"\\u0000x":1}]', str_repeat('[', 513) . '0' . str_repeat(']', 513)] as $body) {
            self::assertSame(400, $this->dispatch($body, $this->headers())->status);
        }
    }

    public function testEnvelopeAndElementStatusesReturn422(): void
    {
        foreach (['{}', '[]', self::positionBatch(json_encode(array_fill(0, 101, ['timestamp' => '2026-10-15T12:00:00.000Z', 'latitude' => 47, 'longitude' => 12]), JSON_THROW_ON_ERROR)), self::positionBatch('[1]')] as $body) {
            self::assertSame(422, $this->dispatch($body, $this->headers())->status);
        }
    }

    public function testOnlyTheNewEnvelopeIsAcceptedAndOnlyItemsEnterHistory(): void
    {
        $item = ['timestamp' => '2026-10-15T10:00:00.000Z', 'latitude' => 48.1, 'longitude' => 11.1];
        $keep = ['measured_at' => '2026-10-15T12:45:03Z', 'latitude' => 48.2, 'longitude' => 11.2];
        foreach ([[$item], ['items' => [$item]], ['current_position' => null], ['items' => [], 'current_position' => $keep],
            ['items' => [$item], 'current_position' => $keep + ['debug' => 'extra']],
            ['items' => [$item], 'current_position' => ['latitude' => 91] + $keep]] as $invalid) {
            self::assertSame(422, $this->dispatch(json_encode($invalid, JSON_THROW_ON_ERROR), $this->headers())->status);
        }
        $positions = $this->tables->resolve('positions');
        $devices = $this->tables->resolve('devices');
        $id = (int) $this->pdo->query("SELECT id FROM {$devices} LIMIT 1")->fetchColumn();
        $reader = new \TrackingPlatform\Positions\PdoPositionReadRepository($this->pdo, $this->tables);
        $send = fn($point, $marker) => $this->dispatch(json_encode(['current_position' => $marker, 'items' => [$point]], JSON_THROW_ON_ERROR), $this->headers());
        self::assertSame(200, $send($item, $keep)->status);
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM {$positions}")->fetchColumn());
        self::assertSame(48.2, $reader->latestValid($id)?->latitude);
        self::assertSame(200, $send($item, null)->status);
        self::assertSame(200, $send($item, ['measured_at' => '2026-10-15T10:30:00.000Z'] + $keep)->status);
        self::assertSame(48.2, $reader->latestValid($id)?->latitude);
        self::assertSame(200, $send(['timestamp' => '2026-10-15T12:50:00.000Z', 'latitude' => 48.3, 'longitude' => 11], $keep)->status);
        self::assertSame(48.3, $reader->latestValid($id)?->latitude);
        $same = ['timestamp' => '2026-10-15T13:00:00.000Z', 'latitude' => 48.4, 'longitude' => 11];
        $marker = ['measured_at' => $same['timestamp'], 'latitude' => 48.4, 'longitude' => 11];
        self::assertSame(200, $send($same, $marker)->status);
        self::assertSame(200, $send($same, $marker)->status);
        self::assertSame(3, (int) $this->pdo->query("SELECT COUNT(*) FROM {$positions}")->fetchColumn());
        self::assertSame(48.4, $reader->latestValid($id)?->latitude);
    }

    public function testRetryWithUpdatedMarkerKeepsTimelessItemIdentity(): void
    {
        $item = '[{"timestamp":null,"latitude":null,"longitude":null}]';
        $first = self::positionBatch($item);
        $marker = '{"latitude":48,"longitude":11,"measured_at":"2026-10-15T12:00:00.123Z"}';
        $retry = '{"items": ' . $item . ', "current_position":' . $marker . '}';
        foreach ([$first, $retry] as $body) {
            self::assertSame(200, $this->dispatch($body, $this->headers())->status);
        }
        $p = $this->tables->resolve('positions');
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM {$p}")->fetchColumn());
        self::assertSame(hash('sha256', hash('sha256', $item, true) . "\0" . '0', true), $this->pdo->query("SELECT identity_hash FROM {$p}")->fetchColumn());
    }

    public function testMissingBadUnknownAndRevokedTokensReturn401WithRetryAfter60(): void
    {
        $missing = $this->dispatch('[]', ['content-type' => 'application/json']);
        self::assertSame(401, $missing->status);
        self::assertSame('60', $missing->headers['Retry-After']);
        foreach (['Bearer invalid', 'Bearer dvt_' . str_repeat('a', 43)] as $authorization) {
            $response = $this->dispatch('[]', ['content-type' => 'application/json', 'authorization' => $authorization]);
            self::assertSame(401, $response->status);
            self::assertSame('60', $response->headers['Retry-After']);
        }
        $this->pdo->exec('UPDATE ' . $this->tables->resolve('device_tokens') . ' SET status = \'revoked\' WHERE device_id = ' . $this->deviceId);
        $revoked = $this->dispatch('[]', ['content-type' => 'application/json', 'authorization' => 'Bearer ' . $this->token]);
        self::assertSame(401, $revoked->status);
        self::assertSame('60', $revoked->headers['Retry-After']);
    }

    public function testValidIngestAndConflictUseExactResponseBodies(): void
    {
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12}]';
        $response = $this->dispatch(self::positionBatch($body), $this->headers());
        self::assertSame(200, $response->status);
        self::assertSame('{"success":true}', $response->body);
        $conflict = $this->dispatch(self::positionBatch('[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":48,"longitude":12}]'), $this->headers());
        self::assertSame(409, $conflict->status);
        self::assertSame('{"success":false,"error":"position_identity_conflict","conflict_batch_indices":[0]}', $conflict->body);
    }

    public function testRootGnssQualityIsPersistedAndMalformedValuesAreMarked(): void
    {
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12,"satellites":14,"hdop":0.8},{"timestamp":"2026-10-15T12:00:10.000Z","latitude":47,"longitude":12,"satellites":"14","hdop":-1}]';
        $response = $this->dispatch(self::positionBatch($body), $this->headers());
        self::assertSame(200, $response->status);
        self::assertSame('{"success":true}', $response->body);
        $query = $this->pdo->query('SELECT satellites, hdop, raw_payload, validation_status, validation_errors FROM ' . $this->tables->resolve('positions') . ' ORDER BY measured_at');
        self::assertNotFalse($query);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(2, $rows);
        self::assertSame(14, (int) $rows[0]['satellites']);
        self::assertSame(0.8, (float) $rows[0]['hdop']);
        self::assertObjectNotHasProperty('telemetry', json_decode((string) $rows[0]['raw_payload'], flags: JSON_THROW_ON_ERROR));
        self::assertSame('valid_position', $rows[0]['validation_status']);
        self::assertNull($rows[1]['satellites']);
        self::assertNull($rows[1]['hdop']);
        self::assertSame('invalid_position', $rows[1]['validation_status']);
        self::assertSame(['invalid_satellites', 'invalid_hdop'], json_decode((string) $rows[1]['validation_errors'], true, flags: JSON_THROW_ON_ERROR));
        self::assertStringContainsString('"satellites":"14"', (string) $rows[1]['raw_payload']);
    }

    public function testBearerSchemeCaseDoesNotChangeTokenAcceptance(): void
    {
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12}]';
        foreach (['bearer', 'BEARER', 'bEaReR'] as $scheme) {
            self::assertSame(200, $this->dispatch(self::positionBatch($body), ['content-type' => 'application/json', 'authorization' => $scheme . ' ' . $this->token])->status);
        }
        $rejected = $this->dispatch(self::positionBatch($body), ['content-type' => 'application/json', 'authorization' => 'Bearer DVT_' . substr($this->token, 4)]);
        self::assertSame(401, $rejected->status);
        self::assertSame('Bearer', $rejected->headers['WWW-Authenticate'] ?? null);
    }

    public function testSuspendedAccountHasExplicitMarkerAndRetainsExistingData(): void
    {
        $body = '[{"timestamp":"2026-10-15T12:00:00.000Z","latitude":47,"longitude":12}]';
        self::assertSame(200, $this->dispatch(self::positionBatch($body), $this->headers())->status);
        $this->pdo->exec('UPDATE ' . $this->tables->resolve('users') . ' SET status = \'suspended\'');
        $response = $this->dispatch(self::positionBatch($body), $this->headers());
        self::assertSame(403, $response->status);
        self::assertSame('900', $response->headers['Retry-After']);
        self::assertSame('{"success":false,"error":"account_suspended"}', $response->body);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('positions'))->fetchColumn());
    }

    /** @param array<string,string> $headers */
    private function dispatch(string $body, array $headers): Response
    {
        return $this->router->dispatch(new Request('POST', 'api/v1/positions', $headers, rawBody: $body));
    }

    /** @return array<string,string> */
    private function headers(): array
    {
        return ['content-type' => 'application/json', 'authorization' => 'Bearer ' . $this->token];
    }
}
