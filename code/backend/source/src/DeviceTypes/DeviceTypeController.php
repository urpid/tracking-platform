<?php

declare(strict_types=1);

namespace TrackingPlatform\DeviceTypes;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Web\AuthenticatedController;

final class DeviceTypeController extends AuthenticatedController
{
    public function __construct(
        private readonly DeviceTypeService $deviceTypes,
        private readonly PdoAccountStore $accounts,
        SessionService $sessions,
        CsrfService $csrf,
        SessionConfig $sessionConfiguration,
        string $templateDirectory,
    ) {
        parent::__construct($sessions, $csrf, $sessionConfiguration, $templateDirectory);
    }

    public function registerRoutes(Router $router): void
    {
        foreach ([['de', 'de/geraetetypen', 'de/geraetetypen/neu', 'bearbeiten', 'loeschen'], ['en', 'en/device-types', 'en/device-types/new', 'edit', 'delete']] as [$locale, $list, $new, $edit, $delete]) {
            $router->add('GET', $list, fn(Request $request, array $parameters): Response => $this->list($request, $locale));
            $router->add('GET', $new, fn(Request $request, array $parameters): Response => $this->form($request, $locale));
            $router->add('POST', $new, fn(Request $request, array $parameters): Response => $this->create($request, $locale));
            $router->add('GET', $list . '/{device_type_id}/' . $edit, fn(Request $request, array $parameters): Response => $this->form($request, $locale, $parameters['device_type_id']));
            $router->add('POST', $list . '/{device_type_id}/' . $edit, fn(Request $request, array $parameters): Response => $this->update($request, $locale, $parameters['device_type_id']));
            $router->add('POST', $list . '/{device_type_id}/' . $delete, fn(Request $request, array $parameters): Response => $this->delete($request, $locale, $parameters['device_type_id']));
        }
    }

    private function list(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        $view = $this->view($locale);
        try {
            $owners = $this->accounts->manageableOwners($session['record']->userId);
            $deviceTypes = [];
            foreach ($owners as $owner) {
                foreach ($this->deviceTypes->list($session['record']->userId, $owner->id) as $deviceType) {
                    $deviceTypes[] = ['device_type' => $deviceType, 'owner_email' => $owner->email];
                }
            }
            return Response::html($this->authenticatedPage($view, $view->text('device_types.title'), 'device-types/list', [
                'device_types' => $deviceTypes,
                'new_action' => $view->route($locale === 'en' ? 'en/device-types/new' : 'de/geraetetypen/neu'),
            ], $locale, $session, $this->accounts->isOperator($session['record']->userId)));
        } catch (DeviceTypeException $exception) {
            throw new HttpException(403, $exception->reason);
        }
    }

    private function form(Request $request, string $locale, ?string $publicId = null): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        $view = $this->view($locale);
        try {
            $owners = $this->accounts->manageableOwners($session['record']->userId);
            $ownerEmail = $request->query['owner_email'] ?? '';
            if (!is_string($ownerEmail)) {
                $ownerEmail = '';
            }
            $values = ['name' => '', 'description' => '', 'owner_email' => $ownerEmail];
            $action = $view->route($locale === 'en' ? 'en/device-types/new' : 'de/geraetetypen/neu');
            $editing = false;
            if ($publicId !== null) {
                $deviceType = $this->deviceTypes->find($session['record']->userId, $publicId);
                $owner = $this->ownerEmail($owners, $deviceType->ownerUserId);
                $values = ['name' => $deviceType->name, 'description' => $deviceType->description ?? '', 'owner_email' => $owner];
                $action = $view->route(($locale === 'en' ? 'en/device-types/' : 'de/geraetetypen/') . $deviceType->publicId . '/' . ($locale === 'en' ? 'edit' : 'bearbeiten'));
                $editing = true;
            }
            return Response::html($this->authenticatedPage($view, $view->text($editing ? 'device_types.edit_title' : 'device_types.create_device_type'), 'device-types/form', [
                'csrf' => $this->csrf->issue($session['raw']),
                'values' => $values,
                'errors' => [],
                'action' => $action,
                'owners' => $owners,
                'editing' => $editing,
                'delete_action' => $publicId === null ? '' : $view->route(($locale === 'en' ? 'en/device-types/' : 'de/geraetetypen/') . $publicId . '/' . ($locale === 'en' ? 'delete' : 'loeschen')),
            ], $locale, $session, $this->accounts->isOperator($session['record']->userId)));
        } catch (DeviceTypeException $exception) {
            throw new HttpException(404, $exception->reason);
        }
    }

    private function create(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        $view = $this->view($locale);
        $values = ['name' => $request->formString('name'), 'description' => $request->formString('description'), 'owner_email' => $request->formString('owner_email')];
        try {
            $this->requireCsrf($request, $session['raw']);
            $owner = $this->ownerFromEmail($session['record']->userId, $values['owner_email']);
            $deviceType = $this->deviceTypes->create($session['record']->userId, $owner->id, $values['name'], $values['description'] === '' ? null : $values['description']);
            return Response::redirect($view->route($locale === 'en' ? 'en/device-types' : 'de/geraetetypen'));
        } catch (DeviceTypeException $exception) {
            return Response::html($this->authenticatedPage($view, $view->text('device_types.create_device_type'), 'device-types/form', [
                'csrf' => $this->csrf->issue($session['raw']), 'values' => $values, 'errors' => [$this->browserError($view, $exception->reason)],
                'action' => $view->route($locale === 'en' ? 'en/device-types/new' : 'de/geraetetypen/neu'),
                'owners' => $this->accounts->manageableOwners($session['record']->userId), 'editing' => false, 'delete_action' => '',
            ], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
        }
    }

    private function update(Request $request, string $locale, string $publicId): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        $view = $this->view($locale);
        try {
            $this->requireCsrf($request, $session['raw']);
            $description = $request->formString('description');
            $this->deviceTypes->update($session['record']->userId, $publicId, $request->formString('name'), $description === '' ? null : $description);
            return Response::redirect($view->route($locale === 'en' ? 'en/device-types' : 'de/geraetetypen'));
        } catch (DeviceTypeException $exception) {
            return Response::html($this->authenticatedPage($view, $view->text('device_types.device_type'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
        }
    }

    private function delete(Request $request, string $locale, string $publicId): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $this->requireCsrf($request, $session['raw']);
            $this->deviceTypes->delete($session['record']->userId, $publicId);
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/device-types' : 'de/geraetetypen'));
        } catch (DeviceTypeException $exception) {
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('device_types.device_type'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
        }
    }

    private function ownerFromEmail(int $actorUserId, string $email): \TrackingPlatform\Users\UserRecord
    {
        $normalized = mb_strtolower(trim($email), 'UTF-8');
        foreach ($this->accounts->manageableOwners($actorUserId) as $owner) {
            if (hash_equals($owner->email, $normalized)) {
                return $owner;
            }
        }
        throw new DeviceTypeException('owner_forbidden');
    }

    /** @param list<\TrackingPlatform\Users\UserRecord> $owners */
    private function ownerEmail(array $owners, int $ownerId): string
    {
        foreach ($owners as $owner) {
            if ($owner->id === $ownerId) {
                return $owner->email;
            }
        }
        throw new DeviceTypeException('owner_forbidden');
    }

    private function view(string $locale): View
    {
        return new View($this->templateDirectory, $locale);
    }
}
