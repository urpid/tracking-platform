<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Json;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use TrackingPlatform\Shared\Json\CanonicalJson;
use TrackingPlatform\Shared\Json\CanonicalJsonException;

final class CanonicalJsonTest extends TestCase
{
    public function testNumericLookingObjectKeysRemainStringsAndSortLexically(): void
    {
        $json = new CanonicalJson(true);
        $input = '{"2":{"0":true},"10":false,"01":null,"-1":"negative","9223372036854775808":"large"}';
        self::assertSame('{"-1":"negative","01":null,"10":false,"2":{"0":true},"9223372036854775808":"large"}', $json->encode($json->decode($input)));
        self::assertSame('{"0":true}', $json->encode($json->decode('{"0":true}')));
        self::assertSame('[true]', $json->encode($json->decode('[true]')));
    }

    public function testDepthLimitCountsArraysObjectsAndMixedContainersOnReadAndWrite(): void
    {
        $json = new CanonicalJson(true);
        foreach (['array', 'object', 'mixed'] as $kind) {
            $source = '0';
            for ($depth = 0; $depth < 512; ++$depth) {
                $source = $kind === 'array' || ($kind === 'mixed' && $depth % 2 === 0) ? '[' . $source . ']' : '{"x":' . $source . '}';
            }
            $value = $json->decode($source);
            self::assertSame($source, $json->encode($value));
            foreach ([fn() => $json->decode('[' . $source . ']'), fn() => $json->encode([$value])] as $tooDeep) {
                try {
                    $tooDeep();
                    self::fail('513 nested containers must be rejected.');
                } catch (CanonicalJsonException $exception) {
                    self::assertSame('depth', $exception->reason);
                }
            }
        }
        self::assertSame('[]', $json->encode($json->decode('[]')));
    }

    public function testOnlyLeadingNulObjectKeysAreRejectedWithAJsonError(): void
    {
        $json = new CanonicalJson(true);
        self::assertSame('{"x\\u0000y":1}', $json->encode($json->decode('{"x\\u0000y":1}')));
        foreach ([fn() => $json->decode('{"\\u0000x":1}'), fn() => $json->encode(["\0x" => 1])] as $invalidKey) {
            try {
                $invalidKey();
                self::fail('Leading NUL property names must be rejected.');
            } catch (CanonicalJsonException $exception) {
                self::assertSame('object_key', $exception->reason);
            }
        }
    }

    private CanonicalJson $json;

    protected function setUp(): void
    {
        $this->json = new CanonicalJson();
    }

    public function testItSortsObjectKeysAndPreservesArrayOrder(): void
    {
        $value = $this->json->decode('{"z":[3,2,1],"a":{"b":true,"a":null}}');

        self::assertSame('{"a":{"a":null,"b":true},"z":[3,2,1]}', $this->json->encode($value));
    }

    public function testItSortsKeysByUtf16CodeUnits(): void
    {
        $object = new stdClass();
        $object->{'€'} = 'Euro';
        $object->{"\r"} = 'CR';
        $object->{'𝄞'} = 'Gclef';
        $object->{'😀'} = 'grin';

        self::assertSame('{"\\r":"CR","€":"Euro","𝄞":"Gclef","😀":"grin"}', $this->json->encode($object));
    }

    public function testItCombinesValidSurrogatePairsAndRejectsLoneSurrogates(): void
    {
        self::assertSame('"𝄞"', $this->json->encode($this->json->decode('"\\ud834\\udd1e"')));

        $this->expectException(CanonicalJsonException::class);
        $this->json->decode('"\\ud834"');
    }

    public function testItRejectsDuplicateKeysIncludingEquivalentEscapes(): void
    {
        $this->expectException(CanonicalJsonException::class);
        $this->json->decode('{"a":1,"\\u0061":2}');
    }

    public function testItRejectsInvalidUtf8BeforeParsing(): void
    {
        $this->expectException(CanonicalJsonException::class);
        $this->json->decode("{\"value\":\xC3\x28}");
    }

    /** @param string $json */
    #[DataProvider('invalidNumberProvider')]
    public function testItRejectsInvalidOrUnrepresentableNumbers(string $json): void
    {
        $this->expectException(CanonicalJsonException::class);
        $this->json->decode($json);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidNumberProvider(): iterable
    {
        yield 'integer too large' => ['9223372036854775808'];
        yield 'negative integer too small' => ['-9223372036854775809'];
        yield 'unsafe positive integer' => ['9007199254740992'];
        yield 'unsafe negative integer' => ['-9007199254740992'];
        yield 'leading zero' => ['01'];
        yield 'missing fraction digit' => ['1.'];
        yield 'missing exponent digit' => ['1e'];
        yield 'infinite exponent' => ['1e400'];
        yield 'nan literal' => ['NaN'];
    }

    public function testItUsesJcsNumberBoundariesAndNormalizesNegativeZero(): void
    {
        $values = [
            '-0' => '0',
            '1e-6' => '0.000001',
            '1e-7' => '1e-7',
            '1e20' => '100000000000000000000',
            '1e21' => '1e+21',
            '9007199254740991' => '9007199254740991',
        ];
        foreach ($values as $source => $expected) {
            $source = (string) $source;
            self::assertSame($expected, $this->json->encode($this->json->decode($source)), $source);
        }
        self::assertSame('0', $this->json->encode(-0.0));
    }

    public function testItKeepsSupportedSafeIntegersExact(): void
    {
        $integer = '9007199254740991';

        self::assertSame($integer, $this->json->encode($this->json->decode($integer)));
    }

    public function testApiInputRejectsUnsafeIntegralDecimalAndExponentForms(): void
    {
        $json = new CanonicalJson(true);
        foreach (['9007199254740992.0', '9007199254740993.0', '1e20', '9.007199254740992e15'] as $source) {
            try {
                $json->decode($source);
                self::fail('Unsafe integral input was accepted: ' . $source);
            } catch (\TrackingPlatform\Shared\Json\CanonicalJsonException $exception) {
                self::assertSame('integer_range', $exception->reason);
            }
        }
        self::assertSame(9007199254740991.0, $json->decode('9007199254740991.0'));
        self::assertSame(0.000001, $json->decode('1e-6'));
        self::assertSame(1.25, $json->decode('1.25'));
    }

    public function testItRejectsNonFiniteValuesDuringEncoding(): void
    {
        $this->expectException(CanonicalJsonException::class);
        $this->json->encode(INF);
    }

    public function testItRejectsTrailingDataAndMalformedContainers(): void
    {
        $this->expectException(CanonicalJsonException::class);
        $this->json->decode('[] []');
    }

    public function testNodeNumberDifferentialMatchesTheJcsNumberOutput(): void
    {
        exec('node --version', $version, $status);
        if ($status !== 0) {
            self::markTestSkipped('Node.js is unavailable for the differential check.');
        }
        $script = 'for (const value of [0,-0,1.5,1e-7,1e-6,1e20,1e21,1e22,1.2345678901234567,1000000000000000100,5e-324,1.7976931348623157e308]) console.log(JSON.stringify(value));';
        exec('node -e ' . escapeshellarg($script), $expected, $status);
        self::assertSame(0, $status);
        $values = [0.0, -0.0, 1.5, 1e-7, 1e-6, 1e20, 1e21, 1e22, 1.2345678901234567, 1000000000000000100.0, 5e-324, 1.7976931348623157e308];
        self::assertCount(count($values), $expected);
        foreach ($values as $index => $value) {
            self::assertSame($expected[$index], $this->json->encode($value), (string) $index);
        }
    }

    public function testNodeUtf16KeyOrderDifferentialMatchesTheJcsKeyOrder(): void
    {
        exec('node --version', $version, $status);
        if ($status !== 0) {
            self::markTestSkipped('Node.js is unavailable for the differential check.');
        }
        $script = <<<'NODE'
const keys = ['€', '\r', '𝄞', '😀'];
const units = (value) => Array.from(value).flatMap((character) => {
  const codePoint = character.codePointAt(0);
  return codePoint <= 0xffff
    ? [codePoint]
    : [0xd800 + ((codePoint - 0x10000) >> 10), 0xdc00 + ((codePoint - 0x10000) & 0x3ff)];
});
keys.sort((left, right) => {
  const a = units(left);
  const b = units(right);
  for (let index = 0; index < Math.min(a.length, b.length); index += 1) {
    if (a[index] !== b[index]) return a[index] - b[index];
  }
  return a.length - b.length;
});
const object = {};
for (const key of keys) object[key] = key;
console.log(JSON.stringify(object));
NODE;
        exec('node -e ' . escapeshellarg($script), $expected, $status);
        self::assertSame(0, $status);
        self::assertSame('{"\\r":"\\r","€":"€","𝄞":"𝄞","😀":"😀"}', $expected[0] ?? '');

        $object = new stdClass();
        $object->{'€'} = '€';
        $object->{"\r"} = "\r";
        $object->{'𝄞'} = '𝄞';
        $object->{'😀'} = '😀';
        self::assertSame($expected[0], $this->json->encode($object));
    }
}
