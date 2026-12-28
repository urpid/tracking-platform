<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Standalone fixture programs historically connected to the host's forwarded DB port.
function trackingTestDatabaseHost(): string
{
    $host = getenv('TRACKING_TEST_DB_HOST');
    if ($host === false) {
        return '127.0.0.1';
    }
    if ($host === '' || preg_match('/[;=\x00-\x20\x7f]/', $host)) {
        throw new RuntimeException('Invalid TRACKING_TEST_DB_HOST');
    }
    return $host;
}

/** Device tests may also use an explicitly selected prefix in a disposable test database. */
function trackingDeviceTestDatabaseMatches(string $database, string $prefix): bool
{
    $expected = getenv('TRACKING_DEVICE_TEST_DATABASE');
    if ($expected === false) {
        return $database === 'tracking_platform_manuell';
    }
    return preg_match('/\A[a-z][a-z0-9_]*_test\z/D', $expected) === 1
        && $database === $expected && $prefix !== '' && $prefix === getenv('TRACKING_DEVICE_TEST_PREFIX');
}
