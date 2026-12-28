<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\System;

use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\NullSchemaPreflight;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Tests\Support\DatabaseTestCase;

final class BackendUpdateHttpTest extends DatabaseTestCase
{
    private string $temporaryDirectory;
    private string $applicationRoot;
    private string $serverAddress;
    private string $baseUrl;
    /** @var resource|null */
    private $server = null;
    /** @var array<string,string> */
    private array $cookies = [];
    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        if (isset($this->temporaryDirectory) && is_dir($this->temporaryDirectory)) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->temporaryDirectory, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                /** @var \SplFileInfo $file */
                if ($file->isLink() || !$file->isDir()) {
                    @unlink($file->getPathname());
                } else {
                    @rmdir($file->getPathname());
                }
            }
            @rmdir($this->temporaryDirectory);
        }
        parent::tearDown();
    }

    public function testLocalZipUploadCompletesThroughSnapshotRecoveryAndUpdatesLiveCode(): void
    {
        $this->temporaryDirectory = sys_get_temp_dir() . '/tracking-backend-http-update-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->temporaryDirectory, 0700, true));
        $this->applicationRoot = $this->temporaryDirectory . '/application';
        self::assertTrue(mkdir($this->applicationRoot, 0700, true));
        $this->copyInstalledSource();
        MigrationRunnerFactory::create(
            $this->pdo,
            $this->tables,
            $this->applicationRoot . '/database/migrations',
            new NullSchemaPreflight(),
        )->apply();
        $this->createOperator();

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
        self::assertIsResource($socket, $errorMessage ?? 'Could not reserve a local HTTP port.');
        $address = stream_socket_get_name($socket, false);
        self::assertIsString($address);
        fclose($socket);
        $this->serverAddress = $address;
        $this->baseUrl = 'http://' . $address . '/';
        $this->startHttpServer();
        $this->createRuntimeConfiguration();

        $baselineDistribution = $this->temporaryDirectory . '/baseline.zip';
        $targetDistribution = $this->temporaryDirectory . '/target.zip';
        $updateZip = $this->temporaryDirectory . '/update.zip';
        $this->temporaryFiles = [$baselineDistribution, $targetDistribution, $updateZip];
        $this->writeDistribution($baselineDistribution, []);
        $this->writeDistribution($targetDistribution, [
            'languages/de.php' => $this->targetLanguageFile(),
            'vendor/autoload.php' => $this->targetAutoloader(),
        ]);
        $this->buildUpdateZip($targetDistribution, $updateZip);

        $this->loginAsOperator();
        $updateRoute = 'de/system/aktualisierung';
        $page = $this->request($updateRoute);
        self::assertSame(200, $page['status'], $page['body']);
        self::assertStringContainsString('0.2.1', $page['body']);

        $upload = $this->multipartRequest($updateRoute, [
            'csrf_token' => $this->field($page['body'], 'csrf_token'),
            'action' => 'upload',
        ], 'package', $updateZip);
        self::assertSame(303, $upload['status'], $upload['body']);

        $page = $this->request($updateRoute);
        self::assertSame(200, $page['status'], $page['body']);
        self::assertStringContainsString('0.2.2', $page['body']);
        $start = $this->post($updateRoute, [
            'csrf_token' => $this->field($page['body'], 'csrf_token'),
            'action' => 'start',
            'confirm_update' => '1',
            'package_sha256' => $this->field($page['body'], 'package_sha256'),
        ]);
        self::assertSame(303, $start['status'], $start['body']);

        $page = $this->request($updateRoute);
        self::assertSame(200, $page['status'], $page['body']);
        self::assertStringContainsString('Backend-Update läuft', $page['body']);
        self::assertStringContainsString('Update-Verlauf', $page['body']);
        self::assertStringContainsString('0.2.1 → 0.2.2', $page['body']);
        self::assertStringContainsString('>Läuft</td>', $page['body']);

        self::assertFileExists($this->applicationRoot . '/config/backend-update/runtime/vendor/autoload.php');
        self::assertFileExists($this->applicationRoot . '/config/backend-update/runtime/config/runtime.php');

        $completed = false;
        for ($attempt = 0; $attempt < 24; ++$attempt) {
            $csrf = $this->field($page['body'], 'csrf_token');
            $continued = $this->post($updateRoute, ['csrf_token' => $csrf, 'action' => 'continue']);
            self::assertSame(303, $continued['status'], $continued['body']);
            if (str_contains($continued['headers']['location'] ?? '', 'updated=1')) {
                $completed = true;
                break;
            }

            $page = $this->request($updateRoute);
            self::assertSame(200, $page['status'], $page['body']);
            self::assertStringContainsString('Backend-Update läuft', $page['body']);
        }

        self::assertTrue($completed, 'The HTTP update must resume through bounded requests until completion.');
        $final = $this->request($updateRoute);
        self::assertSame(200, $final['status'], $final['body']);
        self::assertStringContainsString('0.2.2', $final['body']);
        self::assertStringContainsString('HTTP-Update-Smoke abgeschlossen', $final['body']);
        self::assertSame(1, substr_count($final['body'], '<table>'));
        self::assertStringContainsString('<td>0.2.0</td>', $final['body']);
        $url = 'index.php?route=' . rawurlencode($updateRoute);
        $fragment = $this->httpRequest($url . '&history_page=1', 'GET', '', ['X-Update-History: 1']);
        self::assertSame(200, $fragment['status']);
        self::assertStringNotContainsString('<form', $fragment['body']);
        self::assertStringNotContainsString('<html', $fragment['body']);
        self::assertSame(404, $this->httpRequest($url . '&history_page=2')['status']);
        self::assertSame(1, substr_count($final['body'], '0.2.1 → 0.2.2'));
        self::assertStringContainsString('Nur Code', $final['body']);
        self::assertStringContainsString('>Erfolgreich</td>', $final['body']);

        $installed = json_decode((new ProtectedFileStore($this->applicationRoot . '/config/backend-update'))->read('installed.php'), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($installed);
        self::assertSame('0.2.2', $installed['version'] ?? null);
        self::assertStringContainsString('"active":false', (new ProtectedFileStore($this->applicationRoot . '/config/backend-update'))->read('state.php'));
    }

    private function copyInstalledSource(): void
    {
        $source = dirname(__DIR__, 3) . '/source';
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            $relative = substr($file->getPathname(), strlen($source) + 1);
            if ($relative === 'config/runtime.php' || str_starts_with($relative, 'config/backend-update/')) {
                continue;
            }
            self::assertFalse($file->isLink(), 'The installed test tree must not contain symlinks.');
            $destination = $this->applicationRoot . '/' . $relative;
            if ($file->isDir()) {
                if (!is_dir($destination)) {
                    self::assertTrue(mkdir($destination, 0700, true));
                }
            } else {
                if (!is_dir(dirname($destination))) {
                    self::assertTrue(mkdir(dirname($destination), 0700, true));
                }
                self::assertTrue(copy($file->getPathname(), $destination), $relative);
            }
        }
        foreach (['storage', 'logs', 'firmware'] as $directory) {
            self::assertTrue(mkdir($this->applicationRoot . '/' . $directory, 0700, true));
        }
        $this->writeProductFile('backend-release.json', "{\n  \"schema\": 1,\n  \"component\": \"backend\",\n  \"version\": \"0.2.1\"\n}\n");
        $repository = dirname(__DIR__, 5);
        $licenseDirectory = is_dir($repository . '/dokumentation/datenschutz-recht/lizenzen/1.0')
            ? $repository . '/dokumentation/datenschutz-recht/lizenzen/1.0'
            : $repository . '/docs/license';
        foreach (['LICENSE-NOTICE.md', 'THIRD-PARTY-NOTICES.md'] as $notice) {
            self::assertTrue(copy($licenseDirectory . '/' . $notice, $this->applicationRoot . '/' . $notice));
        }
        $files = $this->distributionFiles([]);
        $this->writeProductFile('BUILD.json', $this->buildMetadata($files, str_repeat('1', 40)));
    }

    private function createRuntimeConfiguration(): void
    {
        $fixture = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        if (!is_array($fixture) || !is_string($fixture['dsn'] ?? null)
            || !is_string($fixture['user'] ?? null) || !is_string($fixture['password'] ?? null)) {
            throw new \LogicException('The isolated database fixture is invalid.');
        }
        /** @var array<string,string> $parts */
        $parts = [];
        foreach (explode(';', substr($fixture['dsn'], strlen('mysql:'))) as $item) {
            if (str_contains($item, '=')) {
                [$name, $value] = explode('=', $item, 2);
                $parts[$name] = $value;
            }
        }
        $configuration = require $this->applicationRoot . '/config/runtime.example.php';
        if (!is_array($configuration) || !is_array($configuration['app'] ?? null)
            || !is_array($configuration['database'] ?? null) || !is_array($configuration['security'] ?? null)
            || !is_array($configuration['paths'] ?? null)) {
            throw new \LogicException('The runtime example configuration is invalid.');
        }
        $configuration['app']['environment'] = 'production';
        $configuration['app']['debug'] = false;
        $configuration['app']['base_url'] = $this->baseUrl;
        $configuration['database']['host'] = $parts['host'] ?? '127.0.0.1';
        $configuration['database']['port'] = (int) ($parts['port'] ?? 3306);
        $configuration['database']['name'] = $parts['dbname'] ?? '';
        $configuration['database']['user'] = $fixture['user'];
        $configuration['database']['password'] = $fixture['password'];
        $configuration['database']['table_prefix'] = $this->tables->prefix();
        $configuration['security']['bcrypt_pepper'] = str_repeat('a', 64);
        $configuration['paths']['storage'] = $this->applicationRoot . '/storage';
        $configuration['paths']['logs'] = $this->applicationRoot . '/logs';
        $configuration['paths']['firmware'] = $this->applicationRoot . '/firmware';
        (new ProtectedFileStore($this->applicationRoot . '/config'))->write(
            'runtime.php',
            "<?php\ndeclare(strict_types=1);\n\nreturn " . $this->phpLiteral($configuration) . ";\n",
        );
    }

    private function phpLiteral(mixed $value): string
    {
        if (is_array($value)) {
            $items = [];
            foreach ($value as $key => $item) {
                $pair = is_string($key) ? var_export($key, true) . ' => ' : '';
                $items[] = $pair . $this->phpLiteral($item);
            }
            return '[' . implode(', ', $items) . ']';
        }
        return match (true) {
            is_string($value) => var_export($value, true),
            is_int($value) => (string) $value,
            is_bool($value) => $value ? 'true' : 'false',
            default => throw new \LogicException('Unexpected runtime configuration value.'),
        };
    }

    private function createOperator(): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $accounts = new PdoAccountStore($this->pdo, $this->tables);
        $passwords = new PasswordService(str_repeat('a', 64), false);
        $userId = $accounts->activateUser(
            $accounts->createPendingUser('backend-http-smoke@example.test', $passwords->hash('HTTP update smoke password 12'), 'de', $now)->id,
            $now,
        )->id;
        $accounts->addLegalConsent($userId, 'terms', 'v1', 'test', $now);
        $accounts->addLegalConsent($userId, 'privacy', 'v1', 'test', $now);
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->tables->resolve('user_roles')
            . ' (user_id, role_key, granted_by_user_id, granted_at, revoked_at) VALUES (?, ?, ?, ?, NULL)',
        );
        $statement->execute([$userId, 'operator', $userId, $now->format('Y-m-d H:i:s.v')]);
    }

    private function startHttpServer(): void
    {
        $logPath = $this->temporaryDirectory . '/server.log';
        $server = proc_open([
            PHP_BINARY, '-d', 'display_errors=1', '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1',
            '-d', 'opcache.validate_timestamps=0', '-d', 'opcache.file_update_protection=0',
            '-d', 'upload_max_filesize=40M', '-d', 'post_max_size=40M',
            '-S', $this->serverAddress, '-t', $this->applicationRoot,
        ], [0 => ['pipe', 'r'], 1 => ['file', $logPath, 'a'], 2 => ['file', $logPath, 'a']], $pipes);
        self::assertIsResource($server);
        $this->server = $server;
        fclose($pipes[0]);

        $ready = false;
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $connection = @stream_socket_client('tcp://' . $this->serverAddress, $errorNumber, $errorMessage, 0.1);
            if (is_resource($connection)) {
                fclose($connection);
                $ready = true;
                break;
            }
            usleep(20000);
        }
        self::assertTrue($ready, 'The isolated PHP HTTP server must start.');
    }

    private function loginAsOperator(): void
    {
        $login = $this->request('de/anmelden');
        self::assertSame(200, $login['status'], $login['body']);
        $response = $this->post('de/anmelden', [
            'csrf_token' => $this->field($login['body'], 'csrf_token'),
            'email' => 'backend-http-smoke@example.test',
            'password' => 'HTTP update smoke password 12',
        ]);
        self::assertSame(303, $response['status'], $response['body']);
        self::assertArrayHasKey('tracking_platform_session', $this->cookies);
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    private function request(string $route): array
    {
        return $this->httpRequest('index.php?route=' . rawurlencode($route));
    }

    /** @param array<string,string> $fields
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function post(string $route, array $fields): array
    {
        $body = http_build_query($fields);
        return $this->httpRequest('index.php?route=' . rawurlencode($route), 'POST', $body, [
            'Content-Type: application/x-www-form-urlencoded',
        ]);
    }

    /** @param array<string,string> $fields
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function multipartRequest(string $route, array $fields, string $fileField, string $filePath): array
    {
        $boundary = '----TrackingUpdate' . bin2hex(random_bytes(12));
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $name . "\"\r\n\r\n" . $value . "\r\n";
        }
        $file = file_get_contents($filePath);
        self::assertIsString($file);
        $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $fileField . '"; filename="backend-update.zip"' . "\r\nContent-Type: application/zip\r\n\r\n" . $file . "\r\n";
        $body .= '--' . $boundary . "--\r\n";
        return $this->httpRequest('index.php?route=' . rawurlencode($route), 'POST', $body, ['Content-Type: multipart/form-data; boundary=' . $boundary]);
    }

    /** @param list<string> $headers
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function httpRequest(string $path, string $method = 'GET', string $body = '', array $headers = []): array
    {
        if ($this->cookies !== []) {
            $headers[] = 'Cookie: ' . implode('; ', array_map(static fn(string $name, string $value): string => $name . '=' . $value, array_keys($this->cookies), array_values($this->cookies)));
        }
        $options = [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 45,
        ];
        $responseBody = file_get_contents($this->baseUrl . $path, false, stream_context_create(['http' => $options]));
        self::assertIsString($responseBody);
        $rawHeaders = $http_response_header;
        $status = 0;
        $responseHeaders = [];
        foreach ($rawHeaders as $index => $header) {
            if ($index === 0) {
                preg_match('/HTTP\/\S+ ([0-9]{3})/', $header, $matches);
                $status = (int) ($matches[1] ?? 0);
                continue;
            }
            if (!str_contains($header, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $header, 2);
            $key = strtolower(trim($name));
            $responseHeaders[$key] = trim($value);
            if ($key === 'set-cookie') {
                $pair = explode(';', trim($value), 2)[0];
                if (str_contains($pair, '=')) {
                    [$cookieName, $cookieValue] = explode('=', $pair, 2);
                    if ($cookieValue === '') {
                        unset($this->cookies[$cookieName]);
                    } else {
                        $this->cookies[$cookieName] = $cookieValue;
                    }
                }
            }
        }
        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $responseBody];
    }

    private function field(string $html, string $name): string
    {
        $quoted = preg_quote($name, '/');
        if (preg_match('/name="' . $quoted . '" value="([^"]+)"/', $html, $matches) !== 1) {
            self::fail('Expected form field ' . $name . ' was missing.');
        }
        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function targetLanguageFile(): string
    {
        $contents = file_get_contents($this->applicationRoot . '/languages/de.php');
        self::assertIsString($contents);
        $old = "'system_update.intro' => 'Betreiber können ein Backend-Update-ZIP hochladen. Es darf Code, SQL-Migrationen oder beides enthalten und muss zur installierten Vorgängerversion passen.'";
        $new = "'system_update.intro' => 'HTTP-Update-Smoke abgeschlossen.'";
        self::assertStringContainsString($old, $contents);
        return str_replace($old, $new, $contents);
    }

    private function targetAutoloader(): string
    {
        $contents = file_get_contents($this->applicationRoot . '/vendor/autoload.php');
        self::assertIsString($contents);
        $guard = <<<'PHP'

$liveStatePath = dirname(__DIR__) . '/config/backend-update/state.php';
if (is_file($liveStatePath)) {
    $liveStateBytes = file_get_contents($liveStatePath);
    if (is_string($liveStateBytes) && str_contains($liveStateBytes, '"active":true')) {
        throw new RuntimeException('Live Composer autoload was used during update recovery.');
    }
}
PHP;
        $guard .= "\n";
        $updated = str_replace("<?php\n", "<?php\n" . $guard, $contents, $replacements);
        self::assertSame(1, $replacements);
        return $updated;
    }

    /** @param array<string,string> $overrides */
    private function writeDistribution(string $path, array $overrides): void
    {
        $files = $this->distributionFiles($overrides);
        $metadata = $this->buildMetadata($files, str_repeat('2', 40));
        $zip = new \ZipArchive();
        self::assertSame(true, $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        try {
            foreach ($files as $relative => $bytes) {
                self::assertTrue($zip->addFromString($relative, $bytes), $relative);
            }
            self::assertTrue($zip->addFromString('BUILD.json', $metadata));
        } finally {
            $zip->close();
        }
    }

    /** @param array<string,string> $overrides
     * @return array<string,string>
     */
    private function distributionFiles(array $overrides): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->applicationRoot, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($this->applicationRoot) + 1);
            if ($relative === 'BUILD.json' || $relative === 'config/runtime.php' || str_starts_with($relative, 'config/backend-update/')) {
                continue;
            }
            $bytes = $overrides[$relative] ?? file_get_contents($file->getPathname());
            self::assertIsString($bytes, $relative);
            $files[$relative] = $bytes;
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    /** @param array<string,string> $files */
    private function buildMetadata(array $files, string $commit): string
    {
        $hashes = [];
        foreach ($files as $relative => $bytes) {
            $hashes[$relative] = hash('sha256', $bytes);
        }
        ksort($hashes, SORT_STRING);
        return json_encode([
            'commit' => $commit,
            'source_time_utc' => gmdate('Y-m-d\TH:i:s.000\Z'),
            'sha256' => $hashes,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    private function buildUpdateZip(string $input, string $output): void
    {
        $tool = dirname(__DIR__, 3) . '/tools/build/build-backend-update.php';
        $process = proc_open([
            PHP_BINARY, $tool,
            '--input=' . $input,
            '--output=' . $output,
            '--from-version=0.2.1',
            '--to-version=0.2.2',
            '--contents=code',
        ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        if (isset($pipes[1]) && is_resource($pipes[1])) {
            fclose($pipes[1]);
        }
        if (isset($pipes[2]) && is_resource($pipes[2])) {
            fclose($pipes[2]);
        }
        self::assertSame(0, proc_close($process), (string) $stderr . (string) $stdout);
        self::assertFileExists($output);
    }

    private function writeProductFile(string $relative, string $contents): void
    {
        $path = $this->applicationRoot . '/' . $relative;
        if (!is_dir(dirname($path))) {
            self::assertTrue(mkdir(dirname($path), 0700, true));
        }
        self::assertSame(strlen($contents), file_put_contents($path, $contents));
    }
}
