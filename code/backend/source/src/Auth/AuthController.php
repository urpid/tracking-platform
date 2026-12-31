<?php

declare(strict_types=1);

namespace TrackingPlatform\Auth;

use TrackingPlatform\Shared\I18n\Translator;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use DateTimeZone;
use TrackingPlatform\Shared\Config\ApplicationConfig;
use TrackingPlatform\Shared\Config\LegalConfig;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Legal\LegalDocumentLoader;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Time\Clock;
use TrackingPlatform\Shared\Time\SystemClock;
use TrackingPlatform\Shared\View\View;

final class AuthController
{
    private const FORM_CSRF_COOKIE = 'tracking_form_csrf';
    private const LOCALE_COOKIE = 'tracking_locale';

    public function __construct(
        private readonly AccountService $accounts,
        private readonly SessionService $sessions,
        private readonly CsrfService $csrf,
        private readonly TokenService $tokens,
        private readonly string $formSigningKey,
        private readonly ApplicationConfig $application,
        private readonly LegalConfig $legal,
        private readonly SessionConfig $sessionConfiguration,
        private readonly string $templateDirectory,
        private readonly Clock $clock = new SystemClock(),
        private readonly bool $maintenance = false,
    ) {
        if (!in_array('de', $this->application->localesSupported, true) || !in_array('en', $this->application->localesSupported, true)) {
            throw new AuthException('locale');
        }
        if (strlen($this->formSigningKey) < 32) {
            throw new AuthException('form_signing_key');
        }
        $this->cookiePath = $this->normalizeCookiePath(parse_url($this->application->baseUrl, PHP_URL_PATH));
    }

    private readonly string $cookiePath;

    public function registerRoutes(Router $router): void
    {
        $this->localeRoutes($router, 'de', [
            'register' => 'de/registrieren',
            'login' => 'de/anmelden',
            'logout' => 'de/abmelden',
            'verify' => 'de/email-bestaetigen',
            'resend_verification' => 'de/bestaetigungslink-anfordern',
            'forgot' => 'de/passwort-vergessen',
            'reset' => 'de/passwort-zuruecksetzen',
            'email_change' => 'de/email-aenderung-bestaetigen',
            'account' => 'de/konto',
            'terms' => 'de/agb',
            'privacy' => 'de/datenschutz',
            'imprint' => 'de/impressum',
        ]);
        $this->localeRoutes($router, 'en', [
            'register' => 'en/register',
            'login' => 'en/login',
            'logout' => 'en/logout',
            'verify' => 'en/verify-email',
            'resend_verification' => 'en/resend-verification',
            'forgot' => 'en/forgot-password',
            'reset' => 'en/reset-password',
            'email_change' => 'en/confirm-email-change',
            'account' => 'en/account',
            'terms' => 'en/terms',
            'privacy' => 'en/privacy',
            'imprint' => 'en/imprint',
        ]);
    }

    /** @param array<string, string> $routes */
    private function localeRoutes(Router $router, string $locale, array $routes): void
    {
        $router->add('GET', $routes['register'], fn(Request $request, array $parameters): Response => $this->register($request, $locale));
        $router->add('POST', $routes['register'], fn(Request $request, array $parameters): Response => $this->register($request, $locale));
        $router->add('GET', $routes['login'], fn(Request $request, array $parameters): Response => $this->login($request, $locale));
        $router->add('POST', $routes['login'], fn(Request $request, array $parameters): Response => $this->login($request, $locale));
        $router->add('GET', $routes['logout'], fn(Request $request, array $parameters): Response => $this->logout($request, $locale));
        $router->add('POST', $routes['logout'], fn(Request $request, array $parameters): Response => $this->logout($request, $locale));
        $router->add('GET', $routes['verify'], fn(Request $request, array $parameters): Response => $this->verify($request, $locale));
        $router->add('POST', $routes['verify'], fn(Request $request, array $parameters): Response => $this->verify($request, $locale));
        $router->add('GET', $routes['resend_verification'], fn(Request $request, array $parameters): Response => $this->resendVerification($request, $locale));
        $router->add('POST', $routes['resend_verification'], fn(Request $request, array $parameters): Response => $this->resendVerification($request, $locale));
        $router->add('GET', $routes['forgot'], fn(Request $request, array $parameters): Response => $this->forgot($request, $locale));
        $router->add('POST', $routes['forgot'], fn(Request $request, array $parameters): Response => $this->forgot($request, $locale));
        $router->add('GET', $routes['reset'], fn(Request $request, array $parameters): Response => $this->reset($request, $locale));
        $router->add('POST', $routes['reset'], fn(Request $request, array $parameters): Response => $this->reset($request, $locale));
        $router->add('GET', $routes['email_change'], fn(Request $request, array $parameters): Response => $this->emailChange($request, $locale));
        $router->add('POST', $routes['email_change'], fn(Request $request, array $parameters): Response => $this->emailChange($request, $locale));
        $router->add('GET', $routes['account'], fn(Request $request, array $parameters): Response => $this->account($request, $locale));
        $router->add('POST', $routes['account'], fn(Request $request, array $parameters): Response => $this->account($request, $locale));
        $router->add('GET', $routes['terms'], fn(Request $request, array $parameters): Response => $this->legalDocument($request, $locale, 'terms'));
        $router->add('GET', $routes['privacy'], fn(Request $request, array $parameters): Response => $this->legalDocument($request, $locale, 'privacy'));
        $router->add('GET', $routes['imprint'], fn(Request $request, array $parameters): Response => $this->legalDocument($request, $locale, 'imprint'));
    }

    private function register(Request $request, string $locale): Response
    {
        $form = $this->preloginForm($request);
        $errors = [];
        $values = ['email' => ''];
        $status = 200;
        $headers = [];
        if ($request->method === 'POST') {
            $values['email'] = $this->formValue($request, 'email');
            try {
                $this->validatePreloginForm($request, $form['token']);
                if ($this->formValue($request, 'terms_accepted') !== '1' || $this->formValue($request, 'privacy_accepted') !== '1') {
                    throw new AuthException('legal_consent');
                }
                $this->accounts->register(
                    $values['email'],
                    $this->formValue($request, 'password'),
                    $this->formValue($request, 'password_confirmation'),
                    $this->formValue($request, 'terms_version'),
                    $this->formValue($request, 'privacy_version'),
                    $locale,
                    'browser',
                    $request->remoteAddress,
                    $this->parseFormIssuedAt($this->formValue($request, 'form_issued_at'), $form['token']),
                    $this->formValue($request, 'website'),
                );
                return $this->withCommonCookies(Response::redirect($this->view($locale)->route($this->routeFor($locale, 'login'), ['registered' => '1'])), $locale, []);
            } catch (AuthException $exception) {
                $errors[] = $this->message($exception->reason, $locale);
                if ($exception->reason === 'csrf' || $exception->reason === 'csrf_session') {
                    $status = 403;
                } elseif ($exception->reason === 'registration_rate_limit' && $exception->retryAfter !== null) {
                    $status = 429;
                    $headers['Retry-After'] = (string) $exception->retryAfter;
                }
            }
        }

        $view = $this->view($locale);
        return $this->renderForm($locale, $this->text($locale, 'auth.register'), 'auth/register', [
            'csrf' => $form['token'],
            'form_issued_at' => $form['form_issued_at'],
            'terms_version' => $this->accountsLegalVersion('terms'),
            'privacy_version' => $this->accountsLegalVersion('privacy'),
            'terms_url' => $view->route($this->routeFor($locale, 'terms')),
            'privacy_url' => $view->route($this->routeFor($locale, 'privacy')),
            'values' => $values,
            'errors' => $errors,
            'action' => $view->route($this->routeFor($locale, 'register')),
        ], [$form['cookie']], $status, $headers);
    }

    private function resendVerification(Request $request, string $locale): Response
    {
        $form = $this->preloginForm($request);
        $errors = [];
        $status = 200;
        if ($request->method === 'POST') {
            try {
                $this->validatePreloginForm($request, $form['token']);
                $this->accounts->resendVerification($this->formValue($request, 'email'), $locale, 'browser');
                return $this->withCommonCookies(Response::redirect($this->view($locale)->route($this->routeFor($locale, 'login'), ['verification_requested' => '1'])), $locale, []);
            } catch (AuthException $exception) {
                $errors[] = $this->message($exception->reason, $locale);
                if ($exception->reason === 'csrf' || $exception->reason === 'csrf_session') {
                    $status = 403;
                }
            }
        }
        return $this->renderForm($locale, $this->text($locale, 'auth.request_another_verification_link'), 'auth/resend-verification', [
            'csrf' => $form['token'],
            'form_issued_at' => $form['form_issued_at'],
            'values' => ['email' => $this->formValue($request, 'email')],
            'errors' => $errors,
            'action' => $this->view($locale)->route($this->routeFor($locale, 'resend_verification')),
        ], [$form['cookie']], $status);
    }

    private function login(Request $request, string $locale): Response
    {
        $hasAccountNoticeQuery = ($request->query['deleted'] ?? null) === '1'
            || ($request->query['password_changed'] ?? null) === '1'
            || ($request->query['email_changed'] ?? null) === '1';
        if ($request->method === 'GET' && !$hasAccountNoticeQuery) {
            $existingSession = $this->session($request);
            if ($existingSession !== null) {
                $target = !$this->maintenance && $this->accounts->hasCurrentLegalConsent($existingSession['record']->userId) ? 'devices' : 'account';
                return $this->withSessionCookies(
                    Response::redirect($this->view($locale)->route($this->routeFor($locale, $target))),
                    $locale,
                    $existingSession['raw'],
                    [],
                );
            }
        }
        $form = $this->preloginForm($request);
        $errors = [];
        $values = ['email' => ''];
        $status = 200;
        if ($request->method === 'POST') {
            $values['email'] = $this->formValue($request, 'email');
            try {
                $this->validatePreloginForm($request, $form['token']);
                $result = $this->accounts->login($values['email'], $this->formValue($request, 'password'), $request->remoteAddress);
                $sessionValue = $result['session'] ?? null;
                $userId = $result['user_id'] ?? null;
                if (($result['success'] ?? false) !== true || !($sessionValue instanceof SessionCredentials) || !is_int($userId)) {
                    throw new AuthException('login_failed');
                }
                $credentials = $sessionValue;
                $target = !$this->maintenance && $this->accounts->hasCurrentLegalConsent($userId) ? 'devices' : 'account';
                $response = Response::redirect($this->view($locale)->route($this->routeFor($locale, $target)));
                return $this->withCommonCookies($response, $locale, [$this->sessionCookie($credentials->token), $this->activityCookie($credentials->token)]);
            } catch (AuthException $exception) {
                $errors[] = $this->message($exception->reason, $locale);
                if ($exception->reason === 'csrf' || $exception->reason === 'csrf_session') {
                    $status = 403;
                }
            }
        }

        $rawSessionCookie = $request->cookies[$this->sessionConfiguration->cookieName] ?? null;
        $pendingVerificationSession = is_string($rawSessionCookie) && $rawSessionCookie !== ''
            && $this->sessions->isPendingVerificationSession($rawSessionCookie);

        return $this->renderForm($locale, $this->text($locale, 'auth.sign_in'), 'auth/login', [
            'csrf' => $form['token'],
            'form_issued_at' => $form['form_issued_at'],
            'values' => $values,
            'errors' => $errors,
            'notice' => match (true) {
                ($request->query['registered'] ?? null) === '1' => $this->text($locale, 'auth.account_created_please_verify_your_email_address_using_the_link'),
                ($request->query['verification_requested'] ?? null) === '1' => $this->text($locale, 'auth.if_an_unverified_registration_exists_a_new_verification_link_has'),
                ($request->query['verified'] ?? null) === '1' => $this->text($locale, 'auth.email_address_verified_you_can_now_sign_in'),
                ($request->query['reset_requested'] ?? null) === '1' => $this->text($locale, 'auth.if_a_matching_account_exists_a_password_reset_link_has'),
                ($request->query['password_changed'] ?? null) === '1' => $this->text($locale, 'auth.password_changed_please_sign_in_again'),
                ($request->query['email_changed'] ?? null) === '1' => $this->text($locale, 'auth.email_address_changed_please_sign_in_with_your_new_address'),
                ($request->query['deleted'] ?? null) === '1' => $this->text($locale, 'auth.the_account_has_been_deleted'),
                $pendingVerificationSession => $this->text($locale, 'auth.account_pending_verification_auto_login'),
                default => '',
            },
            'action' => $this->view($locale)->route($this->routeFor($locale, 'login')),
        ], [$form['cookie']], $status);
    }

    private function logout(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($this->routeFor($locale, 'login')));
        }
        if ($request->method === 'GET') {
            return $this->withSessionCookies($this->renderPage($locale, $this->text($locale, 'auth.sign_out'), 'auth/logout', [
                'csrf' => $this->csrf->issue($session['raw']),
                'action' => $this->view($locale)->route($this->routeFor($locale, 'logout')),
            ], $this->authenticatedLayout($locale, $session)), $locale, $session['raw'], []);
        }

        try {
            $this->validateSessionCsrf($request, $session['raw']);
            $this->accounts->logout($session['record']);
            return $this->withCommonCookies(
                Response::redirect($this->view($locale)->route($this->routeFor($locale, 'login'))),
                $locale,
                [$this->clearSessionCookie(), $this->clearActivityCookie()],
            );
        } catch (AuthException $exception) {
            $status = ($exception->reason === 'csrf' || $exception->reason === 'csrf_session') ? 403 : 200;
            return $this->withSessionCookies($this->renderPage($locale, $this->text($locale, 'auth.sign_out'), 'auth/logout', [
                'csrf' => $this->csrf->issue($session['raw']),
                'action' => $this->view($locale)->route($this->routeFor($locale, 'logout')),
                'errors' => [$this->message($exception->reason, $locale)],
            ], $this->authenticatedLayout($locale, $session), $status), $locale, $session['raw'], []);
        }
    }

    private function verify(Request $request, string $locale): Response
    {
        $form = $this->preloginForm($request);
        $errors = [];
        $status = 200;
        if ($request->method === 'POST') {
            try {
                $this->validatePreloginForm($request, $form['token']);
                $this->accounts->verifyEmail($this->formValue($request, 'token'));
                return $this->withCommonCookies(Response::redirect($this->view($locale)->route($this->routeFor($locale, 'login'), ['verified' => '1'])), $locale, []);
            } catch (AuthException $exception) {
                $errors[] = $this->message($exception->reason, $locale);
                if ($exception->reason === 'csrf' || $exception->reason === 'csrf_session') {
                    $status = 403;
                }
            }
        }

        return $this->renderForm($locale, $this->text($locale, 'auth.verify_email'), 'auth/action', [
            'csrf' => $form['token'],
            'form_issued_at' => $form['form_issued_at'],
            'fragment' => true,
            'action_kind' => 'verify',
            'values' => [],
            'errors' => $errors,
            'action' => $this->view($locale)->route($this->routeFor($locale, 'verify')),
        ], [$form['cookie']], $status);
    }

    private function forgot(Request $request, string $locale): Response
    {
        $form = $this->preloginForm($request);
        $errors = [];
        $status = 200;
        $headers = [];
        if ($request->method === 'POST') {
            try {
                $this->validatePreloginForm($request, $form['token']);
                $this->accounts->requestPasswordReset($this->formValue($request, 'email'), $request->remoteAddress, $locale);
                return $this->withCommonCookies(Response::redirect($this->view($locale)->route($this->routeFor($locale, 'login'), ['reset_requested' => '1'])), $locale, []);
            } catch (AuthException $exception) {
                $errors[] = $this->message($exception->reason, $locale);
                if ($exception->reason === 'csrf' || $exception->reason === 'csrf_session') {
                    $status = 403;
                } elseif ($exception->reason === 'password_reset_rate_limit' && $exception->retryAfter !== null) {
                    $status = 429;
                    $headers['Retry-After'] = (string) $exception->retryAfter;
                }
            }
        }

        return $this->renderForm($locale, $this->text($locale, 'auth.forgot_password'), 'auth/forgot', [
            'csrf' => $form['token'],
            'form_issued_at' => $form['form_issued_at'],
            'values' => ['email' => $this->formValue($request, 'email')],
            'errors' => $errors,
            'action' => $this->view($locale)->route($this->routeFor($locale, 'forgot')),
        ], [$form['cookie']], $status, $headers);
    }

    private function reset(Request $request, string $locale): Response
    {
        $form = $this->preloginForm($request);
        $errors = [];
        $status = 200;
        if ($request->method === 'POST') {
            try {
                $this->validatePreloginForm($request, $form['token']);
                $this->accounts->resetPassword($this->formValue($request, 'token'), $this->formValue($request, 'password'), $this->formValue($request, 'password_confirmation'));
                return $this->withCommonCookies(Response::redirect($this->view($locale)->route($this->routeFor($locale, 'login'), ['password_changed' => '1'])), $locale, []);
            } catch (AuthException $exception) {
                $errors[] = $this->message($exception->reason, $locale);
                if ($exception->reason === 'csrf' || $exception->reason === 'csrf_session') {
                    $status = 403;
                }
            }
        }

        return $this->renderForm($locale, $this->text($locale, 'auth.reset_password'), 'auth/action', [
            'csrf' => $form['token'],
            'form_issued_at' => $form['form_issued_at'],
            'fragment' => true,
            'action_kind' => 'reset',
            'values' => [],
            'errors' => $errors,
            'action' => $this->view($locale)->route($this->routeFor($locale, 'reset')),
        ], [$form['cookie']], $status);
    }

    private function emailChange(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        $form = $this->preloginForm($request);
        $errors = [];
        $status = 200;
        if ($request->method === 'POST') {
            try {
                if ($session !== null) {
                    $this->validateSessionCsrf($request, $session['raw']);
                } else {
                    $this->validatePreloginForm($request, $form['token']);
                }
                $result = $this->accounts->confirmEmailChange($this->formValue($request, 'token'), $session['record'] ?? null);
                if ($session !== null && $result['user_id'] === $session['record']->userId) {
                    return $this->withSessionCookies(Response::redirect($this->view($locale)->route($this->routeFor($locale, 'account'), ['notice' => 'email_changed'])), $locale, $session['raw'], []);
                }
                return $this->withCommonCookies(Response::redirect($this->view($locale)->route($this->routeFor($locale, 'login'), ['email_changed' => '1'])), $locale, []);
            } catch (AuthException $exception) {
                $errors[] = $this->message($exception->reason, $locale);
                if ($exception->reason === 'csrf' || $exception->reason === 'csrf_session') {
                    $status = 403;
                }
            }
        }

        $data = [
            'csrf' => $session === null ? $form['token'] : $this->csrf->issue($session['raw']),
            'form_issued_at' => $form['form_issued_at'],
            'fragment' => true,
            'action_kind' => 'email_change',
            'values' => [],
            'errors' => $errors,
            'action' => $this->view($locale)->route($this->routeFor($locale, 'email_change')),
        ];
        if ($session === null) {
            return $this->renderForm($locale, $this->text($locale, 'auth.confirm_email_change'), 'auth/action', $data, [$form['cookie']], $status);
        }
        return $this->withSessionCookies($this->renderPage($locale, $this->text($locale, 'auth.confirm_email_change'), 'auth/action', $data, $this->authenticatedLayout($locale, $session), $status), $locale, $session['raw'], []);
    }

    private function account(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($this->routeFor($locale, 'login')));
        }
        $user = $this->accounts->findUser($session['record']->userId);
        if ($user === null) {
            return $this->withCommonCookies(Response::redirect($this->view($locale)->route($this->routeFor($locale, 'login'))), $locale, [$this->clearSessionCookie(), $this->clearActivityCookie()]);
        }
        $errors = [];
        $status = 200;
        $noticeValue = $request->query['notice'] ?? null;
        $notice = is_string($noticeValue) ? $this->notice($noticeValue, $locale) : '';
        if ($request->method === 'POST') {
            try {
                $this->validateSessionCsrf($request, $session['raw']);
                $action = $this->formValue($request, 'action');
                match ($action) {
                    'legal_accept' => $this->acceptLegalConsent($request, $user->id),
                    'locale_change' => $this->accounts->setPreferredLocale($user->id, $this->formValue($request, 'locale')),
                    'password_change' => $this->accounts->changePassword($session['record'], $this->formValue($request, 'current_password'), $this->formValue($request, 'password'), $this->formValue($request, 'password_confirmation')),
                    'revoke_sessions' => $this->sessions->revokeOtherSessions($session['record'], 'user_request'),
                    'email_change' => $this->accounts->requestEmailChange($session['record'], $this->formValue($request, 'new_email'), $this->formValue($request, 'current_password'), $locale),
                    'delete_account' => $this->accounts->deleteOwnAccount($user->id, $this->formValue($request, 'current_password')),
                    default => throw new AuthException('invalid_action'),
                };
                if ($action === 'delete_account') {
                    return $this->withCommonCookies(Response::redirect($this->view($locale)->route($this->routeFor($locale, 'login'), ['deleted' => '1'])), $locale, [$this->clearSessionCookie(), $this->clearActivityCookie()]);
                }
                $selectedLocale = $action === 'locale_change' ? $this->formValue($request, 'locale') : $locale;
                if (!in_array($selectedLocale, ['de', 'en'], true)) {
                    $selectedLocale = $locale;
                }
                return $this->withSessionCookies(Response::redirect($this->view($selectedLocale)->route($this->routeFor($selectedLocale, 'account'), ['notice' => $action])), $selectedLocale, $session['raw'], []);
            } catch (AuthException $exception) {
                $errors[] = $this->message($exception->reason, $locale);
                if ($exception->reason === 'csrf' || $exception->reason === 'csrf_session') {
                    $status = 403;
                }
            }
        }

        $view = $this->view($locale);
        return $this->withSessionCookies($this->renderPage($locale, $this->text($locale, 'auth.account'), 'auth/account', [
            'csrf' => $this->csrf->issue($session['raw']),
            'user' => $user,
            'legal_current' => $this->accounts->hasCurrentLegalConsent($user->id),
            'terms_version' => $this->legal->termsVersion,
            'privacy_version' => $this->legal->privacyVersion,
            'terms_url' => $view->route($this->routeFor($locale, 'terms')),
            'privacy_url' => $view->route($this->routeFor($locale, 'privacy')),
            'notice' => $notice,
            'errors' => $errors,
            'action' => $view->route($this->routeFor($locale, 'account')),
            'preferred_locale' => $user->preferredLocale,
        ], $this->authenticatedLayout($locale, $session), $status), $locale, $session['raw'], []);
    }

    private function legalDocument(Request $request, string $locale, string $kind): Response
    {
        $session = $this->session($request);
        $serverDirectory = dirname($this->templateDirectory);
        $view = $this->view($locale);
        if ($kind === 'imprint' && !LegalDocumentLoader::hasImprint($serverDirectory . '/config')) {
            $errorData = [
                'status' => 404,
                'message' => $this->text($locale, 'errors.the_requested_page_was_not_found'),
            ];
            if ($session !== null) {
                return $this->withSessionCookies(
                    $this->renderPage($locale, $this->text($locale, 'auth.imprint'), 'error', $errorData, $this->authenticatedLayout($locale, $session), 404),
                    $locale,
                    $session['raw'],
                    [],
                );
            }

            return $this->renderForm($locale, $this->text($locale, 'auth.imprint'), 'error', $errorData, [], 404);
        }
        $title = match ($kind) {
            'terms' => $this->text($locale, 'auth.terms_of_use'),
            'privacy' => $this->text($locale, 'auth.privacy_policy'),
            default => $this->text($locale, 'auth.imprint'),
        };
        $version = $this->accountsLegalVersion($kind);
        $sections = LegalDocumentLoader::loadSections($serverDirectory, $locale, $kind, $version);
        $data = [
            'title' => $title,
            'version' => $version,
            'sections' => $sections,
            'authenticated' => $session !== null,
            'back_url' => $view->route($this->routeFor($locale, $session !== null ? 'account' : 'register')),
            'login_url' => $view->route($this->routeFor($locale, 'login')),
            'legal_kind' => $kind,
        ];
        if ($session !== null) {
            return $this->withSessionCookies(
                $this->renderPage($locale, $title, 'auth/legal', $data, $this->authenticatedLayout($locale, $session)),
                $locale,
                $session['raw'],
                [],
            );
        }

        return $this->renderForm($locale, $title, 'auth/legal', $data, []);
    }

    private function acceptLegalConsent(Request $request, int $userId): void
    {
        if ($this->formValue($request, 'terms_accepted') !== '1' || $this->formValue($request, 'privacy_accepted') !== '1') {
            throw new AuthException('legal_consent');
        }
        $this->accounts->acceptCurrentLegalConsent(
            $userId,
            $this->formValue($request, 'terms_version'),
            $this->formValue($request, 'privacy_version'),
            'browser',
        );
    }

    /** @return array{raw: string, record: SessionRecord}|null */
    private function session(Request $request): ?array
    {
        $raw = $request->cookies[$this->sessionConfiguration->cookieName] ?? null;
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $activityCookie = $request->cookies[$this->sessions->activityCookieName()] ?? null;
        $record = $this->sessions->authenticate($raw, is_string($activityCookie) ? $activityCookie : null);
        return $record === null ? null : ['raw' => $raw, 'record' => $record];
    }

    /** @return array{token: string, cookie: string, form_issued_at: string} */
    private function preloginForm(Request $request): array
    {
        $cookie = $request->cookies[self::FORM_CSRF_COOKIE] ?? null;
        if (!is_string($cookie) || !$this->tokens->valid($cookie, 'fcs_')) {
            $cookie = $this->tokens->generate('fcs_');
        }
        $now = $this->now();
        return ['token' => $cookie, 'cookie' => $this->formCsrfCookie($cookie), 'form_issued_at' => $this->signedFormTime($cookie, $now)];
    }

    private function validatePreloginForm(Request $request, string $expectedToken): void
    {
        $cookie = $request->cookies[self::FORM_CSRF_COOKIE] ?? null;
        $submitted = $this->formValue($request, 'csrf_token');
        if (!is_string($cookie) || !$this->tokens->valid($cookie, 'fcs_') || !hash_equals($expectedToken, $cookie) || !hash_equals($cookie, $submitted)) {
            throw new AuthException('csrf');
        }
    }

    private function validateSessionCsrf(Request $request, string $sessionToken): void
    {
        $submitted = $request->header('x-csrf-token') ?? $this->formValue($request, 'csrf_token');
        if (!$this->csrf->validate($sessionToken, $submitted)) {
            throw new AuthException('csrf');
        }
    }

    private function parseFormIssuedAt(string $value, string $cookie): DateTimeImmutable
    {
        [$timestamp, $signature] = array_pad(explode('.', $value, 2), 2, '');
        if (!ctype_digit($timestamp) || $signature === '') {
            throw new AuthException('registration_form_age');
        }
        $expected = $this->base64Url(hash_hmac('sha256', 'TrackingPlatform:form-time:v1:' . $cookie . ':' . $timestamp, $this->formSigningKey, true));
        if (!hash_equals($expected, $signature)) {
            throw new AuthException('registration_form_age');
        }
        $date = (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC'));
        if ($date > $this->now()) {
            throw new AuthException('registration_form_age');
        }
        return $date;
    }

    private function signedFormTime(string $cookie, DateTimeImmutable $now): string
    {
        $timestamp = $now->getTimestamp();
        return $timestamp . '.' . $this->base64Url(hash_hmac('sha256', 'TrackingPlatform:form-time:v1:' . $cookie . ':' . $timestamp, $this->formSigningKey, true));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int|string, mixed> $cookies
     * @param array<string, string> $headers
     */
    private function renderForm(string $locale, string $title, string $template, array $data, array $cookies, int $status = 200, array $headers = []): Response
    {
        /** @var array<string, mixed> $layoutData */
        $layoutData = $this->publicLanguageLayout($locale, $template, $data);
        $response = $this->renderPage($locale, $title, $template, $data, $layoutData);
        if ($status !== 200) {
            $response = new Response($response->body, $status, $response->headers);
        }
        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $this->withCommonCookies($response, $locale, $cookies);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $layoutData
     */
    private function renderPage(string $locale, string $title, string $template, array $data, array $layoutData = [], int $status = 200): Response
    {
        return Response::html($this->view($locale)->page($title, $template, $data, $layoutData), $status);
    }

    /**
     * @param array{raw: string, record: SessionRecord} $session
     * @return array<string, mixed>
     */
    private function authenticatedLayout(string $locale, array $session): array
    {
        return [
            'authenticated' => true,
            'operator' => $this->accounts->isOperator($session['record']->userId),
            'csrf' => $this->csrf->issue($session['raw']),
            'logout_action' => $this->view($locale)->route($this->routeFor($locale, 'logout')),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function publicLanguageLayout(string $locale, string $template, array $data): array
    {
        $actionKind = is_string($data['action_kind'] ?? null) ? $data['action_kind'] : '';
        $legalKind = is_string($data['legal_kind'] ?? null) ? $data['legal_kind'] : '';
        $routes = match ($template . ':' . $actionKind . ':' . $legalKind) {
            'auth/register::' => ['de' => 'de/registrieren', 'en' => 'en/register'],
            'auth/login::' => ['de' => 'de/anmelden', 'en' => 'en/login'],
            'auth/forgot::' => ['de' => 'de/passwort-vergessen', 'en' => 'en/forgot-password'],
            'auth/resend-verification::' => ['de' => 'de/bestaetigungslink-anfordern', 'en' => 'en/resend-verification'],
            'auth/action:verify:' => ['de' => 'de/email-bestaetigen', 'en' => 'en/verify-email'],
            'auth/action:reset:' => ['de' => 'de/passwort-zuruecksetzen', 'en' => 'en/reset-password'],
            'auth/action:email_change:' => ['de' => 'de/email-aenderung-bestaetigen', 'en' => 'en/confirm-email-change'],
            'auth/legal::terms' => ['de' => 'de/agb', 'en' => 'en/terms'],
            'auth/legal::privacy' => ['de' => 'de/datenschutz', 'en' => 'en/privacy'],
            'auth/legal::imprint' => ['de' => 'de/impressum', 'en' => 'en/imprint'],
            default => ['de' => 'de/anmelden', 'en' => 'en/login'],
        };

        return [
            'public_language_routes' => [
                'de' => (new View($this->templateDirectory, $locale))->route($routes['de'], ['lang' => 'de']),
                'en' => (new View($this->templateDirectory, $locale))->route($routes['en'], ['lang' => 'en']),
            ],
        ];
    }

    /** @param array<int|string, mixed> $additionalCookies */
    private function withCommonCookies(Response $response, string $locale, array $additionalCookies): Response
    {
        /** @var array<string, string|list<string>> $headers */
        $headers = $response->headers;
        $existingHeader = $headers['Set-Cookie'] ?? [];
        $existing = is_array($existingHeader) ? array_values(array_filter($existingHeader, 'is_string')) : [$existingHeader];
        /** @var list<string> $cookies */
        $cookies = [$this->localeCookie($locale)];
        foreach ($additionalCookies as $cookie) {
            if (!is_string($cookie)) {
                throw new AuthException('cookie');
            }
            $cookies[] = $cookie;
        }
        $headers['Set-Cookie'] = array_merge((array) $existing, $cookies);
        return new Response($response->body, $response->status, $headers);
    }

    /** @param array<int|string, mixed> $additionalCookies */
    private function withSessionCookies(Response $response, string $locale, string $sessionToken, array $additionalCookies): Response
    {
        $additionalCookies[] = $this->activityCookie($sessionToken);
        return $this->withCommonCookies($response, $locale, $additionalCookies);
    }

    private function sessionCookie(string $token): string
    {
        return $this->sessionConfiguration->cookieName . '=' . rawurlencode($token) . '; Path=' . $this->cookiePath
            . ($this->sessionConfiguration->cookieHttpOnly ? '; HttpOnly' : '')
            . '; SameSite=' . $this->sessionConfiguration->cookieSameSite . ($this->sessionConfiguration->cookieSecure ? '; Secure' : '');
    }

    private function clearSessionCookie(): string
    {
        return $this->sessionConfiguration->cookieName . '=; Max-Age=0; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Path=' . $this->cookiePath
            . ($this->sessionConfiguration->cookieHttpOnly ? '; HttpOnly' : '')
            . '; SameSite=' . $this->sessionConfiguration->cookieSameSite . ($this->sessionConfiguration->cookieSecure ? '; Secure' : '');
    }

    private function activityCookie(string $sessionToken): string
    {
        return $this->sessions->activityCookieName() . '=' . rawurlencode($this->sessions->activityCookie($sessionToken)) . '; Max-Age=' . $this->sessionConfiguration->idleTimeoutSeconds . '; Path=' . $this->cookiePath . '; HttpOnly; SameSite=' . $this->sessionConfiguration->cookieSameSite . ($this->sessionConfiguration->cookieSecure ? '; Secure' : '');
    }

    private function clearActivityCookie(): string
    {
        return $this->sessions->activityCookieName() . '=; Max-Age=0; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Path=' . $this->cookiePath . '; HttpOnly; SameSite=' . $this->sessionConfiguration->cookieSameSite . ($this->sessionConfiguration->cookieSecure ? '; Secure' : '');
    }

    private function formCsrfCookie(string $token): string
    {
        return self::FORM_CSRF_COOKIE . '=' . rawurlencode($token) . '; Max-Age=3600; Path=' . $this->cookiePath . '; HttpOnly; SameSite=Lax' . ($this->sessionConfiguration->cookieSecure ? '; Secure' : '');
    }

    private function localeCookie(string $locale): string
    {
        return self::LOCALE_COOKIE . '=' . rawurlencode($locale) . '; Max-Age=31536000; Path=' . $this->cookiePath . '; SameSite=Lax' . ($this->sessionConfiguration->cookieSecure ? '; Secure' : '');
    }

    private function formValue(Request $request, string $key): string
    {
        $value = $request->form[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    private function view(string $locale): View
    {
        return new View($this->templateDirectory, $locale);
    }

    private function routeFor(string $locale, string $name): string
    {
        return match ($locale . ':' . $name) {
            'de:register' => 'de/registrieren', 'en:register' => 'en/register',
            'de:login' => 'de/anmelden', 'en:login' => 'en/login',
            'de:logout' => 'de/abmelden', 'en:logout' => 'en/logout',
            'de:verify' => 'de/email-bestaetigen', 'en:verify' => 'en/verify-email',
            'de:resend_verification' => 'de/bestaetigungslink-anfordern', 'en:resend_verification' => 'en/resend-verification',
            'de:forgot' => 'de/passwort-vergessen', 'en:forgot' => 'en/forgot-password',
            'de:reset' => 'de/passwort-zuruecksetzen', 'en:reset' => 'en/reset-password',
            'de:email_change' => 'de/email-aenderung-bestaetigen', 'en:email_change' => 'en/confirm-email-change',
            'de:account' => 'de/konto', 'en:account' => 'en/account',
            'de:terms' => 'de/agb', 'en:terms' => 'en/terms',
            'de:privacy' => 'de/datenschutz', 'en:privacy' => 'en/privacy',
            'de:imprint' => 'de/impressum', 'en:imprint' => 'en/imprint',
            'de:devices' => 'de/geraete', 'en:devices' => 'en/devices',
            default => throw new AuthException('route'),
        };
    }

    private function accountsLegalVersion(string $kind): string
    {
        return match ($kind) {
            'terms' => $this->legal->termsVersion,
            'privacy' => $this->legal->privacyVersion,
            default => '',
        };
    }

    private function text(string $locale, string $key): string
    {
        return Translator::translate($key, $locale);
    }

    private function message(string $reason, string $locale): string
    {
        return match ($reason) {
            'email_exists' => $this->text($locale, 'auth.this_email_address_is_already_registered'),
            'email', 'email_unavailable' => $this->text($locale, 'auth.please_check_the_email_address'),
            'password_length' => $this->text($locale, 'auth.the_password_must_contain_8_to_1024_characters'),
            'password_confirmation' => $this->text($locale, 'auth.the_two_passwords_do_not_match'),
            'legal_version' => $this->text($locale, 'auth.please_accept_the_currently_published_legal_documents'),
            'legal_consent' => $this->text($locale, 'auth.please_accept_both_legal_documents'),
            'legal_required' => $this->text($locale, 'auth.please_accept_the_current_legal_documents_first'),
            'disposable_email' => $this->text($locale, 'auth.this_email_domain_is_not_accepted'),
            'registration_rate_limit', 'password_reset_rate_limit', 'verification_resend_rate_limit' => $this->text($locale, 'auth.too_many_requests_in_a_short_time_please_try_again'),
            'registration_form_too_fast' => $this->text($locale, 'auth.the_form_was_submitted_too_quickly_please_wait_briefly_and'),
            'registration_form_age' => $this->text($locale, 'auth.the_form_timestamp_could_not_be_verified_please_wait_briefly'),
            'registration_honeypot' => $this->text($locale, 'auth.registration_could_not_be_completed_please_try_again'),
            'csrf', 'csrf_session' => $this->text($locale, 'auth.the_security_check_failed_reload_the_page'),
            'invalid_token' => $this->text($locale, 'auth.this_link_is_invalid_or_has_already_been_used'),
            'reauthentication_required' => $this->text($locale, 'auth.confirm_this_action_with_your_current_password'),
            'login_required' => $this->text($locale, 'auth.please_sign_in'),
            'login_failed' => $this->text($locale, 'auth.the_email_address_or_password_is_not_correct'),
            'email_unchanged' => $this->text($locale, 'auth.the_new_email_address_is_the_same_as_the_current'),
            'mail_delivery' => $this->text($locale, 'auth.the_message_could_not_be_sent_please_try_again_later'),
            'rate_limit' => $this->text($locale, 'auth.the_security_limit_has_been_reached_please_try_again_later'),
            'rate_limit_field' => $this->text($locale, 'auth.the_security_limit_could_not_be_processed_please_try_again'),
            'invalid_action' => $this->text($locale, 'auth.the_requested_account_action_is_invalid'),
            'legal_accept' => $this->text($locale, 'auth.please_accept_the_currently_published_legal_documents'),
            'cookie', 'locale', 'route', 'form_signing_key', 'base_url' => $this->text($locale, 'auth.the_request_cannot_be_processed_because_the_session_or_configuration'),
            'cleanup_limit', 'cleanup_failed', 'cleanup_user', 'cleanup_result', 'account_field', 'account_date', 'transaction_result', 'session_create', 'session_field', 'session_date', 'session_timeout', 'session_touch_throttle', 'session_activity_key', 'session_user', 'operator_count' => $this->text($locale, 'auth.the_account_action_could_not_be_completed_by_the_server'),
            default => $this->text($locale, 'auth.the_account_action_could_not_be_completed_please_try_again'),
        };
    }

    private function notice(string $notice, string $locale): string
    {
        return match ($notice) {
            'legal_accept' => $this->text($locale, 'auth.legal_documents_accepted'),
            'password_change' => $this->text($locale, 'auth.password_changed'),
            'revoke_sessions' => $this->text($locale, 'auth.other_sessions_were_signed_out'),
            'email_change' => $this->text($locale, 'auth.confirmation_link_sent'),
            'email_changed' => $this->text($locale, 'auth.email_address_changed'),
            'locale_change' => $this->text($locale, 'auth.language_saved'),
            default => '',
        };
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
    }

    private function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function normalizeCookiePath(mixed $path): string
    {
        if (!is_string($path) || $path === '' || !str_starts_with($path, '/') || str_contains($path, ';') || str_contains($path, '?') || str_contains($path, '#')) {
            return '/';
        }

        return $path === '/' ? '/' : rtrim($path, '/') . '/';
    }
}
