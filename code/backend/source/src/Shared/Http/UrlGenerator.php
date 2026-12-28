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

final class UrlGenerator
{
    public function __construct(private readonly string $baseUrl)
    {
        $parts = parse_url($baseUrl);
        if ($parts === false || !isset($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $baseUrl) === 1) {
            throw new \InvalidArgumentException('Invalid public base URL.');
        }
    }

    /** @param array<string, scalar> $parameters Public filters only; credentials must never enter this array. */
    public function route(string $route, array $parameters = []): string
    {
        if (array_key_exists('route', $parameters)) {
            throw new \InvalidArgumentException('The route parameter is reserved.');
        }

        return rtrim($this->baseUrl, '/') . '/index.php?' . http_build_query(['route' => $route] + $parameters, '', '&', PHP_QUERY_RFC3986);
    }

    public function actionLink(string $route, string $token): string
    {
        return $this->route($route) . '#' . rawurlencode($token);
    }
}
