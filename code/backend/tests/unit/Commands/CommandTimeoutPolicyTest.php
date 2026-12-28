<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Commands;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Commands\CommandTimeoutPolicy;

final class CommandTimeoutPolicyTest extends TestCase
{
    public function testDefaultTimeoutsMatchTheCommandContract(): void
    {
        $policy = new CommandTimeoutPolicy();

        self::assertSame(300, $policy->secondsFor('set_time'));
        self::assertSame(900, $policy->secondsFor('report_hardware'));
        self::assertSame(86400, $policy->secondsFor('firmware_update'));
        self::assertSame(300, $policy->secondsFor('set_operation_mode'));
        self::assertSame(300, $policy->secondsFor('set_debug'));
        self::assertNull($policy->secondsFor('unknown'));
    }

    public function testConfiguredTimeoutsOverrideDefaultsAndInvalidValuesAreRejected(): void
    {
        $policy = new CommandTimeoutPolicy(['set_time' => 7, 'report_hardware' => 8, 'firmware_update' => 9]);

        self::assertSame(7, $policy->secondsFor('set_time'));
        self::assertSame(8, $policy->secondsFor('report_hardware'));
        self::assertSame(9, $policy->secondsFor('firmware_update'));
        self::assertSame(300, $policy->secondsFor('set_operation_mode'));
        self::assertSame(12, (new CommandTimeoutPolicy(['set_operation_mode' => 12]))->secondsFor('set_operation_mode'));
        self::assertSame(12, (new CommandTimeoutPolicy(['set_operation_mode' => 12]))->secondsFor('set_debug'));

        $this->expectException(InvalidArgumentException::class);
        new CommandTimeoutPolicy(['set_time' => 0]);
    }
}
