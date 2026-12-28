<?php

declare(strict_types=1);

namespace TrackingPlatform\Activities;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Devices\DeviceException;
use TrackingPlatform\Devices\DeviceRecord;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Web\AuthenticatedController;

final class ActivityController extends AuthenticatedController
{
    public function __construct(
        private readonly ActivityService $activities,
        private readonly DeviceService $devices,
        SessionService $sessions,
        CsrfService $csrf,
        SessionConfig $sessionConfiguration,
        string $templateDirectory,
        private readonly AccessPolicy $access,
    ) {
        parent::__construct($sessions, $csrf, $sessionConfiguration, $templateDirectory);
    }

    public function registerRoutes(Router $router): void
    {
        $router->add('GET', 'de/geraete/{device_id}/aktivitaeten', fn(Request $request, array $parameters): Response => $this->browserList($request, 'de', $parameters['device_id']));
        $router->add('GET', 'de/geraete/{device_id}/aktivitaeten/{activity_id}', fn(Request $request, array $parameters): Response => $this->browserDetail($request, 'de', $parameters['device_id'], $parameters['activity_id']));
        $router->add('GET', 'en/devices/{device_id}/activities', fn(Request $request, array $parameters): Response => $this->browserList($request, 'en', $parameters['device_id']));
        $router->add('GET', 'en/devices/{device_id}/activities/{activity_id}', fn(Request $request, array $parameters): Response => $this->browserDetail($request, 'en', $parameters['device_id'], $parameters['activity_id']));
        $router->add('GET', 'api/v1/web/devices/{device_id}/activities', $this->apiList(...));
        $router->add('GET', 'api/v1/web/devices/{device_id}/activities/{activity_id}', $this->apiDetail(...));
    }

    private function browserList(Request $request, string $locale, string $publicDeviceId): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $device = $this->deviceForUser($session['record']->userId, $publicDeviceId);
            $offset = $this->queryInt($request, 'offset', 0);
            $page = $this->activities->listPageForUser($session['record']->userId, $device->id, 100, $offset);
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('activities.title'), 'activities/list', [
                'device' => $device,
                'activities' => $page->activities,
                'has_more' => $page->hasMore,
                'offset' => $offset,
                'page_action' => $request->route,
            ], $locale, $session, $this->access->isOperator($session['record']->userId)));
        } catch (DeviceException|ActivityException $exception) {
            throw $this->httpError($exception->reason);
        }
    }

    private function browserDetail(Request $request, string $locale, string $publicDeviceId, string $activityId): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $device = $this->deviceForUser($session['record']->userId, $publicDeviceId);
            $offset = $this->queryInt($request, 'offset', 0);
            $detail = $this->activities->detailPageForUser($session['record']->userId, $device->id, $activityId, 500, $offset);
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('activities.activity'), 'activities/detail', [
                'device' => $device,
                'activity' => $detail['activity'],
                'positions' => $detail['positions']->positions,
                'has_more' => $detail['positions']->hasMore,
                'offset' => $offset,
                'page_action' => $request->route,
                'locale' => $locale,
            ], $locale, $session, $this->access->isOperator($session['record']->userId)));
        } catch (DeviceException|ActivityException $exception) {
            throw $this->httpError($exception->reason);
        }
    }

    /** @param array<string, string> $parameters */
    private function apiList(Request $request, array $parameters): Response
    {
        $userId = $this->apiUser($request);
        try {
            $device = $this->deviceForUser($userId, $parameters['device_id']);
            $page = $this->activities->listPageForUser($userId, $device->id, $this->queryInt($request, 'limit', 100), $this->queryInt($request, 'offset', 0));
            return Response::json(['success' => true, 'activities' => array_map($this->activity(...), $page->activities), 'has_more' => $page->hasMore]);
        } catch (DeviceException|ActivityException $exception) {
            throw $this->httpError($exception->reason);
        }
    }

    /** @param array<string, string> $parameters */
    private function apiDetail(Request $request, array $parameters): Response
    {
        $userId = $this->apiUser($request);
        try {
            $device = $this->deviceForUser($userId, $parameters['device_id']);
            $detail = $this->activities->detailPageForUser($userId, $device->id, $parameters['activity_id'], $this->queryInt($request, 'limit', 500), $this->queryInt($request, 'offset', 0));
            return Response::json(['success' => true, 'activity' => $this->activity($detail['activity']), 'positions' => array_map($this->position(...), $detail['positions']->positions), 'has_more' => $detail['positions']->hasMore]);
        } catch (DeviceException|ActivityException $exception) {
            throw $this->httpError($exception->reason);
        }
    }

    private function view(string $locale): View
    {
        return new View($this->templateDirectory, $locale);
    }

    private function apiUser(Request $request): int
    {
        $session = $this->session($request);
        if ($session === null) {
            throw new HttpException(401, 'unauthorized');
        }

        return $session['record']->userId;
    }

    private function deviceForUser(int $userId, string $publicId): DeviceRecord
    {
        $device = $this->devices->findByPublicId($publicId);
        if ($device === null) {
            throw new DeviceException('device_not_found');
        }

        return $this->devices->find($userId, $device->id);
    }

    private function queryInt(Request $request, string $key, int $default): int
    {
        $value = $request->query[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (!is_string($value) || preg_match('/\A[0-9]+\z/D', $value) !== 1) {
            throw new HttpException(422, 'invalid_number');
        }

        return (int) $value;
    }

    /** @return array<string, mixed> */
    private function activity(ActivityRecord $activity): array
    {
        return [
            'id' => $activity->publicId,
            'device_id' => $activity->deviceId,
            'created_by_user_id' => $activity->createdByUserId,
            'client_activity_id' => $activity->clientActivityId,
            'activity_type' => $activity->activityType,
            'status' => $activity->status,
            'started_at' => $activity->startedAt?->format('Y-m-d\TH:i:s.v\Z'),
            'ended_at' => $activity->endedAt?->format('Y-m-d\TH:i:s.v\Z'),
            'created_at' => $activity->createdAt->format('Y-m-d\TH:i:s.v\Z'),
            'updated_at' => $activity->updatedAt->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }

    /** @return array<string, mixed> */
    private function position(ActivityPosition $position): array
    {
        return [
            'id' => $position->id,
            'measured_at' => $position->measuredAt->format('Y-m-d\TH:i:s.v\Z'),
            'latitude' => $position->latitude,
            'longitude' => $position->longitude,
            'satellites' => $position->satellites,
            'hdop' => $position->hdop,
            'linked_at' => $position->linkedAt->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }

    private function httpError(string $reason): HttpException
    {
        $status = match ($reason) {
            'activity_not_found', 'device_not_found' => 404,
            'activity_pagination', 'activity_position_pagination' => 422,
            default => 403,
        };

        return new HttpException($status, $reason);
    }
}
