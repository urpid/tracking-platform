<?php

declare(strict_types=1);

namespace TrackingPlatform\Web;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\SessionRecord;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\View\View;

abstract class AuthenticatedController
{
    public function __construct(
        protected readonly SessionService $sessions,
        protected readonly CsrfService $csrf,
        protected readonly SessionConfig $sessionConfiguration,
        protected readonly string $templateDirectory,
    ) {}

    /** @return array{raw: string, record: SessionRecord}|null */
    protected function session(Request $request): ?array
    {
        $raw = $request->cookies[$this->sessionConfiguration->cookieName] ?? null;
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $activity = $request->cookies[$this->sessions->activityCookieName()] ?? null;
        $record = $this->sessions->authenticate($raw, is_string($activity) ? $activity : null);
        return $record === null ? null : ['raw' => $raw, 'record' => $record];
    }

    protected function requireCsrf(Request $request, string $sessionToken): void
    {
        $submitted = $request->header('x-csrf-token') ?? $request->formString('csrf_token');
        if (!$this->csrf->validate($sessionToken, $submitted)) {
            throw new HttpException(403, 'csrf');
        }
    }

    /**
     * @param array{raw: string, record: SessionRecord} $session
     * @param array<string, mixed> $data
     */
    protected function authenticatedPage(View $view, string $title, string $template, array $data, string $locale, array $session, bool $operator): string
    {
        return $view->page($title, $template, $data, [
            'authenticated' => true,
            'operator' => $operator,
            'csrf' => $this->csrf->issue($session['raw']),
            'logout_action' => $view->route($locale === 'en' ? 'en/logout' : 'de/abmelden'),
        ]);
    }

    protected function browserError(View $view, string $reason): string
    {
        return BrowserErrorCatalog::message($view, $reason);
    }
}
