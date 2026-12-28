<?php

declare(strict_types=1);

return [
    'app' => [
        'environment' => 'development',
        'debug' => true,
        'base_url' => 'http://127.0.0.1/TrackingPlatform/code/backend/source/',
        'timezone' => 'UTC',
        'locale_default' => 'en',
        'locales_supported' => ['de', 'en'],
    ],
    'database' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'tracking_platform',
        'user' => 'tracking_platform',
        'password' => 'REPLACE_WITH_DATABASE_PASSWORD',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'table_prefix' => 'tp_',
    ],
    'session' => [
        'cookie_name' => 'tracking_platform_session',
        'cookie_secure' => false,
        'cookie_http_only' => true,
        'cookie_same_site' => 'Lax',
        'idle_timeout_seconds' => 604800,
        'absolute_timeout_seconds' => 2592000,
    ],
    'security' => [
        'bcrypt_pepper' => 'REPLACE_WITH_64_LOWERCASE_HEX_BCRYPT_PEPPER',
    ],
    'mail' => [
        'transport' => 'mail',
        'from_address' => 'noreply@example.invalid',
        'from_name' => 'Tracking Platform',
    ],
    'legal' => [
        'terms_version' => 'v1',
        'privacy_version' => 'v1',
    ],
    'paths' => [
        'storage' => '/path/to/application/storage',
        'logs' => '/path/to/application/logs',
        'firmware' => '/path/to/application/firmware',
    ],
    'logging' => [
        'minimum_level' => 'debug',
    ],
    'limits' => [
        'devices_per_private_account' => 10,
        'positions_batch_max_items' => 100,
        'suspended_account_retry_seconds' => 900,
        'positions_request_max_bytes' => 1000000,
        'map_max_source_points' => 100000,
        'cleanup_retention_days' => 90,
        'command_timeout_seconds' => ['set_time' => 300, 'report_hardware' => 900, 'firmware_update' => 86400, 'set_operation_mode' => 300],
    ],
];
