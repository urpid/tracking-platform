<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Storage;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use Throwable;

/**
 * Stores private bytes after a PHP exit prefix and replaces files atomically.
 */
final class ProtectedFileStore
{
    private const PREFIX = "<?php\nhttp_response_code(404);\nexit;\n__halt_compiler();\n";

    private string $rootDirectory;

    public function __construct(string $rootDirectory)
    {
        if (!str_starts_with($rootDirectory, '/') || is_link($rootDirectory) || !is_dir($rootDirectory)) {
            throw new StorageException('root');
        }

        $resolved = realpath($rootDirectory);
        if ($resolved === false) {
            throw new StorageException('root');
        }
        $this->rootDirectory = rtrim($resolved, '/');
    }

    public static function prefix(): string
    {
        return self::PREFIX;
    }

    public function write(string $relativePath, string $contents): void
    {
        $target = $this->resolve($relativePath, true);
        $temporary = $target . '.tmp.' . bin2hex(random_bytes(16)) . '.php';

        try {
            $handle = @fopen($temporary, 'xb');
            if ($handle === false) {
                throw new StorageException('temporary_open');
            }
            $this->writeAll($handle, self::PREFIX . $contents);
            if (function_exists('fsync') && !@fsync($handle)) {
                throw new StorageException('temporary_sync');
            }
            if (!@fclose($handle)) {
                throw new StorageException('temporary_close');
            }
            if (!@rename($temporary, $target)) {
                throw new StorageException('replace');
            }
        } catch (Throwable $exception) {
            if (isset($handle) && is_resource($handle)) {
                @fclose($handle);
            }
            @unlink($temporary);
            if ($exception instanceof StorageException) {
                throw $exception;
            }
            throw new StorageException('write', $exception);
        }
    }

    public function read(string $relativePath): string
    {
        $target = $this->resolve($relativePath, false);
        if (!is_file($target) || is_link($target)) {
            throw new StorageException('file');
        }
        $contents = @file_get_contents($target);
        if ($contents === false || !str_starts_with($contents, self::PREFIX)) {
            throw new StorageException('format');
        }
        return substr($contents, strlen(self::PREFIX));
    }

    public function readAbsolute(string $absolutePath): string
    {
        $rootPrefix = $this->rootDirectory . '/';
        if (!str_starts_with($absolutePath, $rootPrefix)) {
            throw new StorageException('path');
        }
        return $this->read(substr($absolutePath, strlen($rootPrefix)));
    }

    public function exists(string $relativePath): bool
    {
        $target = $this->resolve($relativePath, false);
        return is_file($target) && !is_link($target);
    }

    public function delete(string $relativePath): void
    {
        $target = $this->resolve($relativePath, false);
        if (is_link($target) || (file_exists($target) && !is_file($target))) {
            throw new StorageException('file');
        }
        if (is_file($target) && !@unlink($target)) {
            throw new StorageException('delete');
        }
    }

    public function append(string $relativePath, string $contents): void
    {
        $target = $this->resolve($relativePath, true);
        $lockPath = $target . '.lock.php';
        if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
            throw new StorageException('lock_path');
        }
        $lock = @fopen($lockPath, 'c+b');
        if ($lock === false) {
            throw new StorageException('lock_open');
        }
        $input = null;
        $output = null;
        $temporary = null;

        try {
            if (!@flock($lock, LOCK_EX)) {
                throw new StorageException('lock');
            }
            rewind($lock);
            $lockContents = @fread($lock, strlen(self::PREFIX));
            if ($lockContents === false) {
                throw new StorageException('lock_read');
            }
            if ($lockContents === '') {
                $this->writeAll($lock, self::PREFIX);
                if (!@fflush($lock)) {
                    throw new StorageException('lock_sync');
                }
            } elseif (!str_starts_with($lockContents, self::PREFIX)) {
                throw new StorageException('lock_format');
            }
            if (is_file($target)) {
                $input = @fopen($target, 'rb');
                if ($input === false) {
                    throw new StorageException('file');
                }
                if (@fread($input, strlen(self::PREFIX)) !== self::PREFIX) {
                    throw new StorageException('format');
                }
            }
            $temporary = $target . '.tmp.' . bin2hex(random_bytes(16)) . '.php';
            $output = @fopen($temporary, 'xb');
            if ($output === false) {
                throw new StorageException('temporary_open');
            }
            $this->writeAll($output, self::PREFIX);
            if (is_resource($input)) {
                if (@stream_copy_to_stream($input, $output) === false) {
                    throw new StorageException('append_copy');
                }
                if (!@fclose($input)) {
                    throw new StorageException('append_close');
                }
            }
            $this->writeAll($output, $contents);
            if (function_exists('fsync') && !@fsync($output)) {
                throw new StorageException('temporary_sync');
            }
            if (!@fclose($output)) {
                throw new StorageException('temporary_close');
            }
            if (!@rename($temporary, $target)) {
                throw new StorageException('replace');
            }
            @flock($lock, LOCK_UN);
            @fclose($lock);
        } catch (Throwable $exception) {
            if (is_resource($input)) {
                @fclose($input);
            }
            if (is_resource($output)) {
                @fclose($output);
            }
            if ($temporary !== null) {
                @unlink($temporary);
            }
            @flock($lock, LOCK_UN);
            @fclose($lock);
            if ($exception instanceof StorageException) {
                throw $exception;
            }
            throw new StorageException('append', $exception);
        }
    }

    private function resolve(string $relativePath, bool $createParent): string
    {
        if ($relativePath === '' || !str_ends_with($relativePath, '.php') || str_starts_with($relativePath, '/') || str_contains($relativePath, '\\') || str_contains($relativePath, "\0") || preg_match('/[\x00-\x1F\x7F]/', $relativePath)) {
            throw new StorageException('path');
        }

        $parts = explode('/', $relativePath);
        $file = array_pop($parts);
        if ($file === '' || $file === '.' || $file === '..') {
            throw new StorageException('path');
        }
        $parent = $this->rootDirectory;
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new StorageException('path');
            }
            $parent .= '/' . $part;
            if (is_link($parent) || (file_exists($parent) && !is_dir($parent))) {
                throw new StorageException('path');
            }
            if (!file_exists($parent)) {
                if (!$createParent || !@mkdir($parent, 0770, true) && !is_dir($parent)) {
                    throw new StorageException('directory');
                }
            }
        }

        $target = $parent . '/' . $file;
        if (is_link($target) || (file_exists($target) && !is_file($target))) {
            throw new StorageException('path');
        }
        return $target;
    }

    /** @param resource $handle */
    private function writeAll($handle, string $contents): void
    {
        $length = strlen($contents);
        $written = 0;
        while ($written < $length) {
            $count = @fwrite($handle, substr($contents, $written));
            if ($count === false || $count === 0) {
                throw new StorageException('temporary_write');
            }
            $written += $count;
        }
    }
}
