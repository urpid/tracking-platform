<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Time;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final class SystemClock implements Clock
{
    public function now(): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');
        $now = new \DateTimeImmutable('now', $utc);

        return new \DateTimeImmutable($now->format('Y-m-d H:i:s.v'), $utc);
    }
}
