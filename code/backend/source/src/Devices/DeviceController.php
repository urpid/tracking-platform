<?php

declare(strict_types=1);

namespace TrackingPlatform\Devices;

use TrackingPlatform\Shared\I18n\Translator;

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
use TrackingPlatform\Firmware\FirmwareException;
use TrackingPlatform\Firmware\FirmwareReadService;
use TrackingPlatform\Positions\PositionReadService;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\DeviceTypes\DeviceTypeException;
use TrackingPlatform\DeviceTypes\DeviceTypeService;
use TrackingPlatform\Telemetry\TelemetryService;
use TrackingPlatform\Tracking\TrackService;
use TrackingPlatform\Web\AuthenticatedController;

final class DeviceController extends AuthenticatedController
{
    public function __construct(
        private readonly DeviceService $devices,
        private readonly PdoAccountStore $accounts,
        private readonly DeviceTypeService $deviceTypes,
        private readonly FirmwareReadService $firmware,
        SessionService $sessions,
        CsrfService $csrf,
        SessionConfig $sessionConfiguration,
        string $templateDirectory,
        private readonly ?PositionReadService $positions = null,
        private readonly ?TelemetryService $telemetry = null,
        private readonly ?TrackService $tracks = null,
        private readonly ?PdoOperationModeConfigurationRepository $operationModes = null,
        private readonly ?PdoDeviceTrackConfigurationRepository $trackConfigurations = null,
    ) {
        parent::__construct($sessions, $csrf, $sessionConfiguration, $templateDirectory);
    }

    public function registerRoutes(Router $router): void
    {
        foreach ([['de', 'de/geraete', 'de/geraete/neu', 'de/geraete/{device_id}', 'bearbeiten', 'loeschen'], ['en', 'en/devices', 'en/devices/new', 'en/devices/{device_id}', 'edit', 'delete']] as [$locale, $list, $new, $detail, $edit, $delete]) {
            $router->add('GET', $list, fn(Request $request, array $parameters): Response => $this->list($request, $locale));
            $router->add('GET', $new, fn(Request $request, array $parameters): Response => $this->newForm($request, $locale));
            $router->add('POST', $new, fn(Request $request, array $parameters): Response => $this->create($request, $locale));
            $router->add('GET', $detail, fn(Request $request, array $parameters): Response => $this->devicePage($request, $locale, $parameters['device_id']));
            $router->add('GET', $detail . ($locale === 'en' ? '/settings' : '/einstellungen'), fn(Request $request, array $parameters): Response => $this->devicePage($request, $locale, $parameters['device_id'], true));
            $router->add('GET', $detail . '/firmware', fn(Request $request, array $parameters): Response => $this->firmwarePage($request, $locale, $parameters['device_id']));
            $router->add('POST', $detail . '/' . $edit, fn(Request $request, array $parameters): Response => $this->update($request, $locale, $parameters['device_id']));
            $router->add('POST', $detail . ($locale === 'en' ? '/operation-mode' : '/betriebsmodus'), fn(Request $request, array $parameters): Response => $this->updateOperationMode($request, $locale, $parameters['device_id']));
            $router->add('POST', $detail . ($locale === 'en' ? '/track-settings' : '/track-einstellungen'), fn(Request $request, array $parameters): Response => $this->updateTrackConfiguration($request, $locale, $parameters['device_id']));
            $router->add('POST', $detail . '/' . $delete, fn(Request $request, array $parameters): Response => $this->delete($request, $locale, $parameters['device_id']));
            $router->add('POST', $detail . '/token', fn(Request $request, array $parameters): Response => $this->importToken($request, $locale, $parameters['device_id']));
            $router->add('POST', $detail . '/token/revoke', fn(Request $request, array $parameters): Response => $this->revokeToken($request, $locale, $parameters['device_id']));
        }
        $router->add('GET', 'api/v1/web/devices', $this->refresh(...));
        $router->add('GET', 'api/v1/web/devices/{device_id}/detail', $this->detailRefresh(...));
    }

    private function list(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        $cards = [];
        foreach ($this->devices->list($session['record']->userId) as $device) {
            $cards[] = ['device' => $device, 'status' => $this->status($device->lastContactAt), 'manage' => $this->canManage($session['record']->userId, $device), 'overview' => $this->overview($session['record']->userId, $device, $locale)];
        }
        $this->sortCards($cards);
        return Response::html($this->authenticatedPage(
            $this->view($locale),
            $this->view($locale)->text('devices.title'),
            'devices/list',
            ['devices' => $cards, 'csrf' => $this->csrf->issue($session['raw']), 'new_action' => $this->view($locale)->route($locale === 'en' ? 'en/devices/new' : 'de/geraete/neu'), 'refresh_action' => $this->view($locale)->route('api/v1/web/devices', ['lang' => $locale])],
            $locale,
            $session,
            $this->accounts->isOperator($session['record']->userId),
        ));
    }

    private function newForm(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        $view = $this->view($locale);
        $owners = $this->accounts->manageableOwners($session['record']->userId);
        $owner = $this->ownerById($owners, $session['record']->userId);
        return Response::html($this->authenticatedPage(
            $view,
            $view->text('devices.create_device'),
            'devices/form',
            $this->formData($session['record']->userId, $session['raw'], $view->route($locale === 'en' ? 'en/devices/new' : 'de/geraete/neu'), ['name' => '', 'description' => '', 'owner_email' => $owner->email, 'device_type_public_id' => '', 'device_token' => ''], [], $owners),
            $locale,
            $session,
            $this->accounts->isOperator($session['record']->userId),
        ));
    }

    private function create(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        $view = $this->view($locale);
        $values = [
            'name' => $request->formString('name'),
            'description' => $request->formString('description'),
            'owner_email' => $request->formString('owner_email'),
            'device_type_public_id' => $request->formString('device_type_public_id'),
            'device_token' => $request->formString('device_token'),
        ];
        try {
            $this->requireCsrf($request, $session['raw']);
            $owner = $this->ownerByEmail($this->accounts->manageableOwners($session['record']->userId), $values['owner_email']);
            $deviceTypeId = $this->deviceTypeId($session['record']->userId, $values['device_type_public_id'], $owner->id);
            $device = $this->devices->create(
                $session['record']->userId,
                $owner->id,
                $values['name'],
                $values['description'] === '' ? null : $values['description'],
                $deviceTypeId,
                $values['device_token'] === '' ? null : $values['device_token'],
            );
            return Response::redirect($view->route($locale === 'en' ? 'en/devices/' . $device->publicId : 'de/geraete/' . $device->publicId));
        } catch (DeviceException|DeviceTypeException $exception) {
            $owners = $this->accounts->manageableOwners($session['record']->userId);
            return Response::html($this->authenticatedPage($view, $view->text('devices.create_device'), 'devices/form', $this->formData($session['record']->userId, $session['raw'], $view->route($locale === 'en' ? 'en/devices/new' : 'de/geraete/neu'), $values, [$this->browserError($view, $exception->reason)], $owners), $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
        }
    }

    private function devicePage(Request $request, string $locale, string $publicId, bool $settings = false): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $device = $this->devices->find($session['record']->userId, $this->deviceId($publicId));
            $canManage = $this->canManage($session['record']->userId, $device);
            if ($settings && !$canManage) {
                throw new HttpException(403, 'forbidden');
            }
            $view = $this->view($locale);
            $base = $locale === 'en' ? 'en/devices/' . $device->publicId : 'de/geraete/' . $device->publicId;
            if (!$settings) {
                return Response::html($this->authenticatedPage($view, $device->name, 'devices/detail', $this->refreshDeviceData($session['record']->userId, $device, $locale) + [
                    'can_manage' => $canManage,
                    'refresh_action' => $view->route('api/v1/web/devices/' . $device->publicId . '/detail', ['lang' => $locale]),
                ], $locale, $session, $this->accounts->isOperator($session['record']->userId)));
            }
            $deviceTypes = [];
            try {
                $deviceTypes = $this->deviceTypes->list($session['record']->userId, $device->ownerUserId);
            } catch (DeviceTypeException) {
                // Device-only grants do not include the owner's device type catalogue.
            }
            return Response::html($this->authenticatedPage($view, $device->name, 'devices/settings', [
                'device' => $device,
                'csrf' => $this->csrf->issue($session['raw']),
                'edit_action' => $view->route($base . ($locale === 'en' ? '/edit' : '/bearbeiten')),
                'operation_mode_action' => $view->route($base . ($locale === 'en' ? '/operation-mode' : '/betriebsmodus')),
                'operation_mode_configuration' => $this->operationModes?->read($device->id),
                'track_configuration_action' => $view->route($base . ($locale === 'en' ? '/track-settings' : '/track-einstellungen')),
                'track_configuration' => $this->trackConfigurations?->read($device->id),
                'delete_action' => $view->route($base . ($locale === 'en' ? '/delete' : '/loeschen')),
                'token_action' => $view->route($base . '/token'),
                'token_revoke_action' => $view->route($base . '/token/revoke'),
                'token_prefix' => is_string($request->query['token_prefix'] ?? null) ? $request->query['token_prefix'] : '',
                'token_active' => $canManage && $this->devices->hasActiveToken($session['record']->userId, $device->id),
                'device_types' => $deviceTypes,
                'can_manage' => $canManage,
                'is_operator' => $this->accounts->isOperator($session['record']->userId),
            ], $locale, $session, $this->accounts->isOperator($session['record']->userId)));
        } catch (DeviceException|DeviceTypeException|FirmwareException $exception) {
            throw new HttpException(404, $exception->reason);
        }
    }

    /**
     * @return array{device: DeviceRecord, status: string, overview: array{voltage: float|null, voltage_display: string|null, position: array{latitude: float, longitude: float, satellites: int|null, hdop: float|null, measured_at: string}|null, warnings: list<array{level: string, key: string, label: string}>, warning_rank: int, warning_count: int}, readings: list<\TrackingPlatform\Telemetry\TelemetryReading>, modules: list<array<string, mixed>>, snapshot: array<string, mixed>, tracks: list<\TrackingPlatform\Tracking\TrackRecord>, tracks_has_more: bool, pending: \TrackingPlatform\Tracking\TrackRecomputePending|null}
     */
    private function refreshDeviceData(int $userId, DeviceRecord $device, string $locale): array
    {
        $page = $this->tracks?->listPageForUser($userId, $device->id, 100);
        $snapshot = $this->firmware->snapshot($userId, $device);
        $readings = $this->telemetry?->latestForUser($userId, $device->id, $locale) ?? [];
        $modules = $this->telemetry?->settingsForUser($userId, $device->id, $locale) ?? [];
        return [
            'device' => $device,
            'status' => $this->status($device->lastContactAt),
            'overview' => $this->overview($userId, $device, $locale, $snapshot, $readings),
            'readings' => $readings,
            'modules' => $modules,
            'snapshot' => $snapshot,
            'tracks' => $page->tracks ?? [],
            'tracks_has_more' => $page->hasMore ?? false,
            'pending' => $this->tracks?->pendingForUser($userId, $device->id),
        ];
    }

    /** @param array<string, string> $parameters */
    private function detailRefresh(Request $request, array $parameters): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::json(['success' => false], 401);
        }
        try {
            $device = $this->devices->find($session['record']->userId, $this->deviceId($parameters['device_id']));
            $locale = ($request->query['lang'] ?? null) === 'en' ? 'en' : 'de';
            $data = $this->refreshDeviceData($session['record']->userId, $device, $locale);
            $view = $this->view($locale);
            return Response::json([
                'success' => true,
                'position' => $data['overview']['position'],
                'status' => $data['status'] === 'inaktiv' ? 'inactive' : $data['status'],
                'last_contact_at' => $device->lastContactAt?->format('Y-m-d\TH:i:s.v\Z'),
                'pending' => $data['pending'] === null ? null : ['state' => $data['pending']->state],
                'status_html' => $view->render('devices/status', $data),
                'content_html' => $view->render('devices/readings', $data),
                'updates_html' => $view->render('devices/updates-list', $data),
            ]);
        } catch (DeviceException|FirmwareException $exception) {
            throw new HttpException(404, $exception->reason);
        }
    }

    private function firmwarePage(Request $request, string $locale, string $publicId): Response
    {
        $session = $this->session($request);
        $view = $this->view($locale);
        if ($session === null) {
            return Response::redirect($view->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $device = $this->devices->find($session['record']->userId, $this->deviceId($publicId));
            $canManage = $this->canManage($session['record']->userId, $device);
            $compatible = [];
            if ($canManage) {
                try {
                    $compatible = $this->firmware->compatibleForDevice($session['record']->userId, $device);
                } catch (FirmwareException) {
                    // A revoked management grant no longer exposes update choices.
                }
            }
            $base = ($locale === 'en' ? 'en/devices/' : 'de/geraete/') . $device->publicId;
            return Response::html($this->authenticatedPage($view, $view->text('devices.firmware_update'), 'devices/updates', [
                'device' => $device,
                'snapshot' => $this->firmware->snapshot($session['record']->userId, $device),
                'can_manage' => $canManage,
                'compatible_releases' => $compatible,
                'csrf' => $canManage ? $this->csrf->issue($session['raw']) : '',
                'firmware_action' => $view->route($base . '/firmware'),
                'back' => $view->route($base . ($locale === 'en' ? '/settings' : '/einstellungen')),
                'refresh_action' => $view->route('api/v1/web/devices/' . $device->publicId . '/detail', ['lang' => $locale]),
            ], $locale, $session, $this->accounts->isOperator($session['record']->userId)));
        } catch (DeviceException|FirmwareException $exception) {
            throw new HttpException(404, $exception->reason);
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
            $device = $this->devices->find($session['record']->userId, $this->deviceId($publicId));
            $deviceType = $request->formString('device_type_public_id');
            $deviceTypeId = $this->deviceTypeIdForUpdate($session['record']->userId, $deviceType, $device);
            $description = $request->formString('description');
            $this->devices->update($session['record']->userId, $device->id, $request->formString('name'), $description === '' ? null : $description, $deviceTypeId);
            return Response::redirect($view->route($locale === 'en' ? 'en/devices/' . $publicId . '/settings' : 'de/geraete/' . $publicId . '/einstellungen'));
        } catch (DeviceException|DeviceTypeException $exception) {
            return Response::html($this->authenticatedPage($view, $view->text('devices.device'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
        }
    }

    private function updateOperationMode(Request $request, string $locale, string $publicId): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        $view = $this->view($locale);
        try {
            $this->requireCsrf($request, $session['raw']);
            $device = $this->devices->find($session['record']->userId, $this->deviceId($publicId));
            if (!$this->canManage($session['record']->userId, $device)) {
                throw new HttpException(403, 'forbidden');
            }
            // Operation-mode changes create device commands; only an operator (who
            // must first be granted manage) may change them to avoid command spam.
            if (!$this->accounts->isOperator($session['record']->userId)) {
                throw new HttpException(403, 'forbidden');
            }
            if ($this->operationModes === null) {
                throw new HttpException(503, 'operation_mode_configuration_unavailable');
            }
            $mode = $request->formString('operation_mode');
            if (!in_array($mode, ['off', 'heartbeat', 'debug', 'debug_awake'], true)) {
                throw new DeviceException('operation_mode_invalid');
            }
            $this->operationModes->saveDesired($device->id, $mode, $this->devicesNow());
            return Response::redirect($view->route($locale === 'en' ? 'en/devices/' . $publicId . '/settings' : 'de/geraete/' . $publicId . '/einstellungen'));
        } catch (DeviceException $exception) {
            return Response::html($this->authenticatedPage($view, $view->text('devices.device'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
        }
    }

    private function updateTrackConfiguration(Request $request, string $locale, string $publicId): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        $view = $this->view($locale);
        try {
            $this->requireCsrf($request, $session['raw']);
            $device = $this->devices->find($session['record']->userId, $this->deviceId($publicId));
            if (!$this->canManage($session['record']->userId, $device)) {
                throw new HttpException(403, 'forbidden');
            }
            if ($this->trackConfigurations === null) {
                throw new HttpException(503, 'track_configuration_unavailable');
            }
            $stoppedRaw = trim($request->formString('stopped_seconds'));
            $radiusRaw = str_replace(',', '.', trim($request->formString('stillness_radius_meters')));
            $minimumRaw = str_replace(',', '.', trim($request->formString('minimum_movement_meters')));
            if (
                preg_match('/\A[0-9]+\z/D', $stoppedRaw) !== 1
                || preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/D', $radiusRaw) !== 1
                || preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/D', $minimumRaw) !== 1
            ) {
                throw new DeviceException('track_configuration_invalid');
            }
            $this->trackConfigurations->save(
                $device->id,
                (int) $stoppedRaw,
                (float) $radiusRaw,
                (float) $minimumRaw,
                $this->devicesNow(),
            );
            return Response::redirect($view->route($locale === 'en' ? 'en/devices/' . $publicId . '/settings' : 'de/geraete/' . $publicId . '/einstellungen'));
        } catch (DeviceException $exception) {
            return Response::html($this->authenticatedPage($view, $view->text('devices.device'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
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
            $device = $this->devices->find($session['record']->userId, $this->deviceId($publicId));
            $this->devices->delete($session['record']->userId, $device->id);
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/devices' : 'de/geraete'));
        } catch (DeviceException $exception) {
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('devices.device'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
        }
    }

    private function importToken(Request $request, string $locale, string $publicId): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $this->requireCsrf($request, $session['raw']);
            $device = $this->devices->find($session['record']->userId, $this->deviceId($publicId));
            $result = $this->devices->importToken($session['record']->userId, $device->id, $request->formString('device_token'));
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/devices/' . $publicId . '/settings' : 'de/geraete/' . $publicId . '/einstellungen', ['token_prefix' => $result->tokenPrefix]));
        } catch (DeviceException $exception) {
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('devices.device'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
        }
    }

    private function revokeToken(Request $request, string $locale, string $publicId): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $this->requireCsrf($request, $session['raw']);
            $device = $this->devices->find($session['record']->userId, $this->deviceId($publicId));
            $this->devices->revokeToken($session['record']->userId, $device->id);
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/devices/' . $publicId . '/settings' : 'de/geraete/' . $publicId . '/einstellungen'));
        } catch (DeviceException $exception) {
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('devices.device'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
        }
    }

    /** @param array<string, string> $parameters */
    private function refresh(Request $request, array $parameters): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::json(['success' => false], 401);
        }
        $devices = [];
        $locale = ($request->query['lang'] ?? null) === 'en' ? 'en' : 'de';
        foreach ($this->devices->list($session['record']->userId) as $device) {
            $snapshot = $this->firmware->snapshot($session['record']->userId, $device);
            $devices[] = [
                'id' => $device->publicId,
                'name' => $device->name,
                'owner_email' => $device->ownerEmail,
                'device_type_name' => $device->deviceTypeName,
                'status' => $this->status($device->lastContactAt),
                'last_contact_at' => $device->lastContactAt?->format('Y-m-d\TH:i:s.v\Z'),
                'overview' => $this->overview($session['record']->userId, $device, $locale, $snapshot),
            ];
        }
        usort($devices, fn(array $left, array $right): int => $this->compareOverview($left, $right));
        return Response::json(['success' => true, 'devices' => $devices]);
    }

    private function view(string $locale): View
    {
        return new View($this->templateDirectory, $locale);
    }

    private function deviceId(string $publicId): int
    {
        $device = $this->devices->findByPublicId($publicId);
        if ($device === null) {
            throw new DeviceException('device_not_found');
        }
        return $device->id;
    }

    /** @param list<\TrackingPlatform\Users\UserRecord> $owners */
    private function ownerByEmail(array $owners, string $email): \TrackingPlatform\Users\UserRecord
    {
        $normalized = mb_strtolower(trim($email), 'UTF-8');
        foreach ($owners as $owner) {
            if (hash_equals($owner->email, $normalized)) {
                return $owner;
            }
        }
        throw new DeviceException('owner_forbidden');
    }

    /** @param list<\TrackingPlatform\Users\UserRecord> $owners */
    private function ownerById(array $owners, int $id): \TrackingPlatform\Users\UserRecord
    {
        foreach ($owners as $owner) {
            if ($owner->id === $id) {
                return $owner;
            }
        }
        throw new DeviceException('owner_forbidden');
    }

    private function deviceTypeId(int $actorUserId, string $publicId, int $ownerUserId): ?int
    {
        if ($publicId === '') {
            return null;
        }

        return $this->deviceTypes->find($actorUserId, $publicId, $ownerUserId)->id;
    }

    private function deviceTypeIdForUpdate(int $actorUserId, string $publicId, DeviceRecord $device): ?int
    {
        if ($publicId !== '') {
            return $this->deviceTypeId($actorUserId, $publicId, $device->ownerUserId);
        }
        if ($device->deviceTypeId === null) {
            return null;
        }
        try {
            foreach ($this->deviceTypes->list($actorUserId, $device->ownerUserId) as $deviceType) {
                if ($deviceType->id === $device->deviceTypeId) {
                    return null;
                }
            }
        } catch (DeviceTypeException) {
            return $device->deviceTypeId;
        }

        return $device->deviceTypeId;
    }

    /**
     * @param array{name: string, description: string, owner_email: string, device_type_public_id: string, device_token: string} $values
     * @param list<string> $errors
     * @param list<\TrackingPlatform\Users\UserRecord> $owners
     * @return array<string, mixed>
     */
    private function formData(int $actorUserId, string $rawSession, string $action, array $values, array $errors, array $owners): array
    {
        $owner = null;
        foreach ($owners as $candidate) {
            if ($candidate->email === mb_strtolower(trim($values['owner_email']), 'UTF-8')) {
                $owner = $candidate;
                break;
            }
        }

        return [
            'csrf' => $this->csrf->issue($rawSession),
            'values' => $values,
            'errors' => $errors,
            'action' => $action,
            'owners' => $owners,
            'device_types' => $owner === null ? [] : $this->deviceTypes->list($actorUserId, $owner->id),
            'device_types_by_owner' => $this->deviceTypesByOwner($actorUserId, $owners),
        ];
    }

    /**
     * @param list<\TrackingPlatform\Users\UserRecord> $owners
     * @return array<string, list<\TrackingPlatform\DeviceTypes\DeviceTypeRecord>>
     */
    private function deviceTypesByOwner(int $actorUserId, array $owners): array
    {
        $deviceTypes = [];
        foreach ($owners as $owner) {
            $deviceTypes[$owner->email] = $this->deviceTypes->list($actorUserId, $owner->id);
        }

        return $deviceTypes;
    }

    /**
     * @param array{hardware: array<string, mixed>|null, firmware: array<string, mixed>|null, assignments: list<array<string, mixed>>, hardware_report_command: array{public_id: string, status: string, created_at: string, delivered_at: string|null, completed_at: string|null, result_received_at: string|null}|null}|null $snapshot
     * @param list<\TrackingPlatform\Telemetry\TelemetryReading>|null $readings
     * @return array{voltage: float|null, voltage_display: string|null, position: array{latitude: float, longitude: float, satellites: int|null, hdop: float|null, measured_at: string}|null, warnings: list<array{level: string, key: string, label: string}>, warning_rank: int, warning_count: int}
     */
    private function overview(int $actorUserId, DeviceRecord $device, string $locale, ?array $snapshot = null, ?array $readings = null): array
    {
        $position = null;
        if ($this->positions !== null) {
            $point = $this->positions->latest($actorUserId, $device->id);
            if ($point !== null) {
                $position = [
                    'latitude' => $point->latitude,
                    'longitude' => $point->longitude,
                    'satellites' => $point->satellites ?? null,
                    'hdop' => $point->hdop ?? null,
                    'measured_at' => $point->measuredAt->format('Y-m-d\TH:i:s.v\Z'),
                ];
            }
        }

        $voltage = null;
        $voltageDisplay = null;
        $warnings = [];
        if ($this->telemetry !== null) {
            foreach ($readings ?? $this->telemetry->latestForUser($actorUserId, $device->id, $locale) as $reading) {
                if ($reading->key === 'tracker_voltage' && $reading->parsed->isValid() && (is_int($reading->parsed->value) || is_float($reading->parsed->value)) && is_finite((float) $reading->parsed->value)) {
                    $voltage = (float) $reading->parsed->value;
                    $decimals = $reading->metadata['decimals'];
                    $formatted = is_int($decimals) ? number_format($voltage, $decimals, $locale === 'de' ? ',' : '.', '') : (string) $voltage;
                    $unit = $reading->metadata['unit'];
                    $voltageDisplay = $reading->metadata['label'] . ': ' . $formatted . ($unit === null || $unit === '' ? '' : ' ' . $unit);
                }
            }
            foreach ($this->telemetry->warningsForUser($actorUserId, $device->id) as $warning) {
                $warnings[] = ['level' => $warning->level, 'key' => $warning->messageKey, 'label' => Translator::translate($warning->messageKey, $locale)];
            }
        }

        if ($snapshot === null) {
            $snapshot = $this->firmware->snapshot($actorUserId, $device);
        }
        $hardwareReport = $snapshot['hardware_report_command'] ?? null;
        if (is_array($hardwareReport) && is_string($hardwareReport['status'] ?? null)) {
            $hardwareStatus = $hardwareReport['status'];
            if (in_array($hardwareStatus, ['pending', 'command_created', 'delivered'], true)) {
                $warnings[] = $this->warning('warning', 'hardware_report_pending', $locale);
            } elseif (in_array($hardwareStatus, ['failed', 'timed_out'], true)) {
                $warnings[] = $this->warning('critical', 'hardware_report_failed', $locale);
            }
        }
        $assignments = $snapshot['assignments'];
        usort($assignments, static function (array $left, array $right): int {
            $leftCreated = is_string($left['created_at'] ?? null) ? $left['created_at'] : '';
            $rightCreated = is_string($right['created_at'] ?? null) ? $right['created_at'] : '';
            $leftPublicId = is_string($left['public_id'] ?? null) ? $left['public_id'] : '';
            $rightPublicId = is_string($right['public_id'] ?? null) ? $right['public_id'] : '';
            return strcmp($leftCreated, $rightCreated) ?: strcmp($leftPublicId, $rightPublicId);
        });
        $firmwareFailed = false;
        foreach ($assignments as $assignment) {
            $status = is_string($assignment['status'] ?? null) ? $assignment['status'] : null;
            if ($status === 'successful') {
                $firmwareFailed = false;
            } elseif (in_array($status, ['failed', 'rolled_back'], true)) {
                $firmwareFailed = true;
            }
        }
        if ($firmwareFailed) {
            $warnings[] = $this->warning('critical', 'firmware_update_failed', $locale);
        }
        usort($warnings, fn(array $left, array $right): int => $this->compareWarnings($left, $right));
        $warningRank = 0;
        foreach ($warnings as $warning) {
            $warningRank = max($warningRank, $this->warningRank($warning['level']));
        }

        return [
            'voltage' => $voltage,
            'voltage_display' => $voltageDisplay,
            'position' => $position,
            'warnings' => $warnings,
            'warning_rank' => $warningRank,
            'warning_count' => count($warnings),
        ];
    }

    /** @return array{level: string, key: string, label: string} */
    private function warning(string $level, string $key, string $locale): array
    {
        $label = match ($key) {
            'hardware_report_pending' => Translator::translate('devices.warning.hardware_report_pending', $locale),
            'hardware_report_failed' => Translator::translate('devices.warning.hardware_report_failed', $locale),
            'firmware_update_failed' => Translator::translate('devices.warning.firmware_update_failed', $locale),
            default => $key,
        };

        return ['level' => $level, 'key' => $key, 'label' => $label];
    }

    /**
     * @param array{level: string, key: string, label: string} $left
     * @param array{level: string, key: string, label: string} $right
     */
    private function compareWarnings(array $left, array $right): int
    {
        return ($this->warningRank($right['level']) <=> $this->warningRank($left['level'])) ?: strcmp($left['key'], $right['key']);
    }

    private function warningRank(string $level): int
    {
        return match ($level) {
            'critical' => 3,
            'warning' => 2,
            'info' => 1,
            default => 0,
        };
    }

    /** @param list<array{device: DeviceRecord, status: string, manage: bool, overview: array{voltage: float|null, voltage_display: string|null, position: array{latitude: float, longitude: float, satellites: int|null, hdop: float|null, measured_at: string}|null, warnings: list<array{level: string, key: string, label: string}>, warning_rank: int, warning_count: int}}> $cards */
    private function sortCards(array &$cards): void
    {
        usort($cards, function (array $left, array $right): int {
            $leftOverview = $left['overview'];
            $rightOverview = $right['overview'];
            $comparison = ((int) ($rightOverview['warning_rank'] ?? 0) <=> (int) ($leftOverview['warning_rank'] ?? 0));
            if ($comparison !== 0) {
                return $comparison;
            }
            $comparison = ((int) ($rightOverview['warning_count'] ?? 0) <=> (int) ($leftOverview['warning_count'] ?? 0));
            if ($comparison !== 0) {
                return $comparison;
            }
            $comparison = strcmp(mb_strtolower($left['device']->name, 'UTF-8'), mb_strtolower($right['device']->name, 'UTF-8'));
            return $comparison !== 0 ? $comparison : strcmp($left['device']->publicId, $right['device']->publicId);
        });
    }

    /**
     * @param array{id: string, name: string, status: string, last_contact_at: string|null, overview: array{voltage: float|null, voltage_display: string|null, position: array{latitude: float, longitude: float, satellites: int|null, hdop: float|null, measured_at: string}|null, warnings: list<array{level: string, key: string, label: string}>, warning_rank: int, warning_count: int}} $left
     * @param array{id: string, name: string, status: string, last_contact_at: string|null, overview: array{voltage: float|null, voltage_display: string|null, position: array{latitude: float, longitude: float, satellites: int|null, hdop: float|null, measured_at: string}|null, warnings: list<array{level: string, key: string, label: string}>, warning_rank: int, warning_count: int}} $right
     */
    private function compareOverview(array $left, array $right): int
    {
        $leftOverview = is_array($left['overview'] ?? null) ? $left['overview'] : [];
        $rightOverview = is_array($right['overview'] ?? null) ? $right['overview'] : [];
        $comparison = ((int) ($rightOverview['warning_rank'] ?? 0) <=> (int) ($leftOverview['warning_rank'] ?? 0));
        if ($comparison !== 0) {
            return $comparison;
        }
        $comparison = ((int) ($rightOverview['warning_count'] ?? 0) <=> (int) ($leftOverview['warning_count'] ?? 0));
        if ($comparison !== 0) {
            return $comparison;
        }
        $leftName = is_string($left['name'] ?? null) ? mb_strtolower($left['name'], 'UTF-8') : '';
        $rightName = is_string($right['name'] ?? null) ? mb_strtolower($right['name'], 'UTF-8') : '';
        $comparison = strcmp($leftName, $rightName);
        return $comparison !== 0 ? $comparison : strcmp((string) ($left['id'] ?? ''), (string) ($right['id'] ?? ''));
    }

    private function canManage(int $actorUserId, DeviceRecord $device): bool
    {
        try {
            $this->firmware->compatibleForDevice($actorUserId, $device);

            return true;
        } catch (FirmwareException) {
            return false;
        }
    }

    private function status(?\DateTimeImmutable $lastContactAt): string
    {
        if ($lastContactAt === null) {
            return 'offline';
        }
        $now = $this->devicesNow();
        $ageMicros = max(0, $this->microseconds($now) - $this->microseconds($lastContactAt));
        $age = $ageMicros / 1_000_000;
        return $age <= 300 ? 'online' : ($age <= 3600 ? 'inaktiv' : 'offline');
    }

    private function microseconds(\DateTimeImmutable $date): int
    {
        return $date->getTimestamp() * 1_000_000 + (int) $date->format('u');
    }

    private function devicesNow(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
