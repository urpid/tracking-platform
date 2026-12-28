<?php

declare(strict_types=1);

namespace TrackingPlatform\BackendTests\Unit\Storage;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\Storage\StorageException;

final class ProtectedFileStoreTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tracking-platform-storage-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function testItRoundTripsBinaryDataAndLeavesAnAtomicProtectedFile(): void
    {
        $store = new ProtectedFileStore($this->directory);
        $payload = "first\0second\xff";

        $store->write('nested/blob.php', $payload);

        self::assertSame($payload, $store->read('nested/blob.php'));
        self::assertSame($payload, $store->readAbsolute($this->directory . '/nested/blob.php'));
        self::assertTrue(str_starts_with($this->raw($this->directory . '/nested/blob.php'), ProtectedFileStore::prefix()));
        self::assertSame([], glob($this->directory . '/nested/*.tmp.*.php') ?: []);
    }

    public function testDirectPhpExecutionDoesNotExposeStoredBytes(): void
    {
        $store = new ProtectedFileStore($this->directory);
        $store->write('private.php', "binary\0bytes <?php unclosed SECRET_DO_NOT_DISCLOSE");
        $output = [];
        $status = 1;
        exec(PHP_BINARY . ' ' . escapeshellarg($this->directory . '/private.php'), $output, $status);

        self::assertSame(0, $status);
        self::assertSame([], $output);
        self::assertSame("binary\0bytes <?php unclosed SECRET_DO_NOT_DISCLOSE", $store->read('private.php'));
    }

    public function testDirectHttpExecutionReturns404WithoutAResponseBody(): void
    {
        $store = new ProtectedFileStore($this->directory);
        $store->write('http-private.php', "<?php unclosed SECRET_DO_NOT_DISCLOSE");
        $port = $this->unusedPort();
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $this->directory],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->directory,
        );
        if (!is_resource($process)) {
            self::markTestSkipped('The PHP development server cannot be started.');
        }

        try {
            $ready = false;
            for ($attempt = 0; $attempt < 20; $attempt++) {
                $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errorNumber, $errorMessage, 0.1);
                if (is_resource($socket)) {
                    fclose($socket);
                    $ready = true;
                    break;
                }
                usleep(50000);
            }
            if (!$ready) {
                self::markTestSkipped('The PHP development server did not become ready.');
            }

            $http_response_header = [];
            $body = file_get_contents('http://127.0.0.1:' . $port . '/http-private.php', false, stream_context_create([
                'http' => ['ignore_errors' => true, 'timeout' => 2],
            ]));
            self::assertSame('', $body);
            self::assertStringStartsWith('HTTP/1.1 404', $http_response_header[0] ?? '');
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

    public function testAppendKeepsOnePrefixAndPreservesEveryRecord(): void
    {
        $store = new ProtectedFileStore($this->directory);
        $store->append('events.php', "one\n");
        $store->append('events.php', "two\n");

        self::assertSame("one\ntwo\n", $store->read('events.php'));
        self::assertSame(1, substr_count($this->raw($this->directory . '/events.php'), ProtectedFileStore::prefix()));
        self::assertFileExists($this->directory . '/events.php.lock.php');
        self::assertTrue(str_starts_with($this->raw($this->directory . '/events.php.lock.php'), ProtectedFileStore::prefix()));
    }

    #[DataProvider('invalidPathProvider')]
    public function testItRejectsPathsOutsideTheStore(string $path): void
    {
        $store = new ProtectedFileStore($this->directory);
        $this->expectException(StorageException::class);
        $store->write($path, 'private');
    }

    public function testAppendStreamsExistingDataWithinASmallMemoryLimit(): void
    {
        foreach (['events.php', 'events.php.lock.php'] as $name) {
            $file = fopen($this->directory . '/' . $name, 'wb');
            self::assertIsResource($file);
            fwrite($file, ProtectedFileStore::prefix());
            self::assertTrue(ftruncate($file, 24 * 1024 * 1024));
            fclose($file);
        }
        $expected = hash_init('sha256');
        $original = fopen($this->directory . '/events.php', 'rb');
        self::assertIsResource($original);
        hash_update_stream($expected, $original);
        fclose($original);
        hash_update($expected, "new record\n");
        $code = 'require $argv[1]; (new TrackingPlatform\\Shared\\Storage\\ProtectedFileStore($argv[2]))->append("events.php", "new record\\n"); echo memory_get_peak_usage(true);';
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=16M', '-r', $code, dirname(__DIR__, 3) . '/vendor/autoload.php', $this->directory], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), (string) $error);
        self::assertIsString($output);
        self::assertTrue(ctype_digit($output));
        self::assertLessThan(16 * 1024 * 1024, (int) $output);
        self::assertSame(hash_final($expected), hash_file('sha256', $this->directory . '/events.php'));
        self::assertSame([], glob($this->directory . '/events.php.tmp.*.php'));
    }

    public function testConcurrentAppendsPreserveEveryRecord(): void
    {
        $children = [];
        $code = 'require $argv[1]; $store = new TrackingPlatform\\Shared\\Storage\\ProtectedFileStore($argv[2]); for ($i = 0; $i < 20; ++$i) { $store->append("parallel.php", $argv[3] . $i . "\\n"); }';
        foreach (['a', 'b'] as $label) {
            $process = proc_open([PHP_BINARY, '-r', $code, dirname(__DIR__, 3) . '/vendor/autoload.php', $this->directory, $label], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $children[] = [$process, $pipes];
        }
        foreach ($children as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), (string) $error);
            self::assertSame('', $output);
        }
        $records = explode("\n", rtrim((new ProtectedFileStore($this->directory))->read('parallel.php'), "\n"));
        $expected = [];
        foreach (['a', 'b'] as $label) {
            for ($index = 0; $index < 20; ++$index) {
                $expected[] = $label . $index;
            }
        }
        sort($records);
        sort($expected);
        self::assertSame($expected, $records);
    }

    public function testAppendDoesNotReplaceACorruptExistingFile(): void
    {
        file_put_contents($this->directory . '/corrupt.php', 'invalid prefix');
        try {
            (new ProtectedFileStore($this->directory))->append('corrupt.php', 'new record');
            self::fail('Appending to an unprotected file must fail.');
        } catch (StorageException) {
            self::assertSame('invalid prefix', file_get_contents($this->directory . '/corrupt.php'));
            self::assertSame([], glob($this->directory . '/corrupt.php.tmp.*.php'));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPathProvider(): iterable
    {
        yield 'traversal' => ['../outside.php'];
        yield 'absolute' => ['/tmp/outside.php'];
        yield 'wrong extension' => ['private.bin'];
        yield 'backslash' => ['nested\\private.php'];
        yield 'empty path segment' => ['nested//private.php'];
    }

    public function testItRejectsCorruptFilesInsteadOfReturningPlainBytes(): void
    {
        file_put_contents($this->directory . '/corrupt.php', 'plain-private-data');
        $store = new ProtectedFileStore($this->directory);

        $this->expectException(StorageException::class);
        $store->read('corrupt.php');
    }

    public function testItRejectsSymlinkTargets(): void
    {
        if (!function_exists('symlink')) {
            self::markTestSkipped('Symlinks are unavailable.');
        }
        file_put_contents($this->directory . '/outside.php', 'outside');
        if (!symlink($this->directory . '/outside.php', $this->directory . '/link.php')) {
            self::markTestSkipped('The test environment does not permit symlinks.');
        }
        $store = new ProtectedFileStore($this->directory);

        $this->expectException(StorageException::class);
        $store->read('link.php');
    }

    private function removeDirectory(string $directory): void
    {
        foreach (glob($directory . '/*') ?: [] as $path) {
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }
        rmdir($directory);
    }

    private function raw(string $path): string
    {
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            self::fail('Could not read a test file.');
        }
        return $contents;
    }

    private function unusedPort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
        if ($socket === false) {
            self::fail('Could not reserve a local test port.');
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        if (!is_string($address)) {
            self::fail('Could not determine the local test port.');
        }
        return (int) substr(strrchr($address, ':') ?: '', 1);
    }
}
