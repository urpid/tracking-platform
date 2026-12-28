<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Development tool: create a self-contained Composer autoloader for the upload directory.
$root = dirname(__DIR__, 2);
$manifest = json_decode(file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
foreach (array_keys($manifest['require']) as $dependency) {
    if (!in_array($dependency, ['php', 'php-64bit'], true) && !str_starts_with($dependency, 'ext-')) {
        throw new RuntimeException('Runtime packages must be included from the locked dependency set before adding this dependency.');
    }
}
$temporary = $root . '/.runtime-build-' . bin2hex(random_bytes(12));
if (!mkdir($temporary, 0700)) {
    throw new RuntimeException('Unable to create the runtime build directory.');
}

function removeBuildDirectory(string $directory): void
{
    if (!is_dir($directory) || is_link($directory)) {
        throw new RuntimeException('Unexpected build directory.');
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir() && !$file->isLink()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($directory);
}

$retainRecoveryDirectory = false;
try {
    mkdir($temporary . '/src');
    file_put_contents($temporary . '/composer.json', json_encode([
        'name' => 'tracking-platform/server-runtime',
        'version' => '0.0.0',
        'type' => 'project',
        'license' => 'proprietary',
        'require' => $manifest['require'],
        'autoload' => ['psr-4' => ['TrackingPlatform\\' => 'src/']],
        'repositories' => ['packagist.org' => false],
        'config' => ['allow-plugins' => false, 'autoloader-suffix' => 'TrackingPlatformRuntime', 'platform-check' => true],
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $process = proc_open([
        $root . '/tools/setup/composer-dev', '--working-dir=' . $temporary,
        'install', '--no-dev', '--no-scripts', '--no-interaction', '--no-progress',
    ], [STDIN, STDOUT, STDERR], $pipes, $root);
    if ($process === false || proc_close($process) !== 0) {
        throw new RuntimeException('Runtime autoloader generation failed.');
    }
    $destination = $root . '/source/vendor';
    $previous = $temporary . '/previous-vendor';
    if (is_dir($destination)) {
        if (is_link($destination) || !rename($destination, $previous)) {
            throw new RuntimeException('Unable to preserve the previous runtime autoloader.');
        }
    }
    if (!rename($temporary . '/vendor', $destination)) {
        if (is_dir($previous) && !rename($previous, $destination)) {
            $retainRecoveryDirectory = true;
            throw new RuntimeException('Restore the previous runtime from: ' . $previous);
        }
        throw new RuntimeException('Unable to install the generated runtime autoloader.');
    }
    echo "Standalone runtime autoloader installed in source/vendor/.\n";
} finally {
    if (!$retainRecoveryDirectory) {
        removeBuildDirectory($temporary);
    }
}
