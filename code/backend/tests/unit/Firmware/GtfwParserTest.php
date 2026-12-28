<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Firmware;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Firmware\FirmwareException;
use TrackingPlatform\Firmware\GtfwParser;

final class GtfwParserTest extends TestCase
{
    public function testParsesExactHeaderManifestAndPayloadHashes(): void
    {
        $payload = "ESP32-PAYLOAD";
        $manifest = json_encode([
            'format_version' => 3, 'icu_size' => 4, 'icu_sha256' => hash('sha256', 'icu!'),
            'firmware_version' => '0.5.0',
            'board_target' => 'h707',
            'board_revision' => null,
            'payload_size' => strlen($payload),
            'payload_sha256' => hash('sha256', $payload),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $bytes = pack('a4CCvVV', 'GTFW', 3, 0, 0, strlen($manifest), strlen($payload)) . $manifest . $payload;

        $package = (new GtfwParser())->parse($bytes);

        self::assertSame($payload, $package->payload);
        self::assertSame(hash('sha256', $bytes), $package->packageSha256);
        self::assertSame('h707', $package->manifest['board_target']);
    }

    public function testRejectsPayloadHashMismatchAndTrailingBytes(): void
    {
        $payload = 'payload';
        $manifest = json_encode([
            'format_version' => 3, 'icu_size' => 4, 'icu_sha256' => hash('sha256', 'icu!'),
            'firmware_version' => '0.5.0',
            'board_target' => 'h707',
            'board_revision' => 'rev_1',
            'payload_size' => strlen($payload),
            'payload_sha256' => str_repeat('0', 64),
        ], JSON_THROW_ON_ERROR);
        $bytes = pack('a4CCvVV', 'GTFW', 3, 0, 0, strlen($manifest), strlen($payload)) . $manifest . $payload;

        $this->expectException(FirmwareException::class);
        (new GtfwParser())->parse($bytes . 'extra');
    }

    public function testRejectsUnsupportedVersionFlagsAndReservedHeader(): void
    {
        $payload = 'payload';
        $manifest = json_encode([
            'format_version' => 3, 'icu_size' => 4, 'icu_sha256' => hash('sha256', 'icu!'),
            'firmware_version' => '0.5.0',
            'board_target' => 'h707',
            'board_revision' => null,
            'payload_size' => strlen($payload),
            'payload_sha256' => hash('sha256', $payload),
        ], JSON_THROW_ON_ERROR);
        $valid = pack('a4CCvVV', 'GTFW', 3, 0, 0, strlen($manifest), strlen($payload)) . $manifest . $payload;
        foreach ([4, 5, 6] as $offset) {
            $bytes = $valid;
            $bytes[$offset] = chr($offset === 6 ? 1 : 2);
            try {
                (new GtfwParser())->parse($bytes);
                self::fail('Invalid GTFW header was accepted at offset ' . $offset);
            } catch (FirmwareException) {
                self::assertTrue(true);
            }
        }
    }

    public function testRejectsSemVerLeadingZero(): void
    {
        $payload = 'payload';
        $manifest = json_encode([
            'format_version' => 3, 'icu_size' => 4, 'icu_sha256' => hash('sha256', 'icu!'),
            'firmware_version' => '01.5.0',
            'board_target' => 'h707',
            'board_revision' => null,
            'payload_size' => strlen($payload),
            'payload_sha256' => hash('sha256', $payload),
        ], JSON_THROW_ON_ERROR);
        $bytes = pack('a4CCvVV', 'GTFW', 3, 0, 0, strlen($manifest), strlen($payload)) . $manifest . $payload;

        $this->expectException(FirmwareException::class);
        (new GtfwParser())->parse($bytes);
    }

    public function testRequiresExplicitBoardRevisionIncludingNullForAllRevisions(): void
    {
        $payload = 'payload';
        $manifest = json_encode([
            'format_version' => 3, 'icu_size' => 4, 'icu_sha256' => hash('sha256', 'icu!'),
            'firmware_version' => '0.5.0',
            'board_target' => 'h707',
            'payload_size' => strlen($payload),
            'payload_sha256' => hash('sha256', $payload),
        ], JSON_THROW_ON_ERROR);
        $bytes = pack('a4CCvVV', 'GTFW', 3, 0, 0, strlen($manifest), strlen($payload)) . $manifest . $payload;

        $this->expectException(FirmwareException::class);
        $this->expectExceptionMessage('invalid_manifest');
        (new GtfwParser())->parse($bytes);
    }
}
