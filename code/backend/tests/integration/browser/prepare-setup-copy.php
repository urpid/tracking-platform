<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if ($argc !== 2 || !is_string($argv[1])) {
    exit(2);
}

$root = dirname(__DIR__, 3);
$target = rtrim($argv[1], '/');
$configuredRoot = getenv('TRACKING_SETUP_ARTIFACT_ROOT');
$artifactRoot = realpath(is_string($configuredRoot) && $configuredRoot !== '' ? $configuredRoot : $root . '/tests/_artifacts/http');
if ($artifactRoot === false || dirname($target) !== $artifactRoot || preg_match('/\A[A-Za-z0-9_-]+\z/D', basename($target)) !== 1) {
    exit(3);
}
$source = $root . '/source';
if (is_link($target) || file_exists($target)) {
    exit(4);
}

$copy = static function (string $sourcePath, string $targetPath) use (&$copy, $source): void {
    if (is_link($sourcePath)) {
        throw new RuntimeException('Source links are not allowed.');
    }
    if (is_dir($sourcePath)) {
        if (!mkdir($targetPath, 0755, true) && !is_dir($targetPath)) {
            throw new RuntimeException('Setup test copy could not create a directory.');
        }
        foreach (scandir($sourcePath) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (($sourcePath === $source && in_array($entry, ['storage', 'logs', 'firmware', 'uploads', 'runtime'], true))
                || ($sourcePath === $source . '/config' && !in_array($entry, ['runtime.example.php', 'disposable-domains.example.php'], true))) {
                continue;
            }
            $copy($sourcePath . '/' . $entry, $targetPath . '/' . $entry);
        }
        return;
    }
    if (!copy($sourcePath, $targetPath)) {
        throw new RuntimeException('Setup test copy could not copy a file.');
    }
};

$copy($source, $target);
if (!chgrp($target . '/config', 'http') || !chmod($target . '/config', 0770)) {
    throw new RuntimeException('Setup test config permissions could not be prepared.');
}
foreach (['storage', 'logs', 'firmware'] as $directory) {
    $path = $target . '/' . $directory;
    if (!mkdir($path, 0770, true) && !is_dir($path)) {
        throw new RuntimeException('Setup test storage could not be created.');
    }
    if (!chgrp($path, 'http') || !chmod($path, 0770)) {
        throw new RuntimeException('Setup test storage permissions could not be prepared.');
    }
}
