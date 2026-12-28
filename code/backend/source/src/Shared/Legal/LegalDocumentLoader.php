<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Legal;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Shared\I18n\Translator;

final class LegalDocumentLoader
{
    private function __construct() {}

    /** @return list<array{kind: 'heading'|'paragraph', text: string}> */
    public static function loadSections(string $serverDirectory, string $locale, string $kind): array
    {
        $isTerms = $kind === 'terms';
        $filename = ($isTerms ? 'AGB.' : 'Datenschutz.') . ($locale === 'en' ? 'en' : 'de') . '.md';
        $path = $serverDirectory . '/assets/licenses/1.0/' . $filename;
        $sections = is_file($path) && !is_link($path) ? self::parseMarkdown((string) file_get_contents($path)) : [];
        if ($sections !== []) {
            return $sections;
        }

        return $isTerms
            ? [
                ['kind' => 'heading', 'text' => Translator::translate('auth.legal_terms_fallback_heading', $locale)],
                ['kind' => 'paragraph', 'text' => Translator::translate('auth.legal_terms_fallback_body', $locale)],
                ['kind' => 'heading', 'text' => Translator::translate('auth.legal_terms_liability_heading', $locale)],
                ['kind' => 'paragraph', 'text' => Translator::translate('auth.legal_terms_liability_body', $locale)],
            ]
            : [
                ['kind' => 'heading', 'text' => Translator::translate('auth.legal_privacy_fallback_heading', $locale)],
                ['kind' => 'paragraph', 'text' => Translator::translate('auth.legal_privacy_fallback_body', $locale)],
                ['kind' => 'heading', 'text' => Translator::translate('auth.legal_privacy_rights_heading', $locale)],
                ['kind' => 'paragraph', 'text' => Translator::translate('auth.legal_privacy_rights_body', $locale)],
                ['kind' => 'heading', 'text' => Translator::translate('auth.legal_privacy_operator_heading', $locale)],
                ['kind' => 'paragraph', 'text' => Translator::translate('auth.legal_privacy_operator_body', $locale)],
            ];
    }

    /** @return list<array{kind: 'heading'|'paragraph', text: string}> */
    private static function parseMarkdown(string $markdown): array
    {
        $blocks = preg_split('/\R{2,}/', trim($markdown)) ?: [];
        $sections = [];
        foreach ($blocks as $index => $block) {
            $line = trim(preg_replace('/\s*\R\s*/', ' ', $block) ?? '');
            if ($line === '' || preg_match('/^\[[^\]]+\]\([^)]+\.md\)$/', $line) === 1) {
                continue;
            }
            if ($index === 0 && str_starts_with($line, '# ')) {
                continue;
            }
            $text = preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $line) ?? $line;
            $text = str_replace('**', '', $text);
            if (str_starts_with($text, '#')) {
                $sections[] = ['kind' => 'heading', 'text' => ltrim($text, "# \t")];
            } else {
                $sections[] = ['kind' => 'paragraph', 'text' => $text];
            }
        }

        return $sections;
    }
}
