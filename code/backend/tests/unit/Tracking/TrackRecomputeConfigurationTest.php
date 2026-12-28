<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Tracking;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Tracking\TrackException;
use TrackingPlatform\Tracking\TrackRecomputeConfiguration;

final class TrackRecomputeConfigurationTest extends TestCase
{
    public function testSyntheticConfigurationHasExplicitBoundedDefaults(): void
    {
        $configuration = new TrackRecomputeConfiguration();

        self::assertSame(3600, $configuration->maximumGapSeconds);
        self::assertSame('synthetic-v1', $configuration->algorithmVersion);
    }

    public function testInvalidConfigurationIsRejected(): void
    {
        $this->expectException(TrackException::class);
        new TrackRecomputeConfiguration(0);
    }

    public function testNonFiniteDistanceThresholdsAreRejected(): void
    {
        foreach ([INF, NAN] as $value) {
            foreach (['minimumMovementMeters', 'stillnessRadiusMeters'] as $field) {
                try {
                    new TrackRecomputeConfiguration(...[$field => $value]);
                    self::fail('A non-finite distance threshold was accepted.');
                } catch (TrackException $exception) {
                    self::assertSame('recompute_configuration', $exception->reason);
                }
            }
        }
    }

    public function testAlgorithmVersionFitsTheUnicodeDatabaseField(): void
    {
        $maximum = str_repeat('🛰', 64);
        self::assertSame($maximum, (new TrackRecomputeConfiguration(algorithmVersion: $maximum))->algorithmVersion);
        foreach ([str_repeat('a', 65), $maximum . '🛰', "invalid\xFF"] as $version) {
            try {
                new TrackRecomputeConfiguration(algorithmVersion: $version);
                self::fail('An algorithm version outside the database contract was accepted.');
            } catch (TrackException $error) {
                self::assertSame('recompute_configuration', $error->reason);
            }
        }
    }

    public function testMovementRequiresAtLeastTwoConfirmationPoints(): void
    {
        self::assertSame(2, (new TrackRecomputeConfiguration(confirmationPoints: 2))->confirmationPoints);
        try {
            new TrackRecomputeConfiguration(confirmationPoints: 1);
            self::fail('One confirmation point must be rejected.');
        } catch (TrackException $error) {
            self::assertSame('recompute_confirmation_points', $error->reason);
        }
    }
}
