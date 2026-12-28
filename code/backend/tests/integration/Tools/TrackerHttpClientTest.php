<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/tools/diagnostics/TrackerHttpClient.php';

final class TrackerHttpClientTest extends TestCase
{
    public function testExponentialRetriesKeepExactBytesAndResetAfterAcknowledgement(): void
    {
        $waits = [];
        $bodies = [];
        $statuses = [500, 502, 503, 504, 0, 500, 500, 500, 200, 500, 200];
        $client = new \TrackerHttpClient(
            transport: static function (string $url, string $token, string $method, string $body) use (&$statuses, &$bodies): array {
                $bodies[] = $body;
                $status = array_shift($statuses);
                self::assertIsInt($status);
                return ['status' => $status, 'body' => '{"success":true}', 'headers' => []];
            },
            wait: static function (float $delay) use (&$waits): void {
                $waits[] = $delay;
            },
            randomFraction: static fn(): float => 0,
        );
        $body = '[{"timestamp":null,"recording_id":"0123456789abcdef0123456789abcdef","sequence":3}]';
        $first = $client->send('http://example.invalid/index.php?route=api/v1/positions', 'synthetic', 'POST', $body);
        $second = $client->send('http://example.invalid/index.php?route=api/v1/positions', 'synthetic', 'POST', $body);
        self::assertSame([200, 200], [$first['status'], $second['status']]);
        self::assertSame([5.0, 10.0, 20.0, 40.0, 80.0, 160.0, 300.0, 300.0, 5.0], $waits);
        self::assertSame(array_fill(0, 11, $body), $bodies);
        self::assertSame([], $client->isolatedRequests);
    }

    /** @return iterable<string,array{int,list<string>,string,float}> */
    public static function minimumDelays(): iterable
    {
        yield 'invalid token floor' => [401, ['Retry-After: 2'], '{}', 72.0];
        yield 'invalid token longer server delay' => [401, ['Retry-After: 120'], '{}', 144.0];
        yield 'suspended default' => [403, [], '{"error":"account_suspended"}', 1080.0];
        yield 'suspended zero delay falls back' => [403, ['Retry-After: 0'], '{"error":"account_suspended"}', 1080.0];
        yield 'suspended server delay' => [403, ['Retry-After: 40'], '{"error":"account_suspended"}', 48.0];
        yield 'rate limited delay' => [429, ['retry-after: 30'], '{}', 36.0];
        yield 'rate limited zero delay falls back' => [429, ['Retry-After: 0'], '{}', 6.0];
        yield 'invalid retry header falls back' => [429, ['Retry-After: tomorrow'], '{}', 6.0];
        yield 'negative retry header falls back' => [429, ['Retry-After: -4'], '{}', 6.0];
        yield 'retry header overflow falls back' => [429, ['Retry-After: 99999999999999999999999999'], '{}', 6.0];
        yield 'server maintenance floor exceeds cap' => [503, ['Retry-After: 1200'], '{}', 1440.0];
    }

    /** @param list<string> $headers */
    #[DataProvider('minimumDelays')]
    public function testServerAndAuthenticationDelaysPrecedeJitter(int $status, array $headers, string $body, float $expected): void
    {
        $responses = [['status' => $status, 'body' => $body, 'headers' => $headers], ['status' => 200, 'body' => '{}', 'headers' => []]];
        $waits = [];
        $client = new \TrackerHttpClient(
            transport: static function () use (&$responses): array {
                $response = array_shift($responses);
                self::assertNotNull($response);
                return $response;
            },
            wait: static function (float $delay) use (&$waits): void {
                $waits[] = $delay;
            },
            randomFraction: static fn(): float => 1,
        );
        self::assertSame(200, $client->send('http://example.invalid/', 'synthetic', 'POST', 'unchanged')['status']);
        self::assertSame([$expected], $waits);
    }

    public function testPermanentFailuresAreIsolatedAndDoNotBlockAnotherRequest(): void
    {
        $statuses = [400, 403, 404, 409, 413, 415, 422, 499, 302, 200];
        $client = new \TrackerHttpClient(
            transport: static function () use (&$statuses): array {
                $status = array_shift($statuses);
                self::assertIsInt($status);
                return ['status' => $status, 'body' => '{}', 'headers' => []];
            },
            wait: static function (): void {
                self::fail('Permanent errors must not be retried.');
            },
        );
        foreach ([400, 403, 404, 409, 413, 415, 422, 499, 302] as $status) {
            self::assertSame($status, $client->send('http://example.invalid/', 'never-persist-token', 'POST', 'raw-' . $status)['status']);
        }
        self::assertCount(9, $client->isolatedRequests);
        self::assertSame('raw-409', $client->isolatedRequests[3]['body']);
        self::assertStringNotContainsString('never-persist-token', json_encode($client->isolatedRequests, JSON_THROW_ON_ERROR));
        self::assertSame(200, $client->send('http://example.invalid/', 'synthetic', 'POST', 'next-request')['status']);
    }

    public function testRealHttpTransportAndSimulatorValidateRetriesInputsAndCommands(): void
    {
        $directory = sys_get_temp_dir() . '/tracking-retry-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $router = <<<'PHP'
<?php
$path = __DIR__ . '/requests.json';
$requests = is_file($path) ? json_decode(file_get_contents($path), true) : [];
$requests[] = ['uri' => $_SERVER['REQUEST_URI'], 'body' => file_get_contents('php://input')];
file_put_contents($path, json_encode($requests));
if ($_SERVER['REQUEST_URI'] === '/redirect') {
    header('Location: /forbidden', true, 302);
} elseif ($_SERVER['REQUEST_URI'] === '/unknown/index.php?route=api%2Fv1%2Fpositions') {
    header('Content-Type: application/json');
    echo '{"success":true,"command":{"id":"cmd_unknown","type":"future_command"}}';
} elseif ($_SERVER['REQUEST_URI'] === '/retry' && count($requests) === 1) {
    header('Content-Length: 100');
    echo 'short';
} elseif (str_starts_with($_SERVER['REQUEST_URI'], '/index.php?route=') && count($requests) === 4) {
    http_response_code(503);
    echo '{"success":false}';
} else {
    header('Content-Type: application/json');
    echo '{"success":true}';
}
PHP;
        file_put_contents($directory . '/router.php', $router);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($address);
        $server = proc_open([PHP_BINARY, '-S', $address, $directory . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', $directory . '/server.log', 'a'], 2 => ['file', $directory . '/server.log', 'a']], $pipes);
        self::assertIsResource($server);
        fclose($pipes[0]);
        try {
            for ($attempt = 0; $attempt < 100; ++$attempt) {
                $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
                if (is_resource($connection)) {
                    fclose($connection);
                    break;
                }
                usleep(10000);
            }
            $client = new \TrackerHttpClient(0.02, 0.04, 0);
            $start = hrtime(true);
            self::assertSame(200, $client->send('http://' . $address . '/retry', 'synthetic', 'POST', 'exact-payload')['status']);
            self::assertGreaterThanOrEqual(0.02, (hrtime(true) - $start) / 1_000_000_000);
            self::assertSame(302, $client->send('http://' . $address . '/redirect', 'synthetic', 'POST', 'redirect-body')['status']);
            $requestLog = file_get_contents($directory . '/requests.json');
            self::assertIsString($requestLog);
            $requests = json_decode($requestLog, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($requests);
            self::assertSame(['/retry', '/retry', '/redirect'], array_column($requests, 'uri'));
            self::assertSame(['exact-payload', 'exact-payload', 'redirect-body'], array_column($requests, 'body'));

            $token = 'dvt_' . str_repeat('A', 43);
            $process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/tools/diagnostics/simulated-tracker.php', '--base-url=http://' . $address, '--token-stdin', '--retry-base-seconds=0.01', '--retry-cap-seconds=0.02', '--retry-jitter-percent=0'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $cliPipes);
            self::assertIsResource($process);
            fwrite($cliPipes[0], $token . "\n");
            fclose($cliPipes[0]);
            $output = stream_get_contents($cliPipes[1]);
            $errors = stream_get_contents($cliPipes[2]);
            fclose($cliPipes[1]);
            fclose($cliPipes[2]);
            self::assertSame(0, proc_close($process));
            self::assertStringContainsString('HTTP 200', $output);
            self::assertStringContainsString('Retry HTTP 503 after 0.01 seconds.', $errors);
            self::assertStringNotContainsString($token, $output . $errors);
            $requestLog = file_get_contents($directory . '/requests.json');
            self::assertIsString($requestLog);
            $requests = json_decode($requestLog, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($requests);
            self::assertCount(5, $requests);
            self::assertIsArray($requests[3]);
            self::assertIsArray($requests[4]);
            self::assertSame($requests[3]['body'], $requests[4]['body']);
            self::assertSame('/index.php?route=api%2Fv1%2Fpositions', $requests[4]['uri']);

            $invalidToken = 'dvt_' . str_repeat('A', 42) . 'B';
            foreach ([['--token-stdin'], ['--token-file=' . $directory . '/missing-' . $invalidToken]] as $sourceArguments) {
                $process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/tools/diagnostics/simulated-tracker.php', '--base-url=http://' . $address, ...$sourceArguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $invalidPipes);
                self::assertIsResource($process);
                fwrite($invalidPipes[0], $invalidToken . "\n");
                fclose($invalidPipes[0]);
                $output = stream_get_contents($invalidPipes[1]);
                $errors = stream_get_contents($invalidPipes[2]);
                fclose($invalidPipes[1]);
                fclose($invalidPipes[2]);
                self::assertSame(1, proc_close($process));
                self::assertStringNotContainsString($invalidToken, $output . $errors);
                $requestLog = file_get_contents($directory . '/requests.json');
                self::assertIsString($requestLog);
                $requests = json_decode($requestLog, true, 512, JSON_THROW_ON_ERROR);
                self::assertIsArray($requests);
                self::assertCount(5, $requests);
            }

            $process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/tools/diagnostics/simulated-tracker.php', '--base-url=http://' . $address . '/unknown/', '--token-stdin', '--mode=commands'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $commandPipes);
            self::assertIsResource($process);
            fwrite($commandPipes[0], $token . "\n");
            fclose($commandPipes[0]);
            $output = stream_get_contents($commandPipes[1]);
            $errors = stream_get_contents($commandPipes[2]);
            fclose($commandPipes[1]);
            fclose($commandPipes[2]);
            self::assertSame(0, proc_close($process));
            self::assertStringNotContainsString($token, $output . $errors);
            $requestLog = file_get_contents($directory . '/requests.json');
            self::assertIsString($requestLog);
            $requests = json_decode($requestLog, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($requests);
            self::assertCount(7, $requests);
            self::assertIsArray($requests[6]);
            self::assertSame('/unknown/index.php?route=api%2Fv1%2Fcommands%2Fcmd_unknown%2Fresult', $requests[6]['uri']);
            self::assertIsString($requests[6]['body']);
            self::assertSame(['success' => false, 'error' => 'unsupported_command'], json_decode($requests[6]['body'], true, 32, JSON_THROW_ON_ERROR));
        } finally {
            proc_terminate($server);
            proc_close($server);
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }
}
