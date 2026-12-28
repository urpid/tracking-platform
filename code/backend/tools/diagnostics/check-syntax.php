<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
$failed = false;
$checked = 0;
foreach (['source', 'tests', 'tools'] as $directory) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php' || str_contains($file->getPathname(), '/vendor/') || str_contains($file->getPathname(), '/_artifacts/')) {
            continue;
        }
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file->getPathname()) . ' 2>&1', $output, $exitCode);
        ++$checked;
        if ($exitCode !== 0) {
            $failed = true;
            fwrite(STDERR, implode("\n", $output) . "\n");
        }
    }
}
printf("PHP syntax checked: %d files\n", $checked);
exit($failed ? 1 : 0);
