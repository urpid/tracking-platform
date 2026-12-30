<?php

declare(strict_types=1);

namespace TrackingPlatform\Setup;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Legal\LegalDocumentLoader;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Web\BrowserErrorCatalog;

final class SetupController
{
    /** @var list<string> */
    private const FORM_FIELDS = [
        'environment', 'base_url', 'locale', 'database_host', 'database_port', 'database_name',
        'database_user', 'database_password', 'table_prefix', 'drop_existing_tables', 'operator_email', 'operator_password',
        'operator_password_repeat', 'mail_from', 'terms_accepted', 'privacy_accepted',
        'terms_version', 'privacy_version',
    ];

    public function __construct(private readonly SetupService $setup, private readonly View $view) {}

    public function show(Request $request): Response
    {
        $this->requireOpen();
        $csrf = $request->cookies['tracking_setup_csrf'] ?? '';
        if (!is_string($csrf) || preg_match('/^[0-9a-f]{64}$/D', $csrf) !== 1) {
            $csrf = bin2hex(random_bytes(32));
        }

        return $this->formResponse($request, $this->defaultValues(), null, 200, $csrf);
    }

    public function legalDocument(Request $request, string $locale, string $kind): Response
    {
        $this->requireOpen();
        $targetLocale = $locale === 'en' ? 'en' : 'de';
        $view = $this->view->locale === $targetLocale
            ? $this->view
            : new View($this->setup->serverDirectory() . '/templates', $targetLocale);
        $isTerms = $kind === 'terms';
        $versions = $this->setup->legalVersions();
        $version = $isTerms ? $versions['terms'] : $versions['privacy'];
        $title = $view->text($isTerms ? 'auth.terms_of_use' : 'auth.privacy_policy');
        $sections = LegalDocumentLoader::loadSections($this->setup->serverDirectory(), $targetLocale, $kind, $version);

        return Response::html($view->page(
            $title,
            'auth/legal',
            [
                'title' => $title,
                'version' => $version,
                'sections' => $sections,
                'authenticated' => false,
                'back_url' => $view->route('installer', ['lang' => $targetLocale]),
                'login_url' => '',
                'setup_mode' => true,
            ],
            [
                'public_language_routes' => [
                    'de' => $view->route($isTerms ? 'de/agb' : 'de/datenschutz'),
                    'en' => $view->route($isTerms ? 'en/terms' : 'en/privacy'),
                ],
            ],
        ));
    }

    public function install(Request $request): Response
    {
        $this->requireOpen();
        $input = $this->formInput($request);
        $csrf = $this->csrfToken($request);
        $formToken = $request->form['csrf_token'] ?? '';
        if (!is_string($formToken) || preg_match('/^[0-9a-f]{64}$/D', $formToken) !== 1 || !hash_equals($csrf, $formToken)) {
            return $this->formError($request, $input, new HttpException(403, 'csrf_failed'), $csrf);
        }
        if ($this->hasNonStringFormValue($request)) {
            return $this->formError($request, $input, new HttpException(422, 'invalid_form'), $csrf);
        }
        try {
            $config = $this->setup->install($input);
        } catch (HttpException $error) {
            if ($error->error === 'setup_locked') {
                throw $error;
            }

            return $this->formError($request, $input, $error, $csrf);
        } catch (\Throwable $error) {
            // Do not expose exception text. In particular, PDO messages can contain
            // connection details or parts of submitted credentials.
            error_log('TrackingPlatform setup failed: ' . get_class($error));

            // The catalog keeps this message neutral; the cause is available only to
            // the server log and is never reflected to the browser.
            return $this->formError($request, $input, new HttpException(500, 'setup_failed'), $csrf);
        }

        $loginLocale = ($input['locale'] ?? $this->view->locale) === 'de' ? 'de' : 'en';

        return Response::redirect($this->view->route($loginLocale === 'en' ? 'en/login' : 'de/anmelden'));
    }

    /** @return array<string, string> */
    private function defaultValues(): array
    {
        $legal = $this->setup->legalVersions();

        return [
            'environment' => 'production', 'base_url' => '', 'locale' => $this->view->locale,
            'mail_from' => '', 'database_host' => '', 'database_port' => '3306',
            'database_name' => '', 'database_user' => '', 'database_password' => '',
            'table_prefix' => 'tp_', 'drop_existing_tables' => '1', 'operator_email' => '', 'operator_password' => '',
            'operator_password_repeat' => '', 'terms_accepted' => '', 'privacy_accepted' => '',
            'terms_version' => $legal['terms'], 'privacy_version' => $legal['privacy'],
        ];
    }

    /** @return array<string, string> */
    private function formInput(Request $request): array
    {
        $input = [];
        foreach (self::FORM_FIELDS as $name) {
            $value = $request->form[$name] ?? '';
            $input[$name] = is_string($value) ? $value : '';
        }

        return array_replace($this->defaultValues(), $input);
    }

    private function hasNonStringFormValue(Request $request): bool
    {
        foreach (array_merge(self::FORM_FIELDS, ['csrf_token']) as $name) {
            if (array_key_exists($name, $request->form) && !is_string($request->form[$name])) {
                return true;
            }
        }

        return false;
    }

    private function csrfToken(Request $request): string
    {
        $csrf = $request->cookies['tracking_setup_csrf'] ?? '';
        if (is_string($csrf) && preg_match('/^[0-9a-f]{64}$/D', $csrf) === 1) {
            return $csrf;
        }

        return bin2hex(random_bytes(32));
    }

    /** @param array<string, string> $values */
    private function formError(Request $request, array $values, HttpException $error, string $csrf): Response
    {
        $response = $this->formResponse($request, $values, $error->error, $error->status, $csrf);
        foreach ($error->headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    /** @param array<string, string> $values */
    private function formResponse(Request $request, array $values, ?string $error, int $status, string $csrf): Response
    {
        $defaults = $this->defaultValues();
        $data = [
            'csrf' => $csrf,
            'values' => array_replace($defaults, $values),
            'terms_version' => $defaults['terms_version'],
            'privacy_version' => $defaults['privacy_version'],
            'terms_url' => $this->view->route($this->view->locale === 'en' ? 'en/terms' : 'de/agb'),
            'privacy_url' => $this->view->route($this->view->locale === 'en' ? 'en/privacy' : 'de/datenschutz'),
            'error' => $error === null ? '' : $this->message($error),
        ];
        $response = Response::html($this->view->page(
            $this->view->text('setup.setup'),
            'setup',
            $data,
        ), $status);

        return $response->withHeader('Set-Cookie', $this->csrfCookie($request, $csrf));
    }

    private function csrfCookie(Request $request, string $csrf): string
    {
        $path = str_replace('\\', '/', dirname($request->scriptPath));
        if (!str_starts_with($path, '/') || strpbrk($path, "\r\n\0;") !== false) {
            throw new HttpException(400, 'invalid_request');
        }
        $cookie = 'tracking_setup_csrf=' . $csrf . '; Path=' . rtrim($path, '/') . '/; HttpOnly; SameSite=Strict';
        if ($request->secureTransport) {
            $cookie .= '; Secure';
        }

        return $cookie;
    }

    private function message(string $reason): string
    {
        return BrowserErrorCatalog::message($this->view, $reason);
    }

    private function requireOpen(): void
    {
        if ($this->setup->isInstalled()) {
            throw new HttpException(403, 'setup_locked');
        }
    }
}
