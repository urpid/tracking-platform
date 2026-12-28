<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Devices;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use TrackingPlatform\Devices\DeviceController;

final class DeviceStatusTest extends TestCase
{
    private ReflectionMethod $status;
    private object $controller;

    protected function setUp(): void
    {
        $reflection = new ReflectionClass(DeviceController::class);
        $this->controller = $reflection->newInstanceWithoutConstructor();
        $this->status = $reflection->getMethod('status');
    }

    public function testNoContactIsOfflineAndContactBoundariesAreFiveMinutesAndOneHour(): void
    {
        self::assertSame('offline', $this->status->invoke($this->controller, null));
        self::assertSame('online', $this->status->invoke($this->controller, new DateTimeImmutable('now - 299 seconds', new DateTimeZone('UTC'))));
        self::assertSame('inaktiv', $this->status->invoke($this->controller, new DateTimeImmutable('now - 301 seconds', new DateTimeZone('UTC'))));
        self::assertSame('offline', $this->status->invoke($this->controller, new DateTimeImmutable('now - 3601 seconds', new DateTimeZone('UTC'))));
    }
}
