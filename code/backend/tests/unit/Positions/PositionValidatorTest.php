<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Positions;

use PHPUnit\Framework\TestCase;
use stdClass;
use TrackingPlatform\Positions\PositionValidator;
use TrackingPlatform\Shared\Json\CanonicalJson;

final class PositionValidatorTest extends TestCase
{
    private PositionValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new PositionValidator();
    }

    public function testValidPositionProducesCanonicalPayloadAndVersionedTimeIdentity(): void
    {
        $item = $this->object([
            'longitude' => 12.3468,
            'timestamp' => '2026-10-13T12:34:56.789Z',
            'latitude' => 47.8561,
        ]);
        $result = $this->validator->validate($item, 4);

        self::assertSame('valid_position', $result->validationStatus);
        self::assertTrue($result->usablePosition);
        self::assertSame('{"latitude":47.8561,"longitude":12.3468,"timestamp":"2026-10-13T12:34:56.789Z"}', $result->canonicalPayload);
        self::assertSame(hash('sha256', "tracking-position:v1\0time\0" . '2026-10-13T12:34:56.789Z', true), $result->identityHash);
        self::assertSame(4, $result->batchIndex);
    }

    public function testGnssQualityIsOptionalNullableAndIndependentOfTelemetry(): void
    {
        $base = ['timestamp' => '2026-10-13T12:34:56.789Z', 'latitude' => 47.8561, 'longitude' => 12.3468];
        foreach ([[], ['satellites' => null, 'hdop' => null], ['satellites' => 0, 'hdop' => 0], ['satellites' => 14, 'hdop' => 0.8], ['satellites' => 9007199254740991, 'hdop' => 12.3456789]] as $quality) {
            $result = $this->validator->validate($this->object($base + $quality));
            self::assertSame('valid_position', $result->validationStatus);
            self::assertSame($quality['satellites'] ?? null, $result->satellites);
            self::assertSame(isset($quality['hdop']) ? (float) $quality['hdop'] : null, $result->hdop);
            self::assertNull($result->telemetry);
        }
        $nested = $this->object($base);
        $nested->telemetry = (object) ['satellites' => 14, 'hdop' => 0.8];
        $result = $this->validator->validate($nested);
        self::assertNull($result->satellites);
        self::assertNull($result->hdop);
    }

    public function testCaptureRecordUsesTimestampAndUptimeIdentity(): void
    {
        $base = ['capture_profile' => 'gnss-raw-v1', 'capture_uptime_ms' => '7000',
            'timestamp' => '2026-10-27T12:00:00.000Z', 'latitude' => 47, 'longitude' => 12];
        $first = $this->validator->validate($this->object($base));
        self::assertSame('timestamp_uptime', $first->identityKind);
        self::assertSame('valid_position', $first->validationStatus);
        self::assertSame('7000', $first->captureUptimeMs);
        self::assertSame($base['timestamp'], $first->measuredAt);
        self::assertNull($first->recordingId);
        self::assertNull($first->sequence);
        self::assertSame([], $first->validationCodes);
        $nextUptime = $this->validator->validate($this->object(array_replace($base, ['capture_uptime_ms' => '7001'])));
        $nextTime = $this->validator->validate($this->object(array_replace(
            $base,
            ['timestamp' => '2026-10-27T12:00:01.000Z'],
        )));
        self::assertNotSame($first->identityHash, $nextUptime->identityHash);
        self::assertNotSame($first->identityHash, $nextTime->identityHash);
    }

    public function testRawAndSummaryCaptureProfilesUseTheSameTimestampUptimeContract(): void
    {
        $base = [
            'capture_uptime_ms' => '7000',
            'timestamp' => '2026-10-27T12:00:00.000Z',
            'latitude' => 47,
            'longitude' => 12,
            'telemetry' => $this->object(['tracker_voltage' => 3.7, 'gnss_fix' => true]),
        ];
        $identities = [];
        foreach (['gnss-raw-v1', 'gnss-summary-v1'] as $profile) {
            $result = $this->validator->validate($this->object(['capture_profile' => $profile] + $base));
            self::assertSame('valid_position', $result->validationStatus);
            self::assertSame('timestamp_uptime', $result->identityKind);
            self::assertSame([], $result->validationCodes);
            $identities[] = $result->identityHash;
        }
        self::assertSame($identities[0], $identities[1]);

        $invalid = $this->validator->validate($this->object(['capture_profile' => 'gnss-summary-v2'] + $base));
        self::assertSame('invalid_position', $invalid->validationStatus);
        self::assertContains('invalid_capture_profile', $invalid->validationCodes);
    }

    public function testCaptureRequiresTimestampAndCanonicalUnsignedUptime(): void
    {
        $base = ['capture_profile' => 'gnss-raw-v1', 'capture_uptime_ms' => '7000',
            'timestamp' => '2026-10-27T12:00:00.000Z', 'latitude' => 47, 'longitude' => 12];
        foreach ([null, 'bad', -1, 7, '18446744073709551616'] as $uptime) {
            $item = $base;
            $item['capture_uptime_ms'] = $uptime;
            $result = $this->validator->validate($this->object($item));
            self::assertSame('fallback', $result->identityKind);
            self::assertFalse($result->usablePosition);
            self::assertContains('invalid_capture_uptime', $result->validationCodes);
        }
        $missing = $base;
        unset($missing['capture_uptime_ms']);
        $result = $this->validator->validate($this->object($missing));
        self::assertSame('fallback', $result->identityKind);
        self::assertContains('capture_uptime_missing', $result->validationCodes);
        $untimed = $this->validator->validate($this->object(array_replace($base, ['timestamp' => null])));
        self::assertSame('fallback', $untimed->identityKind);
        self::assertFalse($untimed->usablePosition);
    }

    public function testInvalidGnssQualityIsAuditedWithoutCoercingRawValues(): void
    {
        $base = ['timestamp' => '2026-10-13T12:34:56.789Z', 'latitude' => 47.8561, 'longitude' => 12.3468];
        foreach (['satellites' => [-1, 1.5, '14', true, [], (object) []], 'hdop' => [-0.1, '0.8', false, [], (object) []]] as $field => $invalidValues) {
            foreach ($invalidValues as $invalid) {
                $item = $this->object($base);
                $item->{$field} = $invalid;
                $result = $this->validator->validate($item);
                self::assertSame('invalid_position', $result->validationStatus);
                self::assertContains('invalid_' . $field, $result->validationCodes);
                self::assertNull($result->{$field});
                self::assertSame((new CanonicalJson())->encode($item), $result->canonicalPayload);
            }
        }
    }

    public function testUnknownTimeIsExcludedAndOldIdentityFieldsAreRejected(): void
    {
        $item = $this->object([
            'timestamp' => null,
            'recording_id' => '0123456789abcdef0123456789abcdef',
            'sequence' => 18427,
            'latitude' => null,
            'longitude' => null,
        ]);
        $result = $this->validator->validate($item, 0, str_repeat('r', 32));
        self::assertSame('fallback', $result->identityKind);
        self::assertFalse($result->usablePosition);
        self::assertNull($result->recordingId);
        self::assertNull($result->sequence);
        self::assertContains('recording_id_not_allowed', $result->validationCodes);
        self::assertContains('sequence_not_allowed', $result->validationCodes);
    }

    public function testInvalidFieldsRemainInCanonicalPayloadAndAreMarkedWithoutThrowing(): void
    {
        $item = $this->object([
            'timestamp' => '2026-10-13T12:34:56.789Z',
            'latitude' => '47.8561',
            'longitude' => 12.3468,
        ]);
        $item->telemetry = ['unexpected' => true];
        $result = $this->validator->validate($item, 2, str_repeat('q', 32));

        self::assertSame('invalid_position', $result->validationStatus);
        self::assertFalse($result->usablePosition);
        self::assertContains('invalid_latitude_type', $result->validationCodes);
        self::assertContains('invalid_telemetry_type', $result->validationCodes);
        self::assertStringContainsString('47.8561', $result->canonicalPayload);
        self::assertNull($result->latitude);
        self::assertNull($result->longitude);
    }

    public function testZeroCoordinatesAreUsableButMarkedSuspicious(): void
    {
        $result = $this->validator->validate($this->object([
            'timestamp' => '2026-10-13T12:34:56.789Z',
            'latitude' => 0,
            'longitude' => -0.0,
        ]));

        self::assertSame('valid_position', $result->validationStatus);
        self::assertTrue($result->usablePosition);
        self::assertContains('suspicious_zero_coordinates', $result->validationCodes);
    }

    public function testCoordinatePairAndRangeErrorsNormalizeBothCoordinatesToNull(): void
    {
        $result = $this->validator->validate($this->object([
            'timestamp' => '2026-10-13T12:34:56.789Z',
            'latitude' => 91,
            'longitude' => 12.3468,
        ]));

        self::assertSame('invalid_position', $result->validationStatus);
        self::assertNull($result->latitude);
        self::assertNull($result->longitude);
        self::assertContains('latitude_out_of_range', $result->validationCodes);

        $pair = $this->validator->validate($this->object([
            'timestamp' => '2026-10-13T12:34:56.789Z',
            'latitude' => 47.8561,
            'longitude' => null,
        ]));
        self::assertContains('invalid_coordinate_pair', $pair->validationCodes);
    }

    public function testContactWithoutFixKeepsTelemetryAsAnObject(): void
    {
        $telemetry = $this->object(['tracker_voltage' => 3.42]);
        $item = $this->object([
            'timestamp' => '2026-10-13T12:34:56.789Z',
            'latitude' => null,
            'longitude' => null,
            'telemetry' => $telemetry,
        ]);
        $result = $this->validator->validate($item);

        self::assertSame('contact_without_fix', $result->validationStatus);
        self::assertFalse($result->usablePosition);
        self::assertEquals($telemetry, $result->telemetry);
    }

    public function testGnssFixTelemetryContradictionsRemainStoredButInvalidateThePosition(): void
    {
        $withoutCoordinates = $this->validator->validate($this->object([
            'timestamp' => '2026-10-13T12:34:56.789Z',
            'latitude' => null,
            'longitude' => null,
            'telemetry' => $this->object(['gnss_fix' => true]),
        ]));
        self::assertSame('invalid_position', $withoutCoordinates->validationStatus);
        self::assertContains('gnss_fix_without_coordinates', $withoutCoordinates->validationCodes);

        $withCoordinates = $this->validator->validate($this->object([
            'timestamp' => '2026-10-13T12:34:56.789Z',
            'latitude' => 47.8561,
            'longitude' => 12.3468,
            'telemetry' => $this->object(['gnss_fix' => false]),
        ]));
        self::assertSame('invalid_position', $withCoordinates->validationStatus);
        self::assertContains('gnss_fix_coordinate_mismatch', $withCoordinates->validationCodes);
    }

    public function testFallbackIdentityUsesRequestHashAndBatchIndexForBrokenIdentity(): void
    {
        $requestHash = str_repeat('x', 32);
        $result = $this->validator->validate($this->object([
            'timestamp' => null,
            'recording_id' => 'INVALID',
            'sequence' => 0,
            'latitude' => null,
            'longitude' => null,
        ]), 7, $requestHash);

        self::assertSame('fallback', $result->identityKind);
        self::assertSame(hash('sha256', $requestHash . "\0" . '7', true), $result->identityHash);
        self::assertContains('recording_id_not_allowed', $result->validationCodes);
        self::assertContains('sequence_not_allowed', $result->validationCodes);
    }

    public function testSequenceAboveTheSafeJsonIntegerRangeIsRejected(): void
    {
        $this->expectException(\TrackingPlatform\Shared\Json\CanonicalJsonException::class);
        $this->validator->validate($this->object([
            'timestamp' => null,
            'recording_id' => '0123456789abcdef0123456789abcdef',
            'sequence' => 9007199254740992,
            'latitude' => null,
            'longitude' => null,
        ]));
    }

    /** @param array<string, mixed> $values */
    private function object(array $values): stdClass
    {
        $json = new CanonicalJson();
        $decoded = $json->decode($json->encode($values));
        self::assertInstanceOf(stdClass::class, $decoded);
        return $decoded;
    }
}
