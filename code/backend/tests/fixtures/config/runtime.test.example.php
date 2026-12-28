<?php

declare(strict_types=1);

return [
    'app' => [
        'environment' => 'test',
        'debug' => true,
        'base_url' => 'http://127.0.0.1/test/',
        'timezone' => 'UTC',
        'locale_default' => 'de',
        'locales_supported' => ['de', 'en'],
    ],
    'database' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'tracking_platform_test',
        'user' => 'tracking_platform_test',
        'password' => 'REPLACE_WITH_TEST_DATABASE_PASSWORD',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'table_prefix' => 'qa_',
    ],
    'session' => [
        'cookie_name' => 'tracking_platform_test_session',
        'cookie_secure' => false,
        'cookie_http_only' => true,
        'cookie_same_site' => 'Lax',
        'idle_timeout_seconds' => 600,
        'absolute_timeout_seconds' => 3600,
    ],
    'security' => [
        'bcrypt_pepper' => 'REPLACE_WITH_64_LOWERCASE_HEX_TEST_BCRYPT_PEPPER',
    ],
    'mail' => [
        'transport' => 'mail',
        'from_address' => 'test@example.invalid',
        'from_name' => 'Tracking Platform Tests',
    ],
    'legal' => [
        'terms_version' => 'test-v1',
        'privacy_version' => 'test-v1',
    ],
    'paths' => [
        'storage' => '/tmp/tracking-platform-test/storage',
        'logs' => '/tmp/tracking-platform-test/logs',
        'firmware' => '/tmp/tracking-platform-test/firmware',
    ],
    'logging' => [
        'minimum_level' => 'debug',
    ],
    'limits' => [
        'devices_per_private_account' => 10,
        'positions_batch_max_items' => 100,
    ],
];
