<?php

declare(strict_types=1);

use TrackingPlatform\Positions\PdoPositionReadRepository;
use TrackingPlatform\Shared\Config\RuntimeConfigLoader;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\PdoConnectionFactory;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\System\RetentionCleanupService;
use TrackingPlatform\Tracking\PdoTrackRepository;

// Standalone CLI entrypoint, also forbidden when included by a web request.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!isset($argv)) {
    fwrite(STDERR, "cron.php: CLI-Argumente fehlen; als eigenen PHP-CLI-Prozess starten. / CLI arguments unavailable; run as a separate PHP CLI process.\n");
    exit(1);
}

$locale = 'de';
$hostOverride = null;
$maxPoints = 5000;
$help = false;
$validOptions = true;
$seen = [];
foreach (array_slice($argv, 1) as $argument) {
    $name = explode('=', $argument, 2)[0];
    if (isset($seen[$name])) {
        $validOptions = false;
    }
    $seen[$name] = true;
    if ($argument === '--help') {
        $help = true;
    } elseif (preg_match('/\A--locale=(de|en)\z/D', $argument, $matches) === 1) {
        $locale = $matches[1];
    } elseif (str_starts_with($argument, '--db-host=')) {
        $hostOverride = substr($argument, strlen('--db-host='));
        if ($hostOverride === '' || preg_match('/[;=\x00-\x20]/', $hostOverride) === 1) {
            $validOptions = false;
        }
    } elseif (preg_match('/\A--max-points=([1-9][0-9]{0,3}|5000)\z/D', $argument, $matches) === 1) {
        $maxPoints = (int) $matches[1];
        if ($maxPoints > 5000) {
            $validOptions = false;
        }
    } else {
        $validOptions = false;
    }
}
$text = static fn(string $de, string $en): string => $locale === 'en' ? $en : $de;
$usage = $text('Aufruf', 'Usage') . ': php cron.php [--db-host=HOST] [--max-points=1..5000] [--locale=de|en] [--help]' . PHP_EOL;
if (!$validOptions) {
    fwrite(STDERR, $text('cron.php: Ungültige oder doppelte Option.', 'cron.php: Invalid or duplicate option.') . PHP_EOL . $usage);
    exit(1);
}
if ($help) {
    echo $usage;
    echo $text(
        'Verarbeitet Trackjobs in Schritten bis 5.000 Punkte, bis keine freie Arbeit vorliegt oder 30 Sekunden vergangen sind, und bereinigt im Leerlauf abgelaufene Altlasten. Mehrere Aufrufe dürfen verschiedene Geräte parallel verarbeiten.',
        'Processes track jobs in steps of up to 5,000 points until no unclaimed work is available or 30 seconds have elapsed, and cleans expired obsolete records when idle. Concurrent invocations may process different devices.',
    ) . PHP_EOL;
    exit(0);
}
if (PHP_INT_SIZE !== 8 || PHP_VERSION_ID < 80200 || PHP_VERSION_ID >= 90000) {
    fwrite(STDERR, $text('cron.php: 64-Bit-PHP ab 8.2 und unter 9.0 erforderlich.', 'cron.php: 64-bit PHP >=8.2 and <9.0 is required.') . PHP_EOL);
    exit(1);
}
if (!is_file(__DIR__ . '/vendor/autoload.php')) {
    fwrite(STDERR, $text('cron.php: Die Laufzeitabhängigkeiten fehlen (vendor/autoload.php).', 'cron.php: Runtime dependencies are missing (vendor/autoload.php).') . PHP_EOL);
    exit(1);
}

require_once __DIR__ . '/update-bootstrap.php';
TrackingPlatformUpdateRuntime::enter(__DIR__, true);

$exitCode = 0;
$phase = 'configuration';
$pdo = null;
try {
    require __DIR__ . '/vendor/autoload.php';
    $config = (new RuntimeConfigLoader())->load(__DIR__ . '/config/runtime.php');
    $database = $config->database;
    $phase = 'connection';
    $pdo = (new PdoConnectionFactory())->connect(
        'mysql:host=' . ($hostOverride ?? $database->host) . ';port=' . $database->port . ';dbname=' . $database->name . ';charset=utf8mb4',
        $database->user,
        $database->password,
    );
    $tables = new TableNameResolver($database->tablePrefix);
    $phase = 'schema';
    if (MigrationRunnerFactory::create($pdo, $tables, __DIR__ . '/database/migrations')->plan()->pending !== []) {
        throw new RuntimeException('Pending migrations');
    }
    $phase = 'processing';
    $reader = new PdoPositionReadRepository($pdo, $tables, $config->limits->mapMaxSourcePoints);
    $tracks = new PdoTrackRepository($pdo, $tables, positionReader: $reader);
    $count = 'SELECT COUNT(*) FROM ' . $tables->resolve('tracking_recompute_jobs') . " WHERE state IN ('pending', 'running', 'failed')";
    $counter = $pdo->prepare($count);
    if ($counter === false) {
        throw new RuntimeException('Job count unavailable');
    }
    $counter->execute();
    $openBefore = (int) $counter->fetchColumn();
    $deadline = hrtime(true) + 30_000_000_000;
    $steps = 0;
    $points = 0;
    $state = 'idle';
    $failedDevices = [];
    $excludedDevices = [];
    $excludedJobs = 0;
    while (hrtime(true) < $deadline) {
        $remaining = max(1, $maxPoints - $points);
        $result = $tracks->processNextBatch($remaining, skipDeviceIds: $excludedDevices, deadlineNanoseconds: $deadline);
        ++$steps;
        $points += $result->processedPoints;
        $state = $result->state;
        if ($state === 'failed') {
            $exitCode = 2;
            fwrite(STDERR, sprintf($text(
                'cron.php: Job %d ist fehlgeschlagen: %s',
                'cron.php: Job %d failed: %s',
            ), $result->jobId ?? 0, $result->error ?? 'recompute_failed') . PHP_EOL);
            if ($result->deviceId === null) {
                break;
            }
            $failedDevices[$result->deviceId] = $result->deviceId;
            if ($result->blocksDevice) {
                $excludedDevices[] = $result->deviceId;
            }
        } elseif ($state === 'excluded') {
            $exitCode = 2;
            ++$excludedJobs;
            fwrite(STDERR, sprintf($text(
                'cron.php: Beschädigter oder unvollständiger Job %d wurde ausgeschlossen: %s',
                'cron.php: Corrupted or incomplete job %d was excluded: %s',
            ), $result->jobId ?? 0, $result->error ?? 'recompute_state') . PHP_EOL);
        } elseif ($state === 'idle') {
            break;
        }
        if ($points >= $maxPoints) {
            break;
        }
    }
    $cleanupDeleted = 0;
    if ($state === 'idle' && $config->limits->cleanupRetentionDays > 0 && ($deadline - hrtime(true)) >= 3_000_000_000) {
        $cleanupDeleted = (new RetentionCleanupService($pdo, $tables))->run(
            $config->limits->cleanupRetentionDays,
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
            $deadline,
        )->totalDeleted();
    }
    $counter->execute();
    $openAfter = (int) $counter->fetchColumn();
    echo sprintf($text(
        'cron.php: Schritte=%d, state=%s, Punkte=%d, offene Jobs=%d -> %d, fehlerhafte Geräte=%d, ausgeschlossene Jobs=%d, bereinigt=%d',
        'cron.php: steps=%d, state=%s, points=%d, open jobs=%d -> %d, failed devices=%d, excluded jobs=%d, cleaned=%d',
    ), $steps, $state, $points, $openBefore, $openAfter, count($failedDevices), $excludedJobs, $cleanupDeleted) . PHP_EOL;
    if ($failedDevices !== []) {
        fwrite(STDERR, $text('cron.php: Fehlgeschlagene Jobs bleiben offen; andere verfügbare Arbeit wurde weiterbearbeitet.', 'cron.php: Failed jobs remain open; other available work was processed.') . PHP_EOL);
    }
} catch (Throwable) {
    $message = match ($phase) {
        'configuration' => $text('Konfiguration oder Laufzeitabhängigkeiten konnten nicht geladen werden.', 'Configuration or runtime dependencies could not be loaded.'),
        'connection' => $text('Datenbankverbindung fehlgeschlagen. Host, Port, Zugangsdaten und Berechtigungen prüfen.', 'Database connection failed. Check host, port, credentials and permissions.'),
        'schema' => $text('Der Migrationsstatus ist ausstehend oder ungültig. Die Systemaktualisierung im Backend prüfen.', 'Migrations are pending or invalid. Check System update in the backend.'),
        default => $text('Die Jobverarbeitung ist fehlgeschlagen.', 'Job processing failed.'),
    };
    fwrite(STDERR, 'cron.php: ' . $message . PHP_EOL);
    $exitCode = 1;
}
exit($exitCode);
