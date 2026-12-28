<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Config;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use ParseError;

/**
 * Parses the deliberately small runtime.php language without evaluating it.
 */
final class StaticPhpArrayParser
{
    /** @var list<array{0:int,1:string,2:int}|string> */
    private array $tokens = [];

    private int $position = 0;

    /** @return array<string|int, mixed> */
    public function parse(string $source): array
    {
        try {
            $this->tokens = token_get_all($source, TOKEN_PARSE);
        } catch (ParseError) {
            throw new ConfigurationException('syntax');
        }

        $this->position = 0;
        $this->expectToken(T_OPEN_TAG);
        $this->expectToken(T_DECLARE);
        $this->expectText('(');
        $this->expectToken(T_STRING, 'strict_types');
        $this->expectText('=');
        $this->expectToken(T_LNUMBER, '1');
        $this->expectText(')');
        $this->expectText(';');
        $this->expectToken(T_RETURN);

        $value = $this->parseValue();
        if (!is_array($value)) {
            throw new ConfigurationException('return_value');
        }

        $this->expectText(';');
        $this->skipIgnorable();
        if ($this->current() !== null) {
            throw new ConfigurationException('trailing_code');
        }

        return $value;
    }

    private function parseValue(): mixed
    {
        $this->skipIgnorable();
        $token = $this->current();
        if ($token === '[') {
            return $this->parseArray();
        }

        if (is_array($token)) {
            $text = $this->tokenText($token);
            return match ($token[0]) {
                T_CONSTANT_ENCAPSED_STRING => $this->decodeString($text),
                T_LNUMBER => $this->parseInteger($text),
                T_DNUMBER => $this->parseFloat($text),
                T_STRING => $this->parseLiteral($text),
                default => throw new ConfigurationException('value'),
            };
        }

        if ($token === '-' || $token === '+') {
            $sign = $token;
            $this->position++;
            $next = $this->current();
            if (!is_array($next) || $next[0] !== T_LNUMBER) {
                throw new ConfigurationException('number');
            }
            $number = $this->parseInteger($this->tokenText($next));
            if ($sign === '-') {
                if ($number > PHP_INT_MAX) {
                    throw new ConfigurationException('number');
                }
                return -$number;
            }

            return $number;
        }

        throw new ConfigurationException('value');
    }

    /** @return array<string|int, mixed> */
    private function parseArray(): array
    {
        $this->expectText('[');
        $result = [];
        $this->skipIgnorable();

        if ($this->current() === ']') {
            $this->position++;
            return $result;
        }

        while (true) {
            $key = null;
            $hasExplicitKey = false;
            if ($this->isArrayKey($this->current()) && $this->isDoubleArrow($this->peekMeaningful())) {
                $key = $this->parseArrayKey();
                $this->expectDoubleArrow();
                $hasExplicitKey = true;
            }

            $value = $this->parseValue();
            if ($hasExplicitKey) {
                if (array_key_exists($key, $result)) {
                    throw new ConfigurationException('duplicate_key');
                }
                $result[$key] = $value;
            } else {
                $result[] = $value;
            }

            $this->skipIgnorable();
            $token = $this->current();
            if ($token === ']') {
                $this->position++;
                return $result;
            }
            if ($token !== ',') {
                throw new ConfigurationException('array');
            }

            $this->position++;
            $this->skipIgnorable();
            if ($this->current() === ']') {
                $this->position++;
                return $result;
            }
        }
    }

    private function parseArrayKey(): string|int
    {
        $token = $this->current();
        if (!is_array($token)) {
            throw new ConfigurationException('array_key');
        }

        if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
            return $this->decodeString($this->tokenText($token));
        }
        if ($token[0] === T_LNUMBER) {
            return $this->parseInteger($this->tokenText($token));
        }

        throw new ConfigurationException('array_key');
    }

    private function parseInteger(string $literal): int
    {
        if (!preg_match('/^(?:0|[1-9][0-9]*)$/D', $literal)) {
            throw new ConfigurationException('number');
        }

        $value = (int) $literal;
        if ((string) $value !== $literal) {
            throw new ConfigurationException('number');
        }

        $this->position++;
        return $value;
    }

    private function parseFloat(string $literal): float
    {
        $value = (float) $literal;
        if (!is_finite($value)) {
            throw new ConfigurationException('number');
        }

        $this->position++;
        return $value;
    }

    private function parseLiteral(string $literal): bool|null
    {
        $this->position++;
        return match (strtolower($literal)) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => throw new ConfigurationException('literal'),
        };
    }

    private function decodeString(string $literal): string
    {
        $length = strlen($literal);
        if ($length < 2) {
            throw new ConfigurationException('string');
        }

        $quote = $literal[0];
        if (($quote !== "'" && $quote !== '"') || $literal[$length - 1] !== $quote) {
            throw new ConfigurationException('string');
        }

        $body = substr($literal, 1, -1);
        $decoded = $quote === "'" ? $this->decodeSingleQuoted($body) : $this->decodeDoubleQuoted($body);
        if (preg_match('//u', $decoded) !== 1) {
            throw new ConfigurationException('string_encoding');
        }

        $this->position++;
        return $decoded;
    }

    private function decodeSingleQuoted(string $body): string
    {
        return str_replace(["\\\\", "\\'"], ["\\", "'"], $body);
    }

    private function decodeDoubleQuoted(string $body): string
    {
        $decoded = '';
        $length = strlen($body);
        for ($index = 0; $index < $length; $index++) {
            if ($body[$index] !== '\\') {
                $decoded .= $body[$index];
                continue;
            }

            if (++$index >= $length) {
                throw new ConfigurationException('string_escape');
            }
            $escape = $body[$index];
            $decoded .= match ($escape) {
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                'v' => "\x0B",
                'e' => "\x1B",
                'f' => "\f",
                '\\' => '\\',
                '"' => '"',
                '$' => '$',
                'x' => $this->decodeHexEscape($body, $index),
                'u' => $this->decodeUnicodeEscape($body, $index),
                default => $this->decodeOctalOrLiteralEscape($body, $index, $escape),
            };
        }

        return $decoded;
    }

    private function decodeHexEscape(string $body, int &$index): string
    {
        $hex = '';
        for ($offset = 1; $offset <= 2 && isset($body[$index + $offset]) && ctype_xdigit($body[$index + $offset]); $offset++) {
            $hex .= $body[$index + $offset];
        }
        if ($hex === '') {
            throw new ConfigurationException('string_escape');
        }
        $index += strlen($hex);
        return $this->byte((int) hexdec($hex));
    }

    private function decodeUnicodeEscape(string $body, int &$index): string
    {
        if (($body[$index + 1] ?? '') !== '{') {
            throw new ConfigurationException('string_escape');
        }
        $end = strpos($body, '}', $index + 2);
        if ($end === false) {
            throw new ConfigurationException('string_escape');
        }
        $hex = substr($body, $index + 2, $end - $index - 2);
        if ($hex === '' || strlen($hex) > 6 || !ctype_xdigit($hex)) {
            throw new ConfigurationException('string_escape');
        }
        $codePoint = (int) hexdec($hex);
        if ($codePoint > 0x10FFFF || ($codePoint >= 0xD800 && $codePoint <= 0xDFFF)) {
            throw new ConfigurationException('string_escape');
        }
        $index = $end;
        return $this->encodeCodePoint($codePoint);
    }

    private function decodeOctalOrLiteralEscape(string $body, int &$index, string $escape): string
    {
        if ($escape < '0' || $escape > '7') {
            return '\\' . $escape;
        }
        $octal = $escape;
        for ($offset = 1; $offset <= 2 && isset($body[$index + $offset]) && $body[$index + $offset] >= '0' && $body[$index + $offset] <= '7'; $offset++) {
            $octal .= $body[$index + $offset];
        }
        $index += strlen($octal) - 1;
        return $this->byte((int) octdec($octal));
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

    /** @param array<mixed, mixed> $token */
    private function tokenText(array $token): string
    {
        if (!isset($token[1]) || !is_string($token[1])) {
            throw new ConfigurationException('syntax');
        }
        return $token[1];
    }

    private function isArrayKey(mixed $token): bool
    {
        return is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_LNUMBER], true);
    }

    private function peekMeaningful(): mixed
    {
        $position = $this->position + 1;
        while (isset($this->tokens[$position]) && $this->isIgnorable($this->tokens[$position])) {
            $position++;
        }
        return $this->tokens[$position] ?? null;
    }

    private function current(): mixed
    {
        return $this->tokens[$this->position] ?? null;
    }

    private function expectToken(int $id, ?string $text = null): void
    {
        $this->skipIgnorable();
        $token = $this->current();
        if (!is_array($token) || $token[0] !== $id || ($text !== null && $token[1] !== $text)) {
            throw new ConfigurationException('syntax');
        }
        $this->position++;
    }

    private function expectText(string $text): void
    {
        $this->skipIgnorable();
        if ($this->current() !== $text) {
            throw new ConfigurationException('syntax');
        }
        $this->position++;
    }

    private function expectDoubleArrow(): void
    {
        $this->skipIgnorable();
        $token = $this->current();
        if (!is_array($token) || $token[0] !== T_DOUBLE_ARROW) {
            throw new ConfigurationException('syntax');
        }
        $this->position++;
    }

    private function isDoubleArrow(mixed $token): bool
    {
        return is_array($token) && $token[0] === T_DOUBLE_ARROW;
    }

    private function skipIgnorable(): void
    {
        while (isset($this->tokens[$this->position]) && $this->isIgnorable($this->tokens[$this->position])) {
            $this->position++;
        }
    }

    private function isIgnorable(mixed $token): bool
    {
        return is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
    }
}
