<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$backend = dirname(__DIR__, 2);
$repository = dirname($backend, 2);
require_once dirname(__DIR__, 3) . '/shared/tools/build/local-release.php';

$options = [];
$confirmWorktree = false;
$arguments = array_slice($argv, 1);
for ($index = 0; $index < count($arguments); $index++) {
    $argument = $arguments[$index];
    if ($argument === '--confirm-working-tree') {
        $confirmWorktree = true;
        continue;
    }
    if ($argument === '--help') {
        echo "Usage: php tools/build/build-distribution.php --output FILE.zip\n";
        exit(0);
    }
    $parts = explode('=', $argument, 2);
    $name = substr($parts[0], 2);
    $value = $parts[1] ?? ($arguments[++$index] ?? null);
    if (!str_starts_with($argument, '--') || $name !== 'output'
        || isset($options[$name]) || !is_string($value) || $value === '' || str_starts_with($value, '--')) {
        throw new InvalidArgumentException('Invalid or duplicate build option.');
    }
    $options[$name] = $value;
}
if (!isset($options['output'])) {
    throw new InvalidArgumentException('Missing --output FILE.zip. To build a release, run tools/backend/build-full.sh from the project root.');
}

/** @param list<string> $command */
function distributionCommand(array $command, string $directory): string
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory);
    if ($process === false) {
        throw new RuntimeException('Unable to start the distribution command.');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $output === false) {
        throw new RuntimeException('Distribution command failed: ' . (string) $error);
    }

    return $output;
}

function assertNoTextCrlf(string $relative, string $bytes): void
{
    if (preg_match('/\.(?:png|jpe?g|gif|webp|ico|woff2?|ttf|eot|otf|zip|gz|br|pdf)$/i', $relative) === 1) {
        return;
    }
    if (!str_contains($bytes, "\0") && str_contains($bytes, "\r\n")) {
        throw new RuntimeException('Shipped text file contains CRLF line endings: ' . $relative);
    }
}

// The full build may package the working tree after explicit confirmation.
$licenseVersion = '1.0';
$licenseDirectory = is_dir($repository . "/dokumentation/datenschutz-recht/lizenzen/$licenseVersion")
    ? "dokumentation/datenschutz-recht/lizenzen/$licenseVersion"
    : 'docs/license';
$additionalFiles = [
    'LICENSE-NOTICE.md' => "$licenseDirectory/LICENSE-NOTICE.md",
    'THIRD-PARTY-NOTICES.md' => "$licenseDirectory/THIRD-PARTY-NOTICES.md",
];
foreach (['Backend-Flasher.de.md', 'Backend-Flasher.en.md', 'AGB.de.md', 'AGB.en.md'] as $filename) {
    $additionalFiles["assets/licenses/$licenseVersion/$filename"] = "$licenseDirectory/$filename";
}
// Only the standalone browser application and its bundled third-party files are public.
foreach ([
    'index.html', 'assets/styles.css', 'src/flasher.js',
    'assets/vendor/esptool-js-0.7.1.js', 'assets/vendor/spark-md5-3.0.2.js',
    'assets/vendor/esptool-js-LICENSE', 'assets/vendor/spark-md5-LICENSE', 'assets/vendor/atob-lite-LICENSE',
    'assets/vendor/pako-LICENSE', 'assets/vendor/README.md', 'assets/vendor/SHA256SUMS',
] as $filename) {
    $additionalFiles['assets/flasher/' . $filename] = 'code/flasher/source/' . $filename;
}
$sourcePaths = ['code/backend/source', 'code/backend/composer.json', 'code/backend/composer.lock', 'code/backend/package-lock.json', 'code/backend/tools/build/build-runtime.php', 'code/backend/tools/build/build-distribution.php', 'code/backend/tools/build/build-backend-update.php', 'code/shared/tools/build/local-release.php', ...array_values($additionalFiles)];
$changes = distributionCommand(['git', 'status', '--porcelain=v1', '--untracked-files=all', '--', ...$sourcePaths], $repository);
$workingTree = $changes !== '';
if ($workingTree) {
    if (!$confirmWorktree) {
        fwrite(STDERR, "Backend-Build abgebrochen. Bitte diese Änderungen vor dem Paketbau committen:\n" . $changes);
        exit(1);
    }
    fwrite(STDERR, 'Es sind Änderungen am Code vorhanden und noch nicht committet. Fortführen (y/n)? ');
    if (strtolower(trim((string) fgets(STDIN))) !== 'y') {
        fwrite(STDERR, "Backend-Build abgebrochen.\n");
        exit(1);
    }
}
$commit = trim(distributionCommand(['git', 'rev-parse', 'HEAD'], $repository));
$timestamp = (int) trim(distributionCommand(['git', 'show', '-s', '--format=%ct', $commit], $repository));
$readSource = static function (string $path) use ($commit, $repository, $workingTree): string {
    if (!$workingTree) {
        return distributionCommand(['git', 'show', $commit . ':' . $path], $repository);
    }

    $file = $repository . '/' . $path;
    if (realpath($file) !== $file || !is_file($file) || ($bytes = file_get_contents($file)) === false) {
        throw new RuntimeException('Unable to read a regular source file: ' . $path);
    }

    return $bytes;
};
$pathCommand = $workingTree
    ? ['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard', '--deduplicate']
    : ['git', 'ls-tree', '-rz', '--name-only', $commit];
$paths = explode("\0", rtrim(distributionCommand([...$pathCommand, '--', 'code/backend/source'], $repository), "\0"));
if ($workingTree) {
    $paths = array_filter($paths, static function (string $path) use ($repository): bool {
        $file = $repository . '/' . $path;
        return $path !== '' && (file_exists($file) || is_link($file));
    });
}
if (!in_array('code/backend/source/index.php', $paths, true)) {
    throw new RuntimeException('The selected source has no complete server entrypoint.');
}
$marker = json_decode($readSource('code/backend/source/backend-release.json'), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($marker) || ($marker['schema'] ?? null) !== 1 || ($marker['component'] ?? null) !== 'backend'
    || !is_string($marker['version'] ?? null)) {
    throw new RuntimeException('The backend release marker is invalid.');
}
$version = $marker['version'];
$directory = realpath(dirname($options['output']));
if ($directory === false || !is_writable($directory) || !str_ends_with($options['output'], '.zip')
    || file_exists($options['output']) || is_link($options['output'])) {
    throw new RuntimeException('The standalone ZIP needs a new filename in a writable directory.');
}
$archivePath = $directory . '/' . basename($options['output']);
distributionCommand([PHP_BINARY, $backend . '/tools/build/build-runtime.php'], $backend);
require_once $backend . '/source/vendor/autoload.php';
$database = $backend . '/source/database';
$store = new TrackingPlatform\Shared\Storage\ProtectedFileStore($database . '/migrations');
$catalog = (new TrackingPlatform\Shared\Database\MigrationCatalog($database . '/migrations', new TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader($store)))->all();
TrackingPlatform\Shared\Database\KnownSchemaExpectationProvider::fromFile($database . '/known-schema.php')->assertCatalogVersions($catalog);
if (!TrackingPlatform\System\BackendUpdatePackage::validVersion($version) || $catalog === []
    || TrackingPlatform\Shared\Database\MigrationFile::compareVersions($catalog[array_key_last($catalog)]->version, $version) > 0) {
    throw new RuntimeException('Migration catalog exceeds the committed backend build version or is empty.');
}

$temporaryPath = $archivePath . '.tmp.' . bin2hex(random_bytes(12));
$archive = new ZipArchive();
if ($archive->open($temporaryPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    throw new RuntimeException('Unable to create the upload archive.');
}
$hashes = [];
try {
    sort($paths, SORT_STRING);
    foreach ($paths as $path) {
        if (!str_starts_with($path, 'code/backend/source/')) {
            throw new RuntimeException('Unexpected source path.');
        }
        $relative = substr($path, strlen('code/backend/source/'));
        if (preg_match('~^(?:storage|logs|firmware|runtime|uploads|vendor)/|^config/(?!(?:runtime|disposable-domains)\.example\.php$)~', $relative) === 1) {
            throw new RuntimeException('Live installation data must never be tracked or shipped.');
        }
        $bytes = $readSource($path);
        assertNoTextCrlf($relative, $bytes);
        LocalRelease::addZipFile($archive, $relative, $bytes, $timestamp);
        $hashes[$relative] = hash('sha256', $bytes);
    }
    $runtime = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($backend . '/source/vendor', FilesystemIterator::SKIP_DOTS));
    $runtimeFiles = [];
    foreach ($runtime as $file) {
        if ($file->isLink()) {
            throw new RuntimeException('Runtime dependency symlinks must not enter an upload package.');
        }
        if (!$file->isFile()) {
            continue;
        }
        $runtimeFiles[] = $file->getPathname();
    }
    sort($runtimeFiles, SORT_STRING);
    foreach ($runtimeFiles as $path) {
        $relative = 'vendor/' . substr($path, strlen($backend . '/source/vendor/'));
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException('Unable to read a generated runtime dependency.');
        }
        assertNoTextCrlf($relative, $bytes);
        LocalRelease::addZipFile($archive, $relative, $bytes, $timestamp);
        $hashes[$relative] = hash('sha256', $bytes);
    }
    foreach ($additionalFiles as $target => $source) {
        $bytes = $readSource($source);
        if (isset($hashes[$target]) || trim($bytes) === '') {
            throw new RuntimeException('Duplicate or empty distribution file: ' . $target);
        }
        assertNoTextCrlf($target, $bytes);
        LocalRelease::addZipFile($archive, $target, $bytes, $timestamp);
        $hashes[$target] = hash('sha256', $bytes);
    }
    ksort($hashes, SORT_STRING);
    $manifest = json_encode(['commit' => $commit, 'source_time_utc' => gmdate('Y-m-d\TH:i:s.000\Z', $timestamp), 'sha256' => $hashes], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    LocalRelease::addZipFile($archive, 'BUILD.json', $manifest . "\n", $timestamp);
    if ($workingTree && !$archive->setArchiveComment('Working tree with uncommitted changes. Base commit: ' . $commit)) {
        throw new RuntimeException('Unable to record working tree provenance.');
    }
    if (!$archive->close()) {
        throw new RuntimeException('Unable to finish the upload archive.');
    }
    $archive = null;
    if (!rename($temporaryPath, $archivePath)) {
        throw new RuntimeException('Unable to install the completed upload archive.');
    }
} finally {
    if ($archive instanceof ZipArchive) {
        $archive->close();
    }
    if (is_file($temporaryPath)) {
        unlink($temporaryPath);
    }
}
$checksum = hash_file('sha256', $archivePath);
if ($checksum === false) {
    throw new RuntimeException('Unable to read the upload archive checksum.');
}
$sum = $checksum . '  ' . basename($archivePath) . "\n";
if (file_put_contents($archivePath . '.sha256', $sum) !== strlen($sum)) {
    throw new RuntimeException('Unable to write the standalone checksum file.');
}
echo json_encode(['archive' => $archivePath, 'version' => $version, 'commit' => $commit, 'files' => count($hashes), 'sha256' => $checksum], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
