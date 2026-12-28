<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Database;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use InvalidArgumentException;

final class SqlScriptParser
{
    /**
     * @return list<string>
     */
    public function parse(string $sql): array
    {
        if (str_contains($sql, "\0")) {
            throw new InvalidArgumentException('A migration contains a NUL byte.');
        }

        $statements = [];
        $statement = '';
        $length = strlen($sql);
        $state = 'normal';

        for ($index = 0; $index < $length; $index++) {
            $character = $sql[$index];
            $next = $index + 1 < $length ? $sql[$index + 1] : null;

            if ($state === 'line_comment') {
                if ($character === "\n" || $character === "\r") {
                    $statement .= $character;
                    $state = 'normal';
                }
                continue;
            }

            if ($state === 'block_comment') {
                if ($character === '*' && $next === '/') {
                    $statement .= ' ';
                    $index++;
                    $state = 'normal';
                }
                continue;
            }

            if ($state === 'single_quote' || $state === 'double_quote' || $state === 'backtick') {
                $statement .= $character;

                if ($character === '\\' && $next !== null) {
                    $statement .= $next;
                    $index++;
                    continue;
                }

                $quote = match ($state) {
                    'single_quote' => "'",
                    'double_quote' => '"',
                    default => '`',
                };

                if ($character === $quote) {
                    if ($next === $quote) {
                        $statement .= $next;
                        $index++;
                    } else {
                        $state = 'normal';
                    }
                }

                continue;
            }

            if ($character === '-' && $next === '-' && ($index + 2 >= $length || ctype_space($sql[$index + 2]))) {
                $statement .= ' ';
                $index++;
                $state = 'line_comment';
                continue;
            }

            if ($character === '#') {
                $statement .= ' ';
                $state = 'line_comment';
                continue;
            }

            if ($character === '/' && $next === '*') {
                if (($sql[$index + 2] ?? null) === '!' || substr($sql, $index + 2, 2) === 'M!') {
                    throw new InvalidArgumentException('Executable SQL comments are not supported in migrations.');
                }
                $statement .= ' ';
                $index++;
                $state = 'block_comment';
                continue;
            }

            if (($character === 'D' || $character === 'd') && trim($statement) === '' && preg_match('/\ADELIMITER\s+/i', substr($sql, $index)) === 1) {
                throw new InvalidArgumentException('DELIMITER directives are not supported in migrations.');
            }

            if ($character === "'") {
                $statement .= $character;
                $state = 'single_quote';
                continue;
            }

            if ($character === '"') {
                $statement .= $character;
                $state = 'double_quote';
                continue;
            }

            if ($character === '`') {
                $statement .= $character;
                $state = 'backtick';
                continue;
            }

            if ($character === ';') {
                $trimmed = trim($statement);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $statement = '';
                continue;
            }

            $statement .= $character;
        }

        if ($state !== 'normal' && $state !== 'line_comment') {
            throw new InvalidArgumentException('A migration contains an unterminated SQL quote or comment.');
        }

        $trimmed = trim($statement);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }
}
