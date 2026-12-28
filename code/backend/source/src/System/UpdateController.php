<?php

declare(strict_types=1);

namespace TrackingPlatform\System;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Web\AuthenticatedController;

/** @phpstan-import-type Entry from BackendUpdateHistory */
final class UpdateController extends AuthenticatedController
{
    public function __construct(
        private readonly UpdateService $updates,
        SessionService $sessions,
        CsrfService $csrf,
        SessionConfig $sessionConfiguration,
        string $templateDirectory,
        private readonly ?BackendUpdateService $packages = null,
    ) {
        parent::__construct($sessions, $csrf, $sessionConfiguration, $templateDirectory);
    }

    public function registerRoutes(Router $router): void
    {
        foreach ([['de', 'de/system/aktualisierung'], ['en', 'en/system/update']] as [$locale, $route]) {
            $router->add('GET', $route, fn(Request $request, array $parameters): Response => $this->show($request, $locale));
            $router->add('POST', $route, fn(Request $request, array $parameters): Response => $this->apply($request, $locale));
        }
    }

    private function show(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        $view = $this->view($locale);
        if ($session === null) {
            return Response::redirect($view->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }

        $page = $request->query['history_page'] ?? '1';
        $number = is_string($page) ? filter_var($page, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, BackendUpdateHistory::PAGE_SIZE)]]) : false;
        $snapshot = $request->query['history_snapshot'] ?? null;
        if ($number === false || ($snapshot !== null && (!is_string($snapshot) || !preg_match('/^h(?:0|[1-9][0-9]{0,19})$/D', $snapshot)))) {
            throw new HttpException(400, 'invalid_request');
        }
        try {
            if ($request->header('x-update-history') === '1') {
                $data = $this->historyPage($session['record']->userId, $number, $snapshot);
                return Response::html($view->render('system/update-history', $data));
            }
            [$packageStatus, $plan, $errors] = $this->readState($session['record']->userId, $view);
            $notice = match ($request->query['updated'] ?? '') {
                '1' => $view->text('system_update.backend_update_completed'),
                'legacy' => $view->text('common.the_database_was_updated'),
                default => '',
            };

            return $this->page($view, $locale, $session, $packageStatus, $plan, $errors, $notice, number: $number, snapshot: $snapshot);
        } catch (UpdateException $exception) {
            return $this->failure($view, $locale, $session, $exception);
        }
    }

    private function apply(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        $view = $this->view($locale);
        if ($session === null) {
            return Response::redirect($view->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }

        try {
            if ($this->packages !== null && $request->form === [] && $request->files === [] && $this->hasRequestBody($request)) {
                throw new UpdateException('update_package_limit');
            }
            $this->requireCsrf($request, $session['raw']);
            $action = $request->formString('action');
            if ($action === '' || $action === 'legacy_migrate') {
                $this->applyLegacyMigrations($request, $session['record']->userId);
                return Response::redirect($view->route($locale === 'en' ? 'en/system/update' : 'de/system/aktualisierung', ['updated' => 'legacy']));
            }

            if ($this->packages === null) {
                throw new UpdateException('update_package_state');
            }

            switch ($action) {
                case 'upload':
                    $file = $request->files['package'] ?? null;
                    if (is_array($file) && in_array($file['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                        throw new UpdateException('update_package_limit');
                    }
                    if (!is_array($file)
                        || ($file['error'] ?? null) !== UPLOAD_ERR_OK
                        || !is_string($file['tmp_name'] ?? null)
                        || !is_uploaded_file($file['tmp_name'])) {
                        throw new UpdateException('update_package_invalid');
                    }
                    $this->packages->stage($session['record']->userId, $file['tmp_name']);
                    break;

                case 'start':
                    if ($request->formString('confirm_update') !== '1') {
                        throw new UpdateException('package_confirmation_required');
                    }
                    $packageHash = $request->formString('package_sha256');
                    if (preg_match('/\A[a-f0-9]{64}\z/D', $packageHash) !== 1) {
                        throw new UpdateException('update_package_hash');
                    }
                    $this->packages->start($session['record']->userId, $packageHash);
                    break;

                case 'continue':
                    $completed = $this->packages->advance($session['record']->userId);
                    return Response::redirect($view->route(
                        $locale === 'en' ? 'en/system/update' : 'de/system/aktualisierung',
                        $completed ? ['updated' => '1'] : ['progress' => '1'],
                    ));

                case 'discard':
                    $this->packages->discard($session['record']->userId);
                    break;

                default:
                    throw new UpdateException('update_package_invalid');
            }

            return Response::redirect($view->route($locale === 'en' ? 'en/system/update' : 'de/system/aktualisierung'));
        } catch (UpdateException $exception) {
            return $this->failure($view, $locale, $session, $exception);
        }
    }

    private function applyLegacyMigrations(Request $request, int $operatorUserId): void
    {
        if ($this->packages !== null) {
            if (!$this->packages->canInitialize($operatorUserId)) {
                throw new UpdateException('update_state');
            }
            if ($request->formString('confirm_update') !== '1') {
                throw new UpdateException('confirmation_required');
            }
            $this->packages->initialize($operatorUserId);
            return;
        }
        $this->updates->plan($operatorUserId);
        if ($request->formString('confirm_update') !== '1') {
            throw new UpdateException('confirmation_required');
        }
        $this->updates->apply($operatorUserId);
    }

    private function hasRequestBody(Request $request): bool
    {
        $length = $request->header('content-length') ?? '';
        return ctype_digit($length) && trim($length, '0') !== '';
    }

    /**
     * @return array{0: array{version:string, staged:?array{from_version:string,to_version:string,code_files:int,sql_files:int,package_sha256:string}, active:bool, phase:?string, error:?string}|null, 1: UpdatePlan|null, 2: list<string>}
     */
    private function readState(int $operatorUserId, View $view): array
    {
        $packageStatus = null;
        $plan = null;
        $errors = [];

        if ($this->packages !== null) {
            try {
                $packageStatus = $this->packages->status($operatorUserId);
            } catch (UpdateException $exception) {
                if ($exception->reason === 'forbidden') {
                    throw $exception;
                }
                $errors[] = $this->message($view, $exception);
            }
        }

        if ($this->packages === null || ($packageStatus !== null && !$packageStatus['active'])) {
            try {
                $plan = $this->updates->plan($operatorUserId, includeApplied: false);
            } catch (UpdateException $exception) {
                if ($exception->reason === 'forbidden') {
                    throw $exception;
                }
                $errors[] = $this->message($view, $exception);
            }
        }

        if (is_string($packageStatus['error'] ?? null) && $packageStatus['error'] !== '') {
            $errors[] = $this->packageError($view, $packageStatus['error']);
        }

        return [$packageStatus, $plan, array_values(array_unique($errors))];
    }

    /** @param array{raw:string,record:\TrackingPlatform\Auth\SessionRecord} $session */
    private function failure(View $view, string $locale, array $session, UpdateException $exception): Response
    {
        if ($exception->reason === 'forbidden') {
            throw new HttpException(403, 'forbidden');
        }

        [$packageStatus, $plan, $stateErrors] = $this->readState($session['record']->userId, $view);
        $errors = [$this->message($view, $exception), ...$stateErrors];
        $status = in_array($exception->reason, [
            'confirmation_required',
            'package_confirmation_required',
            'update_package_invalid',
            'update_package_hash',
            'update_package_limit',
            'update_zip_unavailable',
        ], true) ? 422 : 409;

        return $this->page($view, $locale, $session, $packageStatus, $plan, array_values(array_unique($errors)), '', $status);
    }

    /**
     * @param array{raw:string,record:\TrackingPlatform\Auth\SessionRecord} $session
     * @param array{version:string, staged:?array{from_version:string,to_version:string,code_files:int,sql_files:int,package_sha256:string}, active:bool, phase:?string, error:?string}|null $packageStatus
     * @param list<string> $errors
     */
    private function page(View $view, string $locale, array $session, ?array $packageStatus, ?UpdatePlan $plan, array $errors, string $notice, int $status = 200, int $number = 1, ?string $snapshot = null): Response
    {
        try {
            $history = $this->historyPage($session['record']->userId, $number, $snapshot);
        } catch (UpdateException $exception) {
            $errors[] = $this->packageError($view, $exception->reason);
            $history = null;
        }
        return Response::html($this->authenticatedPage($view, $view->text('common.system_update'), 'system/migrations', [
            'csrf' => $this->csrf->issue($session['raw']),
            'plan' => $plan,
            'package_status' => $packageStatus,
            ...($history ?? []),
            'legacy_allowed' => $this->packages === null || ($packageStatus !== null && $this->packages->canInitialize($session['record']->userId)),
            'notice' => $notice,
            'errors' => $errors,
            'apply_action' => $view->route($locale === 'en' ? 'en/system/update' : 'de/system/aktualisierung'),
        ], $locale, $session, true), $status);
    }

    /** @return array{history:list<Entry>, history_page:int, has_more:bool, history_snapshot:string} */
    private function historyPage(int $userId, int $number, ?string $snapshot): array
    {
        $page = $this->updates->historyPage($userId, $number, $snapshot);
        if ($number > 1 && $page['entries'] === []) {
            throw new HttpException(404, 'not_found');
        }
        return ['history' => $page['entries'], 'history_page' => $number, 'has_more' => $page['has_more'], 'history_snapshot' => $page['snapshot']];
    }

    private function message(View $view, UpdateException $exception): string
    {
        return match ($exception->reason) {
            'confirmation_required' => $view->text('common.explicitly_confirm_the_database_update'),
            'package_confirmation_required' => $view->text('system_update.package_confirmation_missing'),
            'migration_state_invalid' => $view->text('common.the_migration_state_cannot_be_read_safely_nothing_was_executed'),
            default => $this->packageError($view, $exception->reason),
        };
    }

    private function packageError(View $view, string $reason): string
    {
        return match ($reason) {
            'update_package_invalid' => $view->text('system_update.package_invalid'),
            'update_package_hash' => $view->text('system_update.package_hash_invalid'),
            'update_package_limit' => $view->text('system_update.package_too_large'),
            'update_zip_unavailable' => $view->text('system_update.zip_support_unavailable'),
            'update_from_version' => $view->text('system_update.predecessor_mismatch'),
            'update_package_state' => $view->text('system_update.package_state_invalid'),
            'update_state' => $view->text('system_update.package_state_invalid'),
            'update_permissions' => $view->text('system_update.update_permissions'),
            'update_busy' => $view->text('system_update.update_busy'),
            'update_not_staged' => $view->text('system_update.no_staged_package'),
            'update_failed' => $view->text('system_update.update_failed'),
            'update_history_page' => $view->text('errors.the_form_data_is_invalid_please_check_the_entries'),
            'update_history_invalid' => $view->text('system_update.history_invalid'),
            'update_discarded' => $view->text('system_update.history_discarded'),
            default => $view->text('common.the_database_update_failed_check_the_state_and_try_again'),
        };
    }

    private function view(string $locale): View
    {
        return new View($this->templateDirectory, $locale);
    }
}
