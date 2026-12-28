<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\ApnData;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\ApnData\ApnDataDescriptor;
use TrackingPlatform\ApnData\ApnDataException;

final class ApnDataDescriptorTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function embedded(): array
    {
        return ['logic_sha256' => str_repeat('a', 64), 'provider_schema' => 4294967295, 'source' => 'embedded', 'package_sha256' => null, 'dataset_sha256' => str_repeat('b', 64), 'apn_version' => 0, 'carrier_version' => 4294967295];
    }

    public function testFullUnsignedVersionRangeAndEmbeddedPackageSourcesRemainDistinct(): void
    {
        $input = self::embedded();
        $embedded = ApnDataDescriptor::parse((object) $input);
        self::assertSame(4294967295, $embedded->providerSchema);
        self::assertSame(0, $embedded->apnVersion);
        self::assertNull($embedded->packageSha256);
        $input['source'] = 'package';
        $input['package_sha256'] = str_repeat('c', 64);
        $package = ApnDataDescriptor::parse($input);
        self::assertSame(str_repeat('c', 64), $package->packageSha256);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidDescriptors(): iterable
    {
        foreach ([null, false, [], 'text', 1] as $index => $value) {
            yield 'non-object-' . $index => [$value];
        }
        foreach (self::embedded() as $key => $original) {
            $value = self::embedded();
            unset($value[$key]);
            yield 'missing-' . $key => [$value];
        }
        foreach (['provider_schema', 'apn_version', 'carrier_version'] as $key) {
            foreach ([true, -1, 4294967296, 1.0, '1'] as $index => $invalid) {
                yield $key . '-' . $index => [[...self::embedded(), $key => $invalid]];
            }
        }
        yield 'unknown-field' => [[...self::embedded(), 'extra' => null]];
        yield 'uppercase-logic' => [[...self::embedded(), 'logic_sha256' => str_repeat('A', 64)]];
        yield 'short-dataset' => [[...self::embedded(), 'dataset_sha256' => str_repeat('b', 63)]];
        yield 'embedded-with-hash' => [[...self::embedded(), 'package_sha256' => str_repeat('c', 64)]];
        yield 'package-without-hash' => [[...self::embedded(), 'source' => 'package']];
        yield 'unknown-source' => [[...self::embedded(), 'source' => 'other']];
    }

    #[DataProvider('invalidDescriptors')]
    public function testInvalidDescriptorsAreRejectedBeforeDatabaseMutation(mixed $value): void
    {
        $this->expectException(ApnDataException::class);
        $this->expectExceptionMessage('apn_report');
        ApnDataDescriptor::parse($value);
    }
}
