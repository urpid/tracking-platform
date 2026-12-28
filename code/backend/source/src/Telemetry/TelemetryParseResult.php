<?php

declare(strict_types=1);

namespace TrackingPlatform\Telemetry;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final readonly class TelemetryParseResult
{
    private function __construct(
        public string $status,
        public mixed $value,
        public ?string $error,
    ) {}

    public static function valid(mixed $value): self
    {
        return new self('valid', $value, null);
    }

    public static function nullValue(): self
    {
        return new self('null', null, null);
    }

    public static function invalid(string $error): self
    {
        return new self('invalid', null, $error);
    }

    public function isValid(): bool
    {
        return $this->status === 'valid';
    }
}
