<?php

declare(strict_types=1);

namespace TrackingPlatform\Users;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Auth\AccountService;
use TrackingPlatform\Auth\AuthException;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Web\AuthenticatedController;

final class OperatorController extends AuthenticatedController
{
    public function __construct(
        private readonly OperatorService $operators,
        private readonly AccountService $accounts,
        SessionService $sessions,
        CsrfService $csrf,
        SessionConfig $sessionConfiguration,
        string $templateDirectory,
    ) {
        parent::__construct($sessions, $csrf, $sessionConfiguration, $templateDirectory);
    }

    public function registerRoutes(Router $router): void
    {
        foreach ([['de', 'de/benutzer', 'rolle', 'sperren', 'entsperren', 'loeschen'], ['en', 'en/users', 'role', 'suspend', 'unsuspend', 'delete']] as [$locale, $route, $role, $suspend, $unsuspend, $delete]) {
            $router->add('GET', $route, fn(Request $request, array $parameters): Response => $this->list($request, $locale));
            $router->add('POST', $route . '/' . $role, fn(Request $request, array $parameters): Response => $this->role($request, $locale));
            $router->add('POST', $route . '/' . $suspend, fn(Request $request, array $parameters): Response => $this->suspend($request, $locale));
            $router->add('POST', $route . '/' . $unsuspend, fn(Request $request, array $parameters): Response => $this->unsuspend($request, $locale));
            $router->add('POST', $route . '/' . $delete, fn(Request $request, array $parameters): Response => $this->delete($request, $locale));
        }
    }

    private function list(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $view = $this->view($locale);
            $base = $locale === 'en' ? 'en/users' : 'de/benutzer';
            return Response::html($this->authenticatedPage($view, $view->text('common.user_administration'), 'operators/list', ['users' => $this->operators->listUsers($session['record']->userId), 'csrf' => $this->csrf->issue($session['raw']), 'role_action' => $view->route($base . '/' . ($locale === 'en' ? 'role' : 'rolle')), 'suspend_action' => $view->route($base . '/' . ($locale === 'en' ? 'suspend' : 'sperren')), 'unsuspend_action' => $view->route($base . '/' . ($locale === 'en' ? 'unsuspend' : 'entsperren')), 'delete_action' => $view->route($base . '/' . ($locale === 'en' ? 'delete' : 'loeschen'))], $locale, $session, $this->accounts->isOperator($session['record']->userId)));
        } catch (OperatorException $exception) {
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('common.user_administration'), 'error', ['status' => 403, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 403);
        }
    }

    private function role(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $this->requireCsrf($request, $session['raw']);
            $target = $this->positiveInt($request->formString('user_id'));
            $action = $request->formString('action');
            if ($action === 'revoke') {
                $this->operators->revoke($session['record']->userId, $target);
            } elseif ($action === 'grant') {
                $this->operators->grant($session['record']->userId, $target);
            } else {
                throw new OperatorException('invalid_action');
            }
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/users' : 'de/benutzer'));
        } catch (OperatorException $exception) {
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('common.user_administration'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
        }
    }

    private function suspend(Request $request, string $locale): Response
    {
        return $this->accountAction($request, $locale, 'suspend');
    }

    private function unsuspend(Request $request, string $locale): Response
    {
        return $this->accountAction($request, $locale, 'unsuspend');
    }

    private function delete(Request $request, string $locale): Response
    {
        return $this->accountAction($request, $locale, 'delete');
    }

    private function accountAction(Request $request, string $locale, string $action): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $this->requireCsrf($request, $session['raw']);
            $target = $this->positiveInt($request->formString('user_id'));
            if ($action === 'suspend') {
                $this->accounts->suspendUser($session['record']->userId, $target, $request->formString('reason'));
            } elseif ($action === 'unsuspend') {
                $this->accounts->unsuspendUser($session['record']->userId, $target);
            } else {
                $this->accounts->deleteUser($session['record']->userId, $target);
            }
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/users' : 'de/benutzer'));
        } catch (AuthException|OperatorException $exception) {
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('common.user_administration'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
        }
    }

    private function view(string $locale): View
    {
        return new View($this->templateDirectory, $locale);
    }

    private function positiveInt(string $value): int
    {
        if (preg_match('/\A[1-9][0-9]*\z/D', $value) !== 1) {
            throw new OperatorException('invalid_number');
        }
        return (int) $value;
    }
}
