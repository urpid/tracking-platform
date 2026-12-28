<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Telemetry;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Telemetry\TelemetryModuleRegistry;

final class TelemetryLifecycleTest extends TestCase
{
    public function testMissingValuesDoNotCreateWarningsAndValidValuesRemainNormal(): void
    {
        $values = [
            'tracker_voltage' => 3.42,
            'signal_dbm' => -83,
            'gnss_fix' => true,
        ];
        foreach ((new TelemetryModuleRegistry())->all() as $key => $module) {
            $missing = $module->parse(null);
            self::assertSame('null', $missing->status, $key);
            self::assertNull($module->evaluateWarning($missing, $module->defaultWarningSettings()), $key);

            $normal = $module->parse($values[$key]);
            self::assertSame('valid', $normal->status, $key);
            self::assertNull($module->evaluateWarning($normal, $module->defaultWarningSettings()), $key);
        }
    }
}
