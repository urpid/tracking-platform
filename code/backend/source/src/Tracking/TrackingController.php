<?php

declare(strict_types=1);

namespace TrackingPlatform\Tracking;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use DateTimeZone;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Devices\DeviceException;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Positions\CurrentPosition;
use TrackingPlatform\Positions\PositionPoint;
use TrackingPlatform\Positions\PositionReadException;
use TrackingPlatform\Positions\PositionReadService;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Time\Clock;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Telemetry\HardwareReadService;
use TrackingPlatform\Telemetry\TelemetryException;
use TrackingPlatform\Telemetry\TelemetryReading;
use TrackingPlatform\Telemetry\TelemetryService;
use TrackingPlatform\Web\AuthenticatedController;

final class TrackingController extends AuthenticatedController
{
    public function __construct(
        private readonly DeviceService $devices,
        private readonly PositionReadService $positions,
        private readonly TelemetryService $telemetry,
        private readonly HardwareReadService $hardware,
        private readonly TrackService $tracks,
        private readonly Clock $clock,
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
        foreach ([['de', 'de/geraete', 'telemetrie', 'einstellungen', 'tracks', 'korrektur'], ['en', 'en/devices', 'telemetry', 'settings', 'tracks', 'adjustment']] as [$locale, $base, $telemetry, $settings, $tracks, $adjustment]) {
            $router->add('GET', $base . '/{device_id}/' . $telemetry, fn(Request $request, array $parameters): Response => $this->telemetryPage($request, $locale, $parameters['device_id']));
            $router->add('POST', $base . '/{device_id}/' . $telemetry . '/' . $settings, fn(Request $request, array $parameters): Response => $this->updateTelemetrySettings($request, $locale, $parameters['device_id']));
            $router->add('GET', $base . '/{device_id}/' . $tracks, fn(Request $request, array $parameters): Response => $this->tracksPage($request, $locale, $parameters['device_id']));
            $router->add('GET', $base . '/{device_id}/' . $tracks . '/{track_id}', fn(Request $request, array $parameters): Response => $this->trackPage($request, $locale, $parameters['device_id'], $parameters['track_id']));
            $router->add('POST', $base . '/{device_id}/' . $tracks . '/{track_id}/' . $adjustment, fn(Request $request, array $parameters): Response => $this->adjustTrack($request, $locale, $parameters['device_id'], $parameters['track_id']));
            $router->add('GET', $base . '/{device_id}/' . ($locale === 'en' ? 'track-adjustments' : 'trackkorrekturen') . '/{job_id}', fn(Request $request, array $parameters): Response => $this->adjustmentPage($request, $locale, $parameters['device_id'], $parameters['job_id']));
        }
        $router->add('GET', 'api/v1/web/devices/{device_id}/position', $this->latest(...));
        $router->add('GET', 'api/v1/web/devices/{device_id}/history', $this->history(...));
        $router->add('GET', 'api/v1/web/devices/{device_id}/telemetry', $this->measurementsApi(...));
        $router->add('GET', 'api/v1/web/devices/{device_id}/hardware', $this->hardwareApi(...));
        $router->add('GET', 'api/v1/web/devices/{device_id}/tracks', $this->tracksApi(...));
        $router->add('GET', 'api/v1/web/devices/{device_id}/track-neighbor', $this->adjacentTrackApi(...));
        $router->add('GET', 'api/v1/web/devices/{device_id}/track-day', $this->trackDayApi(...));
        $router->add('GET', 'api/v1/web/devices/{device_id}/track-days', $this->trackCalendarApi(...));
        $router->add('POST', 'api/v1/web/devices/{device_id}/tracks/{track_id}/map', $this->trackMapApi(...));
        $router->add('POST', 'api/v1/web/devices/{device_id}/tracks/{track_id}/edit', $this->trackEditApi(...));
        $router->add('GET', 'api/v1/web/devices/{device_id}/tracks/{track_id}', $this->trackApi(...));
        $router->add('GET', 'api/v1/web/devices/{device_id}/track-adjustments/{job_id}', $this->adjustmentApi(...));
    }

    /** @param array<string,string> $parameters */
    private function latest(Request $request, array $parameters): Response
    {
        $userId = $this->apiUser($request);
        $device = $this->device($parameters['device_id'], $userId);
        $point = $this->positions->latest($userId, $device->id);
        $pending = $this->tracks->pendingForUser($userId, $device->id);
        return Response::json(['success' => true, 'position' => $point === null ? null : $this->point($point), 'status' => $this->deviceStatus($device->lastContactAt), 'last_contact_at' => $device->lastContactAt?->format('Y-m-d\TH:i:s.v\Z'), 'pending' => $pending === null ? null : $this->recompute($pending)]);
    }

    /** @param array<string,string> $parameters */
    private function history(Request $request, array $parameters): Response
    {
        $userId = $this->apiUser($request);
        $device = $this->device($parameters['device_id'], $userId);
        $today = ($request->query['today'] ?? null) === '1';
        [$from, $to, $timezone, $timezoneValid] = $today ? $this->todayRange($request) : [...$this->range($request), 'UTC', true];
        $offset = $this->queryInt($request, 'offset', 0);
        if ($offset !== 0) {
            throw new HttpException(422, 'history_offset_not_supported');
        }
        try {
            $page = $this->positions->historyForMap($userId, $device->id, $from, $to, $this->queryInt($request, 'target', $this->queryInt($request, 'limit', 1000)));
        } catch (PositionReadException $exception) {
            throw new HttpException(422, $exception->reason);
        }
        return Response::json(['success' => true, 'from' => $from->format('Y-m-d\TH:i:s.v\Z'), 'to' => $to->format('Y-m-d\TH:i:s.v\Z'), 'today' => $today, 'timezone' => $timezone, 'timezone_valid' => $timezoneValid, 'positions' => array_map($this->point(...), $page->points), 'boundaries' => $page->boundaries, 'has_more' => $page->hasMore, 'reduced' => $page->reduced, 'source_count' => $page->sourceCount]);
    }

    /** @param array<string,string> $parameters */
    private function measurementsApi(Request $request, array $parameters): Response
    {
        $userId = $this->apiUser($request);
        $device = $this->device($parameters['device_id'], $userId);
        $readings = $this->telemetry->latestForUser($userId, $device->id, $this->locale($request));
        $position = $this->positions->latest($userId, $device->id);
        return Response::json(['success' => true, 'telemetry' => array_map($this->reading(...), $readings), 'position' => $position === null ? null : $this->point($position)]);
    }

    /** @param array<string,string> $parameters */
    private function hardwareApi(Request $request, array $parameters): Response
    {
        $userId = $this->apiUser($request);
        $device = $this->device($parameters['device_id'], $userId);
        $state = $this->hardware->latestForUser($userId, $device->id);
        return Response::json(['success' => true, 'hardware' => $state['hardware']?->values, 'reported_at' => $state['hardware']?->reportedAt->format('Y-m-d\TH:i:s.v\Z'), 'firmware' => $state['firmware']]);
    }

    /** @param array<string,string> $parameters */
    private function tracksApi(Request $request, array $parameters): Response
    {
        $userId = $this->apiUser($request);
        $device = $this->device($parameters['device_id'], $userId);
        $pending = $this->tracks->pendingForUser($userId, $device->id);
        try {
            $page = $this->tracks->listPageForUser($userId, $device->id, $this->queryInt($request, 'limit', 100), $this->queryInt($request, 'offset', 0));
        } catch (TrackException $exception) {
            throw new HttpException(422, $exception->reason);
        }
        return Response::json(['success' => true, 'tracks' => array_map($this->track(...), $page->tracks), 'has_more' => $page->hasMore, 'recompute' => $pending === null ? null : $this->recompute($pending)]);
    }

    /** @param array<string,string> $parameters */
    private function trackApi(Request $request, array $parameters): Response
    {
        $userId = $this->apiUser($request);
        $device = $this->device($parameters['device_id'], $userId);
        try {
            $detail = $this->tracks->detailPageForUser($userId, $device->id, $parameters['track_id'], $this->queryInt($request, 'limit', 500), $this->queryInt($request, 'offset', 0));
        } catch (TrackException $exception) {
            throw new HttpException($exception->reason === 'track_not_found' ? 404 : 422, $exception->reason);
        }
        $pending = $this->tracks->pendingForUser($userId, $device->id);
        return Response::json(['success' => true, 'track' => $this->track($detail['track']), 'positions' => array_map($this->point(...), $detail['positions']), 'has_more' => $detail['hasMore'], 'recompute' => $pending === null ? null : $this->recompute($pending)]);
    }

    /** @param array<string,string> $parameters */
    private function trackDayApi(Request $request, array $parameters): Response
    {
        $userId = $this->apiUser($request);
        $device = $this->device($parameters['device_id'], $userId);
        $date = $request->query['date'] ?? null;
        $timezone = $request->query['timezone'] ?? 'UTC';
        if (($date !== null && !is_string($date)) || !is_string($timezone)) {
            throw new HttpException(422, 'track_date');
        }
        try {
            $page = $this->tracks->dayPageForUser($userId, $device->id, $date, $timezone, $this->queryInt($request, 'offset', 0));
            $page['tracks'] = array_map($this->track(...), $page['tracks']);
            return Response::json(['success' => true] + $page);
        } catch (TrackException $error) {
            throw new HttpException(422, $error->reason);
        }
    }

    /** @param array<string,string> $parameters */
    private function trackCalendarApi(Request $request, array $parameters): Response
    {
        $userId = $this->apiUser($request);
        $device = $this->device($parameters['device_id'], $userId);
        $month = $request->query['month'] ?? null;
        $timezone = $request->query['timezone'] ?? 'UTC';
        if (($month !== null && !is_string($month)) || !is_string($timezone)) {
            throw new HttpException(422, 'track_date');
        }
        try {
            return Response::json(['success' => true] + $this->tracks->calendarForUser($userId, $device->id, $month, $timezone));
        } catch (TrackException $error) {
            throw new HttpException(422, $error->reason);
        }
    }

    /** @param array<string,string> $parameters */
    private function trackMapApi(Request $request, array $parameters): Response
    {
        $userId = $this->apiUser($request);
        $device = $this->device($parameters['device_id'], $userId);
        $session = $this->session($request);
        if ($session === null) {
            throw new HttpException(401, 'authentication_required');
        }
        $this->requireCsrf($request, $session['raw']);
        $request->requireJsonContentType();
        try {
            $body = json_decode($request->body(120000), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException(422, 'track_map_request');
        }
        if (!is_array($body) || !is_int($body['revision'] ?? null) || !is_int($body['target'] ?? null) || !is_array($body['known_ids'] ?? null) || !array_is_list($body['known_ids'])) {
            throw new HttpException(422, 'track_map_request');
        }
        $known = [];
        foreach ($body['known_ids'] as $id) {
            if (!is_int($id) || $id < 1) {
                throw new HttpException(422, 'track_map_request');
            } $known[] = $id;
        }
        $selected = $body['selected_id'] ?? null;
        if ($selected !== null && !is_int($selected)) {
            throw new HttpException(422, 'track_map_request');
        }
        $bounds = null;
        if (($body['bounds'] ?? null) !== null) {
            if (!is_array($body['bounds'])) {
                throw new HttpException(422, 'track_map_request');
            }
            $bounds = [];
            foreach (['south', 'west', 'north', 'east'] as $key) {
                $value = $body['bounds'][$key] ?? null;
                if ((!is_float($value) && !is_int($value)) || !is_finite((float) $value)) {
                    throw new HttpException(422, 'track_map_request');
                }
                $bounds[$key] = (float) $value;
            }
        }
        try {
            $result = $this->tracks->mapForUser($userId, $device->id, $parameters['track_id'], $body['revision'], $body['target'], $bounds, $known, $selected);
            $result['track'] = $this->track($result['track']) + ['first_position_id' => $result['track']->startPositionId, 'last_position_id' => $result['track']->endPositionId];
            $result['previous'] = $result['previous'] === null ? null : $this->track($result['previous']);
            return Response::json(['success' => true, 'can_manage' => $this->tracks->canManageForUser($userId, $device->id)] + $result);
        } catch (TrackException $error) {
            return Response::json(['success' => false, 'error' => $error->reason], $error->reason === 'revision_conflict' ? 409 : ($error->reason === 'track_not_found' ? 404 : 422));
        }
    }

    /** @param array<string,string> $parameters */
    private function trackEditApi(Request $request, array $parameters): Response
    {
        $userId = $this->apiUser($request);
        $device = $this->device($parameters['device_id'], $userId);
        $session = $this->session($request);
        if ($session === null) {
            throw new HttpException(401, 'authentication_required');
        }
        $this->requireCsrf($request, $session['raw']);
        $request->requireJsonContentType();
        try {
            $body = json_decode($request->body(4096), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException(422, 'adjustment');
        }
        if (!is_array($body) || !is_string($body['action'] ?? null) || !in_array($body['action'], ['split', 'merge', 'invalidate'], true) || !is_int($body['expected_revision'] ?? null) || $body['expected_revision'] < 1) {
            throw new HttpException(422, 'adjustment');
        }
        $details = [];
        if ($body['action'] === 'split') {
            if (!is_int($body['position_id'] ?? null)) {
                throw new HttpException(422, 'track_position');
            }
            $details['position_id'] = $body['position_id'];
        }
        if ($body['action'] === 'merge') {
            if (!is_string($body['previous_id'] ?? null) || !is_int($body['previous_revision'] ?? null)) {
                throw new HttpException(422, 'merge_tracks');
            }
            $details = ['previous_only' => true, 'track_sources' => [['id' => $body['previous_id'], 'revision' => $body['previous_revision']]]];
        }
        try {
            $result = $this->tracks->applyAdjustment($userId, $device->id, $parameters['track_id'], $body['action'], $details, $this->clock->now(), $body['expected_revision']);
            return Response::json(['success' => true, 'created_track_ids' => $result->createdTrackIds]);
        } catch (TrackException $error) {
            return Response::json(['success' => false, 'error' => $error->reason], $error->reason === 'forbidden' ? 403 : ($error->reason === 'revision_conflict' ? 409 : 422));
        }
    }

    /** @param array<string,string> $parameters */
    private function adjacentTrackApi(Request $request, array $parameters): Response
    {
        $userId = $this->apiUser($request);
        $device = $this->device($parameters['device_id'], $userId);
        $anchor = $request->query['anchor'] ?? null;
        $direction = $request->query['direction'] ?? null;
        if (!is_string($anchor) || $anchor === '' || !is_string($direction)) {
            throw new HttpException(422, 'track_navigation');
        }
        try {
            $track = $this->tracks->adjacentForUser($userId, $device->id, $anchor, $direction);
        } catch (TrackException $exception) {
            throw new HttpException($exception->reason === 'track_not_found' ? 404 : 422, $exception->reason);
        }
        return Response::json(['success' => true, 'track' => $track === null ? null : $this->track($track)]);
    }

    private function telemetryPage(Request $request, string $locale, string $publicId): Response
    {
        $session = $this->browserSession($request, $locale);
        $device = $this->device($publicId, $session['record']->userId);
        $readings = $this->telemetry->latestForUser($session['record']->userId, $device->id, $locale);
        $position = $this->positions->latest($session['record']->userId, $device->id);
        $hardware = $this->hardware->latestForUser($session['record']->userId, $device->id);
        return Response::html($this->authenticatedPage($this->view($locale), $this->view($locale)->text('telemetry.title'), 'tracking/telemetry', ['device' => $device, 'readings' => $readings, 'position' => $position === null ? null : $this->point($position), 'modules' => $this->telemetry->settingsForUser($session['record']->userId, $device->id, $locale), 'hardware' => $hardware, 'csrf' => $this->csrf->issue($session['raw']), 'action' => $this->view($locale)->route($request->route), 'settings_action' => $this->view($locale)->route($request->route . '/' . ($locale === 'en' ? 'settings' : 'einstellungen')), 'telemetry_endpoint' => $this->view($locale)->route('api/v1/web/devices/' . $device->publicId . '/telemetry', ['lang' => $locale])], $locale, $session, $this->access->isOperator($session['record']->userId)));
    }

    private function tracksPage(Request $request, string $locale, string $publicId): Response
    {
        $session = $this->browserSession($request, $locale);
        $device = $this->device($publicId, $session['record']->userId);
        return Response::html($this->authenticatedPage($this->view($locale), $this->view($locale)->text('tracks.title'), 'tracking/tracks', ['device' => $device, 'can_manage' => $this->tracks->canManageForUser($session['record']->userId, $device->id), 'pending' => $this->tracks->pendingForUser($session['record']->userId, $device->id), 'csrf' => $this->csrf->issue($session['raw']), 'initial_track' => null], $locale, $session, $this->access->isOperator($session['record']->userId)));
    }

    private function trackPage(Request $request, string $locale, string $publicId, string $trackId): Response
    {
        $session = $this->browserSession($request, $locale);
        $device = $this->device($publicId, $session['record']->userId);
        try {
            $detail = $this->tracks->detailPageForUser($session['record']->userId, $device->id, $trackId, 1);
        } catch (TrackException $error) {
            throw new HttpException($error->reason === 'track_not_found' ? 404 : 422, $error->reason);
        }
        return Response::html($this->authenticatedPage($this->view($locale), $this->view($locale)->text('tracks.title'), 'tracking/tracks', ['device' => $device, 'can_manage' => $this->tracks->canManageForUser($session['record']->userId, $device->id), 'pending' => $this->tracks->pendingForUser($session['record']->userId, $device->id), 'csrf' => $this->csrf->issue($session['raw']), 'initial_track' => $this->track($detail['track'])], $locale, $session, $this->access->isOperator($session['record']->userId)));
    }

    private function adjustTrack(Request $request, string $locale, string $publicId, string $trackId): Response
    {
        $session = $this->browserSession($request, $locale);
        $device = $this->device($publicId, $session['record']->userId);
        try {
            $this->requireCsrf($request, $session['raw']);
            $action = $request->formString('action');
            if (!in_array($action, ['invalidate', 'split', 'merge'], true)) {
                throw new TrackException('adjustment');
            }
            $details = [];
            if ($action === 'split' && $request->formString('position_id') !== '') {
                $details['position_id'] = $request->formString('position_id');
            }
            if ($action === 'merge') {
                if (isset($request->form['track_ids']) && !isset($request->form['track_sources'])) {
                    throw new TrackException('revision_conflict');
                }
                $rawSources = $request->form['track_sources'] ?? [];
                $jsonSources = $request->form['track_sources_json'] ?? null;
                if ($jsonSources !== null) {
                    if (!is_string($jsonSources)) {
                        throw new TrackException('merge_tracks');
                    }
                    try {
                        $decodedSources = json_decode($jsonSources, true, flags: JSON_THROW_ON_ERROR);
                    } catch (\JsonException) {
                        throw new TrackException('merge_tracks');
                    }
                    if (!is_array($decodedSources) || !array_is_list($decodedSources)) {
                        throw new TrackException('merge_tracks');
                    }
                    if ($decodedSources !== [] || !isset($request->form['track_sources'])) {
                        $rawSources = $decodedSources;
                    }
                }
                if (!is_array($rawSources)) {
                    throw new TrackException('merge_tracks');
                }
                $selected = array_values(array_filter(array_map(static fn(mixed $value): string => is_string($value) ? trim($value) : '', $rawSources), static fn(string $value): bool => $value !== ''));
                $details['track_sources'] = [];
                foreach ($selected as $value) {
                    $separator = strrpos($value, ':');
                    if ($separator === false) {
                        throw new TrackException('merge_tracks');
                    }
                    $revision = filter_var(substr($value, $separator + 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if (!is_int($revision)) {
                        throw new TrackException('revision_conflict');
                    }
                    $details['track_sources'][] = ['id' => substr($value, 0, $separator), 'revision' => $revision];
                }
            }
            $rawRevision = $request->formString('expected_revision');
            $validatedRevision = filter_var($rawRevision, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_int($validatedRevision)) {
                throw new TrackException('revision_conflict');
            }
            $result = $this->tracks->applyAdjustment($session['record']->userId, $device->id, $trackId, $action, $details, $this->clock->now(), $validatedRevision);
            $base = ($locale === 'en' ? 'en/devices/' : 'de/geraete/') . $publicId . '/tracks';
            $route = $result->createdTrackIds === [] ? $base : $base . '/' . $result->createdTrackIds[0];
            return Response::redirect($this->view($locale)->route($route));
        } catch (TrackException $exception) {
            $view = $this->view($locale);
            $status = $exception->reason === 'forbidden' ? 403 : 422;
            return Response::html($this->authenticatedPage($view, $view->text('tracking.track'), 'error', ['status' => $status, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->access->isOperator($session['record']->userId)), $status);
        }
    }

    private function adjustmentPage(Request $request, string $locale, string $publicId, string $jobId): Response
    {
        $session = $this->browserSession($request, $locale);
        $device = $this->device($publicId, $session['record']->userId);
        try {
            $job = $this->tracks->adjustmentForUser($session['record']->userId, $device->id, $jobId);
        } catch (TrackException $failure) {
            throw new HttpException(404, $failure->reason);
        }
        $view = $this->view($locale);
        return Response::html($this->authenticatedPage($view, $view->text('tracking.adjustment'), 'tracking/adjustment', [
            'device' => $device, 'job' => $this->adjustmentStatus($job, $device->publicId, $locale, $this->tracks->pendingForUser($session['record']->userId, $device->id, $this->clock->now()) !== null),
            'refresh_action' => $view->route('api/v1/web/devices/' . $device->publicId . '/track-adjustments/' . $jobId, ['lang' => $locale]),
        ], $locale, $session, $this->access->isOperator($session['record']->userId)));
    }

    /** @param array<string, string> $parameters */
    private function adjustmentApi(Request $request, array $parameters): Response
    {
        $userId = $this->apiUser($request);
        $device = $this->device($parameters['device_id'], $userId);
        try {
            $job = $this->tracks->adjustmentForUser($userId, $device->id, $parameters['job_id']);
        } catch (TrackException $failure) {
            throw new HttpException(404, $failure->reason);
        }
        return Response::json(['success' => true, 'job' => $this->adjustmentStatus($job, $device->publicId, $this->locale($request), $this->tracks->pendingForUser($userId, $device->id, $this->clock->now()) !== null)]);
    }

    /** @return array{state: string, complete: bool, processing_pending: bool, message: string, result_url: string|null, result_urls: list<string>} */
    private function adjustmentStatus(TrackAdjustmentJob $job, string $devicePublicId, string $locale, bool $processingPending): array
    {
        $view = $this->view($locale);
        $complete = $job->state === 'published';
        $message = $view->text(match ($job->state) {
            'pending' => 'tracking.adjustment_queued', 'running' => 'tracking.adjustment_in_progress',
            'failed' => 'tracking.adjustment_retry', 'published' => 'tracking.adjustment_complete',
            default => throw new HttpException(500, 'adjustment_state'),
        });
        $url = null;
        $urls = [];
        if ($complete) {
            if (!is_bool($job->result['success'] ?? null)) {
                throw new HttpException(500, 'adjustment_state');
            }
            if ($job->result['success']) {
                $target = $job->result['track_id'] ?? null;
                $ids = $job->result['track_ids'] ?? null;
                if (!is_array($ids) || !array_is_list($ids) || count($ids) < 1 || count($ids) > 2 || ($target !== null && $target !== $ids[0])) {
                    throw new HttpException(500, 'adjustment_state');
                }
                foreach ($ids as $id) {
                    if (!is_string($id) || preg_match('/^trp_[A-Za-z0-9_-]{22}$/D', $id) !== 1) {
                        throw new HttpException(500, 'adjustment_state');
                    }
                }
                $base = ($locale === 'en' ? 'en/devices/' : 'de/geraete/') . $devicePublicId . '/tracks';
                if ($target === null) {
                    $urls[] = $view->route($base);
                } else {
                    foreach ($ids as $id) {
                        $urls[] = $view->route($base . '/' . $id);
                    }
                }
                $url = $urls[0];
                if ($processingPending) {
                    $message = $view->text('tracking.adjustment_saved_processing');
                }
            } else {
                $reason = $job->result['error'] ?? null;
                if (!is_string($reason)) {
                    throw new HttpException(500, 'adjustment_state');
                }
                $message = $view->text('tracking.adjustment_rejected') . ' ' . $this->browserError($view, $reason);
            }
        }
        return ['state' => $job->state, 'complete' => $complete, 'processing_pending' => $processingPending, 'message' => $message, 'result_url' => $url, 'result_urls' => $urls];
    }

    private function updateTelemetrySettings(Request $request, string $locale, string $publicId): Response
    {
        $session = $this->browserSession($request, $locale);
        $device = $this->device($publicId, $session['record']->userId);
        $this->requireCsrf($request, $session['raw']);
        $submitted = $request->form['modules'] ?? null;
        if (!is_array($submitted)) {
            throw new HttpException(422, 'invalid_telemetry_settings');
        }
        $updates = [];
        foreach ($submitted as $row) {
            if (!is_array($row)) {
                throw new HttpException(422, 'invalid_telemetry_settings');
            }
            $key = $row['key'] ?? null;
            $enabled = $row['enabled'] ?? '0';
            $rawSettings = $row['settings_json'] ?? null;
            if (!is_string($key) || !is_string($enabled) || !in_array($enabled, ['0', '1'], true) || !is_string($rawSettings) || array_key_exists($key, $updates)) {
                throw new HttpException(422, 'invalid_telemetry_settings');
            }
            $settings = [];
            try {
                $decoded = json_decode($rawSettings, true, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new HttpException(422, 'invalid_telemetry_settings');
            }
            if (!is_array($decoded)) {
                throw new HttpException(422, 'invalid_telemetry_settings');
            }
            foreach ($decoded as $settingKey => $value) {
                if (!is_string($settingKey)) {
                    throw new HttpException(422, 'invalid_telemetry_settings');
                }
                $settings[$settingKey] = $value;
            }
            $updates[$key] = ['enabled' => $enabled === '1', 'settings' => $settings];
        }
        try {
            $this->telemetry->updateAllSettings($session['record']->userId, $device->id, $updates, $this->clock->now());
        } catch (TelemetryException $exception) {
            if ($exception->reason === 'forbidden') {
                throw new HttpException(403, 'forbidden');
            }
            throw new HttpException(422, $exception->reason);
        }
        $telemetryRoute = ($locale === 'en' ? 'en/devices/' : 'de/geraete/') . $publicId . '/' . ($locale === 'en' ? 'telemetry' : 'telemetrie');
        return Response::redirect($this->view($locale)->route($telemetryRoute));
    }

    /** @return array{raw:string,record:\TrackingPlatform\Auth\SessionRecord} */
    private function browserSession(Request $request, string $locale): array
    {
        $session = $this->session($request);
        if ($session === null) {
            throw new HttpException(303, 'login_required', ['Location' => $this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden')]);
        }
        return $session;
    }

    private function apiUser(Request $request): int
    {
        $session = $this->session($request);
        if ($session === null) {
            throw new HttpException(401, 'unauthorized');
        }
        return $session['record']->userId;
    }

    private function device(string $publicId, ?int $actorUserId = null): \TrackingPlatform\Devices\DeviceRecord
    {
        $device = $this->devices->findByPublicId($publicId);
        if ($device === null) {
            throw new HttpException(404, 'device_not_found');
        }
        if ($actorUserId !== null) {
            try {
                return $this->devices->find($actorUserId, $device->id);
            } catch (DeviceException $exception) {
                throw new HttpException($exception->reason === 'device_not_found' ? 404 : 403, $exception->reason === 'device_not_found' ? 'device_not_found' : 'forbidden');
            }
        }
        return $device;
    }

    /** @return array{0:DateTimeImmutable,1:DateTimeImmutable} */
    private function range(Request $request): array
    {
        $from = $this->queryDate($request, 'from') ?? $this->clock->now()->modify('-24 hours');
        $to = $this->queryDate($request, 'to') ?? $this->clock->now();
        if ($to < $from) {
            throw new HttpException(422, 'time_range');
        }
        return [$from, $to];
    }

    /** @return array{0:DateTimeImmutable,1:DateTimeImmutable,2:string,3:bool} */
    private function todayRange(Request $request): array
    {
        $requested = $request->query['timezone'] ?? null;
        $timezoneValid = is_string($requested) && in_array($requested, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
        $timezone = $timezoneValid ? $requested : 'UTC';
        $zone = new DateTimeZone($timezone);
        $now = $this->clock->now()->setTimezone($zone);
        $start = new DateTimeImmutable($now->format('Y-m-d') . ' 00:00:00.000', $zone);
        return [$start->setTimezone(new DateTimeZone('UTC')), $now->setTimezone(new DateTimeZone('UTC')), $timezone, $timezoneValid];
    }

    private function queryDate(Request $request, string $key): ?DateTimeImmutable
    {
        $value = $request->query[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new HttpException(422, 'time_range');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d\TH:i:s.v\Z') !== $value) {
            throw new HttpException(422, 'time_range');
        }
        return $date;
    }

    private function queryInt(Request $request, string $key, int $default): int
    {
        $value = $request->query[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (!is_string($value) || preg_match('/^[0-9]+$/D', $value) !== 1) {
            throw new HttpException(422, 'invalid_number');
        }
        $normalized = ltrim($value, '0');
        $maximum = (string) PHP_INT_MAX;
        if (strlen($normalized) > strlen($maximum) || (strlen($normalized) === strlen($maximum) && strcmp($normalized, $maximum) > 0)) {
            throw new HttpException(422, 'invalid_number');
        }
        return (int) $value;
    }

    private function locale(Request $request): string
    {
        return ($request->query['lang'] ?? 'de') === 'en' ? 'en' : 'de';
    }

    /** @return array<string,mixed> */
    private function point(PositionPoint|CurrentPosition $point): array
    {
        return ['id' => $point->id ?? null, 'latitude' => $point->latitude, 'longitude' => $point->longitude, 'satellites' => $point->satellites ?? null, 'hdop' => $point->hdop ?? null, 'measured_at' => $point->measuredAt->format('Y-m-d\TH:i:s.v\Z')];
    }

    /** @return array<string,mixed> */
    private function reading(TelemetryReading $reading): array
    {
        return [
            'key' => $reading->key,
            'status' => $reading->parsed->status,
            'value' => $reading->parsed->value,
            'error' => $reading->parsed->error,
            'metadata' => $reading->metadata,
            'warning' => $reading->warning?->messageKey,
            'measured_at' => $reading->measuredAt?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
            'received_at' => $reading->receivedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }

    /** @return array<string,mixed> */
    private function track(TrackRecord $track): array
    {
        return ['id' => $track->publicId, 'start_at' => $track->startAt?->format('Y-m-d\TH:i:s.v\Z'), 'end_at' => $track->endAt?->format('Y-m-d\TH:i:s.v\Z'), 'status' => $track->status, 'revision' => $track->revision, 'manually_edited' => $track->manuallyEdited];
    }

    /** @return array<string,mixed> */
    private function recompute(TrackRecomputePending $pending): array
    {
        return ['state' => $pending->state, 'error' => $pending->error, 'from' => $pending->from->format('Y-m-d\TH:i:s.v\Z'), 'to' => $pending->to->format('Y-m-d\TH:i:s.v\Z')];
    }

    private function view(string $locale): View
    {
        return new View($this->templateDirectory, $locale);
    }

    private function deviceStatus(?DateTimeImmutable $lastContactAt): string
    {
        if ($lastContactAt === null) {
            return 'offline';
        }
        $age = max(0, (float) $this->clock->now()->format('U.u') - (float) $lastContactAt->format('U.u'));
        return $age <= 300 ? 'online' : ($age <= 3600 ? 'inactive' : 'offline');
    }
}
