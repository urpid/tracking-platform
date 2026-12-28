<?php

declare(strict_types=1);

namespace BackendTests\Unit\System;

use PHPUnit\Framework\TestCase;

final class UpdateRuntimeTest extends TestCase
{
    private const PREFIX = "<?php\nhttp_response_code(404);\nexit;\n__halt_compiler();\n";
    private string $directory;
    private string $bootstrap;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tracking-platform-update-runtime-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
        $this->bootstrap = dirname(__DIR__, 3) . '/source/update-bootstrap.php';
        require_once $this->bootstrap;
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function testInactiveRuntimeUsesInstalledRootAndKeepsOriginalRootGlobal(): void
    {
        $root = $this->createRoot();
        $_GET['route'] = '';

        $runtime = \TrackingPlatformUpdateRuntime::enter($root . '/');

        self::assertSame($root, $runtime);
        self::assertSame($root . '/', $GLOBALS['tracking_backend_root']);
        self::assertFileExists($root . '/config/backend-update/runtime.lock.php');
        self::assertSame(self::PREFIX, file_get_contents($root . '/config/backend-update/runtime.lock.php'));
    }

    public function testRecoveryRouteUsesValidatedFrozenRuntime(): void
    {
        $root = $this->createRoot();
        $snapshot = $this->createSnapshot($root);
        $this->writeState($root, ['active' => true, 'phase' => 'applying', 'version' => '0.1.0']);
        $_GET['route'] = 'de/system/aktualisierung';

        $runtime = \TrackingPlatformUpdateRuntime::enter($root);

        self::assertSame($snapshot, $runtime);
        self::assertSame($root, $GLOBALS['tracking_backend_root']);
    }

    public function testActiveApiRequestGetsJsonMaintenanceResponse(): void
    {
        $root = $this->createRoot();
        $this->createSnapshot($root);
        $this->writeState($root, ['active' => true, 'phase' => 'applying']);

        [$status, $headers, $body] = $this->requestThroughGate($root, 'api/v1/positions');

        self::assertSame(503, $status);
        self::assertContains('Retry-After: 60', $headers);
        self::assertContains('Content-Type: application/json; charset=utf-8', $headers);
        self::assertSame('{"success":false,"error":"maintenance"}', $body);
        self::assertStringNotContainsString('APPLICATION_LOADED', $body);
    }

    public function testInvalidStateFailsClosedEvenForRecoveryRoute(): void
    {
        $root = $this->createRoot();
        $this->createSnapshot($root);
        $directory = $root . '/config/backend-update';
        file_put_contents($directory . '/state.php', 'not a protected state file');

        [$status, $headers, $body] = $this->requestThroughGate($root, 'de/system/aktualisierung');

        self::assertSame(503, $status);
        self::assertContains('Retry-After: 60', $headers);
        self::assertStringContainsString('Wartungsarbeiten.', $body);
        self::assertStringNotContainsString('APPLICATION_LOADED', $body);
    }

    public function testInvalidSnapshotFailsClosedForRecoveryRoute(): void
    {
        $root = $this->createRoot();
        $this->writeState($root, ['active' => true, 'phase' => 'applying']);

        [$status, $headers, $body] = $this->requestThroughGate($root, 'en/system/update');

        self::assertSame(503, $status);
        self::assertContains('Retry-After: 60', $headers);
        self::assertStringContainsString('Maintenance in progress.', $body);
        self::assertStringNotContainsString('APPLICATION_LOADED', $body);
    }

    public function testExclusiveLockReportsBusyWhenAnotherProcessHoldsSharedLock(): void
    {
        $root = $this->createRoot();
        $_GET['route'] = '';
        \TrackingPlatformUpdateRuntime::enter($root);

        $code = 'require $argv[1]; try { $lock = TrackingPlatformUpdateRuntime::exclusive($argv[2]); TrackingPlatformUpdateRuntime::releaseExclusive($lock); echo "acquired"; } catch (RuntimeException $error) { echo $error->getMessage(); }';
        $process = proc_open([PHP_BINARY, '-r', $code, $this->bootstrap, $root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(0, proc_close($process), (string) $error);
        self::assertSame('update_busy', $output);
    }

    public function testExclusiveLockReleasesItsOwnSharedLockBeforeAcquiring(): void
    {
        $root = $this->createRoot();
        $_GET['route'] = '';
        \TrackingPlatformUpdateRuntime::enter($root);

        $lock = \TrackingPlatformUpdateRuntime::exclusive($root);
        self::assertIsResource($lock);
        \TrackingPlatformUpdateRuntime::releaseExclusive($lock);
    }

    public function testCronExitsWithMaintenanceCodeWhileUpdateIsActive(): void
    {
        $root = $this->createRoot();
        $this->createSnapshot($root);
        $this->writeState($root, ['active' => true, 'phase' => 'applying']);

        $code = 'require $argv[1]; TrackingPlatformUpdateRuntime::enter($argv[2], true); echo "APPLICATION_LOADED";';
        $process = proc_open([PHP_BINARY, '-r', $code, $this->bootstrap, $root], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(3, proc_close($process));
        self::assertSame('', $stdout);
        self::assertStringContainsString('Maintenance in progress.', $stderr);
    }

    public function testConcurrentInitialEnterDoesNotTriggerFalseMaintenance(): void
    {
        $code = 'require $argv[1]; $wait = (float) $argv[3] - microtime(true); if ($wait > 0) { usleep((int) ($wait * 1000000)); } TrackingPlatformUpdateRuntime::enter($argv[2], true); echo "OK";';
        for ($round = 0; $round < 5; $round++) {
            $root = $this->directory . '/application-' . $round;
            mkdir($root . '/config', 0700, true);
            $startAt = sprintf('%.6F', microtime(true) + 0.05);
            $processes = [];
            $pipesByIndex = [];
            for ($worker = 0; $worker < 6; $worker++) {
                $pipes = [];
                $process = proc_open([PHP_BINARY, '-r', $code, $this->bootstrap, $root, $startAt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                $processes[$worker] = $process;
                $pipesByIndex[$worker] = $pipes;
            }
            foreach ($processes as $worker => $process) {
                $stdout = stream_get_contents($pipesByIndex[$worker][1]);
                $stderr = stream_get_contents($pipesByIndex[$worker][2]);
                fclose($pipesByIndex[$worker][1]);
                fclose($pipesByIndex[$worker][2]);
                self::assertSame(0, proc_close($process), 'round ' . $round . ' worker ' . $worker . ': ' . (string) $stderr);
                self::assertSame('OK', $stdout);
                self::assertSame('', $stderr);
            }
            $updateDir = $root . '/config/backend-update';
            self::assertSame(self::PREFIX, file_get_contents($updateDir . '/runtime.lock.php'));
            self::assertSame([], glob($updateDir . '/.runtime.lock.*.tmp') ?: []);
        }
    }

    private function createRoot(): string
    {
        $root = $this->directory . '/application';
        mkdir($root . '/config', 0700, true);
        return $root;
    }

    private function createSnapshot(string $root): string
    {
        $runtime = $root . '/config/backend-update/runtime';
        foreach (['src', 'vendor', 'config', 'templates/system'] as $directory) {
            mkdir($runtime . '/' . $directory, 0700, true);
        }
        foreach (['src/Application.php', 'vendor/autoload.php', 'config/runtime.php', 'templates/system/migrations.php'] as $file) {
            file_put_contents($runtime . '/' . $file, '<?php');
        }
        return $runtime;
    }

    /** @param array<string, mixed> $state */
    private function writeState(string $root, array $state): void
    {
        $directory = $root . '/config/backend-update';
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        file_put_contents($directory . '/state.php', self::PREFIX . json_encode($state, JSON_THROW_ON_ERROR));
    }

    /** @return array{int,list<string>,string} */
    private function requestThroughGate(string $root, string $route): array
    {
        $router = $this->directory . '/router.php';
        $bootstrap = var_export($this->bootstrap, true);
        $applicationRoot = var_export($root, true);
        file_put_contents($router, "<?php\nrequire {$bootstrap};\nTrackingPlatformUpdateRuntime::enter({$applicationRoot});\necho 'APPLICATION_LOADED';\n");
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
        self::assertIsResource($socket, $errorMessage ?? 'Could not reserve a local TCP port.');
        $address = stream_socket_get_name($socket, false);
        self::assertIsString($address);
        $portSeparator = strrpos($address, ':');
        self::assertNotFalse($portSeparator);
        $port = (int) substr($address, $portSeparator + 1);
        fclose($socket);

        $pipes = [];
        $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->directory);
        self::assertIsResource($process);
        try {
            $ready = false;
            for ($attempt = 0; $attempt < 40; $attempt++) {
                $probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $errorNumber, $errorMessage, 0.1);
                if (is_resource($probe)) {
                    fclose($probe);
                    $ready = true;
                    break;
                }
                usleep(25000);
            }
            self::assertTrue($ready, 'The PHP development server did not become ready.');

            $body = file_get_contents('http://127.0.0.1:' . $port . '/?route=' . rawurlencode($route), false, stream_context_create([
                'http' => ['ignore_errors' => true, 'timeout' => 3],
            ]));
            $headers = $http_response_header;
            self::assertIsString($body);
            preg_match('~\s([0-9]{3})(?:\s|$)~', $headers[0] ?? '', $matches);
            return [(int) ($matches[1] ?? 0), $headers, $body];
        } finally {
            proc_terminate($process);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            @unlink($directory);
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($directory);
    }
}
