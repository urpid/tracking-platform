<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Support;

use PDO;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\Database\PdoConnectionFactory;
use TrackingPlatform\Shared\Database\TableNameResolver;

abstract class DatabaseTestCase extends TestCase
{
    protected PDO $pdo;
    protected TableNameResolver $tables;

    protected static function positionBatch(string $items): string
    {
        return '{"current_position":null,"items":' . $items . '}';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $path = dirname(__DIR__) . '/fixtures/config/database.php';
        if (!is_file($path)) {
            self::markTestSkipped('Create the isolated database test configuration before running integration tests.');
        }
        $config = require $path;
        if (!is_array($config) || !is_string($config['dsn'] ?? null) || !is_string($config['user'] ?? null) || !is_string($config['password'] ?? null)) {
            throw new \RuntimeException('Invalid database test configuration.');
        }
        $this->pdo = (new PdoConnectionFactory())->connect($config['dsn'], $config['user'], $config['password']);
        $database = $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        if (!is_string($database) || !str_ends_with($database, '_test')) {
            throw new \RuntimeException('Integration tests require a dedicated database ending in _test.');
        }
        $this->tables = new TableNameResolver('t' . bin2hex(random_bytes(5)) . '_');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo, $this->tables)) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $names = $this->pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
            $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            try {
                foreach ($names as $name) {
                    if (is_string($name) && str_starts_with($name, $this->tables->prefix()) && preg_match('/^[a-z][a-z0-9_]*$/D', $name) === 1) {
                        $this->pdo->exec('DROP TABLE `' . $name . '`');
                    }
                }
            } finally {
                $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
        }
        parent::tearDown();
    }
}
