<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Users;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationRunner;
use TrackingPlatform\Shared\Database\NullSchemaPreflight;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\SchemaMigrationsRepository;
use TrackingPlatform\Shared\Database\SqlScriptParser;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tests\Support\FrozenClock;
use TrackingPlatform\Users\OperatorException;
use TrackingPlatform\Users\OperatorService;

final class OperatorServiceTest extends DatabaseTestCase
{
    private PasswordService $passwords;
    private FrozenClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->passwords = new PasswordService(str_repeat('p', 32), false);
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-10-15 12:00:00.000', new DateTimeZone('UTC')));
    }

    public function testOperatorCanGrantAndRevokeAnotherOperator(): void
    {
        $first = $this->user('operator-first@example.test');
        $second = $this->user('operator-second@example.test');
        $this->insertOperator($first, $first);
        $service = $this->service();

        $service->grant($first, $second);
        self::assertSame(2, $this->activeOperatorCount());
        $service->revoke($first, $second);
        self::assertSame(1, $this->activeOperatorCount());
    }

    public function testLastActiveOperatorCannotBeRevoked(): void
    {
        $first = $this->user('operator-last@example.test');
        $this->insertOperator($first, $first);
        $service = $this->service();

        $this->expectException(OperatorException::class);
        $this->expectExceptionMessage('last_operator');
        $service->revoke($first, $first);
    }

    public function testUserListDistinguishesMissingRevokedAndCurrentOperatorRoles(): void
    {
        $operator = $this->user('operator-list@example.test');
        $regular = $this->user('regular-list@example.test');
        $former = $this->user('former-list@example.test');
        $renewed = $this->user('renewed-list@example.test');
        $this->insertOperator($operator, $operator);
        $service = $this->service();
        $service->grant($operator, $former);
        $service->revoke($operator, $former);
        $service->grant($operator, $renewed);
        $service->revoke($operator, $renewed);
        $service->grant($operator, $renewed);

        $users = [];
        foreach ($service->listUsers($operator) as $user) {
            $users[$user->id] = $user;
        }
        self::assertCount(4, $users);
        self::assertTrue($users[$operator]->operator);
        self::assertFalse($users[$regular]->operator);
        self::assertFalse($users[$former]->operator);
        self::assertTrue($users[$renewed]->operator);

        $access = new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables));
        self::assertFalse($access->canManageUsers($regular));
        self::assertFalse($access->canManageUsers($former));
        self::assertTrue($access->canManageUsers($renewed));

        foreach (['de', 'en'] as $locale) {
            $view = new View(dirname(__DIR__, 3) . '/source/templates', $locale);
            $data = ['users' => [$users[$regular]], 'csrf' => 'csrf-test', 'role_action' => 'role', 'suspend_action' => 'suspend', 'unsuspend_action' => 'unsuspend', 'delete_action' => 'delete'];
            $normalHtml = $view->render('operators/list', $data);
            self::assertStringContainsString('name="action" value="grant"', $normalHtml);
            self::assertStringContainsString($locale === 'de' ? 'Zum Betreiber machen' : 'Grant operator', $normalHtml);
            self::assertStringNotContainsString($locale === 'de' ? ' · Betreiber' : ' · operator', $normalHtml);

            $data['users'] = [$users[$operator]];
            $operatorHtml = $view->render('operators/list', $data);
            self::assertStringContainsString('name="action" value="revoke"', $operatorHtml);
            self::assertStringContainsString($locale === 'de' ? 'Betreiber entziehen' : 'Revoke operator', $operatorHtml);
            self::assertStringContainsString($locale === 'de' ? ' · Betreiber' : ' · operator', $operatorHtml);
        }
    }

    private function service(): OperatorService
    {
        return new OperatorService(
            $this->pdo,
            $this->tables,
            new AccessPolicy(new PdoAccessRepository($this->pdo, $this->tables)),
            $this->clock,
        );
    }

    private function user(string $email): int
    {
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $now = $this->clock->now();
        $user = $accounts->createPendingUser($email, $this->passwords->hash('owner password 12'), 'de', $now);
        return $accounts->activateUser($user->id, $now)->id;
    }

    private function insertOperator(int $userId, int $grantedBy): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('user_roles') . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, ?, ?, ?, NULL)',
        );
        $statement->execute([$userId, 'operator', $grantedBy, $this->clock->now()->format('Y-m-d H:i:s.v')]);
    }

    private function activeOperatorCount(): int
    {
        $query = $this->pdo->query('SELECT COUNT(DISTINCT user_id) FROM ' . $this->tables->resolve('user_roles') . ' WHERE role_key = \'operator\' AND revoked_at IS NULL');
        self::assertNotFalse($query);
        return (int) $query->fetchColumn();
    }

    private function migrate(): void
    {
        $directory = dirname(__DIR__, 3) . '/source/database/migrations';
        $store = new ProtectedFileStore($directory);
        $catalog = new MigrationCatalog($directory, new ProtectedMigrationSourceReader($store));
        (new MigrationRunner($this->pdo, $catalog, $this->tables, new SchemaMigrationsRepository($this->tables), new SqlScriptParser(), new NullSchemaPreflight()))->apply();
    }
}
