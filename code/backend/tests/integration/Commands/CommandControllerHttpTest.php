<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Commands;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Commands\CommandController;
use TrackingPlatform\Commands\CommandService;
use TrackingPlatform\Commands\PdoCommandRepository;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Firmware\FirmwareService;
use TrackingPlatform\Firmware\PdoFirmwareRepository;
use TrackingPlatform\Positions\PdoPositionRepository;
use TrackingPlatform\Shared\Config\LimitsConfig;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Http\UrlGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;

final class CommandControllerHttpTest extends DatabaseTestCase
{
    private FrozenClock $clock;
    private PasswordService $passwords;
    private TokenService $tokens;
    private string $storageDirectory;
    private int $ownerId;
    private int $deviceId;
    private string $deviceToken;
    private CommandService $commands;
    private CommandController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC')));
        $this->passwords = new PasswordService(str_repeat('p', 32), false);
        $this->tokens = new TokenService();
        $this->storageDirectory = sys_get_temp_dir() . '/tracking-platform-command-http-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->storageDirectory, 0700, true));
        [$this->ownerId, $this->deviceId, $this->deviceToken] = $this->device('command-http-owner');
        $repository = new PdoCommandRepository($this->pdo, $this->tables);
        $this->commands = new CommandService($repository, $this->clock);
        $firmware = new FirmwareService(
            new PdoFirmwareRepository($this->pdo, $this->tables),
            $this->commands,
            new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)),
            new ProtectedFileStore($this->storageDirectory),
            $this->clock,
            new UrlGenerator('https://example.test/tracker'),
        );
        $this->controller = new CommandController($this->commands, $firmware, new PdoPositionRepository($this->pdo, $this->tables), new PdoDeviceRepository($this->pdo, $this->tables));
    }

    protected function tearDown(): void
    {
        if (isset($this->storageDirectory)) {
            foreach (glob($this->storageDirectory . '/*') ?: [] as $file) {
                unlink($file);
            }
            @rmdir($this->storageDirectory);
        }
        parent::tearDown();
    }

    public function testDuplicateJsonKeysAre400AndStoredHardwareResultIs200(): void
    {
        $command = $this->reportCommand($this->deviceId);
        $router = $this->router();
        $duplicate = $this->dispatch($router, $command, '{"success":true,"success":false}');
        self::assertSame(400, $duplicate->status);
        self::assertSame(400, $this->dispatch($router, $command, '{"success":true,"result":{"\\u0000x":1}}')->status);
        self::assertSame(400, $this->dispatch($router, $command, str_repeat('[', 513) . '0' . str_repeat(']', 513))->status);

        $history = [
            'damage_observations' => '2', 'last_damage_medium' => 1, 'last_damage_block' => '7',
            'rotated_pending' => '3', 'last_rotated_medium' => 1, 'last_rotated_block' => '6',
            'rotation_uncertain' => '4', 'last_uncertain_medium' => 2, 'last_uncertain_block' => '8',
            'rotation_intent_count' => '0', 'rotation_intent_medium' => 0, 'rotation_intent_block' => '0',
            'error' => 'none',
        ];
        $stored = $this->dispatch($router, $command, json_encode([
            'success' => true,
            'result' => ['board' => 'h707', 'history_evidence' => $history],
        ], JSON_THROW_ON_ERROR));
        self::assertSame(200, $stored->status);
        self::assertSame('{"success":true}', $stored->body);
        self::assertSame(1, $this->scalar('device_hardware_state', 'device_id', (string) $this->deviceId));
        $statement = $this->pdo->prepare(
            'SELECT history_evidence_json FROM ' . $this->tables->resolve('device_hardware_state') .
            ' WHERE device_id = ?',
        );
        $statement->execute([$this->deviceId]);
        self::assertSame($history, json_decode((string) $statement->fetchColumn(), true, 32, JSON_THROW_ON_ERROR));
    }

    public function testPollingWithoutPositionsDoesNotConsumeTheResultBudget(): void
    {
        $router = $this->router();
        $request = new Request('POST', 'api/v1/commands/poll', ['content-type' => 'application/json', 'authorization' => 'Bearer ' . $this->deviceToken], rawBody: '{"needs_time":false}');
        $response = $router->dispatch($request);
        self::assertSame(200, $response->status);
        self::assertIsString($response->body);
        $payload = json_decode($response->body, true, 8, JSON_THROW_ON_ERROR);
        self::assertSame('report_hardware', $payload['command']['type']);
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(200, $router->dispatch($request)->status);
        }
        self::assertSame(429, $router->dispatch($request)->status);
        self::assertSame(200, $this->dispatch($router, $payload['command']['id'], '{"success":true,"result":{"board":"h707"}}')->status);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('positions'))->fetchColumn());
    }

    public function testPollRequiresAuthenticationAndAnExplicitTimeBoolean(): void
    {
        $router = $this->router();
        $headers = ['content-type' => 'application/json'];
        self::assertSame(401, $router->dispatch(new Request('POST', 'api/v1/commands/poll', $headers, rawBody: '{"needs_time":false}'))->status);
        $headers['authorization'] = 'Bearer ' . $this->deviceToken;
        self::assertSame(422, $router->dispatch(new Request('POST', 'api/v1/commands/poll', $headers, rawBody: '{"needs_time":0}'))->status);
        self::assertSame(422, $router->dispatch(new Request('POST', 'api/v1/commands/poll', $headers, rawBody: '{"needs_time":false,"device_id":9}'))->status);
        self::assertSame(400, $router->dispatch(new Request('POST', 'api/v1/commands/poll', $headers, rawBody: '{"needs_time":false,"needs_time":true}'))->status);
    }

    public function testPollStoresAValidBootReportAndRejectsInvalidShapes(): void
    {
        $router = $this->router();
        $headers = ['content-type' => 'application/json', 'authorization' => 'Bearer ' . $this->deviceToken];
        $poll = fn(string $body): Response => $router->dispatch(new Request('POST', 'api/v1/commands/poll', $headers, rawBody: $body));

        // Invalid shapes are rejected (second device: its own rate-limit bucket).
        [, $secondDeviceId, $secondToken] = $this->device('command-boot-report');
        $badHeaders = ['content-type' => 'application/json', 'authorization' => 'Bearer ' . $secondToken];
        $badPoll = fn(string $body): Response => $router->dispatch(new Request('POST', 'api/v1/commands/poll', $badHeaders, rawBody: $body));
        self::assertSame(422, $badPoll('{"needs_time":false,"boot_report":{"reset_reason":"3","watchdog_hint":"none","liveness":1}}')->status);
        self::assertSame(422, $badPoll('{"needs_time":false,"boot_report":{"reset_reason":256,"watchdog_hint":"none","liveness":1}}')->status);
        self::assertSame(422, $badPoll('{"needs_time":false,"boot_report":{"reset_reason":3,"watchdog_hint":"Storage","liveness":1}}')->status);
        self::assertSame(422, $badPoll('{"needs_time":false,"boot_report":{"reset_reason":3,"watchdog_hint":"none","liveness":1,"extra":0}}')->status);
        $statement = $this->pdo->prepare(
            'SELECT last_boot_report FROM ' . $this->tables->resolve('devices') . ' WHERE id = ?',
        );
        $statement->execute([$secondDeviceId]);
        self::assertNull($statement->fetchColumn());

        // A valid report is accepted and stored in canonical form.
        $accepted = $poll('{"needs_time":false,"boot_report":{"liveness":2,"reset_reason":3,"watchdog_hint":"storage"}}');
        self::assertSame(200, $accepted->status);
        $statement->execute([$this->deviceId]);
        self::assertSame('{"liveness":2,"reset_reason":3,"watchdog_hint":"storage"}', (string) $statement->fetchColumn());

        // A second report replaces the stored one.
        self::assertSame(200, $poll('{"needs_time":false,"boot_report":{"liveness":0,"reset_reason":7,"watchdog_hint":"none"}}')->status);
        $statement->execute([$this->deviceId]);
        self::assertSame('{"liveness":0,"reset_reason":7,"watchdog_hint":"none"}', (string) $statement->fetchColumn());
    }

    public function testIdlePollOmitsCommandAndCreatesNoPosition(): void
    {
        $command = $this->reportCommand($this->deviceId);
        $router = $this->router();
        self::assertSame(200, $this->dispatch($router, $command, '{"success":true,"result":{"board":"h707"}}')->status);
        $response = $router->dispatch(new Request(
            'POST',
            'api/v1/commands/poll',
            ['content-type' => 'application/json', 'authorization' => 'Bearer ' . $this->deviceToken],
            rawBody: '{"needs_time":false}',
        ));
        self::assertSame(200, $response->status);
        self::assertSame('{"success":true}', $response->body);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('positions'))->fetchColumn());
    }

    public function testResultMustBeAnObjectAndNestedJsonShapeIsStored(): void
    {
        $command = $this->commands->createManual($this->deviceId, $this->ownerId, 'set_time', []);
        $router = $this->router();
        self::assertSame(422, $this->dispatch($router, $command->id, '{"success":true,"result":null}')->status);
        self::assertNull($this->resultPayload($command->id));
        self::assertSame(422, $this->dispatch($router, $command->id, '{"success":true,"result":[]}')->status);
        self::assertNull($this->resultPayload($command->id));

        $emptyObject = $this->dispatch($router, $command->id, '{"success":true,"result":{}}');
        self::assertSame(200, $emptyObject->status);
        self::assertSame('{}', $this->resultPayload($command->id));

        $nestedCommand = $this->commands->createManual($this->deviceId, $this->ownerId, 'set_time', []);
        $nested = $this->dispatch($router, $nestedCommand->id, '{"success":true,"result":{"empty_object":{},"empty_list":[]}}');
        self::assertSame(200, $nested->status);
        self::assertSame('{"empty_object":{},"empty_list":[]}', $this->resultPayload($nestedCommand->id));
    }

    public function testResultEnvelopeWhitelistUsesCanonicalDuplicateHashAndKeepsFirstRawPayload(): void
    {
        $command = $this->commands->createManual($this->deviceId, $this->ownerId, 'set_time', []);
        $router = $this->router();
        self::assertSame(422, $this->dispatch($router, $command->id, '{"success":true,"result":{},"extra":1}')->status);
        self::assertNull($this->resultPayload($command->id));

        $first = $this->dispatch($router, $command->id, '{"success":true,"result":{"z":{"b":2,"a":1},"empty":{}}}');
        self::assertSame(200, $first->status);
        $rawPayload = $this->resultPayload($command->id);
        $receivedAt = $this->resultReceivedAt($command->id);
        self::assertSame('{"z":{"b":2,"a":1},"empty":{}}', $rawPayload);
        self::assertIsString($receivedAt);
        $legacyHash = hash('sha256', $rawPayload, true);
        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('device_commands') . ' SET result_payload_hash = ? WHERE public_id = ?')->execute([$legacyHash, $command->id]);

        $reordered = $this->dispatch($router, $command->id, '{"result":{"empty":{},"z":{"a":1,"b":2}},"success":true}');
        self::assertSame(200, $reordered->status);
        self::assertSame($rawPayload, $this->resultPayload($command->id));
        self::assertSame($receivedAt, $this->resultReceivedAt($command->id));
        self::assertSame($legacyHash, $this->resultPayloadHash($command->id));

        $shapeCommand = $this->commands->createManual($this->deviceId, $this->ownerId, 'set_time', []);
        self::assertSame(200, $this->dispatch($router, $shapeCommand->id, '{"success":true,"result":{"value":{}}}')->status);
        $conflict = $this->dispatch($router, $shapeCommand->id, '{"success":true,"result":{"value":[]}}');
        self::assertSame(409, $conflict->status);
        self::assertSame('{"success":false}', $conflict->body);
    }

    public function testForeignCommandIs404AndAuthFailuresHaveRetryHeaders(): void
    {
        [$foreignOwner, $foreignDevice] = $this->device('command-http-foreign');
        $foreignCommand = $this->commands->createManual($foreignDevice, $foreignOwner, 'set_time', ['timestamp' => '2026-10-15T12:00:00.000Z']);
        $router = $this->router();
        $foreign = $this->dispatch($router, $foreignCommand->id, '{"success":true}');
        self::assertSame(404, $foreign->status);

        $unauthorized = $router->dispatch(new Request('POST', 'api/v1/commands/' . $foreignCommand->id . '/result', ['content-type' => 'application/json'], rawBody: '{"success":true}'));
        self::assertSame(401, $unauthorized->status);
        self::assertSame('60', $unauthorized->headers['Retry-After']);

        $this->pdo->prepare('UPDATE ' . $this->tables->resolve('users') . ' SET status = ?, suspended_at = ? WHERE id = ?')->execute(['suspended', $this->clock->now()->format('Y-m-d H:i:s.v'), $this->ownerId]);
        $suspended = $router->dispatch(new Request('POST', 'api/v1/commands/' . $foreignCommand->id . '/result', ['content-type' => 'application/json', 'authorization' => 'Bearer ' . $this->deviceToken], rawBody: '{"success":true}'));
        self::assertSame(403, $suspended->status);
        self::assertSame('{"success":false,"error":"account_suspended"}', $suspended->body);
        self::assertSame('900', $suspended->headers['Retry-After']);
    }

    public function testCommandResultBucketReturns429AfterTenRequests(): void
    {
        $command = $this->reportCommand($this->deviceId);
        $router = $this->router();
        self::assertSame(200, $this->dispatch($router, $command, '{"success":true}')->status);
        for ($index = 0; $index < 9; $index++) {
            $duplicate = $this->dispatch($router, $command, '{"success":true}');
            self::assertSame(200, $duplicate->status);
        }
        $limited = $this->dispatch($router, $command, '{"success":true}');
        self::assertSame(429, $limited->status);
        self::assertSame('60', $limited->headers['Retry-After']);
    }

    public function testOversizedErrorCodeIsRejectedWithoutClosingCommand(): void
    {
        $command = $this->commands->createManual($this->deviceId, $this->ownerId, 'set_time', []);
        $router = $this->router();
        $response = $this->dispatch($router, $command->id, json_encode(['success' => false, 'error' => str_repeat('e', 65)], JSON_THROW_ON_ERROR));
        self::assertSame(422, $response->status);
        self::assertNull($this->resultReceivedAt($command->id));
        self::assertSame(200, $this->dispatch($router, $command->id, json_encode(['success' => false, 'error' => str_repeat('e', 64)], JSON_THROW_ON_ERROR))->status);
    }

    public function testBearerSchemeCaseDoesNotChangeTokenAcceptance(): void
    {
        $command = $this->reportCommand($this->deviceId);
        $router = $this->router();
        foreach (['bearer', 'BEARER', 'bEaReR'] as $scheme) {
            $response = $router->dispatch(new Request('POST', 'api/v1/commands/' . $command . '/result', ['content-type' => 'application/json', 'authorization' => $scheme . ' ' . $this->deviceToken], rawBody: '{"success":true}'));
            self::assertSame(200, $response->status);
        }
        $response = $router->dispatch(new Request('POST', 'api/v1/commands/' . $command . '/result', ['content-type' => 'application/json', 'authorization' => 'Bearer DVT_' . substr($this->deviceToken, 4)], rawBody: '{"success":true}'));
        self::assertSame(401, $response->status);
        self::assertSame('Bearer', $response->headers['WWW-Authenticate'] ?? null);
    }

    private function router(): Router
    {
        $router = new Router();
        $this->controller->registerRoutes($router);
        return $router;
    }

    private function dispatch(Router $router, string $commandId, string $body): Response
    {
        return $router->dispatch(new Request(
            'POST',
            'api/v1/commands/' . $commandId . '/result',
            ['content-type' => 'application/json', 'authorization' => 'Bearer ' . $this->deviceToken],
            rawBody: $body,
        ));
    }

    private function reportCommand(int $deviceId): string
    {
        $command = $this->commands->forIngest($deviceId, false);
        self::assertIsArray($command);
        self::assertIsString($command['id'] ?? null);
        return $command['id'];
    }

    /** @return array{0: int, 1: int, 2: string} */
    private function device(string $suffix): array
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->clock->now();
        $user = $accounts->createPendingUser($suffix . '-' . bin2hex(random_bytes(4)) . '@example.test', $this->passwords->hash('owner password 12'), 'de', $now);
        $userId = $accounts->activateUser($user->id, $now)->id;
        $repository = new PdoDeviceRepository($this->pdo, $this->tables);
        $service = new DeviceService($repository, new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), $accounts, new DeviceDeletionService($repository), new LimitsConfig(10, 100), $this->clock, $this->tokens);
        $deviceId = $service->create($userId, $userId, 'HTTP command tracker')->id;
        $token = $this->tokens->generate('dvt_');
        $service->importToken($userId, $deviceId, $token);
        return [$userId, $deviceId, $token];
    }

    private function scalar(string $table, string $column, string $value): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $this->tables->resolve($table) . ' WHERE ' . $column . ' = ?');
        $statement->execute([$value]);
        return (int) $statement->fetchColumn();
    }

    private function resultPayload(string $commandId): ?string
    {
        $statement = $this->pdo->prepare('SELECT result_payload FROM ' . $this->tables->resolve('device_commands') . ' WHERE public_id = ?');
        $statement->execute([$commandId]);
        $value = $statement->fetchColumn();
        return $value === false ? null : (is_string($value) ? $value : null);
    }

    private function resultReceivedAt(string $commandId): ?string
    {
        $statement = $this->pdo->prepare('SELECT result_received_at FROM ' . $this->tables->resolve('device_commands') . ' WHERE public_id = ?');
        $statement->execute([$commandId]);
        $value = $statement->fetchColumn();
        return $value === false ? null : (is_string($value) ? $value : null);
    }

    private function resultPayloadHash(string $commandId): ?string
    {
        $statement = $this->pdo->prepare('SELECT result_payload_hash FROM ' . $this->tables->resolve('device_commands') . ' WHERE public_id = ?');
        $statement->execute([$commandId]);
        $value = $statement->fetchColumn();
        return $value === false ? null : (is_string($value) ? $value : null);
    }
}
