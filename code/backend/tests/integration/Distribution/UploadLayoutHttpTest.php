<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Distribution;

use PHPUnit\Framework\Attributes\DataProvider;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\System\BackendUpdateHistory;
use TrackingPlatform\Tests\Support\DatabaseTestCase;

final class UploadLayoutHttpTest extends DatabaseTestCase
{
    private string $directory;
    /** @var resource|null */
    private $server = null;
    private string $baseUrl;

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function installationPaths(): iterable
    {
        yield 'HTTP root' => [''];
        yield 'HTTP subdirectory' => ['/trackers'];
    }

    #[DataProvider('installationPaths')]
    public function testStandaloneUploadSetupAndDirectFileProtection(string $path): void
    {
        $this->directory = sys_get_temp_dir() . '/tracking-upload-' . bin2hex(random_bytes(8));
        $documentRoot = $this->directory . '/www';
        $serverRoot = $documentRoot . $path;
        mkdir($serverRoot, 0700, true);
        $source = getenv('TRACKING_DISTRIBUTION_SOURCE') ?: dirname(__DIR__, 3) . '/source';
        $source = realpath($source);
        self::assertNotFalse($source, 'The upload source directory must exist.');
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($files as $file) {
            $relative = substr($file->getPathname(), strlen($source) + 1);
            if (preg_match('~^(?:storage|logs|firmware|uploads|runtime)(?:/|$)|^config/(?!(?:runtime|disposable-domains)\.example\.php$)~', $relative) === 1) {
                continue;
            }
            self::assertFalse($file->isLink(), 'Upload source must not depend on symlinks.');
            $file->isDir() ? mkdir($serverRoot . '/' . $relative) : copy($file->getPathname(), $serverRoot . '/' . $relative);
        }
        self::assertFileExists($serverRoot . '/vendor/autoload.php');
        self::assertSame("CGIPassAuth On\n", file_get_contents($serverRoot . '/.htaccess'));
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($address);
        $this->baseUrl = 'http://' . $address . $path . '/';
        $this->server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=1', '-S', $address, '-t', $documentRoot],
            [0 => ['pipe', 'r'], 1 => ['file', $this->directory . '/server.log', 'a'], 2 => ['file', $this->directory . '/server.log', 'a']],
            $pipes,
        );
        self::assertIsResource($this->server);
        fclose($pipes[0]);
        $ready = false;
        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
            if (is_resource($connection)) {
                fclose($connection);
                $ready = true;
                break;
            }
            usleep(20000);
        }
        self::assertTrue($ready, 'The isolated HTTP server must start.');
        $setup = $this->request('index.php?route=installer');
        self::assertSame(200, $setup['status']);
        self::assertStringContainsString('name="operator_password"', $setup['body']);
        $preInstallTerms = $this->request('index.php?route=de/agb');
        self::assertSame(200, $preInstallTerms['status']);
        self::assertStringContainsString('Zurück zur Einrichtung', $preInstallTerms['body']);
        $preInstallPrivacy = $this->request('index.php?route=en/privacy');
        self::assertSame(200, $preInstallPrivacy['status']);
        self::assertStringContainsString('Back to setup', $preInstallPrivacy['body']);
        $germanError = $this->request('index.php?route=de/missing&lang=en');
        self::assertSame(503, $germanError['status']);
        self::assertStringContainsString('<html lang="de">', $germanError['body']);
        $englishError = $this->request('index.php?route=missing', null, 'tracking_locale=en');
        self::assertSame(503, $englishError['status']);
        self::assertStringContainsString('<html lang="en">', $englishError['body']);
        $cookie = $this->cookie($setup['headers'], 'tracking_setup_csrf');
        self::assertStringContainsString('Path=' . $path . '/', implode('\n', $setup['headers']));
        $csrf = substr($cookie, strlen('tracking_setup_csrf='));
        $database = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        $databaseName = $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        self::assertIsString($databaseName);
        $installed = $this->request('index.php?route=installer', [
            'csrf_token' => $csrf, 'environment' => 'development', 'base_url' => $this->baseUrl, 'locale' => 'de',
            'database_host' => '127.0.0.1', 'database_port' => '3306', 'database_name' => $databaseName,
            'database_user' => $database['user'], 'database_password' => $database['password'], 'table_prefix' => $this->tables->prefix(),
            'operator_email' => 'upload-test@example.invalid', 'operator_password' => 'Synthetic upload test password',
            'operator_password_repeat' => 'Synthetic upload test password', 'mail_from' => 'noreply@example.invalid',
            'terms_accepted' => '1', 'privacy_accepted' => '1', 'terms_version' => 'v1', 'privacy_version' => 'v1',
        ], $cookie);
        self::assertSame(303, $installed['status']);
        self::assertFileExists($serverRoot . '/config/runtime.php');
        self::assertFileExists($serverRoot . '/config/legal/terms/v1.de.md.php');
        self::assertFileExists($serverRoot . '/config/legal/terms/v1.en.md.php');
        self::assertFileExists($serverRoot . '/config/legal/privacy/v1.de.md.php');
        self::assertFileExists($serverRoot . '/config/legal/privacy/v1.en.md.php');
        self::assertSame(404, $this->request('index.php?route=de/impressum')['status']);
        $directLegal = $this->request('config/legal/terms/v1.de.md.php');
        self::assertSame(404, $directLegal['status']);
        self::assertSame('', $directLegal['body']);
        $release = json_decode((string) file_get_contents($serverRoot . '/backend-release.json'), true, 16, JSON_THROW_ON_ERROR);
        $history = (new BackendUpdateHistory($this->pdo, $this->tables))->page(1)['entries'];
        self::assertCount(1, $history);
        self::assertNull($history[0]['from']);
        self::assertSame($release['version'], $history[0]['version']);
        self::assertSame('mixed', $history[0]['kind']);
        self::assertSame(count(glob($serverRoot . '/database/migrations/*.sql.php') ?: []), $history[0]['migration_count']);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('users'))->fetchColumn());
        self::assertSame(403, $this->request('index.php?route=installer')['status']);
        self::assertSame('', $this->request('config/runtime.php')['body']);
        (new ProtectedFileStore($serverRoot . '/config'))->write('disposable-domains.php', "private-domain.invalid\n");
        foreach (['config/disposable-domains.example.php', 'config/disposable-domains.php'] as $relative) {
            $response = $this->request($relative);
            self::assertSame(404, $response['status']);
            self::assertSame('', $response['body']);
        }
        file_put_contents($serverRoot . '/config/setup-partial.php', ProtectedFileStore::prefix() . '<?php return ["password" => "SYNTHETIC_PRIVATE_VALUE');
        $partial = $this->request('config/setup-partial.php');
        self::assertSame(404, $partial['status']);
        self::assertSame('', $partial['body'], 'A partially written configuration must not expose its payload through PHP errors.');
        self::assertSame(200, $this->request('index.php?route=de/anmelden')['status']);
        self::assertSame(200, $this->request('assets/vendor/leaflet/leaflet.js')['status']);
        foreach (['templates/setup.php', 'templates/layout.php', 'src/Application.php', 'src/Auth/AuthException.php', 'database/migrations/0.2.0.sql.php'] as $relative) {
            $response = $this->request($relative);
            self::assertSame(404, $response['status'], $relative);
            self::assertSame('', $response['body'], $relative);
        }
        (new ProtectedFileStore($serverRoot . '/logs'))->write('private.php', "private log\n<?php invalid php syntax");
        (new ProtectedFileStore($serverRoot . '/firmware'))->write('test.gtfw.php', "\0binary package\xff<?php invalid php syntax");
        foreach (['languages/de.php', 'languages/en.php', 'src/Shared/I18n/Translator.php', 'logs/private.php', 'firmware/test.gtfw.php'] as $relative) {
            $response = $this->request($relative);
            self::assertSame(404, $response['status']);
            self::assertSame('', $response['body']);
        }
        rename($serverRoot . '/vendor/autoload.php', $serverRoot . '/vendor/autoload.missing');
        try {
            $incomplete = $this->request('index.php');
            self::assertSame(503, $incomplete['status']);
            self::assertSame('Der Upload ist unvollständig. Bitte den mitgelieferten vendor-Ordner hochladen. / The upload is incomplete. Please upload the bundled vendor directory.', $incomplete['body']);
        } finally {
            rename($serverRoot . '/vendor/autoload.missing', $serverRoot . '/vendor/autoload.php');
        }
        (new ProtectedFileStore($serverRoot . '/config'))->write('runtime.php', '<?php return false;');
        self::assertSame(403, $this->request('index.php?route=installer')['status']);
    }

    /** @param array<string, string>|null $form
     * @return array{status:int,body:string,headers:list<string>}
     */
    private function request(string $relative, ?array $form = null, string $cookie = ''): array
    {
        $headers = $cookie === '' ? [] : ['Cookie: ' . $cookie];
        $body = $form === null ? '' : http_build_query($form);
        if ($form !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $context = stream_context_create(['http' => ['method' => $form === null ? 'GET' : 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30]]);
        $response = file_get_contents($this->baseUrl . $relative, false, $context);
        if (!is_string($response)) {
            $serverLog = @file_get_contents($this->directory . '/server.log');
            self::fail('The isolated HTTP request failed: ' . $relative . "\n" . (is_string($serverLog) ? $serverLog : 'Server log unavailable.'));
        }
        $responseHeaders = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
        self::assertIsArray($responseHeaders);
        preg_match('/HTTP\/\S+ (\d+)/', $responseHeaders[0], $match);

        return ['status' => (int) $match[1], 'body' => $response, 'headers' => $responseHeaders];
    }

    /** @param list<string> $headers */
    private function cookie(array $headers, string $name): string
    {
        foreach ($headers as $header) {
            if (str_starts_with($header, 'Set-Cookie: ' . $name . '=')) {
                return explode(';', substr($header, 12), 2)[0];
            }
        }
        self::fail('Expected HTTP cookie is missing.');
    }
}
