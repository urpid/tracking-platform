<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\System;

use DateTimeImmutable;
use DateTimeZone;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\NullSchemaPreflight;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SchemaMigrationsRepository;
use TrackingPlatform\Shared\Database\SqlScriptParser;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\System\UpdateException;
use TrackingPlatform\System\UpdateService;
use TrackingPlatform\System\BackendUpdateHistory;

final class UpdateServiceTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $store = new ProtectedFileStore($directory);
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader($store));
        (new \TrackingPlatform\Shared\Database\MigrationRunner($this->pdo, $catalog, $this->tables, new SchemaMigrationsRepository($this->tables), new SqlScriptParser(), new NullSchemaPreflight()))->apply();
    }

    public function testOperatorCanReadRedactedPlanAndApplyNoPendingMigrations(): void
    {
        $operator = $this->operator('update-operator@example.test');
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $runner = MigrationRunnerFactory::create($this->pdo, $this->tables, $directory, new NullSchemaPreflight());
        $service = new UpdateService($runner, new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), new BackendUpdateHistory($this->pdo, $this->tables));

        $plan = $service->plan($operator);
        self::assertNotEmpty($plan->applied);
        $summary = $service->plan($operator, includeApplied: false);
        self::assertSame([], $summary->applied);
        self::assertSame($plan->pending, $summary->pending);
        self::assertSame([], $plan->pending);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{8}…[a-f0-9]{8}\z/u', $plan->applied[0]['checksum']);
        self::assertNotSame(str_repeat('a', 64), $plan->applied[0]['checksum']);
        self::assertSame([], $service->apply($operator)->executed);
    }

    public function testCompactPlanRejectsChecksumDriftAndGapsInAppliedVersions(): void
    {
        $runner = MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations');
        $table = $this->tables->resolve('schema_migrations');
        $this->pdo->exec("DELETE FROM {$table} WHERE version='0.2.1'");
        self::assertSame('0.2.1', $runner->plan(false)->pending[0]->version);
        $runner->apply();
        foreach (["UPDATE {$table} SET checksum_sha256=REPEAT('a',64) WHERE version='0.2.0'",
            "UPDATE {$table} SET version='0.1.17' WHERE version='0.2.0'"] as $damage) {
            $this->pdo->beginTransaction();
            try {
                $this->pdo->exec($damage);
                $runner->plan(false);
                self::fail('Invalid migration prefix was accepted.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('catalog prefix', $error->getMessage());
            } finally {
                $this->pdo->rollBack();
            }
        }
    }

    public function testNonOperatorCannotReadOrApplyPlan(): void
    {
        $user = $this->user('update-user@example.test');
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $service = new UpdateService(MigrationRunnerFactory::create($this->pdo, $this->tables, $directory, new NullSchemaPreflight()), new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)), new BackendUpdateHistory($this->pdo, $this->tables));

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('forbidden');
        $service->plan($user);
    }

    private function operator(string $email): int
    {
        $user = $this->user($email);
        $date = (new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
        $statement = $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, ?, ?, ?, NULL)');
        $statement->execute([$user, 'operator', $user, $date]);

        return $user;
    }

    private function user(string $email): int
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC'));
        $passwords = new PasswordService(str_repeat('p', 32), false);

        return $accounts->activateUser($accounts->createPendingUser($email, $passwords->hash('update password 12'), 'de', $now)->id, $now)->id;
    }
}
