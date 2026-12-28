<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Database;

use PDO;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Tests\Support\DatabaseTestCase;

final class OperationModeMigrationTest extends DatabaseTestCase
{
    public function testFreshInstallationHasOperationModesAndTrackOrderIndex(): void
    {
        MigrationRunnerFactory::create($this->pdo, $this->tables, dirname(__DIR__, 3) . '/source/database/migrations')->apply();
        $devices = $this->tables->resolve('device_debug_configuration');
        $columns = $this->pdo->query("SHOW COLUMNS FROM {$devices}")->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('operation_mode', $columns);
        self::assertNotContains('debug_mode', $columns);
        $table = $this->tables->resolve('track_positions');
        $index = $this->pdo->query("SHOW INDEX FROM {$table} WHERE Key_name = 'idx_track_positions_order'")->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame(['track_id', 'position_order', 'position_id'], array_column($index, 'Column_name'));
    }
}
