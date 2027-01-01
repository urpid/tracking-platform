<?php

declare(strict_types=1);

namespace TrackingPlatform\Auth;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use JsonException;
use TrackingPlatform\Shared\Config\ApplicationConfig;
use TrackingPlatform\Shared\Config\LegalConfig;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Http\LocaleNegotiator;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Http\UrlGenerator;
use TrackingPlatform\Shared\Legal\LegalDocumentLoader;

final class AppQuickAuthController
{
    private const MAX_BODY_BYTES = 16384;
    private const MIN_PASSWORD_LENGTH = 8;

    public function __construct(
        private readonly AppQuickAuthService $quickAuth,
        private readonly SessionService $sessions,
        private readonly ApplicationConfig $application,
        private readonly LegalConfig $legal,
        private readonly SessionConfig $sessionConfiguration,
        private readonly string $configDirectory,
    ) {}

    public function registerRoutes(Router $router): void
    {
        $router->add('GET', 'api/v1/app/setup-info', fn(Request $request, array $parameters): Response => $this->setupInfo($request));
        $router->add('POST', 'api/v1/app/quick-auth', fn(Request $request, array $parameters): Response => $this->quickAuth($request));
    }

    private function setupInfo(Request $request): Response
    {
        $queryLocale = $request->query['lang'] ?? null;
        $locale = is_string($queryLocale) && in_array($queryLocale, ['de', 'en'], true)
            ? $queryLocale
            : (new LocaleNegotiator())->choose($request, $this->application->localeDefault);
        $urls = new UrlGenerator($this->application->baseUrl);
        $hasImprint = LegalDocumentLoader::hasImprint($this->configDirectory);

        return Response::json([
            'success' => true,
            'locale' => $locale,
            'terms_version' => $this->legal->termsVersion,
            'privacy_version' => $this->legal->privacyVersion,
            'terms_url' => $urls->route($locale === 'de' ? 'de/agb' : 'en/terms'),
            'privacy_url' => $urls->route($locale === 'de' ? 'de/datenschutz' : 'en/privacy'),
            'imprint_url' => $hasImprint ? $urls->route($locale === 'de' ? 'de/impressum' : 'en/imprint') : null,
            'min_password_length' => self::MIN_PASSWORD_LENGTH,
        ], 200)->withHeader('Cache-Control', 'private, no-store');
    }

    private function quickAuth(Request $request): Response
    {
        $rawBody = $request->body(self::MAX_BODY_BYTES);
        try {
            $decoded = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->errorResponse('invalid_json', 400);
        }
        if (!is_array($decoded)) {
            return $this->errorResponse('invalid_json', 400);
        }

        $email = $decoded['email'] ?? null;
        $password = $decoded['password'] ?? null;
        $acceptedLegal = $decoded['accepted_legal'] ?? false;
        $termsVersion = $decoded['terms_version'] ?? null;
        $privacyVersion = $decoded['privacy_version'] ?? null;
        $locale = $decoded['locale'] ?? null;
        $deviceToken = $decoded['device_token'] ?? null;
        $deviceName = $decoded['device_name'] ?? null;
        if (
            !is_string($email)
            || !is_string($password)
            || !is_bool($acceptedLegal)
            || !is_string($termsVersion)
            || !is_string($privacyVersion)
            || !is_string($locale)
            || !is_string($deviceToken)
            || ($deviceName !== null && !is_string($deviceName))
        ) {
            return $this->errorResponse('invalid_request', 400);
        }

        try {
            $result = $this->quickAuth->quickAuth(
                $email,
                $password,
                $acceptedLegal,
                $termsVersion,
                $privacyVersion,
                $locale,
                $deviceToken,
                $deviceName,
                $request->remoteAddress,
            );
        } catch (AuthException $exception) {
            $status = match ($exception->reason) {
                'email', 'password_length', 'invalid_token', 'invalid_device_name', 'legal_consent_required', 'disposable_email', 'device_limit', 'locale' => 422,
                'invalid_credentials' => 401,
                'token_already_registered', 'email_exists' => 409,
                'login_rate_limit', 'registration_rate_limit' => 429,
                'mail_delivery' => 503,
                default => 400,
            };
            $extra = $exception->reason === 'legal_consent_required'
                ? ['terms_version' => $this->legal->termsVersion, 'privacy_version' => $this->legal->privacyVersion]
                : [];
            $response = $this->errorResponse($exception->reason, $status, $extra);
            if ($status === 429 && $exception->retryAfter !== null) {
                $response = $response->withHeader('Retry-After', (string) max(1, $exception->retryAfter));
            }
            return $response;
        }

        $credentials = $result['session'];
        $device = $result['device'];
        $cookie = $this->sessions->cookie($credentials->token);
        $httpStatus = $result['status'] === 'active' ? 200 : 201;

        return Response::json([
            'success' => true,
            'status' => $result['status'],
            'device' => [
                'id' => $device->publicId,
                'name' => $device->name,
            ],
            'session' => [
                'cookie_name' => $cookie['name'],
                'cookie_value' => $cookie['value'],
                'activity_cookie_name' => $this->sessions->activityCookieName(),
                'activity_cookie_value' => $this->sessions->activityCookie($credentials->token),
                'activity_max_age' => $this->sessionConfiguration->idleTimeoutSeconds,
                'cookie_path' => $cookie['path'],
                'secure' => $cookie['secure'],
                'httponly' => $cookie['httponly'],
                'samesite' => $this->sessionConfiguration->cookieSameSite,
            ],
        ], $httpStatus)->withHeader('Cache-Control', 'private, no-store');
    }

    /** @param array<string, mixed> $extra */
    private function errorResponse(string $error, int $status, array $extra = []): Response
    {
        return Response::json(['success' => false, 'error' => $error] + $extra, $status)
            ->withHeader('Cache-Control', 'private, no-store');
    }
}
