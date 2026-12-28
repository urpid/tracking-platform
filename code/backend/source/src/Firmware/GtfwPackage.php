<?php

declare(strict_types=1);

namespace TrackingPlatform\Firmware;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final readonly class GtfwPackage
{
    /** @param array<string, mixed> $manifest */
    public function __construct(
        public string $bytes,
        public array $manifest,
        public string $payload,
        public string $packageSha256,
        public string $payloadSha256,
        public bool $hasFactory,
    ) {}

    public function otaBytes(): string
    {
        if (!$this->hasFactory) {
            return $this->bytes;
        }
        $manifest = array_intersect_key($this->manifest, array_flip([
            'format_version', 'firmware_version', 'board_target', 'board_revision', 'payload_size', 'payload_sha256', 'icu_size', 'icu_sha256',
        ]));
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return pack('a4CCvVV', 'GTFW', 3, 0, 0, strlen($json), strlen($this->payload)) . $json . $this->payload;
    }
}
