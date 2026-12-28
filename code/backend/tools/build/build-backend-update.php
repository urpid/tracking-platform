<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__, 2) . '/source/vendor/autoload.php';
require_once dirname(__DIR__, 3) . '/shared/tools/build/local-release.php';

use TrackingPlatform\System\BackendUpdatePackage;
use TrackingPlatform\Shared\Database\MigrationFile;
use TrackingPlatform\Shared\Json\CanonicalJson;
use TrackingPlatform\Shared\Json\CanonicalJsonException;

const UPDATE_MIGRATION_PREFIX = "<?php\nhttp_response_code(404);\nexit;\n__halt_compiler();\n";

/**
 * @param list<string> $arguments
 * @return array{help: '1'}|array{input: string, output: string, from-version: string, to-version: string, contents: 'code'|'sql'|'both'}
 */
function updateBuildOptions(array $arguments): array
{
    $options = [];
    for ($index = 0; $index < count($arguments); $index++) {
        $argument = $arguments[$index];
        if ($argument === '--help') {
            return ['help' => '1'];
        }
        if (!str_starts_with($argument, '--')) {
            throw new RuntimeException('Unexpected argument.');
        }
        $separator = strpos($argument, '=');
        if ($separator === false) {
            $name = substr($argument, 2);
            $value = $arguments[++$index] ?? null;
        } else {
            $name = substr($argument, 2, $separator - 2);
            $value = substr($argument, $separator + 1);
        }
        if (!in_array($name, ['input', 'output', 'from-version', 'to-version', 'contents'], true)
            || isset($options[$name])
            || !is_string($value)
            || $value === '') {
            throw new RuntimeException('Invalid or duplicate option.');
        }
        $options[$name] = $value;
    }
    foreach (['input', 'output', 'from-version', 'to-version', 'contents'] as $required) {
        if (!isset($options[$required])) {
            throw new RuntimeException('Missing required option: --' . $required);
        }
    }
    if (!in_array($options['contents'], ['code', 'sql', 'both'], true)) {
        throw new RuntimeException('The --contents value must be code, sql, or both.');
    }
    if (!BackendUpdatePackage::validVersion($options['from-version']) || !BackendUpdatePackage::validVersion($options['to-version'])
        || MigrationFile::compareVersions($options['to-version'], $options['from-version']) <= 0) {
        throw new RuntimeException('The version transition is invalid.');
    }
    return [
        'input' => $options['input'],
        'output' => $options['output'],
        'from-version' => $options['from-version'],
        'to-version' => $options['to-version'],
        'contents' => $options['contents'],
    ];
}

function updatePathIsSafe(string $path): bool
{
    if ($path === '' || str_starts_with($path, '/') || str_ends_with($path, '/')
        || str_contains($path, '\\') || str_contains($path, ':')
        || preg_match('/[\x00-\x20\x7f]/', $path) === 1) {
        return false;
    }
    foreach (explode('/', $path) as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..' || str_ends_with($segment, '.')
            || preg_match('/\A[A-Za-z0-9._+-]+\z/D', $segment) !== 1) {
            return false;
        }
    }
    return true;
}

function updateDistributionRegularFile(\ZipArchive $zip, int $index, string $name): void
{
    if (str_ends_with($name, '/')) {
        throw new RuntimeException('Distribution directories are not allowed.');
    }
    $operatingSystem = 0;
    $attributes = 0;
    if (!$zip->getExternalAttributesIndex($index, $operatingSystem, $attributes) || $operatingSystem !== \ZipArchive::OPSYS_UNIX) {
        return;
    }
    if (!is_int($attributes)) {
        throw new RuntimeException('Distribution attributes are invalid.');
    }
    $type = ($attributes >> 16) & 0170000;
    if ($type !== 0 && $type !== 0100000) {
        throw new RuntimeException('Distribution links and special files are not allowed.');
    }
}

function updateHashStream(\ZipArchive $zip, string $entry, int $expectedSize): string
{
    $stream = $zip->getStream($entry);
    if ($stream === false) {
        throw new RuntimeException('Unable to read a distribution entry.');
    }
    $context = hash_init('sha256');
    $bytes = 0;
    try {
        while (!feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false) {
                throw new RuntimeException('Unable to read a distribution entry.');
            }
            $bytes += strlen($chunk);
            if ($bytes > $expectedSize || $bytes > BackendUpdatePackage::MAX_FILE_BYTES) {
                throw new RuntimeException('A distribution entry exceeds the package limit.');
            }
            hash_update($context, $chunk);
        }
    } finally {
        fclose($stream);
    }
    if ($bytes !== $expectedSize) {
        throw new RuntimeException('A distribution entry size changed while building.');
    }
    return hash_final($context);
}

function updateReadEntry(\ZipArchive $zip, string $entry, int $expectedSize): string
{
    $stream = $zip->getStream($entry);
    if ($stream === false) {
        throw new RuntimeException('Unable to read a distribution entry.');
    }
    $bytes = '';
    try {
        while (!feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false) {
                throw new RuntimeException('Unable to read a distribution entry.');
            }
            $bytes .= $chunk;
            if (strlen($bytes) > $expectedSize || strlen($bytes) > BackendUpdatePackage::MAX_FILE_BYTES) {
                throw new RuntimeException('A distribution entry exceeds the package limit.');
            }
        }
    } finally {
        fclose($stream);
    }
    if (strlen($bytes) !== $expectedSize) {
        throw new RuntimeException('A distribution entry size changed while building.');
    }
    return $bytes;
}

/** @param array{input: string, output: string, from-version: string, to-version: string, contents: 'code'|'sql'|'both'} $options */
function buildBackendUpdate(array $options): void
{
    if (!class_exists(\ZipArchive::class)) {
        throw new RuntimeException('PHP ZipArchive is required.');
    }
    $workingDirectory = getcwd();
    if ($workingDirectory === false) {
        throw new RuntimeException('Working directory cannot be resolved.');
    }
    $inputPath = str_starts_with($options['input'], '/') ? $options['input'] : $workingDirectory . '/' . $options['input'];
    if (is_link($inputPath) || !is_file($inputPath) || !is_readable($inputPath)) {
        throw new RuntimeException('Input path is invalid.');
    }
    $inputPath = realpath($inputPath) ?: throw new RuntimeException('Input path cannot be resolved.');
    $outputPath = str_starts_with($options['output'], '/')
        ? $options['output']
        : $workingDirectory . '/' . $options['output'];
    if (is_link($outputPath) || file_exists($outputPath)) {
        throw new RuntimeException('Output path is invalid.');
    }
    $outputDirectory = realpath(dirname($outputPath));
    if ($outputDirectory === false || !is_dir($outputDirectory) || !is_writable($outputDirectory)
        || $outputDirectory . '/' . basename($outputPath) === $inputPath) {
        throw new RuntimeException('Output directory is invalid or not writable.');
    }
    $outputPath = $outputDirectory . '/' . basename($outputPath);

    $inputBytes = filesize($inputPath);
    if ($inputBytes === false || $inputBytes < 1 || $inputBytes > BackendUpdatePackage::MAX_ARCHIVE_BYTES) {
        throw new RuntimeException('Input distribution exceeds the package limit.');
    }
    $source = new \ZipArchive();
    if ($source->open($inputPath, \ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('Input is not a readable distribution ZIP.');
    }

    $temporaryPath = null;
    $destination = null;
    try {
        if ($source->numFiles < 2 || $source->numFiles > BackendUpdatePackage::MAX_FILES + 1) {
            throw new RuntimeException('Distribution file count is invalid.');
        }
        $members = [];
        $foldedNames = [];
        $expandedBytes = 0;
        $buildIndex = null;
        for ($index = 0; $index < $source->numFiles; $index++) {
            $stat = $source->statIndex($index, \ZipArchive::FL_UNCHANGED);
            if (!is_array($stat) || !is_string($stat['name'] ?? null) || !is_int($stat['size'] ?? null)) {
                throw new RuntimeException('Distribution entry is malformed.');
            }
            $name = $stat['name'];
            if (!updatePathIsSafe($name) || str_ends_with($name, '/')) {
                throw new RuntimeException('Distribution path is invalid.');
            }
            updateDistributionRegularFile($source, $index, $name);
            $folded = strtolower($name);
            if (isset($foldedNames[$folded])) {
                throw new RuntimeException('Distribution contains duplicate or case-colliding paths.');
            }
            $foldedNames[$folded] = true;
            if ($name === 'BUILD.json') {
                $buildIndex = $index;
            }
            $size = $stat['size'];
            if ($size < 0 || $size > BackendUpdatePackage::MAX_FILE_BYTES) {
                throw new RuntimeException('A distribution entry exceeds the package limit.');
            }
            $expandedBytes += $size;
            if ($expandedBytes > BackendUpdatePackage::MAX_EXPANDED_BYTES) {
                throw new RuntimeException('Distribution expanded size exceeds the package limit.');
            }
            $members[$name] = ['index' => $index, 'size' => $size];
        }
        if ($buildIndex === null) {
            throw new RuntimeException('BUILD.json is missing from the distribution.');
        }

        $buildBytes = updateReadEntry($source, 'BUILD.json', $members['BUILD.json']['size']);
        try {
            $build = (new CanonicalJson(true))->decode($buildBytes);
        } catch (CanonicalJsonException) {
            throw new RuntimeException('BUILD.json is invalid.');
        }
        if (!$build instanceof \stdClass) {
            throw new RuntimeException('BUILD.json is invalid.');
        }
        $buildFields = array_keys(get_object_vars($build));
        sort($buildFields, SORT_STRING);
        if ($buildFields !== ['commit', 'sha256', 'source_time_utc']
            || !is_string($build->commit)
            || preg_match('/\A[a-f0-9]{40}\z/D', $build->commit) !== 1
            || !is_string($build->source_time_utc)
            || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.000Z\z/D', $build->source_time_utc) !== 1
            || !$build->sha256 instanceof \stdClass) {
            throw new RuntimeException('BUILD.json is invalid.');
        }
        $sourceHashes = get_object_vars($build->sha256);
        if (count($sourceHashes) !== count($members) - 1) {
            throw new RuntimeException('BUILD.json does not describe every distribution file.');
        }
        foreach ($members as $name => $member) {
            if ($name === 'BUILD.json') {
                continue;
            }
            $expectedHash = $sourceHashes[$name] ?? null;
            if (!is_string($expectedHash) || preg_match('/\A[a-f0-9]{64}\z/D', $expectedHash) !== 1
                || !hash_equals($expectedHash, updateHashStream($source, $name, $member['size']))) {
                throw new RuntimeException('BUILD.json checksum verification failed.');
            }
        }
        foreach ($sourceHashes as $name => $hash) {
            if (!isset($members[$name]) || $name === 'BUILD.json' || !is_string($hash)) {
                throw new RuntimeException('BUILD.json contains an unknown file.');
            }
        }

        $codeHashes = [];
        $sqlHashes = [];
        $includeCode = in_array($options['contents'], ['code', 'both'], true);
        $includeSql = in_array($options['contents'], ['sql', 'both'], true);
        $releaseBytes = null;
        foreach ($sourceHashes as $name => $hash) {
            if ($name === 'BUILD.json') {
                continue;
            }
            if ($includeSql && str_starts_with($name, 'database/')) {
                $sqlHashes[substr($name, strlen('database/'))] = $hash;
            } elseif ($includeCode && !str_starts_with($name, 'database/')) {
                $codeHashes[$name] = $hash;
            }
        }
        if ($includeCode) {
            $releaseBytes = json_encode(['schema' => 1, 'component' => 'backend', 'version' => $options['to-version']], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            $codeHashes['backend-release.json'] = hash('sha256', $releaseBytes);
        }
        ksort($codeHashes, SORT_STRING);
        ksort($sqlHashes, SORT_STRING);
        $manifest = [
            'schema' => 1,
            'component' => 'backend',
            'from_version' => $options['from-version'],
            'to_version' => $options['to-version'],
            'commit' => $build->commit,
            'code' => (object) $codeHashes,
            'sql' => (object) $sqlHashes,
        ];

        if (is_link($outputPath) || file_exists($outputPath)) {
            throw new RuntimeException('Output path is invalid.');
        }
        $temporaryPath = $outputDirectory . '/' . basename($outputPath) . '.tmp.' . bin2hex(random_bytes(12));

        $destination = new \ZipArchive();
        if ($destination->open($temporaryPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create the update package.');
        }
        LocalRelease::addZipFile($destination, 'UPDATE.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        foreach (['code' => $codeHashes, 'sql' => $sqlHashes] as $section => $hashes) {
            foreach ($hashes as $relative => $_) {
                $target = $section === 'code' ? $relative : 'database/' . $relative;
                if ($section === 'code' && $relative === 'backend-release.json') {
                    if (!is_string($releaseBytes)) {
                        throw new RuntimeException('Backend release marker was not generated.');
                    }
                    $bytes = $releaseBytes;
                } else {
                    $sourceName = $section === 'code' ? $relative : 'database/' . $relative;
                    $bytes = updateReadEntry($source, $sourceName, $members[$sourceName]['size']);
                }
                LocalRelease::addZipFile($destination, $section . '/' . $relative, $bytes);
            }
        }
        if (!$destination->close()) {
            throw new RuntimeException('Unable to finish the update package.');
        }
        $destination = null;
        $validated = BackendUpdatePackage::inspect($temporaryPath);
        if (!rename($temporaryPath, $outputPath)) {
            throw new RuntimeException('Unable to install the completed package file.');
        }
        echo json_encode([
            'archive' => $outputPath,
            'from_version' => $validated->manifest['from_version'],
            'to_version' => $validated->manifest['to_version'],
            'commit' => $validated->manifest['commit'],
            'code_files' => count($validated->manifest['code']),
            'sql_files' => count($validated->manifest['sql']),
            'sha256' => hash_file('sha256', $outputPath),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    } finally {
        if ($destination instanceof \ZipArchive) {
            $destination->close();
        }
        $source->close();
        if (is_string($temporaryPath) && is_file($temporaryPath)) {
            unlink($temporaryPath);
        }
    }
}

try {
    $rawArguments = $GLOBALS['argv'] ?? null;
    if (!is_array($rawArguments) || !array_is_list($rawArguments)) {
        throw new RuntimeException('Command-line arguments are unavailable.');
    }
    $arguments = [];
    foreach ($rawArguments as $argument) {
        if (!is_string($argument)) {
            throw new RuntimeException('Command-line arguments are invalid.');
        }
        $arguments[] = $argument;
    }
    $options = updateBuildOptions(array_slice($arguments, 1));
    if (isset($options['help'])) {
        echo "Usage: php tools/build/build-backend-update.php --input ../../releases/backend/v0.1.16/backend-v0.2.1.zip --output update.zip --from-version 0.2.0 --to-version 0.2.1 --contents code|sql|both\n";
        exit(0);
    }
    buildBackendUpdate($options);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
