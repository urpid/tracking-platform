<?php

declare(strict_types=1);

namespace TrackingPlatform\System;

use TrackingPlatform\Shared\Database\MigrationFile;
use TrackingPlatform\Shared\Json\CanonicalJson;
use TrackingPlatform\Shared\Json\CanonicalJsonException;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final class BackendUpdatePackage
{
    public const MAX_ARCHIVE_BYTES = 32 * 1024 * 1024;
    public const MAX_EXPANDED_BYTES = 64 * 1024 * 1024;
    public const MAX_FILE_BYTES = 16 * 1024 * 1024;
    public const MAX_FILES = 4096;
    private const MAX_MANIFEST_BYTES = 1024 * 1024;
    private const PROTECTED_MIGRATION_PREFIX = "<?php\nhttp_response_code(404);\nexit;\n__halt_compiler();\n";
    private const REQUIRED_CODE_FILES = [
        'index.php', 'cron.php', 'update-bootstrap.php', 'vendor/autoload.php',
        'vendor/composer/autoload_real.php', 'vendor/composer/ClassLoader.php',
        'vendor/composer/platform_check.php', 'vendor/composer/autoload_static.php',
        'config/runtime.example.php', 'config/disposable-domains.example.php',
        'LICENSE-NOTICE.md', 'THIRD-PARTY-NOTICES.md', 'backend-release.json',
        'src/Application.php', 'src/Shared/I18n/Translator.php',
        'src/System/BackendUpdateService.php', 'src/System/BackendUpdatePackage.php', 'src/System/BackendUpdateHistory.php',
        'src/System/UpdateController.php', 'templates/system/migrations.php', 'templates/system/update-history.php',
        'templates/layout.php', 'languages/de.php', 'languages/en.php',
        'assets/backend-update.js', 'assets/vendor/jquery/jquery.min.js',
    ];

    /**
     * @param array{schema: int, component: string, from_version: string, to_version: string, commit: string, code: array<string, string>, sql: array<string, string>} $manifest
     * @param array<string, array{entry: string, sha256: string, size: int, section: 'code'|'sql'}> $files
     */
    private function __construct(
        public readonly string $path,
        public readonly array $manifest,
        public readonly array $files,
    ) {}

    public static function inspect(string $path): self
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new UpdateException('update_zip_unavailable');
        }
        if (!str_starts_with($path, '/') || is_link($path) || !is_file($path) || !is_readable($path)) {
            throw new UpdateException('update_package_invalid');
        }
        $realPath = realpath($path);
        $archiveBytes = filesize($path);
        if ($realPath === false || $archiveBytes === false) {
            throw new UpdateException('update_package_invalid');
        }
        if ($archiveBytes < 1 || $archiveBytes > self::MAX_ARCHIVE_BYTES) {
            throw new UpdateException('update_package_limit');
        }

        $zip = new \ZipArchive();
        if ($zip->open($realPath, \ZipArchive::RDONLY) !== true) {
            throw new UpdateException('update_package_invalid');
        }

        try {
            if ($zip->numFiles < 2 || $zip->numFiles > self::MAX_FILES + 1) {
                throw new UpdateException($zip->numFiles < 2 ? 'update_package_invalid' : 'update_package_limit');
            }
            $entries = [];
            $caseFolded = [];
            $expandedBytes = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index, \ZipArchive::FL_UNCHANGED);
                if (!is_array($stat) || !is_string($stat['name'] ?? null) || !is_int($stat['size'] ?? null)) {
                    throw new UpdateException('update_package_invalid');
                }
                $entry = $stat['name'];
                self::validatePath($entry);
                if ($entry !== 'UPDATE.json' && !str_starts_with($entry, 'code/') && !str_starts_with($entry, 'sql/')) {
                    throw new UpdateException('update_package_invalid');
                }
                self::assertRegularFile($zip, $index, $entry);
                $folded = strtolower($entry);
                if (isset($caseFolded[$folded])) {
                    throw new UpdateException('update_package_invalid');
                }
                $caseFolded[$folded] = true;
                $size = $stat['size'];
                if ($size < 0 || $size > self::MAX_FILE_BYTES) {
                    throw new UpdateException('update_package_limit');
                }
                if ($entry === 'UPDATE.json' && $size > self::MAX_MANIFEST_BYTES) {
                    throw new UpdateException('update_package_limit');
                }
                $expandedBytes += $size;
                if ($expandedBytes > self::MAX_EXPANDED_BYTES) {
                    throw new UpdateException('update_package_limit');
                }
                $entries[$entry] = ['index' => $index, 'size' => $size];
            }

            $manifestBytes = self::readEntry($zip, 'UPDATE.json', self::MAX_MANIFEST_BYTES);
            try {
                $manifestObject = (new CanonicalJson(true))->decode($manifestBytes);
            } catch (CanonicalJsonException) {
                throw new UpdateException('update_package_invalid');
            }
            if (!$manifestObject instanceof \stdClass) {
                throw new UpdateException('update_package_invalid');
            }
            $manifestFields = get_object_vars($manifestObject);
            $requiredFields = ['schema', 'component', 'from_version', 'to_version', 'commit', 'code', 'sql'];
            $fieldNames = array_keys($manifestFields);
            sort($fieldNames, SORT_STRING);
            sort($requiredFields, SORT_STRING);
            if ($fieldNames !== $requiredFields
                || $manifestObject->schema !== 1
                || $manifestObject->component !== 'backend'
                || !is_string($manifestObject->from_version)
                || !self::validVersion($manifestObject->from_version)
                || !is_string($manifestObject->to_version)
                || !self::validVersion($manifestObject->to_version)
                || MigrationFile::compareVersions($manifestObject->to_version, $manifestObject->from_version) <= 0
                || !is_string($manifestObject->commit)
                || preg_match('/\A[a-f0-9]{40}\z/D', $manifestObject->commit) !== 1
                || !$manifestObject->code instanceof \stdClass
                || !$manifestObject->sql instanceof \stdClass) {
                throw new UpdateException('update_package_invalid');
            }

            $codeHashes = self::hashMap($manifestObject->code, 'code');
            $sqlHashes = self::hashMap($manifestObject->sql, 'sql');
            if ($codeHashes === [] && $sqlHashes === []) {
                throw new UpdateException('update_package_invalid');
            }
            $files = [];
            $declaredEntries = ['UPDATE.json' => true];
            $targets = [];
            foreach (['code' => $codeHashes, 'sql' => $sqlHashes] as $section => $hashes) {
                foreach ($hashes as $relativePath => $sha256) {
                    $target = $section === 'code' ? $relativePath : 'database/' . $relativePath;
                    if ($section === 'code' && !self::allowedCodePath($relativePath)) {
                        throw new UpdateException('update_package_invalid');
                    }
                    if ($section === 'sql' && !self::allowedSqlPath($relativePath)) {
                        throw new UpdateException('update_package_invalid');
                    }
                    $targetFolded = strtolower($target);
                    if (isset($targets[$targetFolded])) {
                        throw new UpdateException('update_package_invalid');
                    }
                    $targets[$targetFolded] = true;
                    $entry = $section . '/' . $relativePath;
                    if (!isset($entries[$entry])) {
                        throw new UpdateException('update_package_invalid');
                    }
                    $declaredEntries[$entry] = true;
                    $files[$target] = [
                        'entry' => $entry,
                        'sha256' => $sha256,
                        'size' => $entries[$entry]['size'],
                        'section' => $section,
                    ];
                }
            }
            if (count($declaredEntries) !== count($entries)) {
                throw new UpdateException('update_package_invalid');
            }

            if ($codeHashes !== []) {
                self::assertCompleteCode($codeHashes, $manifestObject->to_version, $zip);
            }
            if ($sqlHashes !== []) {
                self::assertCompleteSql($sqlHashes, $manifestObject->to_version, $zip);
            }

            foreach ($files as $file) {
                $actualHash = self::hashEntry($zip, $file['entry'], $file['size']);
                if (!hash_equals($file['sha256'], $actualHash)) {
                    throw new UpdateException('update_package_hash');
                }
            }

            $manifest = [
                'schema' => 1,
                'component' => 'backend',
                'from_version' => $manifestObject->from_version,
                'to_version' => $manifestObject->to_version,
                'commit' => $manifestObject->commit,
                'code' => $codeHashes,
                'sql' => $sqlHashes,
            ];
            return new self($realPath, $manifest, $files);
        } finally {
            $zip->close();
        }
    }

    public function read(string $relative): string
    {
        $file = $this->files[$relative] ?? null;
        if (!is_array($file) || is_link($this->path) || !is_file($this->path)) {
            throw new UpdateException('update_package_invalid');
        }
        $zip = new \ZipArchive();
        if ($zip->open($this->path, \ZipArchive::RDONLY) !== true) {
            throw new UpdateException('update_package_invalid');
        }
        try {
            $bytes = self::readEntry($zip, $file['entry'], $file['size']);
            if (strlen($bytes) !== $file['size'] || !hash_equals($file['sha256'], hash('sha256', $bytes))) {
                throw new UpdateException('update_package_hash');
            }
            return $bytes;
        } finally {
            $zip->close();
        }
    }

    /** @return array<string, string> */
    private static function hashMap(\stdClass $source, string $section): array
    {
        $hashes = [];
        $caseFolded = [];
        foreach (get_object_vars($source) as $relative => $sha256) {
            if (!is_string($relative) || !is_string($sha256)) {
                throw new UpdateException('update_package_invalid');
            }
            self::validatePath($relative);
            if (str_contains($relative, '/') && str_starts_with($relative, $section . '/')) {
                throw new UpdateException('update_package_invalid');
            }
            $folded = strtolower($relative);
            if (isset($caseFolded[$folded]) || preg_match('/\A[a-f0-9]{64}\z/D', $sha256) !== 1) {
                throw new UpdateException('update_package_invalid');
            }
            $caseFolded[$folded] = true;
            $hashes[$relative] = $sha256;
        }
        ksort($hashes, SORT_STRING);
        return $hashes;
    }

    private static function validatePath(string $path): void
    {
        if ($path === '' || str_starts_with($path, '/') || str_ends_with($path, '/')
            || str_contains($path, '\\') || str_contains($path, ':')
            || preg_match('/[\x00-\x20\x7f]/', $path) === 1) {
            throw new UpdateException('update_package_invalid');
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..'
                || str_ends_with($segment, '.')
                || preg_match('/\A[A-Za-z0-9._+-]+\z/D', $segment) !== 1) {
                throw new UpdateException('update_package_invalid');
            }
        }
    }

    private static function assertRegularFile(\ZipArchive $zip, int $index, string $name): void
    {
        if (str_ends_with($name, '/')) {
            throw new UpdateException('update_package_invalid');
        }
        $operatingSystem = 0;
        $attributes = 0;
        if (!$zip->getExternalAttributesIndex($index, $operatingSystem, $attributes)) {
            return;
        }
        if (!is_int($operatingSystem) || !is_int($attributes)) {
            throw new UpdateException('update_package_invalid');
        }
        if ($operatingSystem !== \ZipArchive::OPSYS_UNIX) {
            return;
        }
        $type = ($attributes >> 16) & 0170000;
        if ($type !== 0 && $type !== 0100000) {
            throw new UpdateException('update_package_invalid');
        }
    }

    private static function readEntry(\ZipArchive $zip, string $name, int $maximumBytes): string
    {
        $stream = $zip->getStream($name);
        if ($stream === false) {
            throw new UpdateException('update_package_invalid');
        }
        $bytes = '';
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    throw new UpdateException('update_package_invalid');
                }
                $bytes .= $chunk;
                if (strlen($bytes) > $maximumBytes) {
                    throw new UpdateException('update_package_limit');
                }
            }
        } finally {
            fclose($stream);
        }
        return $bytes;
    }

    private static function hashEntry(\ZipArchive $zip, string $name, int $expectedSize): string
    {
        $stream = $zip->getStream($name);
        if ($stream === false) {
            throw new UpdateException('update_package_invalid');
        }
        $context = hash_init('sha256');
        $bytes = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    throw new UpdateException('update_package_invalid');
                }
                $bytes += strlen($chunk);
                if ($bytes > $expectedSize || $bytes > self::MAX_FILE_BYTES) {
                    throw new UpdateException('update_package_limit');
                }
                hash_update($context, $chunk);
            }
        } finally {
            fclose($stream);
        }
        if ($bytes !== $expectedSize) {
            throw new UpdateException('update_package_invalid');
        }
        return hash_final($context);
    }

    /** @param array<string, string> $hashes */
    private static function assertCompleteCode(array $hashes, string $version, \ZipArchive $zip): void
    {
        foreach (self::REQUIRED_CODE_FILES as $required) {
            if (!isset($hashes[$required])) {
                throw new UpdateException('update_package_invalid');
            }
        }
        foreach (['src/', 'templates/', 'assets/', 'languages/', 'vendor/'] as $prefix) {
            $found = false;
            foreach (array_keys($hashes) as $path) {
                if (str_starts_with($path, $prefix)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                throw new UpdateException('update_package_invalid');
            }
        }
        try {
            $releaseBytes = $zip->getFromName('code/backend-release.json');
            if (!is_string($releaseBytes)) {
                throw new UpdateException('update_package_invalid');
            }
            $release = (new CanonicalJson(true))->decode($releaseBytes);
        } catch (CanonicalJsonException) {
            throw new UpdateException('update_package_invalid');
        }
        if (!$release instanceof \stdClass) {
            throw new UpdateException('update_package_invalid');
        }
        $releaseFields = array_keys(get_object_vars($release));
        sort($releaseFields, SORT_STRING);
        if ($releaseFields !== ['component', 'schema', 'version']
            || $release->schema !== 1
            || $release->component !== 'backend'
            || $release->version !== $version) {
            throw new UpdateException('update_package_invalid');
        }
    }

    /** @param array<string, string> $hashes */
    private static function assertCompleteSql(array $hashes, string $targetVersion, \ZipArchive $zip): void
    {
        if ($hashes === [] || !isset($hashes['known-schema.php'], $hashes['known-schema-steps.php'])) {
            throw new UpdateException('update_package_invalid');
        }
        $migrations = [];
        foreach ($hashes as $relative => $_) {
            if ($relative === 'known-schema.php' || $relative === 'known-schema-steps.php') {
                continue;
            }
            $version = substr(basename($relative), 0, -strlen('.sql.php'));
            if (MigrationFile::compareVersions($version, $targetVersion) > 0) {
                throw new UpdateException('update_package_invalid');
            }
            $migrations[] = $relative;
        }
        if ($migrations === []) {
            throw new UpdateException('update_package_invalid');
        }
        foreach ($migrations as $relative) {
            $entry = 'sql/' . $relative;
            $stream = $zip->getStream($entry);
            if ($stream === false) {
                throw new UpdateException('update_package_invalid');
            }
            try {
                $prefix = fread($stream, strlen(self::PROTECTED_MIGRATION_PREFIX));
            } finally {
                fclose($stream);
            }
            if ($prefix !== self::PROTECTED_MIGRATION_PREFIX) {
                throw new UpdateException('update_package_invalid');
            }
        }
    }

    private static function allowedCodePath(string $path): bool
    {
        if (in_array($path, ['.htaccess', 'index.php', 'cron.php', 'update-bootstrap.php', 'vendor/autoload.php', 'config/runtime.example.php', 'config/disposable-domains.example.php', 'LICENSE-NOTICE.md', 'THIRD-PARTY-NOTICES.md', 'backend-release.json'], true)) {
            return true;
        }
        foreach (['src/', 'templates/', 'assets/', 'languages/', 'vendor/'] as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private static function allowedSqlPath(string $path): bool
    {
        return in_array($path, ['known-schema.php', 'known-schema-steps.php'], true)
            || preg_match('~\Amigrations/' . MigrationFile::BUILD_VERSION . '\.sql\.php\z~D', $path) === 1;
    }

    public static function validVersion(string $version): bool
    {
        return preg_match('/\A' . MigrationFile::BUILD_VERSION . '\z/D', $version) === 1;
    }
}
