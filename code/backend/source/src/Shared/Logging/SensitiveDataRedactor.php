<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Logging;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final class SensitiveDataRedactor
{
    /**
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    public function context(array $context): array
    {
        $redacted = [];
        foreach ($context as $key => $value) {
            $keyString = (string) $key;
            if (preg_match('/password|secret|token|authorization|api[_-]?key|cookie|csrf|pepper|payload|private[_-]?key/i', $keyString)) {
                $redacted[$key] = '[REDACTED]';
                continue;
            }
            $redacted[$key] = $this->value($value);
        }
        return $redacted;
    }

    public function text(string $text): string
    {
        $text = preg_replace('/((?:Bearer|Basic)\s+)[A-Za-z0-9._~+=\/-]+/i', '$1[REDACTED]', $text) ?? '[REDACTED]';
        $text = preg_replace('/\b(?:dvt|shr|ses|emv|rst|ect|fcs)_[A-Za-z0-9_-]{8,}(?![A-Za-z0-9_-])/', '[REDACTED]', $text) ?? '[REDACTED]';
        $assignment = <<<'REGEX'
~((?:["']?)(?:password|secret|token|authorization|api[_-]?key|cookie|csrf|pepper|private[_-]?key)(?:["']?)\s*[:=]\s*)(?:"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|[^\r\n,;&]+)~i
REGEX;
        return preg_replace($assignment, '$1[REDACTED]', $text) ?? '[REDACTED]';
    }

    private function value(mixed $value): mixed
    {
        if (is_array($value)) {
            return $this->context($value);
        }
        if (is_string($value)) {
            return $this->text($value);
        }
        if (is_scalar($value) || $value === null) {
            return $value;
        }
        if (is_object($value)) {
            return '[OBJECT]';
        }
        return '[RESOURCE]';
    }
}
