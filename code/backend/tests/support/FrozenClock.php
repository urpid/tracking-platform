<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Support;

use TrackingPlatform\Shared\Time\Clock;

final class FrozenClock implements Clock
{
    public function __construct(private \DateTimeImmutable $time) {}

    public function now(): \DateTimeImmutable
    {
        return $this->time->setTimezone(new \DateTimeZone('UTC'));
    }

    public function advance(string $interval): void
    {
        $this->time = $this->time->add(new \DateInterval($interval));
    }
}
