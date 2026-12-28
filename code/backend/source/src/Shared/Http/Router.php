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

final class Router
{
    /** @var list<array{method: string, pattern: string, handler: callable(Request, array<string,string>): Response}> */
    private array $routes = [];

    /** @param callable(Request, array<string,string>): Response $handler */
    public function add(string $method, string $route, callable $handler): void
    {
        $quoted = preg_quote($route, '~');
        $pattern = preg_replace('/\\\\\{([a-z][a-z0-9_]*)\\\\\}/', '(?P<$1>[^/]+)', $quoted);
        if ($pattern === null) {
            throw new \InvalidArgumentException('Invalid route definition.');
        }
        $this->routes[] = ['method' => strtoupper($method), 'pattern' => '~^' . $pattern . '$~D', 'handler' => $handler];
    }

    public function dispatch(Request $request): Response
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            if (preg_match($route['pattern'], $request->route, $matches) !== 1) {
                continue;
            }
            $allowed[] = $route['method'];
            if ($request->method !== $route['method'] && !($request->method === 'HEAD' && $route['method'] === 'GET')) {
                continue;
            }
            $parameters = [];
            foreach ($matches as $name => $value) {
                if (is_string($name)) {
                    $parameters[$name] = $value;
                }
            }

            return ($route['handler'])($request, $parameters);
        }
        if ($allowed !== []) {
            if (in_array('GET', $allowed, true)) {
                $allowed[] = 'HEAD';
            }
            $allowed = array_unique($allowed);
            sort($allowed);
            throw new HttpException(405, 'method_not_allowed', ['Allow' => implode(', ', $allowed)]);
        }
        throw new HttpException(404, 'not_found');
    }
}
