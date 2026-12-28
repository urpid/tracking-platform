<?php

declare(strict_types=1);

namespace TrackingPlatform\Positions;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use stdClass;
use TrackingPlatform\Shared\Json\CanonicalJson;

final class PositionValidator
{
    private const IDENTITY_PREFIX = "tracking-position:v1\0";

    private const MAX_SAFE_INTEGER = 9007199254740991;

    public function __construct(private readonly CanonicalJson $json = new CanonicalJson()) {}

    public function currentPosition(mixed $value): ?CurrentPosition
    {
        if ($value === null) {
            return null;
        }
        if (!$value instanceof stdClass || count(get_object_vars($value)) !== 3 || !is_string($value->measured_at ?? null)) {
            throw new IngestException(422, 'invalid_current_position');
        }
        $codes = [];
        [$latitude, $longitude, $valid] = $this->coordinates($value, $codes);
        $time = $value->measured_at;
        if (strlen($time) === 20 && str_ends_with($time, 'Z')) {
            $time = substr($time, 0, -1) . '.000Z';
        }
        if (!$valid || $latitude === null || $longitude === null || !$this->isCanonicalTimestamp($time) || strcmp(substr($time, 0, 4), '1000') < 0) {
            throw new IngestException(422, 'invalid_current_position');
        }
        return new CurrentPosition($latitude, $longitude, new DateTimeImmutable($time));
    }

    /** @param string|\Closure():string|null $requestHash */
    public function validate(stdClass $item, int $batchIndex = 0, string|\Closure|null $requestHash = null): PositionValidationResult
    {
        if ($batchIndex < 0 || $batchIndex > 99) {
            throw new InvalidArgumentException('The batch index must be between 0 and 99.');
        }
        if (is_string($requestHash) && strlen($requestHash) !== 32) {
            throw new InvalidArgumentException('The request hash must contain 32 bytes.');
        }

        $canonicalPayload = $this->json->encode($item);
        $payloadHash = hash('sha256', $canonicalPayload, true);
        /** @var list<string> $codes */
        $codes = [];
        [$timestamp, $timestampValid, $timestampIsNull] = $this->timestamp($item, $codes);
        [$captureUptime, $captureUptimeValid] = $this->captureUptime($item, $codes);
        $hasCaptureProfile = property_exists($item, 'capture_profile');
        $captureProfile = $hasCaptureProfile && is_string($item->capture_profile) &&
            in_array($item->capture_profile, ['gnss-raw-v1', 'gnss-summary-v1'], true);
        if ($hasCaptureProfile && !$captureProfile) {
            $codes[] = 'invalid_capture_profile';
        }

        if ($hasCaptureProfile) {
            if (!$captureUptimeValid && !property_exists($item, 'capture_uptime_ms')) {
                $codes[] = 'capture_uptime_missing';
            }
            if (property_exists($item, 'recording_id')) {
                $codes[] = 'recording_id_not_allowed';
            }
            if (property_exists($item, 'sequence')) {
                $codes[] = 'sequence_not_allowed';
            }
        } else {
            if (property_exists($item, 'capture_uptime_ms')) {
                $codes[] = 'capture_uptime_not_allowed';
            }
            if (property_exists($item, 'recording_id')) {
                $codes[] = 'recording_id_not_allowed';
            }
            if (property_exists($item, 'sequence')) {
                $codes[] = 'sequence_not_allowed';
            }
        }

        [$latitude, $longitude, $coordinatesValid, $coordinatesMissing] = $this->coordinates($item, $codes);
        $satellites = $item->satellites ?? null;
        if ($satellites !== null && (!is_int($satellites) || $satellites < 0 || $satellites > self::MAX_SAFE_INTEGER)) {
            $codes[] = 'invalid_satellites';
            $satellites = null;
        }
        $hdop = $item->hdop ?? null;
        if ($hdop !== null && ((!is_int($hdop) && !is_float($hdop)) || !is_finite((float) $hdop) || $hdop < 0)) {
            $codes[] = 'invalid_hdop';
            $hdop = null;
        }
        $telemetry = $this->telemetry($item, $codes);
        $this->validateGnssConsistency($telemetry, $coordinatesValid, $coordinatesMissing, $codes);

        if ($captureProfile && $timestampValid && $captureUptimeValid) {
            $identityKind = 'timestamp_uptime';
            $identityHash = hash('sha256', self::IDENTITY_PREFIX . "timestamp_uptime\0" . $timestamp . "\0" . $captureUptime, true);
        } elseif (!$hasCaptureProfile && $timestampValid) {
            $identityKind = 'measured_at';
            $identityHash = hash('sha256', self::IDENTITY_PREFIX . "time\0" . $timestamp, true);
        } else {
            $identityKind = 'fallback';
            $fallbackSource = $requestHash instanceof \Closure ? $requestHash() : ($requestHash ?? $payloadHash);
            $identityHash = hash('sha256', $fallbackSource . "\0" . (string) $batchIndex, true);
        }

        /** @var list<string> $fatalCodes */
        $fatalCodes = array_values(array_filter($codes, static fn(string $code): bool => $code !== 'suspicious_zero_coordinates'));
        $status = $this->status($timestampValid, $timestampIsNull, $coordinatesValid, $coordinatesMissing, $fatalCodes);
        return new PositionValidationResult(
            $canonicalPayload,
            $payloadHash,
            $identityKind,
            $identityHash,
            null,
            null,
            null,
            $identityKind === 'timestamp_uptime' ? $captureUptime : null,
            $identityKind === 'fallback' ? null : $timestamp,
            $latitude,
            $longitude,
            $telemetry,
            $status,
            array_values(array_unique($codes)),
            $status === 'valid_position',
            $batchIndex,
            $satellites,
            $hdop === null ? null : (float) $hdop,
        );
    }

    /**
     * @param list<string> $codes
     * @return array{0: ?string, 1: bool, 2: bool}
     */
    private function timestamp(stdClass $item, array &$codes): array
    {
        if (!property_exists($item, 'timestamp')) {
            $codes[] = 'timestamp_missing';
            return [null, false, false];
        }
        $value = $item->timestamp;
        if ($value === null) {
            return [null, false, true];
        }
        if (!is_string($value)) {
            $codes[] = 'invalid_timestamp_type';
            return [null, false, false];
        }
        if (!$this->isCanonicalTimestamp($value)) {
            $codes[] = 'invalid_timestamp_format';
            return [null, false, false];
        }
        return [$value, true, false];
    }

    /**
     * @param list<string> $codes
     * @return array{0: ?string, 1: bool}
     */
    private function captureUptime(stdClass $item, array &$codes): array
    {
        if (!property_exists($item, 'capture_uptime_ms')) {
            return [null, false];
        }
        $value = $item->capture_uptime_ms;
        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,19})\z/D', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)) {
            $codes[] = 'invalid_capture_uptime';
            return [null, false];
        }
        return [$value, true];
    }

    /**
     * @param list<string> $codes
     * @return array{0: ?float, 1: ?float, 2: bool, 3: bool}
     */
    private function coordinates(stdClass $item, array &$codes): array
    {
        $hasLatitude = property_exists($item, 'latitude');
        $hasLongitude = property_exists($item, 'longitude');
        if (!$hasLatitude) {
            $codes[] = 'latitude_missing';
        }
        if (!$hasLongitude) {
            $codes[] = 'longitude_missing';
        }
        $latitude = $hasLatitude ? $item->latitude : null;
        $longitude = $hasLongitude ? $item->longitude : null;
        if ($latitude === null && $longitude === null && $hasLatitude && $hasLongitude) {
            return [null, null, false, true];
        }
        if ($latitude === null || $longitude === null) {
            $codes[] = 'invalid_coordinate_pair';
            if ($latitude === null) {
                $codes[] = 'latitude_missing';
            }
            if ($longitude === null) {
                $codes[] = 'longitude_missing';
            }
            return [null, null, false, false];
        }
        if ((!is_int($latitude) && !is_float($latitude)) || (!is_int($longitude) && !is_float($longitude))) {
            if (!is_int($latitude) && !is_float($latitude)) {
                $codes[] = 'invalid_latitude_type';
            }
            if (!is_int($longitude) && !is_float($longitude)) {
                $codes[] = 'invalid_longitude_type';
            }
            return [null, null, false, false];
        }
        $latitudeFloat = (float) $latitude;
        $longitudeFloat = (float) $longitude;
        if (!is_finite($latitudeFloat) || $latitudeFloat < -90 || $latitudeFloat > 90) {
            $codes[] = 'latitude_out_of_range';
        }
        if (!is_finite($longitudeFloat) || $longitudeFloat < -180 || $longitudeFloat > 180) {
            $codes[] = 'longitude_out_of_range';
        }
        if (in_array('latitude_out_of_range', $codes, true) || in_array('longitude_out_of_range', $codes, true)) {
            return [null, null, false, false];
        }
        if ($latitudeFloat == 0.0 && $longitudeFloat == 0.0) {
            $codes[] = 'suspicious_zero_coordinates';
        }
        return [$latitudeFloat, $longitudeFloat, true, false];
    }

    /** @param list<string> $codes */
    private function telemetry(stdClass $item, array &$codes): ?stdClass
    {
        if (!property_exists($item, 'telemetry')) {
            return null;
        }
        if (!$item->telemetry instanceof stdClass) {
            $codes[] = 'invalid_telemetry_type';
            return null;
        }
        if (get_object_vars($item->telemetry) === []) {
            $codes[] = 'empty_telemetry';
        }
        return $item->telemetry;
    }

    /** @param list<string> $codes */
    private function validateGnssConsistency(?stdClass $telemetry, bool $coordinatesValid, bool $coordinatesMissing, array &$codes): void
    {
        if ($telemetry === null || !property_exists($telemetry, 'gnss_fix') || !is_bool($telemetry->gnss_fix)) {
            return;
        }
        if ($telemetry->gnss_fix && !$coordinatesValid) {
            $codes[] = 'gnss_fix_without_coordinates';
        } elseif (!$telemetry->gnss_fix && !$coordinatesMissing) {
            $codes[] = 'gnss_fix_coordinate_mismatch';
        }
    }

    /** @param list<string> $codes */
    private function status(bool $timestampValid, bool $timestampIsNull, bool $coordinatesValid, bool $coordinatesMissing, array $codes): string
    {
        if ($codes !== []) {
            if ($this->onlyWarningCodes($codes)) {
                if ($timestampValid && $coordinatesValid) {
                    return 'valid_position';
                }
                if ($timestampIsNull && $coordinatesValid) {
                    return 'position_without_measured_time';
                }
                if ($timestampValid && $coordinatesMissing) {
                    return 'contact_without_fix';
                }
                if ($timestampIsNull && $coordinatesMissing) {
                    return 'contact_without_time_and_fix';
                }
            }
            return 'invalid_position';
        }
        if ($timestampIsNull && $coordinatesMissing) {
            return 'contact_without_time_and_fix';
        }
        if ($timestampIsNull) {
            return 'position_without_measured_time';
        }
        if ($coordinatesMissing) {
            return 'contact_without_fix';
        }
        return 'valid_position';
    }

    /** @param list<string> $codes */
    private function onlyWarningCodes(array $codes): bool
    {
        return $codes !== [] && count(array_diff($codes, ['suspicious_zero_coordinates'])) === 0;
    }

    private function isCanonicalTimestamp(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D', $value) !== 1) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        return $date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) && $date->format('Y-m-d\TH:i:s.v\Z') === $value;
    }
}
