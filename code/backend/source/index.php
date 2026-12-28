<?php

declare(strict_types=1);

use TrackingPlatform\Application;
use TrackingPlatform\Shared\I18n\Translator;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\LocaleNegotiator;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Web\BrowserErrorCatalog;

ini_set('display_errors', '0');
date_default_timezone_set('UTC');
require_once __DIR__ . '/update-bootstrap.php';
$runtimeDirectory = TrackingPlatformUpdateRuntime::enter(__DIR__);
require_once $runtimeDirectory . '/src/Shared/I18n/Translator.php';
if (PHP_INT_SIZE !== 8) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: private, no-store');
    echo Translator::translate('bootstrap.php_64bit', 'de') . ' / ' . Translator::translate('bootstrap.php_64bit', 'en');
    exit;
}
if (!is_file($runtimeDirectory . '/vendor/autoload.php')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: private, no-store');
    header('Retry-After: 60');
    echo Translator::translate('bootstrap.incomplete_upload', 'de') . ' / ' . Translator::translate('bootstrap.incomplete_upload', 'en');
    exit;
}
require $runtimeDirectory . '/vendor/autoload.php';

$request = null;
try {
    $request = Request::fromGlobals();
    $response = (new Application($runtimeDirectory, installationDirectory: __DIR__))->handle($request);
} catch (Throwable $error) {
    $status = $error instanceof HttpException ? $error->status : 500;
    $errorCode = $error instanceof HttpException ? $error->error : 'internal_error';
    $requestReference = null;
    $unexpected = !($error instanceof HttpException) || ($status >= 500 && in_array($errorCode, ['internal_error', 'request_failed'], true));
    $databaseReason = null;
    if ($unexpected) {
        try {
            $requestReference = 'req_' . bin2hex(random_bytes(8));
        } catch (Throwable) {
            $requestReference = 'req_' . substr(hash('sha256', (string) microtime(true)), 0, 16);
        }
        $sqlState = 'none';
        $driverCode = 'none';
        if ($error instanceof \PDOException && is_array($error->errorInfo)) {
            $sqlStateValue = $error->errorInfo[0] ?? null;
            $driverCodeValue = $error->errorInfo[1] ?? null;
            if (is_string($sqlStateValue) && preg_match('/\A[A-Z0-9]{5}\z/D', $sqlStateValue) === 1) {
                $sqlState = $sqlStateValue;
            }
            if (is_int($driverCodeValue) || (is_string($driverCodeValue) && ctype_digit($driverCodeValue))) {
                $driverCode = (string) $driverCodeValue;
                $databaseReason = match ((int) $driverCodeValue) {
                    1044, 1045, 1142, 1698 => 'database_access_denied',
                    1049 => 'database_missing',
                    2002, 2003, 2005, 2006, 2013 => 'database_connection',
                    default => null,
                };
            }
        }
        $exceptionCode = $error->getCode();
        $exceptionCodeText = is_int($exceptionCode) || (is_string($exceptionCode) && ctype_digit($exceptionCode)) ? (string) $exceptionCode : 'none';
        $sourceFile = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($error->getFile()));
        $sourceFile = is_string($sourceFile) && $sourceFile !== '' ? $sourceFile : 'unknown';
        $sourceLine = $error->getLine() > 0 ? (string) $error->getLine() : 'unknown';
        error_log('TrackingPlatform request failed reference=' . $requestReference
            . ' class=' . get_class($error)
            . ' file=' . $sourceFile
            . ' line=' . $sourceLine
            . ' sqlstate=' . $sqlState
            . ' driver_code=' . $driverCode
            . ' code=' . $exceptionCodeText);
    }
    if ($request?->isApi()) {
        $response = Response::json(['success' => false, 'error' => $errorCode], $status);
    } else {
        $locale = $request === null ? 'en' : (new LocaleNegotiator())->choose($request);
        $view = new View($runtimeDirectory . '/templates', $locale);
        $message = $unexpected
            ? ($databaseReason === null
                ? BrowserErrorCatalog::serverFailure($view, $requestReference ?? 'unbekannt')
                : BrowserErrorCatalog::databaseFailure($view, $databaseReason, $requestReference ?? 'unbekannt'))
            : BrowserErrorCatalog::message($view, $errorCode);
        $response = Response::html($view->page('Tracking Platform', 'error', ['status' => $status, 'message' => $message]), $status);
    }
    if ($error instanceof HttpException) {
        foreach ($error->headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }
    }
    if ($requestReference !== null) {
        $response = $response->withHeader('X-Request-ID', $requestReference);
    }
}
// XHR exposes the final URL but cannot distinguish a 303 back to the same URL.
if ($request !== null && !$request->isApi() && $request->header('x-requested-with') === 'XMLHttpRequest') {
    $response = $response->withHeader('X-Tracking-Request-Method', $request->method);
}
$response->send($request?->method === 'HEAD');
