<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\View;

use TrackingPlatform\Shared\I18n\Translator;
use TrackingPlatform\Shared\Legal\LegalDocumentLoader;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

final class View
{
    public function __construct(private readonly string $directory, public readonly string $locale = 'de') {}

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = []): string
    {
        if (preg_match('~^[a-z0-9/-]+$~D', $template) !== 1 || !is_file($this->directory . '/' . $template . '.php')) {
            throw new \RuntimeException('Template unavailable.');
        }
        $view = $this;
        ob_start();
        try {
            require $this->directory . '/' . $template . '.php';

            return (string) ob_get_clean();
        } catch (\Throwable $error) {
            ob_end_clean();
            throw $error;
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $layoutData
     */
    public function page(string $title, string $template, array $data = [], array $layoutData = []): string
    {
        $configDirectory = dirname($this->directory) . '/config';
        $footerLinks = [];
        if (LegalDocumentLoader::hasImprint($configDirectory)) {
            $footerLinks[] = [
                'label' => $this->text('common.footer_imprint'),
                'url' => $this->route($this->locale === 'en' ? 'en/imprint' : 'de/impressum'),
            ];
        }
        $footerLinks[] = [
            'label' => $this->text('common.footer_privacy'),
            'url' => $this->route($this->locale === 'en' ? 'en/privacy' : 'de/datenschutz'),
        ];
        $footerLinks[] = [
            'label' => $this->text('common.footer_terms'),
            'url' => $this->route($this->locale === 'en' ? 'en/terms' : 'de/agb'),
        ];

        return $this->render('layout', [
            'title' => $title,
            'content' => $this->render($template, $data),
            'navigation' => $layoutData,
            'footer_links' => $footerLinks,
            'login_page' => $template === 'auth/login',
        ]);
    }

    public function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Render a UTC instant for browser-local display; keep an explicit UTC fallback without JavaScript. */
    public function localTime(\DateTimeInterface|string|null $value, string $precision = 'millisecond', string $fallback = ''): string
    {
        if ($value === null || $value === '') {
            return $this->escape($fallback);
        }
        $formats = ['short-minute' => $this->locale === 'en' ? 'm/d, H:i' : 'd.m., H:i', 'minute' => 'Y-m-d H:i', 'second' => 'Y-m-d H:i:s', 'millisecond' => 'Y-m-d H:i:s.v'];
        if (!isset($formats[$precision])) {
            throw new \InvalidArgumentException('Unknown display time precision.');
        }
        if ($value instanceof \DateTimeInterface) {
            $date = \DateTimeImmutable::createFromInterface($value);
        } else {
            // SQL DATETIME values in this application are UTC even without an offset.
            $timestamp = preg_replace('/\A(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?)\z/D', '$1T$2Z', $value);
            if (!is_string($timestamp)
                || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/D', $timestamp) !== 1) {
                return $this->escape($value);
            }
            try {
                $date = new \DateTimeImmutable($timestamp);
                if (\DateTimeImmutable::getLastErrors() !== false) {
                    return $this->escape($value);
                }
            } catch (\Exception) {
                return $this->escape($value);
            }
        }
        $date = $date->setTimezone(new \DateTimeZone('UTC'));
        $instant = $this->escape($date->format('Y-m-d\TH:i:s.v\Z'));

        return '<time datetime="' . $instant . '" data-local-time="' . $instant . '" data-time-precision="' . $precision . '">'
            . $this->escape($date->format($formats[$precision]) . ' UTC') . '</time>';
    }

    /** @param array<string, scalar> $parameters */
    public function text(string $key, array $parameters = []): string
    {
        return Translator::translate($key, $this->locale, $parameters);
    }

    /** @param array<string, scalar> $parameters */
    public function route(string $route, array $parameters = []): string
    {
        return 'index.php?' . http_build_query(['route' => $route] + $parameters, '', '&', PHP_QUERY_RFC3986);
    }
}
