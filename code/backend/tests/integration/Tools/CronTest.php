<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Tools;

use DateTimeImmutable;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use TrackingPlatform\Positions\IngestService;
use TrackingPlatform\Positions\PdoPositionRepository;
use TrackingPlatform\Positions\PositionValidationResult;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;
use TrackingPlatform\Tracking\PdoTrackRepository;
use TrackingPlatform\Tracking\TrackRecomputeConfiguration;

final class CronTest extends DatabaseTestCase
{
    private string $directory;
    /** @var array<mixed> */
    private array $config;
    /** @var array{host: string, port: int, name: string, user: string, password: string, charset: string, collation: string, table_prefix: string} */
    private array $database;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $server = dirname(__DIR__, 3) . '/source';
        MigrationRunnerFactory::create($this->pdo, $this->tables, $server . '/database/migrations')->apply();
        $this->now = new DateTimeImmutable('2026-10-22T10:00:00Z');
        $this->directory = sys_get_temp_dir() . '/tracking-cron-' . bin2hex(random_bytes(8));
        foreach (['config', 'vendor', 'database/migrations', 'storage', 'logs', 'firmware'] as $path) {
            mkdir($this->directory . '/' . $path, 0700, true);
        }
        copy($server . '/cron.php', $this->directory . '/cron.php');
        copy($server . '/update-bootstrap.php', $this->directory . '/update-bootstrap.php');
        file_put_contents($this->directory . '/vendor/autoload.php', '<?php require ' . var_export($server . '/vendor/autoload.php', true) . ';');
        foreach (['known-schema.php', 'known-schema-steps.php', ...array_map(static fn(string $path): string => 'migrations/' . basename($path), glob($server . '/database/migrations/*.sql.php') ?: [])] as $path) {
            copy($server . '/database/' . $path, $this->directory . '/database/' . $path);
        }
        $connection = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        self::assertIsArray($connection);
        self::assertIsString($connection['dsn'] ?? null);
        self::assertIsString($connection['user'] ?? null);
        self::assertIsString($connection['password'] ?? null);
        $parts = [];
        foreach (explode(';', substr($connection['dsn'], strlen('mysql:'))) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $parts[$key] = $value;
        }
        $config = require $server . '/config/runtime.example.php';
        self::assertIsArray($config);
        self::assertIsArray($config['security'] ?? null);
        self::assertIsArray($config['paths'] ?? null);
        self::assertIsString($parts['host'] ?? null);
        $databaseName = $this->query('SELECT DATABASE()')->fetchColumn();
        self::assertIsString($databaseName);
        $this->database = [
            'host' => $parts['host'], 'port' => (int) ($parts['port'] ?? 3306),
            'name' => $databaseName,
            'user' => $connection['user'], 'password' => $connection['password'],
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'table_prefix' => $this->tables->prefix(),
        ];
        $config['database'] = $this->database;
        $config['security']['bcrypt_pepper'] = bin2hex(random_bytes(32));
        foreach (['storage', 'logs', 'firmware'] as $key) {
            $config['paths'][$key] = $this->directory . '/' . $key;
        }
        $this->config = $config;
        $this->writeConfig();
    }

    protected function tearDown(): void
    {
        if (isset($this->directory) && is_dir($this->directory)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                self::assertInstanceOf(\SplFileInfo::class, $file);
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    public function testIdleHelpAndInvalidOptionsAreLocalizedAndDoNotExposeArguments(): void
    {
        foreach (['de', 'en'] as $locale) {
            [$exit, $out, $error] = $this->runCron(['--locale=' . $locale]);
            self::assertSame(0, $exit, $error);
            self::assertSame('', $error);
            self::assertStringContainsString('state=idle', $out);
            self::assertStringContainsString($locale === 'de' ? 'Schritte=1' : 'steps=1', $out);
        }
        [$exit, $out, $error] = $this->runCron([], ['-d', 'register_argc_argv=0']);
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('state=idle', $out);
        [$exit, $out, $error] = $this->runCron([], ['-r', 'unset($argv); require ' . var_export($this->directory . '/cron.php', true) . ';']);
        self::assertSame(1, $exit);
        self::assertSame('', $out);
        self::assertStringContainsString('CLI arguments unavailable', $error);
        unlink($this->directory . '/config/runtime.php');
        [$exit, $out] = $this->runCron(['--help', '--locale=en']);
        self::assertSame(0, $exit);
        self::assertStringContainsString('Usage:', $out);
        foreach ([['--unknown=private-test-value'], ['--db-host='], ['--db-host=localhost;dbname=other'], ['--max-points=0'], ['--max-points=5001'], ['--locale=de', '--locale=en']] as $arguments) {
            [$exit, $out, $error] = $this->runCron($arguments);
            self::assertSame(1, $exit);
            self::assertSame('', $out);
            self::assertStringContainsString('--help', $error);
            self::assertStringNotContainsString('private-test-value', $error);
            self::assertStringNotContainsString('dbname=other', $error);
        }
        [$exit, , $error] = $this->runCron(['--locale=en']);
        self::assertSame(1, $exit);
        self::assertStringContainsString('Configuration', $error);
        unlink($this->directory . '/vendor/autoload.php');
        [$exit, , $error] = $this->runCron(['--locale=en']);
        self::assertSame(1, $exit);
        self::assertStringContainsString('dependencies', $error);
    }

    public function testExplicitHostOverrideWorksWithoutAutomaticFallback(): void
    {
        $host = $this->database['host'];
        $this->config['database'] = [...$this->database, 'host' => 'cron-database.invalid'];
        $this->writeConfig();
        [$exit, $out, $error] = $this->runCron(['--locale=en']);
        self::assertSame(1, $exit);
        self::assertSame('', $out);
        self::assertStringContainsString('Database connection failed', $error);
        self::assertStringNotContainsString($this->database['password'], $error);
        [$exit, $out, $error] = $this->runCron(['--locale=en', '--db-host=' . $host]);
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('state=idle', $out);
    }

    public function testRunDrainsMoreThanFiftyJobsWithoutAnotherInvocation(): void
    {
        for ($i = 0; $i < 51; ++$i) {
            [$device] = $this->device();
            $this->enqueue($device, 1);
        }
        [$exit, $out, $error] = $this->runCron(['--locale=en']);
        self::assertSame(0, $exit, $error);
        $matches = [];
        if (preg_match('/steps=([1-9][0-9]*), state=idle, points=0, open jobs=51 -> 0/', $out, $matches) !== 1) {
            self::fail('Cron did not drain all 51 jobs: ' . $out);
        }
        $steps = $matches[1];
        self::assertGreaterThan(51, (int) $steps);
        self::assertSame(51, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . " WHERE state='published'")->fetchColumn());
    }

    public function testLargeSingleDeviceBacklogSelectsItsHeadWithinTheWorkerDeadline(): void
    {
        [$device] = $this->device();
        $this->enqueue($device, 1);
        $table = $this->tables->resolve('tracking_recompute_jobs');
        $copy = 'INSERT INTO ' . $table . ' (device_id, from_at, to_at, state, algorithm_version, configuration_json, configuration_sha256, state_json, attempt_count, created_at, updated_at, work_kind, input_ready) SELECT device_id, from_at, to_at, state, algorithm_version, configuration_json, configuration_sha256, state_json, attempt_count, created_at, updated_at, work_kind, input_ready FROM ' . $table . ' WHERE device_id = ? LIMIT ';
        $rows = 1;
        for ($step = 0; $step < 14; ++$step) {
            $statement = $this->pdo->prepare($copy . $rows);
            $statement->execute([$device]);
            $rows *= 2;
        }
        self::assertSame(16384, (int) $this->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn());
        $started = hrtime(true);
        $result = (new PdoTrackRepository($this->pdo, $this->tables))->processNextBatch(500, $this->now, deadlineNanoseconds: $started + 10_000_000_000);
        self::assertSame($device, $result->deviceId);
        self::assertNotSame('idle', $result->state);
        self::assertLessThan(10.0, (hrtime(true) - $started) / 1_000_000_000);
        self::assertSame(15885, (int) $this->query('SELECT COUNT(*) FROM ' . $table . " WHERE state <> 'published'")->fetchColumn());
    }

    public function testRealPositionPagesAreProcessedAndRawDataRemains(): void
    {
        [$device, $token] = $this->device();
        $service = new IngestService(new PdoPositionRepository($this->pdo, $this->tables));
        $points = [];
        for ($i = 0; $i < 501; ++$i) {
            $points[] = ['timestamp' => $this->now->modify('+' . $i . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $i / 100000, 'longitude' => 12];
        }
        foreach (array_chunk($points, 100) as $batch) {
            self::assertSame(200, $service->ingest($token, self::positionBatch(json_encode($batch, JSON_THROW_ON_ERROR)), $this->now->modify('+1 hour'))->status);
        }
        (new PdoTrackRepository($this->pdo, $this->tables))->enqueueRange($device, $this->now, $this->now->modify('+1 hour'), new TrackRecomputeConfiguration(), $this->now);
        [$exit, $out, $error] = $this->runCron(['--locale=en', '--max-points=500']);
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('state=pending, points=500, open jobs=1 -> 1', $out);
        [$exit, $out, $error] = $this->runCron(['--locale=en', '--max-points=5000']);
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('state=idle, points=1, open jobs=1 -> 0', $out);
        self::assertSame(501, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('positions'))->fetchColumn());
        self::assertSame(1, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . " WHERE state='published'")->fetchColumn());
    }

    /** @return iterable<string, array{float, int, int}> */
    public static function fiveThousandPointPatterns(): iterable
    {
        yield 'stationary checkpoints' => [0.0, 9, 0];
        yield 'moving track members' => [0.00001, 1, 4900];
    }

    #[DataProvider('fiveThousandPointPatterns')]
    public function testRepositoryAllowsFiveThousandPointCronStep(float $latitudeStep, int $expectedCheckpoints, int $minimumTrackPositions): void
    {
        [$device, $token] = $this->device();
        $service = new IngestService(new PdoPositionRepository($this->pdo, $this->tables));
        $points = [];
        for ($index = 0; $index < 5001; ++$index) {
            $points[] = ['timestamp' => $this->now->modify('+' . $index . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $index * $latitudeStep, 'longitude' => 12];
        }
        foreach (array_chunk($points, 100) as $batch) {
            self::assertSame(200, $service->ingest($token, self::positionBatch(json_encode($batch, JSON_THROW_ON_ERROR)), $this->now->modify('+2 hours'))->status);
        }
        $tracks = new PdoTrackRepository($this->pdo, $this->tables);
        $tracks->enqueueRange($device, $this->now, $this->now->modify('+2 hours'), new TrackRecomputeConfiguration(), $this->now);
        unset($points);
        $questions = static function (PDO $pdo): int {
            $statement = $pdo->query("SHOW SESSION STATUS LIKE 'Questions'");
            self::assertNotFalse($statement);
            $row = $statement->fetch(PDO::FETCH_NUM);
            self::assertIsArray($row);
            return (int) $row[1];
        };
        $questionsBefore = $questions($this->pdo);
        $previousLimit = ini_get('memory_limit');
        self::assertNotFalse($previousLimit);
        self::assertNotFalse(ini_set('memory_limit', '128M'));
        memory_reset_peak_usage();
        $started = hrtime(true);

        try {
            $result = $tracks->processNextBatch(5000, $this->now);
            $peak = memory_get_peak_usage(true);
        } finally {
            ini_set('memory_limit', $previousLimit);
        }
        $elapsed = (hrtime(true) - $started) / 1_000_000_000;
        $questionCount = $questions($this->pdo) - $questionsBefore;

        self::assertSame('pending', $result->state);
        self::assertSame(5000, $result->processedPoints);
        self::assertSame(5001, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('positions'))->fetchColumn());
        self::assertSame($expectedCheckpoints, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_motion_checkpoints'))->fetchColumn());
        self::assertGreaterThanOrEqual($minimumTrackPositions, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('track_positions'))->fetchColumn());
        self::assertLessThan(200, $questionCount, 'The 5,000-point calculation issued per-point SQL requests.');
        self::assertLessThan(30.0, $elapsed, 'The 5,000-point calculation exceeded the cron worker deadline.');
        self::assertLessThanOrEqual((int) floor(128 * 1024 * 1024 * 0.85), $peak, 'The calculation used the reserved 15% PHP memory.');
    }

    public function testBusyDeviceIsSkippedWhileOtherDevicesAreProcessedAndLocksAreReleased(): void
    {
        [$device] = $this->device();
        $this->enqueue($device, 1);
        [$other] = $this->device();
        $this->enqueue($other, 1);
        $name = $this->deviceLockName($device);
        $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$name]);
        self::assertSame(1, (int) $lock->fetchColumn());
        try {
            [$exit, $out, $error] = $this->runCron(['--locale=en']);
            self::assertSame(0, $exit, $error);
            self::assertStringContainsString('open jobs=2 -> 1', $out);
            $rows = $this->query('SELECT device_id, state, attempt_count FROM ' . $this->tables->resolve('tracking_recompute_jobs') . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
            self::assertSame(['pending', 'published'], array_column($rows, 'state'));
            self::assertIsArray($rows[0]);
            self::assertIsArray($rows[1]);
            self::assertIsInt($rows[0]['attempt_count']);
            self::assertIsInt($rows[1]['attempt_count']);
            self::assertSame(0, $rows[0]['attempt_count']);
            self::assertGreaterThan(1, $rows[1]['attempt_count']);
            $free = $this->pdo->prepare('SELECT IS_FREE_LOCK(?)');
            $free->execute([$this->deviceLockName($other)]);
            self::assertSame(1, (int) $free->fetchColumn());
        } finally {
            $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
        [$exit, $out, $error] = $this->runCron(['--locale=en']);
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('open jobs=1 -> 0', $out);
        $lock = $this->pdo->prepare('SELECT IS_FREE_LOCK(?)');
        $lock->execute([$name]);
        self::assertSame(1, (int) $lock->fetchColumn());
    }

    public function testConcurrentCronDrainsTenDevicesWhileNewPositionsArrive(): void
    {
        $queue = new PdoTrackRepository($this->pdo, $this->tables);
        $service = $this->incrementalIngestService($queue);
        $devices = [];
        foreach (range(0, 9) as $number) {
            [$device, $token] = $this->device();
            $devices[] = [$device, $token];
            $points = [];
            for ($index = 0; $index < 600; ++$index) {
                $points[] = ['timestamp' => $this->now->modify('+' . $index . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $index * 0.001, 'longitude' => 12 + $number * 0.01];
            }
            foreach (array_chunk($points, 100) as $batch) {
                self::assertSame(200, $service->ingest($token, self::positionBatch(json_encode($batch, JSON_THROW_ON_ERROR)), $this->now->modify('+1 hour'))->status);
            }
        }
        $progress = $this->tables->resolve('tracking_device_progress');
        $trigger = $this->tables->prefix() . 'incremental_observation_delay';
        // Keep the active claims observable without slowing each raw point.
        $this->pdo->exec('CREATE TRIGGER ' . $trigger . ' BEFORE INSERT ON ' . $progress . ' FOR EACH ROW DO SLEEP(0.15)');
        $processes = $allPipes = [];
        $overlap = false;
        $maxUploadSeconds = 0.0;
        try {
            for ($worker = 0; $worker < 2; ++$worker) {
                $process = proc_open([PHP_BINARY, $this->directory . '/cron.php', '--locale=en'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                fclose($pipes[0]);
                $processes[] = $process;
                $allPipes[] = [$pipes[1], $pipes[2]];
            }
            $claim = $this->pdo->prepare('SELECT IS_USED_LOCK(?)');
            for ($round = 0; $round < 2; ++$round) {
                foreach ($devices as $number => [$device, $token]) {
                    foreach ($devices as [$candidate]) {
                        $claim->execute([$this->deviceLockName($candidate)]);
                        $overlap = $overlap || $claim->fetchColumn() !== null;
                    }
                    $points = [];
                    for ($index = 600 + 100 * $round; $index < 700 + 100 * $round; ++$index) {
                        $points[] = ['timestamp' => $this->now->modify('+' . $index . ' seconds')->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47 + $index * 0.001, 'longitude' => 12 + $number * 0.01];
                    }
                    $started = hrtime(true);
                    self::assertSame(200, $service->ingest($token, self::positionBatch(json_encode($points, JSON_THROW_ON_ERROR)), $this->now->modify('+1 hour'))->status);
                    $maxUploadSeconds = max($maxUploadSeconds, (hrtime(true) - $started) / 1_000_000_000);
                }
            }
            foreach ($processes as $index => $process) {
                [$outPipe, $errorPipe] = $allPipes[$index];
                $out = stream_get_contents($outPipe);
                $error = stream_get_contents($errorPipe);
                self::assertIsString($out);
                self::assertIsString($error);
                $exit = proc_close($process);
                unset($processes[$index]);
                self::assertSame(0, $exit, $error . $out);
                self::assertStringContainsString('state=idle', $out);
                self::assertSame('', $error);
            }
        } finally {
            foreach ($processes as $process) {
                proc_terminate($process, 9);
                proc_close($process);
            }
            foreach ($allPipes as $pipes) {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
            }
            $this->pdo->exec('DROP TRIGGER ' . $trigger);
        }
        self::assertTrue($overlap, 'Uploads must overlap real device claims.');
        self::assertLessThan(5.0, $maxUploadSeconds, 'Uploads stay bounded while workers process a backlog.');
        self::assertSame(8000, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('positions'))->fetchColumn());
        self::assertSame(0, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . " WHERE state <> 'published'")->fetchColumn());
        self::assertSame(10, (int) $this->query('SELECT COUNT(*) FROM ' . $progress)->fetchColumn());
        foreach ($devices as [$device]) {
            $visible = $queue->list($device);
            self::assertCount(1, $visible);
            self::assertCount(800, $queue->positions($visible[0]->id));
            $distinct = $this->pdo->prepare('SELECT COUNT(DISTINCT position_id), COUNT(*) FROM ' . $this->tables->resolve('track_positions') . ' WHERE track_id = ?');
            $distinct->execute([$visible[0]->id]);
            self::assertSame([800, 800], $distinct->fetch(PDO::FETCH_NUM));
        }
    }

    public function testCorruptJobIsExcludedWithoutBlockingOtherJobs(): void
    {
        [$device] = $this->device();
        $this->enqueue($device, 2);
        [$other] = $this->device();
        $this->enqueue($other, 1);
        $table = $this->tables->resolve('tracking_recompute_jobs');
        $this->pdo->exec("UPDATE {$table} SET configuration_json='{}' ORDER BY id LIMIT 1");
        [$exit, $out, $error] = $this->runCron(['--locale=en']);
        self::assertSame(2, $exit);
        self::assertStringContainsString('state=idle', $out);
        self::assertStringContainsString('failed devices=0', $out);
        self::assertStringContainsString('excluded jobs=1', $out);
        self::assertStringContainsString('Corrupted or incomplete job', $error);
        self::assertStringContainsString('recompute_configuration', $error);
        self::assertSame(['published', 'published', 'published'], $this->query('SELECT state FROM ' . $table . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        $result = $this->query('SELECT result_json FROM ' . $table . ' ORDER BY id LIMIT 1')->fetchColumn();
        self::assertIsString($result);
        self::assertSame(['success' => false, 'error' => 'recompute_configuration', 'excluded' => true], json_decode($result, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testTwoCronProcessesHoldDifferentDeviceClaimsAtTheSameTime(): void
    {
        [$first] = $this->device();
        [$second] = $this->device();
        $this->enqueue($first, 1);
        $this->enqueue($second, 1);
        $table = $this->tables->resolve('tracking_recompute_jobs');
        $this->pdo->exec('CREATE TRIGGER ' . $this->tables->prefix() . 'cron_parallel BEFORE UPDATE ON ' . $table
            . " FOR EACH ROW BEGIN IF NEW.state = 'running' THEN DO SLEEP(5); END IF; END");
        $processes = [];
        $allPipes = [];
        try {
            foreach ([$first, $second] as $device) {
                $process = proc_open([PHP_BINARY, $this->directory . '/cron.php', '--locale=en'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                $processes[] = $process;
                fclose($pipes[0]);
                $allPipes[] = [$pipes[1], $pipes[2]];
                $owner = null;
                $deadline = microtime(true) + 15;
                do {
                    $lock = $this->pdo->prepare('SELECT IS_USED_LOCK(?)');
                    $lock->execute([$this->deviceLockName($device)]);
                    $owner = $lock->fetchColumn();
                    if ($owner === null) {
                        usleep(10000);
                    }
                } while ($owner === null && microtime(true) < $deadline);
                self::assertNotNull($owner, 'Each process must acquire its own device.');
            }
            $owners = [];
            foreach ([$first, $second] as $device) {
                $lock = $this->pdo->prepare('SELECT IS_USED_LOCK(?)');
                $lock->execute([$this->deviceLockName($device)]);
                $owners[] = $lock->fetchColumn();
            }
            self::assertNotNull($owners[0]);
            self::assertNotNull($owners[1]);
            self::assertNotSame($owners[0], $owners[1], 'Device claims must belong to different live sessions.');
            foreach ($processes as $index => $process) {
                $currentPipes = $allPipes[$index] ?? null;
                self::assertNotNull($currentPipes);
                $out = stream_get_contents($currentPipes[0]);
                $error = stream_get_contents($currentPipes[1]);
                if (is_resource($currentPipes[0])) {
                    fclose($currentPipes[0]);
                }
                if (is_resource($currentPipes[1])) {
                    fclose($currentPipes[1]);
                }
                unset($allPipes[$index]);
                $exit = proc_close($process);
                unset($processes[$index]);
                self::assertSame(0, $exit, (string) $error);
                self::assertStringContainsString('state=pending', (string) $out);
            }
        } finally {
            foreach ($processes as $process) {
                if (is_resource($process)) {
                    proc_terminate($process);
                    proc_close($process);
                }
            }
            foreach ($allPipes as $pipes) {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
            }
            $this->pdo->exec('DROP TRIGGER IF EXISTS ' . $this->tables->prefix() . 'cron_parallel');
        }
        foreach ([$first, $second] as $device) {
            $free = $this->pdo->prepare('SELECT IS_FREE_LOCK(?)');
            $free->execute([$this->deviceLockName($device)]);
            self::assertSame(1, (int) $free->fetchColumn());
        }
        [$exit, $out, $error] = $this->runCron(['--locale=en']);
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('state=idle', $out);
        self::assertSame(['published', 'published'], $this->query('SELECT state FROM ' . $table . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        foreach ($this->query('SELECT attempt_count FROM ' . $table . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $attempts) {
            self::assertGreaterThan(1, $attempts);
        }
    }

    public function testKilledIncrementalWorkerReleasesClaimAndRollsBackVisibleTrackAndCheckpoint(): void
    {
        [$device, $token] = $this->device();
        $queue = new PdoTrackRepository($this->pdo, $this->tables);
        $service = $this->incrementalIngestService($queue);
        self::assertSame(200, $service->ingest($token, self::positionBatch('[{"timestamp":"2026-10-22T10:00:00.000Z","latitude":47,"longitude":12},{"timestamp":"2026-10-22T10:00:01.000Z","latitude":47.001,"longitude":12},{"timestamp":"2026-10-22T10:00:02.000Z","latitude":47.002,"longitude":12}]'), $this->now)->status);
        $this->publishNextJob($queue);
        $visible = $queue->list($device);
        self::assertCount(1, $visible);
        $progress = $this->query('SELECT * FROM ' . $this->tables->resolve('tracking_device_progress'))->fetchAll(PDO::FETCH_ASSOC);
        $checkpoints = $this->query('SELECT * FROM ' . $this->tables->resolve('tracking_motion_checkpoints'))->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame(200, $service->ingest($token, self::positionBatch('[{"timestamp":"2026-10-22T10:00:03.000Z","latitude":47.003,"longitude":12},{"timestamp":"2026-10-22T10:00:04.000Z","latitude":47.004,"longitude":12},{"timestamp":"2026-10-22T10:00:05.000Z","latitude":47.005,"longitude":12}]'), $this->now)->status);
        $table = $this->tables->resolve('tracking_recompute_jobs');
        $trigger = $this->tables->prefix() . 'cron_kill';
        $this->pdo->exec('CREATE TRIGGER ' . $trigger . ' BEFORE INSERT ON ' . $this->tables->resolve('track_positions') . ' FOR EACH ROW BEGIN IF NEW.position_order = 4 THEN DO SLEEP(10); END IF; END');
        $process = proc_open([PHP_BINARY, $this->directory . '/cron.php', '--locale=en'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            $lock = $this->pdo->prepare('SELECT IS_USED_LOCK(?)');
            $deadline = microtime(true) + 15;
            do {
                $lock->execute([$this->deviceLockName($device)]);
                $owner = $lock->fetchColumn();
                if ($owner === null) {
                    usleep(10000);
                }
            } while ($owner === null && microtime(true) < $deadline);
            self::assertNotNull($owner, 'Worker never reached its device claim.');
            $query = $this->pdo->prepare('SELECT STATE, INFO FROM information_schema.PROCESSLIST WHERE ID = ?');
            $writing = false;
            $observed = [];
            do {
                $query->execute([$owner]);
                $row = $query->fetch(PDO::FETCH_ASSOC);
                $sql = is_array($row) ? $row['INFO'] : null;
                $observed[json_encode($row, JSON_THROW_ON_ERROR)] = true;
                // MariaDB exposes the trigger's active statement, rather than
                // its outer UPDATE, while this write transaction is paused.
                $writing = is_array($row) && $row['STATE'] === 'User sleep' && $sql === 'DO SLEEP(10)';
                if (!$writing) {
                    usleep(10000);
                }
            } while (!$writing && microtime(true) < $deadline);
            self::assertTrue($writing, 'Kill must interrupt a real in-flight write transaction: ' . implode(' / ', array_keys($observed)));
            self::assertTrue(proc_terminate($process, 9));
        } finally {
            proc_terminate($process, 9);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
        $lock = $this->pdo->prepare('SELECT IS_FREE_LOCK(?)');
        $deadline = microtime(true) + 15;
        do {
            $lock->execute([$this->deviceLockName($device)]);
            $free = (int) $lock->fetchColumn();
            if (!$free) {
                usleep(10000);
            }
        } while (!$free && microtime(true) < $deadline);
        self::assertSame(1, $free, 'Server must release the killed client session claim.');
        $this->pdo->exec('DROP TRIGGER ' . $trigger);
        self::assertSame(['state' => 'pending', 'attempt_count' => 0], $this->query('SELECT state, attempt_count FROM ' . $table . " WHERE state <> 'published'")->fetch(PDO::FETCH_ASSOC));
        self::assertEquals($visible, $queue->list($device));
        self::assertCount(3, $queue->positions($visible[0]->id));
        self::assertSame($progress, $this->query('SELECT * FROM ' . $this->tables->resolve('tracking_device_progress'))->fetchAll(PDO::FETCH_ASSOC));
        self::assertSame($checkpoints, $this->query('SELECT * FROM ' . $this->tables->resolve('tracking_motion_checkpoints'))->fetchAll(PDO::FETCH_ASSOC));
        [$exit, $out, $error] = $this->runCron(['--locale=en']);
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('open jobs=1 -> 0', $out);
        self::assertGreaterThan(1, (int) $this->query('SELECT attempt_count FROM ' . $table . ' ORDER BY id DESC LIMIT 1')->fetchColumn());
        self::assertSame($visible[0]->id, $queue->list($device)[0]->id);
        self::assertCount(6, $queue->positions($visible[0]->id));
    }

    public function testAbandonedRunningJobIsResumedAfterItsOldSessionIsGone(): void
    {
        [$device] = $this->device();
        $this->enqueue($device, 1);
        $table = $this->tables->resolve('tracking_recompute_jobs');
        $this->pdo->exec("UPDATE {$table} SET state = 'running', attempt_count = 4");
        [$exit, $out, $error] = $this->runCron(['--locale=en']);
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('open jobs=1 -> 0', $out);
        $job = $this->query('SELECT state, attempt_count FROM ' . $table)->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($job);
        self::assertSame('published', $job['state']);
        self::assertGreaterThan(5, $job['attempt_count']);
    }

    public function testCorruptAbandonedRunningJobIsExcludedWithoutRetry(): void
    {
        [$device] = $this->device();
        $this->enqueue($device, 1);
        $table = $this->tables->resolve('tracking_recompute_jobs');
        $this->pdo->exec("UPDATE {$table} SET state = 'running', attempt_count = 4, configuration_json = '{}'");
        [$exit, $out, $error] = $this->runCron(['--locale=en']);
        self::assertSame(2, $exit);
        self::assertStringContainsString('excluded jobs=1', $out);
        self::assertStringContainsString('Corrupted or incomplete job', $error);
        $job = $this->query('SELECT state, attempt_count, error_message, result_json FROM ' . $table)->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($job);
        self::assertSame('published', $job['state']);
        self::assertSame(5, $job['attempt_count']);
        self::assertSame('recompute_configuration', $job['error_message']);
        self::assertSame(['success' => false, 'error' => 'recompute_configuration', 'excluded' => true], json_decode((string) $job['result_json'], true, flags: JSON_THROW_ON_ERROR));
    }

    public function testPendingMigrationsPreventJobProcessingAndAreNotApplied(): void
    {
        [$device] = $this->device();
        $this->enqueue($device, 1);
        $this->pdo->exec('DELETE FROM ' . $this->tables->resolve('schema_migrations') . " WHERE version='0.2.0'");
        $migrations = $this->query('SELECT * FROM ' . $this->tables->resolve('schema_migrations') . ' ORDER BY version');
        self::assertNotFalse($migrations);
        $before = $migrations->fetchAll(PDO::FETCH_ASSOC);
        [$exit, $out, $error] = $this->runCron(['--locale=en']);
        self::assertSame(1, $exit);
        self::assertSame('', $out);
        self::assertStringContainsString('Migrations are pending or invalid', $error);
        $migrations = $this->query('SELECT * FROM ' . $this->tables->resolve('schema_migrations') . ' ORDER BY version');
        self::assertNotFalse($migrations);
        self::assertSame($before, $migrations->fetchAll(PDO::FETCH_ASSOC));
        self::assertSame(0, (int) $this->query('SELECT SUM(attempt_count) FROM ' . $this->tables->resolve('tracking_recompute_jobs'))->fetchColumn());
    }

    public function testThirtySecondBudgetFinishesCurrentStepAndLeavesFurtherJobsOpen(): void
    {
        [$device] = $this->device();
        $this->enqueue($device, 40);
        $this->pdo->exec('CREATE TRIGGER ' . $this->tables->prefix() . 'cron_delay BEFORE UPDATE ON ' . $this->tables->resolve('tracking_recompute_jobs') . ' FOR EACH ROW DO SLEEP(0.75)');
        $start = hrtime(true);
        [$exit, $out, $error] = $this->runCron(['--locale=en']);
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        self::assertSame(0, $exit, $error);
        self::assertGreaterThanOrEqual(30, $seconds);
        self::assertLessThan(40, $seconds);
        self::assertMatchesRegularExpression('/steps=([1-9]|[1-4][0-9]), state=(?:pending|published)/', $out);
        $open = (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . " WHERE state='pending'")->fetchColumn();
        self::assertGreaterThan(0, $open);
        self::assertLessThan(40, $open);
        self::assertSame(0, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . " WHERE state='running'")->fetchColumn());
        self::assertGreaterThan(0, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . " WHERE state='published'")->fetchColumn());
        self::assertGreaterThan(0, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracking_recompute_jobs') . " WHERE state='pending' AND publication_state_json IS NOT NULL")->fetchColumn());
    }

    public function testQueueSchemaDriftFailsProcessingWithoutExposingSqlErrors(): void
    {
        $table = $this->tables->resolve('tracking_recompute_jobs');
        $this->pdo->exec('RENAME TABLE ' . $table . ' TO ' . $table . '_drift');
        [$exit, $out, $error] = $this->runCron(['--locale=en']);
        self::assertSame(1, $exit);
        self::assertSame('', $out);
        self::assertStringContainsString('Job processing failed', $error);
        self::assertStringNotContainsString('SQLSTATE', $error);
    }

    public function testHttpAndWebIncludeAreDeniedBeforeAnyJobRuns(): void
    {
        [$device] = $this->device();
        $this->enqueue($device, 1);
        file_put_contents($this->directory . '/included.php', "<?php require __DIR__ . '/cron.php';");
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, $error ?? 'Socket creation failed.');
        $address = stream_socket_get_name($socket, false);
        self::assertIsString($address);
        fclose($socket);
        $process = proc_open([PHP_BINARY, '-S', $address, '-t', $this->directory], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            $ready = false;
            for ($i = 0; $i < 100; ++$i) {
                $probe = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
                if (is_resource($probe)) {
                    fclose($probe);
                    $ready = true;
                    break;
                }
                usleep(20000);
            }
            self::assertTrue($ready);
            foreach (['cron.php', 'included.php'] as $file) {
                $response = fopen('http://' . $address . '/' . $file, 'rb', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]));
                self::assertIsResource($response);
                $headers = stream_get_meta_data($response)['wrapper_data'];
                self::assertIsArray($headers);
                self::assertArrayHasKey(0, $headers);
                self::assertIsString($headers[0]);
                self::assertStringContainsString('404', $headers[0]);
                self::assertSame('', stream_get_contents($response));
                fclose($response);
            }
        } finally {
            proc_terminate($process);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
        self::assertSame(0, (int) $this->query('SELECT SUM(attempt_count) FROM ' . $this->tables->resolve('tracking_recompute_jobs'))->fetchColumn());
    }

    public function testCronRunsRetentionCleanupWhenIdleAndRespectsZeroSetting(): void
    {
        [$device, $token] = $this->device();
        $old = (new DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-120 days');
        $recent = (new DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-1 day');
        $service = new IngestService(new PdoPositionRepository($this->pdo, $this->tables));
        $payload = json_encode([
            ['timestamp' => $old->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47.1, 'longitude' => 12.1],
            ['timestamp' => $recent->format('Y-m-d\TH:i:s.v\Z'), 'latitude' => 47.2, 'longitude' => 12.2],
        ], JSON_THROW_ON_ERROR);
        self::assertSame(200, $service->ingest($token, self::positionBatch($payload), $recent)->status);
        $positionId = (int) $this->query('SELECT id FROM ' . $this->tables->resolve('positions') . ' ORDER BY measured_at ASC, id ASC LIMIT 1')->fetchColumn();
        $oldSql = $old->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('tracks') . " (public_id, device_id, start_position_id, end_position_id, start_at, end_at, status, detection_method, algorithm_version, revision, manually_edited, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 'invalid', 'manual', 'manual-v1', 2, 1, ?, ?)")
            ->execute([(new PublicIdGenerator())->generate('trp_'), $device, $positionId, $positionId, $oldSql, $oldSql, $oldSql, $oldSql]);
        $trackId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('track_positions') . ' (track_id, position_id, position_order) VALUES (?, ?, 0)')
            ->execute([$trackId, $positionId]);

        $this->config['limits']['cleanup_retention_days'] = 0;
        $this->writeConfig();
        [$exit, $out, $error] = $this->runCron(['--locale=en']);
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('cleaned=0', $out);
        self::assertSame(1, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracks'))->fetchColumn());
        self::assertSame(2, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('positions'))->fetchColumn());

        $this->config['limits']['cleanup_retention_days'] = 90;
        $this->writeConfig();
        [$exit, $out, $error] = $this->runCron(['--locale=en']);
        self::assertSame(0, $exit, $error);
        self::assertStringContainsString('cleaned=3', $out);
        self::assertSame(0, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('tracks'))->fetchColumn());
        self::assertSame(1, (int) $this->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('positions'))->fetchColumn());
    }

    private function incrementalIngestService(PdoTrackRepository $queue): IngestService
    {
        $enqueue = function (int $deviceId, array $items, DateTimeImmutable $receivedAt) use ($queue): void {
            $typed = [];
            foreach ($items as $item) {
                if (!$item instanceof PositionValidationResult) {
                    throw new \LogicException('Unexpected test position.');
                }
                $typed[] = $item;
            }
            $queue->enqueueForIngest($deviceId, $typed, $receivedAt);
        };
        return new IngestService(new PdoPositionRepository($this->pdo, $this->tables, recomputeEnqueueHook: $enqueue));
    }

    private function publishNextJob(PdoTrackRepository $queue): void
    {
        for ($step = 0; $step < 100; ++$step) {
            $result = $queue->processNextBatch(500, $this->now);
            if ($result->state === 'published') {
                return;
            }
            self::assertSame('pending', $result->state);
        }
        self::fail('Track job did not finish its bounded publication phases.');
    }

    private function query(string $sql): PDOStatement
    {
        $query = $this->pdo->query($sql);
        self::assertNotFalse($query);
        return $query;
    }

    /** @return array{int, string} */
    private function device(): array
    {
        $date = $this->now->format('Y-m-d H:i:s.v');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('users') . ' (public_id,email,password_hash,status,email_verified_at,preferred_locale,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([(new PublicIdGenerator())->generate('usr_'), bin2hex(random_bytes(8)) . '@example.test', 'synthetic-hash', 'active', $date, 'de', $date, $date]);
        $owner = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('devices') . ' (public_id,owner_user_id,name,created_at,updated_at) VALUES (?,?,?,?,?)')
            ->execute([(new PublicIdGenerator())->generate('dev_'), $owner, 'Cron test', $date, $date]);
        $device = (int) $this->pdo->lastInsertId();
        $token = (new TokenService())->generate('dvt_');
        $this->pdo->prepare('INSERT INTO ' . $this->tables->resolve('device_tokens') . ' (device_id,generation_no,token_prefix,token_hash,status,created_at) VALUES (?,1,?,?,?,?)')
            ->execute([$device, (new TokenService())->prefix($token), hash('sha256', $token, true), 'active', $date]);
        return [$device, $token];
    }

    private function enqueue(int $device, int $count): void
    {
        $queue = new PdoTrackRepository($this->pdo, $this->tables);
        for ($i = 0; $i < $count; ++$i) {
            // Distinct ranges preserve independent work for failure/budget
            // tests; identical ranges are deliberately coalesced by enqueue.
            $from = $this->now->modify('+' . (2 * $i) . ' minutes');
            $queue->enqueueRange($device, $from, $from->modify('+1 minute'), new TrackRecomputeConfiguration(), $this->now);
        }
    }

    private function deviceLockName(int $deviceId): string
    {
        return 'tracking-device:' . substr(hash('sha256', $this->database['name'] . "\0" . $this->tables->resolve('devices') . "\0" . $deviceId), 0, 48);
    }

    /** @param list<string> $arguments
     *  @param list<string> $phpOptions
     *  @return array{int, string, string}
     */
    private function runCron(array $arguments, array $phpOptions = []): array
    {
        $process = proc_open([PHP_BINARY, ...$phpOptions, $this->directory . '/cron.php', ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertIsString($out);
        self::assertIsString($error);
        return [proc_close($process), $out, $error];
    }

    private function writeConfig(): void
    {
        (new ProtectedFileStore($this->directory . '/config'))->write('runtime.php', "<?php\ndeclare(strict_types=1);\nreturn " . $this->render($this->config) . ';');
        chmod($this->directory . '/config/runtime.php', 0600);
    }

    private function render(mixed $value): string
    {
        if (!is_array($value)) {
            return var_export($value, true);
        }
        $items = [];
        foreach ($value as $key => $item) {
            $items[] = var_export($key, true) . ' => ' . $this->render($item);
        }
        return '[' . implode(', ', $items) . ']';
    }
}
