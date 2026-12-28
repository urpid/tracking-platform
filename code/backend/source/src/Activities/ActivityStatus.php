<?php

declare(strict_types=1);

namespace TrackingPlatform\Activities;

use TrackingPlatform\Shared\I18n\Translator;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final class ActivityStatus
{
    public const ACTIVE = 'active';
    public const PAUSED = 'paused';
    public const COMPLETED = 'completed';
    public const CANCELLED = 'cancelled';

    public static function assert(string $status): void
    {
        if (!in_array($status, [self::ACTIVE, self::PAUSED, self::COMPLETED, self::CANCELLED], true)) {
            throw new ActivityException('activity_status');
        }
    }

    public static function label(string $status, string $locale): string
    {
        self::assert($status);

        return match ($status) {
            self::ACTIVE => Translator::translate('activities.status.active', $locale),
            self::PAUSED => Translator::translate('activities.status.paused', $locale),
            self::COMPLETED => Translator::translate('activities.status.completed', $locale),
            self::CANCELLED => Translator::translate('devices.cancelled', $locale),
            default => throw new ActivityException('activity_status'),
        };
    }
}
