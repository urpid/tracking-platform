<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Json;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use stdClass;

/**
 * Small RFC 8785 JSON Canonicalization Scheme implementation for the API.
 */
final class CanonicalJson
{
    private const MAX_SAFE_INTEGER = '9007199254740991';
    private const MAX_DEPTH = 512;

    private string $source = '';

    private int $offset = 0;

    private int $length = 0;

    public function __construct(private readonly bool $safeInputNumbers = false) {}

    /** @param array{int,int}|null $span Byte offset and length of the requested root member. */
    public function decode(string $json, ?string $member = null, ?array &$span = null): mixed
    {
        if (preg_match('//u', $json) !== 1) {
            throw new CanonicalJsonException('invalid_utf8');
        }

        $this->source = $json;
        $this->offset = 0;
        $this->length = strlen($json);
        $span = null;
        $this->skipWhitespace();
        $value = $member !== null && $this->current() === '{'
            ? $this->parseObject(1, $member, $span)
            : $this->parseValue();
        $this->skipWhitespace();
        if ($this->offset !== $this->length) {
            throw new CanonicalJsonException('trailing_data');
        }

        return $value;
    }

    public function encode(mixed $value): string
    {
        return $this->encodeValue($value);
    }

    private function parseValue(int $depth = 0): mixed
    {
        $this->skipWhitespace();
        if ($this->offset >= $this->length) {
            throw new CanonicalJsonException('unexpected_end');
        }
        if (($this->source[$this->offset] === '{' || $this->source[$this->offset] === '[') && $depth >= self::MAX_DEPTH) {
            throw new CanonicalJsonException('depth');
        }

        return match ($this->source[$this->offset]) {
            '{' => $this->parseObject($depth + 1),
            '[' => $this->parseArray($depth + 1),
            '"' => $this->parseString(),
            't' => $this->parseLiteral('true', true),
            'f' => $this->parseLiteral('false', false),
            'n' => $this->parseLiteral('null', null),
            default => $this->parseNumberOrFail(),
        };
    }

    /** @param array{int,int}|null $span */
    private function parseObject(int $depth, ?string $member = null, ?array &$span = null): stdClass
    {
        $this->offset++;
        $object = new stdClass();
        $seen = [];
        $this->skipWhitespace();
        if ($this->consumeIf('}')) {
            return $object;
        }

        while (true) {
            $this->skipWhitespace();
            if ($this->current() !== '"') {
                throw new CanonicalJsonException('object_key');
            }
            $key = $this->parseString();
            if (str_starts_with($key, "\0")) {
                throw new CanonicalJsonException('object_key');
            }
            if (array_key_exists($key, $seen)) {
                throw new CanonicalJsonException('duplicate_key');
            }
            $seen[$key] = true;
            $this->skipWhitespace();
            $this->expect(':');
            if ($key === $member) {
                $this->skipWhitespace();
                $start = $this->offset;
                $object->{$key} = $this->parseValue($depth);
                $span = [$start, $this->offset - $start];
            } else {
                $object->{$key} = $this->parseValue($depth);
            }
            $this->skipWhitespace();
            if ($this->consumeIf('}')) {
                return $object;
            }
            $this->expect(',');
        }
    }

    /** @return list<mixed> */
    private function parseArray(int $depth): array
    {
        $this->offset++;
        $array = [];
        $this->skipWhitespace();
        if ($this->consumeIf(']')) {
            return $array;
        }

        while (true) {
            $array[] = $this->parseValue($depth);
            $this->skipWhitespace();
            if ($this->consumeIf(']')) {
                return $array;
            }
            $this->expect(',');
        }
    }

    private function parseString(): string
    {
        $this->expect('"');
        $result = '';
        while ($this->offset < $this->length) {
            $character = $this->source[$this->offset++];
            if ($character === '"') {
                return $result;
            }
            if ($character === '\\') {
                $result .= $this->parseEscape();
                continue;
            }
            if (ord($character) < 0x20) {
                throw new CanonicalJsonException('control_character');
            }
            $result .= $character;
        }

        throw new CanonicalJsonException('unterminated_string');
    }

    private function parseEscape(): string
    {
        if ($this->offset >= $this->length) {
            throw new CanonicalJsonException('escape');
        }
        $escape = $this->source[$this->offset++];
        return match ($escape) {
            '"', '\\', '/' => $escape,
            'b' => "\x08",
            'f' => "\x0C",
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            'u' => $this->parseUnicodeEscape(),
            default => throw new CanonicalJsonException('escape'),
        };
    }

    private function parseUnicodeEscape(): string
    {
        $codeUnit = $this->parseHexCodeUnit();
        if ($codeUnit >= 0xD800 && $codeUnit <= 0xDBFF) {
            if (substr($this->source, $this->offset, 2) !== '\\u') {
                throw new CanonicalJsonException('surrogate');
            }
            $this->offset += 2;
            $low = $this->parseHexCodeUnit();
            if ($low < 0xDC00 || $low > 0xDFFF) {
                throw new CanonicalJsonException('surrogate');
            }
            return $this->encodeCodePoint(0x10000 + (($codeUnit - 0xD800) << 10) + ($low - 0xDC00));
        }
        if ($codeUnit >= 0xDC00 && $codeUnit <= 0xDFFF) {
            throw new CanonicalJsonException('surrogate');
        }

        return $this->encodeCodePoint($codeUnit);
    }

    private function parseHexCodeUnit(): int
    {
        if ($this->offset + 4 > $this->length) {
            throw new CanonicalJsonException('escape');
        }
        $hex = substr($this->source, $this->offset, 4);
        if (!ctype_xdigit($hex)) {
            throw new CanonicalJsonException('escape');
        }
        $this->offset += 4;
        return (int) hexdec($hex);
    }

    private function parseLiteral(string $literal, mixed $value): mixed
    {
        if (substr($this->source, $this->offset, strlen($literal)) !== $literal) {
            throw new CanonicalJsonException('literal');
        }
        $this->offset += strlen($literal);
        return $value;
    }

    private function parseNumberOrFail(): int|float
    {
        $start = $this->offset;
        if ($this->consumeIf('-') && $this->offset >= $this->length) {
            throw new CanonicalJsonException('number');
        }

        if ($this->consumeIf('0')) {
            if ($this->isDigit($this->current())) {
                throw new CanonicalJsonException('number');
            }
        } else {
            if (!$this->isNonzeroDigit($this->current())) {
                throw new CanonicalJsonException('number');
            }
            do {
                $this->offset++;
            } while ($this->isDigit($this->current()));
        }

        $fractionOrExponent = false;
        if ($this->consumeIf('.')) {
            $fractionOrExponent = true;
            if (!$this->isDigit($this->current())) {
                throw new CanonicalJsonException('number');
            }
            do {
                $this->offset++;
            } while ($this->isDigit($this->current()));
        }
        if ($this->current() === 'e' || $this->current() === 'E') {
            $fractionOrExponent = true;
            $this->offset++;
            if ($this->current() === '+' || $this->current() === '-') {
                $this->offset++;
            }
            if (!$this->isDigit($this->current())) {
                throw new CanonicalJsonException('number');
            }
            do {
                $this->offset++;
            } while ($this->isDigit($this->current()));
        }

        $literal = substr($this->source, $start, $this->offset - $start);
        if (!$fractionOrExponent) {
            return $this->parseIntegerLiteral($literal);
        }
        $value = (float) $literal;
        if (!is_finite($value)) {
            throw new CanonicalJsonException('number_range');
        }
        if ($this->safeInputNumbers && $this->isUnsafeIntegralFloat($value)) {
            throw new CanonicalJsonException('integer_range');
        }
        return $value;
    }

    private function isUnsafeIntegralFloat(float $value): bool
    {
        return is_finite($value) && fmod($value, 1.0) === 0.0 && abs($value) > (float) self::MAX_SAFE_INTEGER;
    }

    private function parseIntegerLiteral(string $literal): int
    {
        $negative = str_starts_with($literal, '-');
        $digits = $negative ? substr($literal, 1) : $literal;
        $limit = self::MAX_SAFE_INTEGER;
        if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
            throw new CanonicalJsonException('integer_range');
        }
        if ($negative && $digits === '9223372036854775808') {
            return PHP_INT_MIN;
        }
        $value = (int) $digits;
        return $negative ? -$value : $value;
    }

    private function encodeValue(mixed $value, int $depth = 0): string
    {
        if (($value instanceof stdClass || is_array($value)) && $depth >= self::MAX_DEPTH) {
            throw new CanonicalJsonException('depth');
        }
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => $this->encodeInteger($value),
            is_float($value) => $this->encodeNumber($value),
            is_string($value) => $this->encodeString($value),
            $value instanceof stdClass => $this->encodeObject(get_object_vars($value), $depth + 1),
            is_array($value) => $this->encodeArrayOrObject($value, $depth + 1),
            default => throw new CanonicalJsonException('unsupported_value'),
        };
    }

    /** @param array<array-key, mixed> $properties */
    private function encodeObject(array $properties, int $depth): string
    {
        $keys = [];
        foreach (array_keys($properties) as $key) {
            // get_object_vars converts decimal property names to integer array keys.
            if (str_starts_with((string) $key, "\0")) {
                throw new CanonicalJsonException('object_key');
            }
            $keys[] = (string) $key;
        }
        usort($keys, fn(string $left, string $right): int => strcmp($this->utf16Key($left), $this->utf16Key($right)));
        $parts = [];
        foreach ($keys as $key) {
            $parts[] = $this->encodeString($key) . ':' . $this->encodeValue($properties[$key], $depth);
        }
        return '{' . implode(',', $parts) . '}';
    }

    /** @param array<array-key, mixed> $value */
    private function encodeArrayOrObject(array $value, int $depth): string
    {
        if (array_is_list($value)) {
            return '[' . implode(',', array_map(fn(mixed $item): string => $this->encodeValue($item, $depth), $value)) . ']';
        }
        foreach (array_keys($value) as $key) {
            if (!is_string($key)) {
                throw new CanonicalJsonException('array_key');
            }
        }
        /** @var array<string, mixed> $object */
        $object = $value;
        return $this->encodeObject($object, $depth);
    }

    private function encodeString(string $value): string
    {
        if (preg_match('//u', $value) !== 1) {
            throw new CanonicalJsonException('invalid_utf8');
        }
        $result = '"';
        $length = strlen($value);
        for ($index = 0; $index < $length; $index++) {
            $character = $value[$index];
            $ord = ord($character);
            $result .= match ($character) {
                '"' => '\\"',
                '\\' => '\\\\',
                "\x08" => '\\b',
                "\x0C" => '\\f',
                "\n" => '\\n',
                "\r" => '\\r',
                "\t" => '\\t',
                default => $ord < 0x20 ? sprintf('\\u%04x', $ord) : $character,
            };
        }
        return $result . '"';
    }

    private function encodeNumber(float $value): string
    {
        if (!is_finite($value)) {
            throw new CanonicalJsonException('number_range');
        }
        if ($value == 0.0) {
            return '0';
        }
        $raw = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        $negative = str_starts_with($raw, '-');
        if ($negative) {
            $raw = substr($raw, 1);
        }
        $parts = preg_split('/e/i', $raw, 2);
        if (!is_array($parts) || !isset($parts[0]) || !is_string($parts[0])) {
            throw new CanonicalJsonException('number');
        }
        $mantissa = $parts[0];
        $exponent = isset($parts[1]) ? (int) $parts[1] : 0;
        $beforeDecimal = strpos($mantissa, '.');
        $decimalPosition = $beforeDecimal === false ? strlen($mantissa) : $beforeDecimal;
        $digits = str_replace('.', '', $mantissa);
        $leadingZeros = strlen($digits) - strlen(ltrim($digits, '0'));
        $digits = ltrim($digits, '0');
        $decimalPosition -= $leadingZeros;
        $decimalPosition += $exponent;
        $digits = rtrim($digits, '0');
        if ($digits === '') {
            return '0';
        }
        $scientificExponent = $decimalPosition - 1;
        if ($scientificExponent >= -6 && $scientificExponent < 21) {
            if ($decimalPosition <= 0) {
                $encoded = '0.' . str_repeat('0', -$decimalPosition) . $digits;
            } elseif ($decimalPosition >= strlen($digits)) {
                $encoded = $digits . str_repeat('0', $decimalPosition - strlen($digits));
            } else {
                $encoded = substr($digits, 0, $decimalPosition) . '.' . substr($digits, $decimalPosition);
            }
        } else {
            $encoded = $digits[0] . (strlen($digits) > 1 ? '.' . substr($digits, 1) : '') . 'e' . ($scientificExponent >= 0 ? '+' : '') . $scientificExponent;
        }

        return $negative ? '-' . $encoded : $encoded;
    }

    private function encodeInteger(int $value): string
    {
        if ($value > (int) self::MAX_SAFE_INTEGER || $value < -(int) self::MAX_SAFE_INTEGER) {
            throw new CanonicalJsonException('integer_range');
        }
        return (string) $value;
    }

    private function utf16Key(string $value): string
    {
        return mb_convert_encoding($value, 'UTF-16BE', 'UTF-8');
    }

    private function encodeCodePoint(int $codePoint): string
    {
        if ($codePoint <= 0x7F) {
            return $this->byte($codePoint);
        }
        if ($codePoint <= 0x7FF) {
            return $this->byte(0xC0 | ($codePoint >> 6)) . $this->byte(0x80 | ($codePoint & 0x3F));
        }
        if ($codePoint <= 0xFFFF) {
            return $this->byte(0xE0 | ($codePoint >> 12)) . $this->byte(0x80 | (($codePoint >> 6) & 0x3F)) . $this->byte(0x80 | ($codePoint & 0x3F));
        }
        return $this->byte(0xF0 | ($codePoint >> 18)) . $this->byte(0x80 | (($codePoint >> 12) & 0x3F)) . $this->byte(0x80 | (($codePoint >> 6) & 0x3F)) . $this->byte(0x80 | ($codePoint & 0x3F));
    }

    private function byte(int $value): string
    {
        return chr($value & 0xFF);
    }

    private function current(): ?string
    {
        return $this->offset < $this->length ? $this->source[$this->offset] : null;
    }

    private function skipWhitespace(): void
    {
        while ($this->offset < $this->length && str_contains(" \t\r\n", $this->source[$this->offset])) {
            $this->offset++;
        }
    }

    private function expect(string $character): void
    {
        if ($this->current() !== $character) {
            throw new CanonicalJsonException('syntax');
        }
        $this->offset++;
    }

    /** @phpstan-impure */
    private function consumeIf(string $character): bool
    {
        if ($this->current() !== $character) {
            return false;
        }
        $this->offset++;
        return true;
    }

    private function isDigit(?string $character): bool
    {
        return $character !== null && $character >= '0' && $character <= '9';
    }

    private function isNonzeroDigit(?string $character): bool
    {
        return $character !== null && $character >= '1' && $character <= '9';
    }
}
