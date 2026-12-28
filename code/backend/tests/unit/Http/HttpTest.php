<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Http\UrlGenerator;

final class HttpTest extends TestCase
{
    public function testQueryRouteCapturesOneSegmentWithoutRewrites(): void
    {
        $router = new Router();
        $router->add('POST', 'api/v1/commands/{command_id}/result', static fn(Request $request, array $parameters): Response => Response::json($parameters));
        $response = $router->dispatch(new Request('POST', 'api/v1/commands/cmd_ab/result'));
        self::assertSame('{"command_id":"cmd_ab"}', $response->body);
        self::assertSame(200, $response->status);
        $this->expectException(HttpException::class);
        $router->dispatch(new Request('POST', 'api/v1/commands/cmd_ab/extra/result'));
    }

    public function testWrongMethodCannotCallMutationHandler(): void
    {
        $called = false;
        $router = new Router();
        $router->add('POST', 'de/abmelden', static function () use (&$called): Response {
            $called = true;

            return Response::json(['success' => true]);
        });
        try {
            $router->dispatch(new Request('GET', 'de/abmelden'));
            self::fail('GET must not run a state change.');
        } catch (HttpException $error) {
            self::assertSame(405, $error->status);
            self::assertSame('POST', $error->headers['Allow']);
            self::assertFalse($called);
        }
    }

    public function testRouteTreatsLiteralRegexCharactersAsLiterals(): void
    {
        $router = new Router();
        $router->add('GET', 'file.json', static fn(): Response => Response::html('ok'));
        self::assertSame('ok', $router->dispatch(new Request('GET', 'file.json'))->body);
        $this->expectException(HttpException::class);
        $router->dispatch(new Request('GET', 'fileXjson'));
    }

    public function testBodyLimitIsBasedOnActualBytes(): void
    {
        $request = new Request('POST', 'api/v1/positions', ['content-length' => '1'], rawBody: str_repeat('x', 101));
        try {
            $request->body(100);
            self::fail('Actual oversized body must be rejected.');
        } catch (HttpException $error) {
            self::assertSame(413, $error->status);
        }
        $this->expectException(HttpException::class);
        $request->body(1000);
    }

    public function testJsonContentTypeAllowsParametersButRejectsSuffixes(): void
    {
        (new Request('POST', '', ['content-type' => 'Application/JSON; charset=utf-8']))->requireJsonContentType();
        try {
            (new Request('POST', '', ['content-type' => 'application/problem+json']))->requireJsonContentType();
            self::fail('Only application/json is supported.');
        } catch (HttpException $error) {
            self::assertSame(415, $error->status);
        }
    }

    public function testLargestIntegerBodyLimitDoesNotOverflowDuringLazyRead(): void
    {
        $request = new Request('POST', 'api/v1/positions', rawBody: null);
        self::assertSame('', $request->body(PHP_INT_MAX));
    }

    public function testUrlsKeepSecretsInFragmentsAndRespectSubdirectories(): void
    {
        $urls = new UrlGenerator('https://example.invalid/tracker');
        $link = $urls->actionLink('de/email-bestaetigen', 'secret_token');
        self::assertSame('https://example.invalid/tracker/index.php?route=de%2Femail-bestaetigen#secret_token', $link);
        self::assertSame('route=de%2Femail-bestaetigen', parse_url($link, PHP_URL_QUERY));
        self::assertSame('secret_token', parse_url($link, PHP_URL_FRAGMENT));
    }

    public function testResponseRejectsHeaderInjection(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Response::redirect("/index.php\r\nSet-Cookie: injected=1");
    }

    public function testUnknownRouteIs404(): void
    {
        try {
            (new Router())->dispatch(new Request('GET', 'missing'));
            self::fail('Unknown route must not resolve.');
        } catch (HttpException $error) {
            self::assertSame(404, $error->status);
        }
    }

    public function testHttpsDetectionUsesServerTransportRatherThanUntrustedProxyHeaders(): void
    {
        $server = $_SERVER;
        $query = $_GET;
        try {
            $_GET = [];
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
            $_SERVER['HTTPS'] = 'off';
            self::assertFalse(Request::fromGlobals()->secureTransport);
            $_SERVER['HTTPS'] = 'on';
            self::assertTrue(Request::fromGlobals()->secureTransport);
        } finally {
            $_SERVER = $server;
            $_GET = $query;
        }
    }
}
