<?php

declare(strict_types=1);

namespace TrackingPlatform\Auth;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Shared\Storage\ProtectedFileStore;

final class DisposableEmailDomains
{
    public function __construct(private readonly ProtectedFileStore $configuration) {}

    public function contains(string $domain): bool
    {
        if (!$this->configuration->exists('disposable-domains.php')) {
            return false;
        }

        $domain = strtolower($domain);
        foreach (explode("\n", $this->configuration->read('disposable-domains.php')) as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, '#') && strtolower($line) === $domain) {
                return true;
            }
        }

        return false;
    }
}
