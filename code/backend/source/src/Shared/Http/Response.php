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

use Closure;

final class Response
{
    /**
     * @param string|Closure(): void $body
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(
        public readonly string|Closure $body = '',
        public readonly int $status = 200,
        public readonly array $headers = [],
    ) {
        if ($status < 100 || $status > 599) {
            throw new \InvalidArgumentException('Invalid HTTP status.');
        }
        foreach ($headers as $name => $values) {
            if (preg_match('/^[!#$%&\x27*+.^_`|~0-9A-Za-z-]+$/D', $name) !== 1) {
                throw new \InvalidArgumentException('Invalid HTTP header name.');
            }
            foreach ((array) $values as $value) {
                if (strpbrk($value, "\r\n\0") !== false) {
                    throw new \InvalidArgumentException('Invalid HTTP header value.');
                }
            }
        }
    }

    /** @param array<string, mixed>|list<mixed> $data */
    public static function json(array $data, int $status = 200): self
    {
        return new self(
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'],
        );
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function redirect(string $url): self
    {
        return new self('', 303, ['Location' => $url]);
    }

    public function withHeader(string $name, string $value): self
    {
        return new self($this->body, $this->status, array_merge($this->headers, [$name => $value]));
    }

    public function send(bool $headOnly = false): void
    {
        http_response_code($this->status);
        $defaults = [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://tile.openstreetmap.org; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
        ];
        foreach (array_merge($defaults, $this->headers) as $name => $values) {
            foreach ((array) $values as $index => $value) {
                header($name . ': ' . $value, $index === 0);
            }
        }
        if (!$headOnly) {
            if ($this->body instanceof Closure) {
                ($this->body)();
            } else {
                echo $this->body;
            }
        }
    }
}
