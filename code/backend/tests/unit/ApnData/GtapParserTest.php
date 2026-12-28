<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\ApnData;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\ApnData\ApnDataException;
use TrackingPlatform\ApnData\GtapParser;

final class GtapParserTest extends TestCase
{
    /** @return array<string, mixed> */
    private function manifest(): array
    {
        $xml = str_repeat('a', 64);
        $config = str_repeat('b', 64);
        $carrier = str_repeat('c', 64);
        $schema = 4784128;
        $fingerprint = json_encode(['external_xml_sha256' => $xml, 'provider_config_sha256' => $config, 'rows' => [], 'schema' => $schema], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $sources = [];
        foreach (['data/apns-full-conf.xml' => $xml, 'data/provider-config.xml' => $config, 'data/carrier_list.textpb' => $carrier] as $path => $hash) {
            $sources[] = ['local_path' => $path, 'source_url' => 'https://example.invalid/' . $path, 'revision' => str_repeat('a', 40), 'bytes' => 0, 'sha256' => $hash];
        }
        return ['format_version' => 1, 'data_format' => 'aosp-provider-v1', 'license' => 'Apache-2.0', 'logic_sha256' => str_repeat('d', 64), 'provider_schema' => $schema, 'carrier_version' => 1, 'apn_version' => 8, 'apn_xml_sha256' => $xml, 'provider_config_sha256' => $config, 'carrier_sha256' => $carrier, 'apn_dataset_sha256' => hash('sha256', $fingerprint), 'payload_sha256' => hash('sha256', pack('V', 0)), 'payload_size' => 4, 'counts' => ['carrier_rows' => 0, 'apn_rows' => 0, 'mcc_rows' => 0, 'mnc_exceptions' => 0, 'string_bytes' => 0, 'apn_bytes' => 0], 'sources' => $sources];
    }

    /** @param array<string, mixed> $manifest */
    private function package(array $manifest, string $payload = "\0\0\0\0", ?string $manifestJson = null): string
    {
        $json = $manifestJson ?? json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $body = pack('a4CCvVV', 'GTAP', 1, 0, 0, strlen($json), strlen($payload)) . $json . $payload;
        return $body . hash('sha256', $body, true);
    }

    public function testReadsEmptyDatasetAndItsExactMetadata(): void
    {
        $bytes = $this->package($this->manifest());
        $package = (new GtapParser())->parse($bytes, str_repeat('d', 64), 4784128);
        self::assertSame($bytes, $package->bytes);
        self::assertSame(0, $package->apnRows);
        self::assertSame(0, $package->carrierRows);
        self::assertSame(4, $package->payloadSize);
        self::assertSame(hash('sha256', $bytes), $package->packageSha256);
    }

    public function testCatalogAcceptsDifferentLogicAndTargetBindingRejectsIt(): void
    {
        $bytes = $this->package($this->manifest());
        self::assertSame(str_repeat('d', 64), (new GtapParser())->parse($bytes)->logicSha256);
        $this->expectException(ApnDataException::class);
        $this->expectExceptionMessage('apn_package_incompatible');
        (new GtapParser())->parse($bytes, str_repeat('e', 64));
    }

    public function testTargetSchemaIsComparedWithoutVersionOrderHeuristics(): void
    {
        $this->expectException(ApnDataException::class);
        $this->expectExceptionMessage('apn_package_incompatible');
        (new GtapParser())->parse($this->package($this->manifest()), null, 4784129);
    }

    public function testEveryTruncationAndExtraByteAreRejected(): void
    {
        $bytes = $this->package($this->manifest());
        for ($length = 0; $length < strlen($bytes); ++$length) {
            try {
                (new GtapParser())->parse(substr($bytes, 0, $length));
                self::fail('Truncated package accepted at byte ' . $length);
            } catch (ApnDataException) {
                self::assertTrue(true);
            }
        }
        $this->expectException(ApnDataException::class);
        (new GtapParser())->parse($bytes . 'x');
    }

    public function testChecksPayloadAndWholeContainerHashesSeparately(): void
    {
        $manifest = $this->manifest();
        foreach ([false, true] as $container) {
            $bytes = $this->package($manifest);
            $offset = $container ? strlen($bytes) - 1 : strlen($bytes) - 33;
            $bytes[$offset] = chr(ord($bytes[$offset]) ^ 1);
            try {
                (new GtapParser())->parse($bytes);
                self::fail('Hash damage accepted');
            } catch (ApnDataException $exception) {
                self::assertSame($container ? 'apn_package_container_hash_mismatch' : 'apn_package_hash_mismatch', $exception->reason);
            }
        }
    }

    public function testRejectsUnknownAndDuplicateManifestMembers(): void
    {
        $manifest = $this->manifest();
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertIsString($json);
        foreach (['{"format_version":1,' . substr($json, 1), str_replace('"counts":{', '"counts":{"apn_rows":9,', $json), str_replace('"local_path":', '"local_path":"ignored","local_path":', $json), '{"unknown":1,' . substr($json, 1)] as $invalid) {
            try {
                (new GtapParser())->parse($this->package($manifest, manifestJson: $invalid));
                self::fail('Duplicate or unknown member accepted');
            } catch (ApnDataException $exception) {
                self::assertSame('apn_package_manifest', $exception->reason);
            }
        }
    }

    public function testCountOverflowAndInvalidLayoutNeverReadPayloadOffsets(): void
    {
        foreach ([true, -1, 4294967296, 4294967295] as $count) {
            $manifest = $this->manifest();
            $manifest['counts']['carrier_rows'] = $count;
            try {
                (new GtapParser())->parse($this->package($manifest));
                self::fail('Invalid count accepted');
            } catch (ApnDataException $exception) {
                self::assertSame($count === 4294967295 ? 'apn_package_layout' : 'apn_package_manifest', $exception->reason);
            }
        }
    }
}
