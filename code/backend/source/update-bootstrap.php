<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

/**
 * Stable gate loaded before the backend autoloader while a package is applied.
 * Format-1 updates preserve this lock and state-file protocol, including when
 * replacing this entry gate after the other application files.
 */
final class TrackingPlatformUpdateRuntime
{
    private const PREFIX = "<?php\nhttp_response_code(404);\nexit;\n__halt_compiler();\n";
    private const STATE_MAX_BYTES = 16_777_216;
    private const MAINTENANCE_TEXT = 'Wartungsarbeiten. Bitte in einer Minute erneut versuchen. / Maintenance in progress. Please try again in one minute.';

    /** @var resource|null */
    private static $sharedHandle = null;
    private static ?string $sharedLockPath = null;

    public static function enter(string $root, bool $cron = false): string
    {
        $GLOBALS['tracking_backend_root'] = $root;

        try {
            $resolvedRoot = self::resolveRoot($root);
            $updateDirectory = self::updateDirectory($resolvedRoot, true);
            if ($updateDirectory === null) {
                return $resolvedRoot;
            }

            $lockPath = $updateDirectory . '/runtime.lock.php';
            $handle = self::openSharedLock($lockPath);

            if (!is_resource($handle)) {
                self::maintenance($cron, self::isApiRequest());
            }
            self::$sharedHandle = $handle;
            self::$sharedLockPath = $lockPath;

            $state = self::readState($updateDirectory);
            if ($state['status'] === 'missing' || ($state['status'] === 'valid' && !$state['data']->active)) {
                return $resolvedRoot;
            }
            if ($state['status'] !== 'valid') {
                self::maintenance($cron, self::isApiRequest());
            }

            $runtimeDirectory = self::validateSnapshot($updateDirectory);
            if ($cron) {
                self::maintenance(true, false);
            }

            if (self::isRecoveryRequest()) {
                return $runtimeDirectory;
            }

            self::maintenance(false, self::isApiRequest());
        } catch (Throwable) {
            self::maintenance($cron, self::isApiRequest());
        }
    }

    /**
     * @return resource
     */
    public static function exclusive(string $root)
    {
        $resolvedRoot = self::resolveRoot($root);
        $updateDirectory = self::updateDirectory($resolvedRoot, true);
        if ($updateDirectory === null) {
            throw new RuntimeException('update_permissions');
        }
        $lockPath = $updateDirectory . '/runtime.lock.php';

        if (self::$sharedLockPath === $lockPath && is_resource(self::$sharedHandle)) {
            @flock(self::$sharedHandle, LOCK_UN);
            @fclose(self::$sharedHandle);
            self::$sharedHandle = null;
            self::$sharedLockPath = null;
        }

        if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
            throw new RuntimeException('update_permissions');
        }
        self::initializeLockFile($lockPath);
        $handle = @fopen($lockPath, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('update_permissions');
        }
        if (!@flock($handle, LOCK_EX | LOCK_NB)) {
            @fclose($handle);
            throw new RuntimeException('update_busy');
        }

        try {
            self::assertOpenRegularFile($handle, $lockPath);
            self::ensureLockPrefix($handle);
            return $handle;
        } catch (Throwable $exception) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
            if ($exception instanceof RuntimeException) {
                throw $exception;
            }
            throw new RuntimeException('update_permissions', 0, $exception);
        }
    }

    /** @param resource $handle */
    public static function releaseExclusive($handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    private static function resolveRoot(string $root): string
    {
        $candidate = rtrim($root, '/');
        if ($candidate === '' || !str_starts_with($candidate, '/') || is_link($candidate) || !is_dir($candidate)) {
            throw new RuntimeException('update_runtime_root');
        }
        $resolved = realpath($candidate);
        if ($resolved === false) {
            throw new RuntimeException('update_runtime_root');
        }
        return rtrim($resolved, '/');
    }

    private static function updateDirectory(string $root, bool $create): ?string
    {
        $config = $root . '/config';
        if (is_link($config)) {
            throw new RuntimeException('update_path');
        }
        if (!is_dir($config)) {
            return null;
        }

        $directory = $config . '/backend-update';
        if (is_link($directory)) {
            throw new RuntimeException('update_path');
        }
        if (!file_exists($directory) && $create) {
            @mkdir($directory, 0700);
        }
        if (!file_exists($directory)) {
            return null;
        }
        if (!is_dir($directory)) {
            throw new RuntimeException('update_path');
        }
        return $directory;
    }

    /** @return resource */
    private static function openSharedLock(string $lockPath)
    {
        if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
            throw new RuntimeException('update_lock_invalid');
        }
        self::initializeLockFile($lockPath);
        $readOnly = false;
        $handle = @fopen($lockPath, 'c+b');
        if ($handle === false) {
            if (!is_file($lockPath)) {
                throw new RuntimeException('update_lock_unavailable');
            }
            $handle = @fopen($lockPath, 'rb');
            if ($handle === false) {
                throw new RuntimeException('update_lock_unavailable');
            }
            $readOnly = true;
        }

        if (!@flock($handle, LOCK_SH | LOCK_NB)) {
            @fclose($handle);
            throw new RuntimeException('update_busy');
        }

        try {
            self::assertOpenRegularFile($handle, $lockPath);
            if (self::fileSize($handle) === 0 && $readOnly) {
                throw new RuntimeException('update_lock_invalid');
            }
            if (self::fileSize($handle) === 0) {
                @flock($handle, LOCK_UN);
                if (!@flock($handle, LOCK_EX | LOCK_NB)) {
                    throw new RuntimeException('update_busy');
                }
                self::assertOpenRegularFile($handle, $lockPath);
                self::ensureLockPrefix($handle);
                if (!@flock($handle, LOCK_SH | LOCK_NB)) {
                    throw new RuntimeException('update_busy');
                }
            }
            self::assertLockPrefix($handle);
            return $handle;
        } catch (Throwable $exception) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
            if ($exception instanceof RuntimeException) {
                throw $exception;
            }
            throw new RuntimeException('update_lock_invalid', 0, $exception);
        }
    }

    private static function initializeLockFile(string $lockPath): void
    {
        if (is_link($lockPath) || file_exists($lockPath)) {
            return;
        }

        $tempPath = dirname($lockPath) . '/.runtime.lock.' . bin2hex(random_bytes(8)) . '.tmp';
        $handle = @fopen($tempPath, 'xb');
        if ($handle === false) {
            return;
        }

        try {
            self::writeAll($handle, self::PREFIX);
            if (!@fflush($handle)) {
                return;
            }
            @fclose($handle);
            $handle = null;
            @chmod($tempPath, 0600);
            @link($tempPath, $lockPath);
        } catch (Throwable) {
            // Fallback auf bestehende Erzeugung in openSharedLock/exclusive.
        } finally {
            if (is_resource($handle)) {
                @fclose($handle);
            }
            @unlink($tempPath);
            clearstatcache(true, $lockPath);
        }
    }

    /** @param resource $handle */
    private static function ensureLockPrefix($handle): void
    {
        if (self::fileSize($handle) === 0) {
            rewind($handle);
            self::writeAll($handle, self::PREFIX);
            if (!@fflush($handle)) {
                throw new RuntimeException('update_lock_invalid');
            }
        }
        self::assertLockPrefix($handle);
    }

    /** @param resource $handle */
    private static function assertLockPrefix($handle): void
    {
        rewind($handle);
        $prefix = @fread($handle, strlen(self::PREFIX));
        if ($prefix !== self::PREFIX || self::fileSize($handle) !== strlen(self::PREFIX)) {
            throw new RuntimeException('update_lock_invalid');
        }
    }

    /** @param resource $handle */
    private static function fileSize($handle): int
    {
        $stat = @fstat($handle);
        if (!is_array($stat) || !is_int($stat['size'] ?? null)) {
            throw new RuntimeException('update_lock_invalid');
        }
        return $stat['size'];
    }

    /** @param resource $handle */
    private static function assertOpenRegularFile($handle, string $path): void
    {
        if (is_link($path)) {
            throw new RuntimeException('update_path');
        }
        $pathStat = @lstat($path);
        $fileStat = @fstat($handle);
        if (!is_array($pathStat) || !is_array($fileStat)
            || (($pathStat['mode'] ?? 0) & 0170000) !== 0100000
            || ($pathStat['dev'] ?? null) !== ($fileStat['dev'] ?? null)
            || ($pathStat['ino'] ?? null) !== ($fileStat['ino'] ?? null)) {
            throw new RuntimeException('update_path');
        }
    }

    /** @return array{status:'missing'}|array{status:'invalid'}|array{status:'valid',data:stdClass} */
    private static function readState(string $updateDirectory): array
    {
        $path = $updateDirectory . '/state.php';
        if (!file_exists($path)) {
            return ['status' => 'missing'];
        }
        if (is_link($path) || !is_file($path)) {
            return ['status' => 'invalid'];
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return ['status' => 'invalid'];
        }
        try {
            self::assertOpenRegularFile($handle, $path);
            $size = self::fileSize($handle);
            if ($size < strlen(self::PREFIX) || $size > self::STATE_MAX_BYTES) {
                return ['status' => 'invalid'];
            }
            $contents = @stream_get_contents($handle, self::STATE_MAX_BYTES + 1);
            if (!is_string($contents) || strlen($contents) > self::STATE_MAX_BYTES || !str_starts_with($contents, self::PREFIX)) {
                return ['status' => 'invalid'];
            }
            try {
                $state = json_decode(substr($contents, strlen(self::PREFIX)), false, 128, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return ['status' => 'invalid'];
            }
            if (!$state instanceof stdClass || !is_bool($state->active ?? null)
                || !is_string($state->phase ?? null) || $state->phase === '' || strlen($state->phase) > 128
                || preg_match('/[\x00-\x1f\x7f]/', $state->phase) === 1) {
                return ['status' => 'invalid'];
            }
            return ['status' => 'valid', 'data' => $state];
        } catch (Throwable) {
            return ['status' => 'invalid'];
        } finally {
            @fclose($handle);
        }
    }

    private static function validateSnapshot(string $updateDirectory): string
    {
        $runtime = $updateDirectory . '/runtime';
        if (is_link($runtime) || !is_dir($runtime)) {
            throw new RuntimeException('update_snapshot_invalid');
        }
        $resolvedRuntime = realpath($runtime);
        $resolvedUpdate = realpath($updateDirectory);
        if ($resolvedRuntime === false || $resolvedUpdate === false || !str_starts_with($resolvedRuntime, $resolvedUpdate . '/')) {
            throw new RuntimeException('update_snapshot_invalid');
        }

        foreach (['src/Application.php', 'vendor/autoload.php', 'config/runtime.php', 'templates/system/migrations.php'] as $relativePath) {
            $path = $runtime . '/' . $relativePath;
            $current = $runtime;
            foreach (explode('/', $relativePath) as $part) {
                $current .= '/' . $part;
                if (is_link($current)) {
                    throw new RuntimeException('update_snapshot_invalid');
                }
            }
            if (!is_file($path)) {
                throw new RuntimeException('update_snapshot_invalid');
            }
            $resolvedFile = realpath($path);
            if ($resolvedFile === false || !str_starts_with($resolvedFile, $resolvedRuntime . '/')) {
                throw new RuntimeException('update_snapshot_invalid');
            }
        }
        return $resolvedRuntime;
    }

    private static function isRecoveryRequest(): bool
    {
        $route = $_GET['route'] ?? '';
        if (!is_string($route)) {
            return false;
        }
        return preg_match('~\A(?:de/(?:anmelden|abmelden|konto|system/aktualisierung)|en/(?:login|logout|account|system/update))\z~D', $route) === 1;
    }

    private static function isApiRequest(): bool
    {
        $route = $_GET['route'] ?? '';
        return is_string($route) && str_starts_with($route, 'api/');
    }

    private static function maintenance(bool $cron, bool $api): never
    {
        if ($cron) {
            fwrite(STDERR, self::MAINTENANCE_TEXT . PHP_EOL);
            exit(3);
        }

        http_response_code(503);
        header('Cache-Control: private, no-store');
        header('Retry-After: 60');
        header('X-Content-Type-Options: nosniff');
        if ($api) {
            header('Content-Type: application/json; charset=utf-8');
            echo '{"success":false,"error":"maintenance"}';
        } else {
            header('Content-Type: text/plain; charset=utf-8');
            echo self::MAINTENANCE_TEXT;
        }
        exit;
    }

    /** @param resource $handle */
    private static function writeAll($handle, string $contents): void
    {
        $offset = 0;
        $length = strlen($contents);
        while ($offset < $length) {
            $written = @fwrite($handle, substr($contents, $offset));
            if (!is_int($written) || $written < 1) {
                throw new RuntimeException('update_lock_invalid');
            }
            $offset += $written;
        }
    }
}
