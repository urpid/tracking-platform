<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\I18n;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final class Translator
{
    /** @var array<string, array<string, string>> */
    private static array $catalogs = [];

    /** @param array<string, scalar> $parameters */
    public static function translate(string $key, string $language, array $parameters = []): string
    {
        $catalog = self::catalog($language);
        if (!isset($catalog[$key])) {
            throw new \RuntimeException('Translation unavailable: ' . $key);
        }
        $replacements = [];
        foreach ($parameters as $name => $value) {
            $replacements['{' . $name . '}'] = (string) $value;
        }

        return strtr($catalog[$key], $replacements);
    }

    // Only browser messages are sent to the client. Both languages preserve existing
    // English fallbacks and language changes made by the form-response handler.
    public static function browserMessages(): string
    {
        $messages = [];
        foreach (['de', 'en'] as $language) {
            foreach (array_keys(self::catalog($language)) as $key) {
                if (str_starts_with($key, 'client.') || in_array($key, ['common.yes', 'common.no'], true)) {
                    $messages[$language][$key] = self::translate($key, $language);
                }
            }
        }

        return json_encode($messages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    /** @return array<string, string> */
    private static function catalog(string $language): array
    {
        $language = $language === 'en' ? 'en' : 'de';
        if (!isset(self::$catalogs[$language])) {
            $catalog = require dirname(__DIR__, 3) . '/languages/' . $language . '.php';
            if (!is_array($catalog)) {
                throw new \RuntimeException('Invalid translation catalog.');
            }
            $messages = [];
            foreach ($catalog as $key => $text) {
                if (!is_string($key) || !is_string($text)) {
                    throw new \RuntimeException('Invalid translation entry.');
                }
                $messages[$key] = $text;
            }
            self::$catalogs[$language] = $messages;
        }

        return self::$catalogs[$language];
    }
}
