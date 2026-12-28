<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Id;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final class PublicIdGenerator
{
    public function generate(string $prefix): string
    {
        if (preg_match('/^[a-z]{2,8}_$/D', $prefix) !== 1) {
            throw new \InvalidArgumentException('Invalid public identifier prefix.');
        }

        return $prefix . rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }
}
