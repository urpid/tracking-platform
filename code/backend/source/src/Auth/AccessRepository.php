<?php

declare(strict_types=1);

namespace TrackingPlatform\Auth;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

interface AccessRepository
{
    public function isActiveUser(int $userId): bool;

    public function isActiveOperator(int $userId): bool;

    /** @return list<string> Values are `read` and/or `manage`. */
    public function effectiveDevicePermissions(int $granteeUserId, int $ownerUserId, int $deviceId): array;

    public function canManageAccount(int $granteeUserId, int $ownerUserId): bool;

    public function countActiveOperators(): int;
}
