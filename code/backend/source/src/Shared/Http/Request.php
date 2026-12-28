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

final class Request
{
    private bool $bodyTruncated = false;

    /**
     * @param array<string, string> $headers Lowercase header names.
     * @param array<array-key, mixed> $query PHP preserves numeric keys in request arrays.
     * @param array<array-key, mixed> $form
     * @param array<array-key, mixed> $cookies
     * @param array<array-key, mixed> $files
     */
    public function __construct(
        public readonly string $method,
        public readonly string $route,
        public readonly array $headers = [],
        public readonly array $query = [],
        public readonly array $form = [],
        public readonly array $cookies = [],
        public readonly array $files = [],
        public readonly string $remoteAddress = '127.0.0.1',
        public readonly string $scriptPath = '/index.php',
        private ?string $rawBody = '',
        public readonly bool $secureTransport = false,
    ) {
        if (str_contains($route, "\0") || !mb_check_encoding($route, 'UTF-8') || strlen($route) > 2048) {
            throw new HttpException(400, 'invalid_route');
        }
    }

    public static function fromGlobals(): self
    {
        $route = $_GET['route'] ?? '';
        if (!is_string($route)) {
            throw new HttpException(400, 'invalid_route');
        }
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }
        // Apache can expose Bearer headers here without adding HTTP_AUTHORIZATION
        // to $_SERVER. Reading the native headers requires no .htaccess directive.
        if (function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $headers[strtolower($name)] = $value;
                }
            }
        }
        // Some CGI configurations expose Authorization without the HTTP_ prefix.
        if (!isset($headers['authorization']) && is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null)) {
            $headers['authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        return new self(
            strtoupper(self::serverString('REQUEST_METHOD', 'GET')),
            $route,
            $headers,
            $_GET,
            $_POST,
            $_COOKIE,
            $_FILES,
            self::serverString('REMOTE_ADDR', ''),
            self::serverString('SCRIPT_NAME', '/index.php'),
            null,
            !in_array(strtolower(self::serverString('HTTPS', '')), ['', 'off', '0'], true),
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function body(int $maximumBytes): string
    {
        if ($maximumBytes < 1) {
            throw new \InvalidArgumentException('The request size limit must be positive.');
        }
        if ($this->bodyTruncated) {
            throw new HttpException(413, 'request_too_large');
        }
        if ($this->rawBody === null) {
            $stream = fopen('php://input', 'rb');
            if ($stream === false) {
                throw new HttpException(400, 'unreadable_request');
            }
            try {
                $body = stream_get_contents($stream, $maximumBytes === PHP_INT_MAX ? PHP_INT_MAX : $maximumBytes + 1);
            } finally {
                fclose($stream);
            }
            if ($body === false) {
                throw new HttpException(400, 'unreadable_request');
            }
            $this->rawBody = $body;
        }
        if (strlen($this->rawBody) > $maximumBytes) {
            $this->bodyTruncated = true;
            throw new HttpException(413, 'request_too_large');
        }

        return $this->rawBody;
    }

    public function requireJsonContentType(): void
    {
        $type = strtolower(trim(explode(';', $this->header('content-type') ?? '', 2)[0]));
        if ($type !== 'application/json') {
            throw new HttpException(415, 'unsupported_media_type');
        }
    }

    public function isApi(): bool
    {
        return str_starts_with($this->route, 'api/');
    }

    public function formString(string $name): string
    {
        $value = $this->form[$name] ?? '';
        if (!is_string($value)) {
            throw new HttpException(422, 'invalid_form');
        }

        return $value;
    }

    private static function serverString(string $name, string $default): string
    {
        $value = $_SERVER[$name] ?? $default;

        return is_string($value) ? $value : $default;
    }
}
