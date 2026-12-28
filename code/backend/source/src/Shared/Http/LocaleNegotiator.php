<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Http;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final class LocaleNegotiator
{
    public function choose(Request $request, string $default = 'en', ?string $preferred = null): string
    {
        if (preg_match('~^(de|en)/~D', $request->route, $match) === 1) {
            return $match[1];
        }
        foreach ([$request->query['lang'] ?? null, $request->cookies['tracking_locale'] ?? null, $preferred] as $choice) {
            if (is_string($choice) && in_array($choice, ['de', 'en'], true)) {
                return $choice;
            }
        }
        $best = null;
        $weight = 0.0;
        foreach (explode(',', $request->header('accept-language') ?? '') as $part) {
            if (preg_match('/^\s*(de|en)(?:-[a-z0-9]+)*(?:\s*;\s*q=(0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?))?\s*$/iD', $part, $match) !== 1) {
                continue;
            }
            $quality = isset($match[2]) ? (float) $match[2] : 1.0;
            if ($quality > $weight) {
                $best = strtolower($match[1]);
                $weight = $quality;
            }
        }

        return $best ?? (in_array($default, ['de', 'en'], true) ? $default : 'en');
    }
}
