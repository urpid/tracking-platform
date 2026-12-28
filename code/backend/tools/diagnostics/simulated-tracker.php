<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/TrackerHttpClient.php';

use TrackingPlatform\Firmware\FirmwareException;
use TrackingPlatform\Firmware\GtfwPackage;
use TrackingPlatform\Firmware\GtfwParser;
use TrackingPlatform\Shared\Security\TokenService;

/**
 * Small device-side protocol simulator. Device tokens are read from a file or
 * stdin and are never accepted as command-line values.
 */

const MAX_BODY_BYTES = 1_000_000;

function usage(): void
{
    echo <<<'HELP'
Usage:
  php tools/diagnostics/simulated-tracker.php --base-url=URL --token-file=FILE [--mode=MODE]
  cat token.txt | php tools/diagnostics/simulated-tracker.php --base-url=URL --token-stdin [--mode=MODE]

Modes:
  current       Send one current position (default).
  timeless      Send one position with timestamp=null, recording_id and sequence.
  backlog       Send three older positions in one batch.
  same-retry    Send one exact body twice.
  conflict      Send two different payloads with the same measured identity.
  commands      Send contact data and execute returned set_time/report_hardware/
                firmware_update commands with synthetic result data.
  firmware-result  Request and complete a firmware command with synthetic result data.
  all           Run current, timeless, backlog, same-retry, conflict and commands.

Retry settings (seconds; configurable):
  --retry-base-seconds=5 --retry-cap-seconds=300 --retry-jitter-percent=20

Temporary failures retain and resend the identical request until success or Ctrl-C.
401 waits at least 60 seconds; administrative 403 uses Retry-After or 900 seconds;
429 uses Retry-After or exponential backoff. Other 4xx, including 409, are isolated.
The exponential delay doubles to its cap, followed by 0..jitter-percent extra wait.
Retries and isolation are held in this process; this is not the hardware SD queue.

The simulator prints only HTTP status and redacted response bodies. It does not
put the device token in process arguments, logs or output.
HELP;
}

/** @return array{base_url:string,token_source:string,mode:string,stdin:bool,retry_base:float,retry_cap:float,retry_jitter:float} */
function arguments(): array
{
    $options = getopt('', ['base-url:', 'token-file:', 'token-stdin', 'mode::', 'retry-base-seconds:', 'retry-cap-seconds:', 'retry-jitter-percent:', 'help']);
    if ($options === false) {
        usage();
        exit(2);
    }
    if (array_key_exists('help', $options)) {
        usage();
        exit(0);
    }
    $baseUrl = $options['base-url'] ?? null;
    $url = is_string($baseUrl) ? parse_url($baseUrl) : false;
    if (!is_string($baseUrl) || !is_array($url) || !isset($url['host'])
        || !in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true)
        || isset($url['query']) || isset($url['fragment']) || isset($url['user']) || isset($url['pass'])) {
        fwrite(STDERR, "--base-url must be an absolute HTTP(S) URL without credentials, query or fragment.\n");
        exit(2);
    }
    $hasFile = isset($options['token-file']);
    $hasStdin = isset($options['token-stdin']);
    if ($hasFile === $hasStdin) {
        fwrite(STDERR, "Use exactly one of --token-file or --token-stdin.\n");
        exit(2);
    }
    $tokenSource = $hasFile ? $options['token-file'] : 'stdin';
    if (!is_string($tokenSource) || $tokenSource === '') {
        fwrite(STDERR, "The token source is empty.\n");
        exit(2);
    }
    $mode = $options['mode'] ?? 'current';
    if (!is_string($mode) || !in_array($mode, ['current', 'timeless', 'backlog', 'same-retry', 'conflict', 'commands', 'firmware-result', 'all'], true)) {
        fwrite(STDERR, "Unknown mode. Use --help for the list.\n");
        exit(2);
    }
    $retry = [];
    foreach (['retry-base-seconds' => 5, 'retry-cap-seconds' => 300, 'retry-jitter-percent' => 20] as $name => $default) {
        $value = $options[$name] ?? $default;
        if ((!is_string($value) && !is_int($value)) || !is_numeric($value)) {
            throw new InvalidArgumentException('Retry settings must be numeric.');
        }
        $retry[$name] = (float) $value;
    }
    return ['base_url' => $baseUrl, 'token_source' => $tokenSource, 'mode' => $mode, 'stdin' => $hasStdin,
        'retry_base' => $retry['retry-base-seconds'], 'retry_cap' => $retry['retry-cap-seconds'], 'retry_jitter' => $retry['retry-jitter-percent']];
}

function readToken(string $source, bool $stdin): string
{
    $value = $stdin ? stream_get_contents(STDIN) : @file_get_contents($source);
    if (!is_string($value)) {
        throw new RuntimeException('Unable to read the device token.');
    }
    $token = trim($value);
    if (!(new TokenService())->valid($token, 'dvt_')) {
        throw new RuntimeException('The token source does not contain a valid dvt_ token.');
    }
    return $token;
}

function endpoint(string $baseUrl, string $route): string
{
    $baseUrl = rtrim($baseUrl, '/');
    if (!str_ends_with($baseUrl, '/index.php')) {
        $baseUrl .= '/index.php';
    }
    return $baseUrl . '?route=' . rawurlencode($route);
}

/**
 * @param array<string, mixed>|list<mixed> $payload
 * @return array{status:int, body:string}
 */
function request(TrackerHttpClient $client, string $baseUrl, string $token, string $route, string $method, array $payload = []): array
{
    if ($route === 'api/v1/positions') {
        $payload = ['current_position' => null, 'items' => $payload];
    }
    $body = $method === 'GET' ? '' : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $client->send(endpoint($baseUrl, $route), $token, $method, $body);
}

/**
 * @param mixed $candidate
 */
function trustedFirmwareUrl(string $baseUrl, mixed $candidate): string
{
    if (!is_string($candidate) || $candidate === '') {
        throw new RuntimeException('The firmware command has no download URL.');
    }
    $base = parse_url($baseUrl);
    if (!is_array($base) || !is_string($base['scheme'] ?? null) || !is_string($base['host'] ?? null)) {
        throw new RuntimeException('The configured base URL is invalid.');
    }
    $baseScheme = $base['scheme'];
    $baseHost = $base['host'];
    $url = parse_url($candidate);
    if ($url === false) {
        throw new RuntimeException('The firmware download URL is invalid.');
    }
    if (!isset($url['scheme'])) {
        $origin = strtolower($baseScheme) . '://' . $baseHost;
        if (isset($base['port'])) {
            $origin .= ':' . $base['port'];
        }
        $candidate = str_starts_with($candidate, '/') ? $origin . $candidate : rtrim($baseUrl, '/') . '/' . $candidate;
        $url = parse_url($candidate);
        if ($url === false) {
            throw new RuntimeException('The firmware download URL is invalid.');
        }
    }
    $urlScheme = $url['scheme'] ?? null;
    $urlHost = $url['host'] ?? null;
    if (!is_string($urlScheme) || !in_array(strtolower($urlScheme), ['http', 'https'], true)
        || !is_string($urlHost)
        || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])) {
        throw new RuntimeException('The firmware download URL is invalid.');
    }
    $basePort = $base['port'] ?? (strtolower($baseScheme) === 'https' ? 443 : 80);
    $urlPort = $url['port'] ?? (strtolower($urlScheme) === 'https' ? 443 : 80);
    if (strtolower($baseScheme) !== strtolower($urlScheme)
        || strtolower($baseHost) !== strtolower($urlHost)
        || $basePort !== $urlPort) {
        throw new RuntimeException('The firmware download URL has an untrusted origin.');
    }
    return $candidate;
}

function downloadFirmware(TrackerHttpClient $client, string $baseUrl, string $token, mixed $downloadUrl): string
{
    $response = $client->send(trustedFirmwareUrl($baseUrl, $downloadUrl), $token, 'GET', '', 'application/octet-stream', 30);
    if ($response['status'] !== 200) {
        throw new RuntimeException('The firmware download failed with HTTP ' . $response['status'] . '.');
    }
    return $response['body'];
}

/** @param array{status:int, body:string} $response */
function report(string $label, array $response): void
{
    $body = preg_replace('/dvt_[A-Za-z0-9_-]+/', 'dvt_[REDACTED]', $response['body']) ?? $response['body'];
    $body = preg_replace('/Bearer\s+\S+/', 'Bearer [REDACTED]', $body) ?? $body;
    echo $label . ': HTTP ' . $response['status'] . ' ' . trim($body) . PHP_EOL;
}

/** @return array<string, mixed> */
function currentPosition(DateTimeImmutable $now, int $offsetSeconds = 0): array
{
    return [
        'timestamp' => $now->modify(($offsetSeconds >= 0 ? '+' : '') . $offsetSeconds . ' seconds')->format('Y-m-d\TH:i:s.v\Z'),
        'latitude' => 47.8561 + ($offsetSeconds / 100000.0),
        'longitude' => 12.3468,
    ];
}

/** @return array<string, mixed> */
function timelessPosition(): array
{
    return ['timestamp' => null, 'recording_id' => bin2hex(random_bytes(16)), 'sequence' => 1, 'latitude' => null, 'longitude' => null];
}

/** @return array<string, mixed> */
function syntheticHardware(): array
{
    return [
        'hardware_instance' => 'simulated-tracker',
        'board' => 'h707',
        'board_revision' => 'simulated',
        'mcu' => 'esp32-s3',
        'mcu_revision' => 1,
        'flash_bytes' => 16777216,
        'psram_bytes' => 8388608,
        'modem' => 'simulated',
        'modem_firmware' => 'simulated',
        'firmware_version' => '0.0.0-simulated',
        'firmware_build' => 'simulated',
    ];
}

/**
 * @param array<string, mixed> $command
 * @return array<string, mixed>
 */
function syntheticFirmwareResult(array $command, GtfwPackage $package): array
{
    $version = $package->manifest['firmware_version'] ?? null;
    $board = $package->manifest['board_target'] ?? null;
    $revision = $package->manifest['board_revision'] ?? null;
    if (!is_string($version) || !is_string($board) || ($revision !== null && !is_string($revision))) {
        throw new FirmwareException('invalid_manifest');
    }
    if (is_string($command['version'] ?? null) && $command['version'] !== $version) {
        throw new RuntimeException('The downloaded firmware version does not match the command.');
    }
    if (is_string($command['board_target'] ?? null) && $command['board_target'] !== $board) {
        throw new RuntimeException('The downloaded firmware board does not match the command.');
    }
    if (($command['board_revision'] ?? null) !== null && $command['board_revision'] !== $revision) {
        throw new RuntimeException('The downloaded firmware revision does not match the command.');
    }
    if (is_int($command['size'] ?? null) && $command['size'] !== strlen($package->bytes)) {
        throw new RuntimeException('The downloaded firmware size does not match the command.');
    }
    if (is_string($command['sha256'] ?? null) && !hash_equals(strtolower($command['sha256']), $package->packageSha256)) {
        throw new RuntimeException('The downloaded firmware hash does not match the command.');
    }
    return [
        'installed_version' => $version,
        'board_target' => $board,
        'board_revision' => $revision,
        'firmware_build' => 'simulated',
        'sha256' => $package->payloadSha256,
        'rollback' => false,
    ];
}

/** @return array<string, mixed>|null */
function decodeBody(string $body): ?array
{
    try {
        $value = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }
    if (!is_array($value)) {
        return null;
    }
    $result = [];
    foreach ($value as $key => $item) {
        if (!is_string($key)) {
            return null;
        }
        $result[$key] = $item;
    }
    return $result;
}

/**
 * @param array<string, mixed> $responseBody
 * @return array<string, mixed>|null
 */
function completeCommand(TrackerHttpClient $client, string $baseUrl, string $token, array $responseBody, bool $firmwareOnly = false): ?array
{
    $command = $responseBody['command'] ?? null;
    if (!is_array($command)) {
        return null;
    }
    $normalizedCommand = [];
    foreach ($command as $key => $value) {
        if (!is_string($key)) {
            return null;
        }
        $normalizedCommand[$key] = $value;
    }
    $command = $normalizedCommand;
    if (!is_string($command['id'] ?? null) || !is_string($command['type'] ?? null)) {
        return null;
    }
    if ($firmwareOnly && $command['type'] !== 'firmware_update') {
        return null;
    }
    try {
        $result = match ($command['type']) {
            'set_time' => [],
            'report_hardware' => syntheticHardware(),
            'firmware_update' => syntheticFirmwareResult($command, (new GtfwParser())->parse(downloadFirmware($client, $baseUrl, $token, $command['download_url'] ?? null))),
            default => null,
        };
        $payload = $result === null ? ['success' => false, 'error' => 'unsupported_command'] : ['success' => true];
        if ($result !== null && $result !== []) {
            $payload['result'] = $result;
        }
    } catch (Throwable $error) {
        if ($command['type'] !== 'firmware_update') {
            throw $error;
        }
        $payload = ['success' => false, 'error' => $error instanceof FirmwareException && $error->reason === 'hash_mismatch' ? 'hash_mismatch' : 'download_failed'];
    }
    $response = request($client, $baseUrl, $token, 'api/v1/commands/' . rawurlencode($command['id']) . '/result', 'POST', $payload);
    report('command ' . $command['type'], $response);
    return $command;
}

function runMode(TrackerHttpClient $client, string $baseUrl, string $token, string $mode): void
{
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    if ($mode === 'current') {
        report('current', request($client, $baseUrl, $token, 'api/v1/positions', 'POST', [currentPosition($now)]));
        return;
    }
    if ($mode === 'timeless') {
        report('timeless', request($client, $baseUrl, $token, 'api/v1/positions', 'POST', [timelessPosition()]));
        return;
    }
    if ($mode === 'backlog') {
        report('backlog', request($client, $baseUrl, $token, 'api/v1/positions', 'POST', [currentPosition($now, -120), currentPosition($now, -60), currentPosition($now)]));
        return;
    }
    if ($mode === 'same-retry') {
        $body = [currentPosition($now)];
        report('same-retry-1', request($client, $baseUrl, $token, 'api/v1/positions', 'POST', $body));
        report('same-retry-2', request($client, $baseUrl, $token, 'api/v1/positions', 'POST', $body));
        return;
    }
    if ($mode === 'conflict') {
        $body = currentPosition($now);
        report('conflict-baseline', request($client, $baseUrl, $token, 'api/v1/positions', 'POST', [$body]));
        $latitude = $body['latitude'] ?? null;
        if (!is_int($latitude) && !is_float($latitude)) {
            throw new RuntimeException('The simulator generated an invalid latitude.');
        }
        $body['latitude'] = $latitude + 0.01;
        report('conflict', request($client, $baseUrl, $token, 'api/v1/positions', 'POST', [$body]));
        return;
    }
    if ($mode === 'commands' || $mode === 'firmware-result') {
        $response = request($client, $baseUrl, $token, 'api/v1/positions', 'POST', [currentPosition($now)]);
        report($mode . '-contact', $response);
        $decoded = decodeBody($response['body']);
        if ($decoded !== null) {
            completeCommand($client, $baseUrl, $token, $decoded, $mode === 'firmware-result');
        }
        return;
    }
    foreach (['current', 'timeless', 'backlog', 'same-retry', 'conflict', 'commands'] as $child) {
        runMode($client, $baseUrl, $token, $child);
    }
}

try {
    $arguments = arguments();
    $tokenSource = $arguments['token_source'] ?? null;
    $baseUrl = $arguments['base_url'] ?? null;
    $mode = $arguments['mode'] ?? null;
    if (!is_string($tokenSource) || !is_string($baseUrl) || !is_string($mode)) {
        throw new RuntimeException('The command-line arguments are invalid.');
    }
    $client = new TrackerHttpClient(
        $arguments['retry_base'],
        $arguments['retry_cap'],
        $arguments['retry_jitter'],
        retryNotice: static function (int $status, float $seconds): void {
            fwrite(STDERR, 'Retry HTTP ' . $status . ' after ' . $seconds . " seconds.\n");
        },
    );
    $token = readToken($tokenSource, ($arguments['stdin'] ?? false) === true);
    runMode($client, $baseUrl, $token, $mode);
    if ($client->isolatedRequests !== []) {
        fwrite(STDERR, count($client->isolatedRequests) . " permanent request(s) isolated; no unchanged retry.\n");
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'simulated-tracker: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
