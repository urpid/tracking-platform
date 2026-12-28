<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/**
 * Prepare an isolated Apache-visible copy of source/ for HTTP integration tests.
 * Database credentials are read from environment variables and never printed.
 */

$options = getopt('', ['source::', 'target:', 'base-url:', 'database::', 'db-host::', 'db-user::', 'db-password-env::', 'prefix::']);
if ($options === false || isset($options['help'])) {
    fwrite(STDERR, "Usage: php tests/integration/http/prepare-http-test.php --target=/absolute/test-artifact-directory --base-url=http://... [--source=source]\n");
    exit(2);
}

$root = dirname(__DIR__, 3);
$source = $options['source'] ?? $root . '/source';
$target = $options['target'] ?? null;
$baseUrl = $options['base-url'] ?? null;
if (!is_string($source) || !is_dir($source) || !is_string($target) || !str_starts_with($target, '/') || !is_string($baseUrl) || !preg_match('~^https?://[^?]+/?$~', $baseUrl)) {
    throw new RuntimeException('source, target and base-url are invalid.');
}
$source = realpath($source);
if ($source === false) {
    throw new RuntimeException('The source directory could not be resolved.');
}
if (is_link($target) || file_exists($target)) {
    throw new RuntimeException('The target must not already exist.');
}
$artifactRoot = realpath(getenv('TRACKING_SETUP_ARTIFACT_ROOT') ?: $root . '/tests/_artifacts');
$targetParent = realpath(dirname($target));
if ($artifactRoot === false || $targetParent === false
    || ($targetParent !== $artifactRoot && !str_starts_with($targetParent, $artifactRoot . '/'))
    || preg_match('/\A[A-Za-z0-9_-]+\z/D', basename($target)) !== 1) {
    throw new RuntimeException('The target must be inside the isolated test artifacts directory.');
}
$database = is_string($options['database'] ?? null) ? $options['database'] : 'tracking_platform_test';
if (!str_ends_with($database, '_test')) {
    throw new RuntimeException('HTTP test copies require a dedicated test database.');
}
$dbHost = is_string($options['db-host'] ?? null) ? $options['db-host'] : 'lamp-db';
$dbUser = is_string($options['db-user'] ?? null) ? $options['db-user'] : 'root';
$passwordEnv = is_string($options['db-password-env'] ?? null) ? $options['db-password-env'] : 'TRACKING_HTTP_DB_PASSWORD';
$dbPassword = getenv($passwordEnv);
if (!is_string($dbPassword)) {
    throw new RuntimeException('The database password environment variable is missing.');
}
$prefix = is_string($options['prefix'] ?? null) ? $options['prefix'] : 'h' . bin2hex(random_bytes(6)) . '_';
if (preg_match('/\A[a-z][a-z0-9_]{0,15}\z/D', $prefix) !== 1) {
    throw new RuntimeException('The table prefix is invalid.');
}

function copyTree(string $source, string $target): void
{
    if (!mkdir($target, 0755, true) && !is_dir($target)) {
        throw new RuntimeException('Unable to create HTTP test target.');
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $entry) {
        if (!$entry instanceof SplFileInfo) {
            throw new RuntimeException('The source iterator returned an invalid entry.');
        }
        $relative = substr($entry->getPathname(), strlen($source) + 1);
        $destination = $target . '/' . $relative;
        if (preg_match('~^(?:storage|logs|firmware|uploads|runtime)(?:/|$)|^config/(?!(?:runtime|disposable-domains)\.example\.php$)~', $relative) === 1) {
            continue;
        }
        if ($entry->isLink()) {
            throw new RuntimeException('Source symlinks are not allowed.');
        }
        if ($entry->isDir()) {
            mkdir($destination, 0755, true);
            continue;
        }
        if (!copy($entry->getPathname(), $destination)) {
            throw new RuntimeException('Unable to copy HTTP test source.');
        }
    }
}

function renderValue(mixed $value, int $indent = 0): string
{
    if (!is_array($value)) {
        return var_export($value, true);
    }
    $padding = str_repeat('    ', $indent);
    $childPadding = str_repeat('    ', $indent + 1);
    $parts = [];
    foreach ($value as $key => $item) {
        $keyText = is_int($key) ? (string) $key : var_export($key, true);
        $parts[] = $childPadding . $keyText . ' => ' . renderValue($item, $indent + 1);
    }
    return "[\n" . implode(",\n", $parts) . "\n" . $padding . ']';
}

copyTree($source, $target);
foreach (['storage', 'logs', 'firmware'] as $directory) {
    if (!mkdir($target . '/var/' . $directory, 0777, true) && !is_dir($target . '/var/' . $directory)) {
        throw new RuntimeException('Unable to create HTTP test storage.');
    }
}
$dockerRoot = '/srv/docker/lamp/www/';
$serverTarget = str_starts_with($target, $dockerRoot) ? '/var/www/html/' . substr($target, strlen($dockerRoot)) : $target;
$runtime = [
    'app' => ['environment' => 'development', 'debug' => false, 'base_url' => rtrim($baseUrl, '/') . '/', 'timezone' => 'UTC', 'locale_default' => 'de', 'locales_supported' => ['de', 'en']],
    'database' => ['host' => $dbHost, 'port' => 3306, 'name' => $database, 'user' => $dbUser, 'password' => $dbPassword, 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'table_prefix' => $prefix],
    'session' => ['cookie_name' => 'tracking_http_test_session', 'cookie_secure' => false, 'cookie_http_only' => true, 'cookie_same_site' => 'Lax', 'idle_timeout_seconds' => 3600, 'absolute_timeout_seconds' => 86400],
    'security' => ['bcrypt_pepper' => bin2hex(random_bytes(32))],
    'mail' => ['transport' => 'mail', 'from_address' => 'test@example.invalid', 'from_name' => 'HTTP test'],
    'legal' => ['terms_version' => 'test-v1', 'privacy_version' => 'test-v1'],
    'paths' => ['storage' => $serverTarget . '/var/storage', 'logs' => $serverTarget . '/var/logs', 'firmware' => $serverTarget . '/var/firmware'],
    'logging' => ['minimum_level' => 'debug'],
    'limits' => ['devices_per_private_account' => 10, 'positions_batch_max_items' => 100, 'suspended_account_retry_seconds' => 900, 'positions_request_max_bytes' => 1000000, 'command_timeout_seconds' => ['set_time' => 300, 'report_hardware' => 900, 'firmware_update' => 86400]],
];
$configPath = $target . '/config/runtime.php';
if (!is_dir(dirname($configPath)) && !mkdir(dirname($configPath), 0755, true)) {
    throw new RuntimeException('Unable to create HTTP test config directory.');
}
$sourceText = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . renderValue($runtime) . ";\n";
(new \TrackingPlatform\Shared\Storage\ProtectedFileStore($target . '/config'))->write('runtime.php', $sourceText);
echo json_encode(['target' => $target, 'base_url' => rtrim($baseUrl, '/') . '/index.php', 'table_prefix' => $prefix], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
