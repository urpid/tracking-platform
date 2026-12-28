<?php

declare(strict_types=1);

namespace TrackingPlatform\ApnData;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Commands\CommandException;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Positions\PdoPositionRepository;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Web\AuthenticatedController;

final class ApnDataController extends AuthenticatedController
{
    public function __construct(
        private readonly ApnDataService $apnData,
        private readonly DeviceService $devices,
        private readonly AccessPolicy $access,
        private readonly PdoPositionRepository $deviceAuthentication,
        SessionService $sessions,
        CsrfService $csrf,
        SessionConfig $sessionConfiguration,
        string $templateDirectory,
        private readonly TokenService $tokens = new TokenService(),
        private readonly int $accountSuspensionRetryAfter = 900,
    ) {
        parent::__construct($sessions, $csrf, $sessionConfiguration, $templateDirectory);
    }

    public function registerRoutes(Router $router): void
    {
        foreach (['de', 'en'] as $locale) {
            $catalog = $locale . '/apn-data';
            $device = $locale . ($locale === 'en' ? '/devices/' : '/geraete/') . '{device_id}/apn-data';
            $router->add('GET', $catalog, fn(Request $request): Response => $this->browser($request, $locale));
            foreach (['upload', 'status'] as $operation) {
                $router->add('POST', $catalog . '/' . $operation, fn(Request $request): Response => $this->browser($request, $locale, operation: $operation));
            }
            $router->add('GET', $device, fn(Request $request, array $parameters): Response => $this->browser($request, $locale, $parameters['device_id']));
            $router->add('POST', $device, fn(Request $request, array $parameters): Response => $this->browser($request, $locale, $parameters['device_id'], 'assign'));
            $router->add('POST', $device . '/remove', fn(Request $request, array $parameters): Response => $this->browser($request, $locale, $parameters['device_id'], 'remove'));
        }
        $router->add('GET', 'api/v1/apn-data/{assignment_id}/download', $this->download(...));
    }

    private function browser(Request $request, string $locale, ?string $devicePublicId = null, ?string $operation = null): Response
    {
        $view = new View($this->templateDirectory, $locale);
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($view->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        $actor = $session['record']->userId;
        $operator = $this->access->isOperator($actor);
        $title = $view->text('apn_data.apn_data_packages');
        $base = $locale . '/apn-data';
        try {
            // PHP drops both arrays when post_max_size is exceeded. Reject the
            // unreadable upload before looking for a CSRF field it discarded.
            $length = $request->header('content-length') ?? '';
            if ($operation === 'upload' && $operator && $request->form === [] && $request->files === [] && ctype_digit($length) && trim($length, '0') !== '') {
                throw new ApnDataException('apn_upload');
            }
            if ($operation !== null) {
                $this->requireCsrf($request, $session['raw']);
            }
            if ($devicePublicId !== null) {
                $device = $this->devices->findByPublicId($devicePublicId) ?? throw new ApnDataException('device_not_found');
                $deviceRoute = $locale . ($locale === 'en' ? '/devices/' : '/geraete/') . $devicePublicId;
                $snapshot = $this->apnData->snapshot($actor, $device->id);
                if ($operation === 'remove') {
                    $this->apnData->remove($actor, $device->id);
                    return Response::redirect($view->route($deviceRoute . '/apn-data'));
                }
                if ($operation === 'assign') {
                    $this->apnData->assign($actor, $device->id, $request->formString('release_public_id'), $request->formString('update_policy'));
                    return Response::redirect($view->route($deviceRoute . '/apn-data'));
                }
                return Response::html($this->authenticatedPage($view, $title, 'apn-data/device', ['device' => $device, 'snapshot' => $snapshot, 'csrf' => $this->csrf->issue($session['raw']), 'action' => $view->route($deviceRoute . '/apn-data'), 'removeAction' => $view->route($deviceRoute . '/apn-data/remove'), 'back' => $view->route($deviceRoute . ($locale === 'en' ? '/settings' : '/einstellungen'))], $locale, $session, $operator));
            }
            if (!$operator) {
                throw new ApnDataException('forbidden');
            }
            if ($operation === 'upload') {
                $file = $request->files['package'] ?? null;
                if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_string($file['name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
                    throw new ApnDataException('apn_upload');
                }
                $bytes = @file_get_contents($file['tmp_name']);
                if ($bytes === false) {
                    throw new ApnDataException('apn_upload');
                }
                $notes = $request->formString('release_notes');
                $this->apnData->upload($actor, $file['name'], $bytes, $notes === '' ? null : $notes);
                return Response::redirect($view->route($base));
            }
            if ($operation === 'status') {
                $this->apnData->changeStatus($actor, $request->formString('release_public_id'), $request->formString('status'));
                return Response::redirect($view->route($base));
            }
            return Response::html($this->authenticatedPage($view, $title, 'apn-data/catalog', ['csrf' => $this->csrf->issue($session['raw']), 'base' => $base, 'releases' => $this->apnData->catalog($actor)], $locale, $session, $operator));
        } catch (ApnDataException|CommandException $error) {
            $status = $error->reason === 'forbidden' ? 403 : ($error->reason === 'device_not_found' ? 404 : 422);
            return Response::html($this->authenticatedPage($view, $title, 'error', ['status' => $status, 'message' => $this->browserError($view, $error->reason)], $locale, $session, $operator), $status);
        }
    }

    /** @param array<string, string> $parameters */
    private function download(Request $request, array $parameters): Response
    {
        if ($request->method === 'HEAD') {
            throw new HttpException(405, 'method_not_allowed', ['Allow' => 'GET']);
        }
        $authorization = $request->header('authorization') ?? '';
        $authentication = null;
        if (preg_match('/\ABearer\s+(\S+)\z/Di', $authorization, $matches) === 1 && $this->tokens->valid($matches[1], 'dvt_')) {
            $authentication = $this->deviceAuthentication->authenticate($this->tokens->hash($matches[1]));
        }
        if ($authentication === null) {
            throw new HttpException(401, 'unauthorized', ['Retry-After' => '60', 'WWW-Authenticate' => 'Bearer']);
        }
        if ($authentication->accountSuspended) {
            throw new HttpException(403, 'account_suspended', ['Retry-After' => (string) $this->accountSuspensionRetryAfter]);
        }
        try {
            $bytes = $this->apnData->download($authentication->deviceId, $parameters['assignment_id']);
            return new Response($bytes, 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => (string) strlen($bytes), 'Content-Disposition' => 'attachment; filename="apn-data.gtap"']);
        } catch (ApnDataException $error) {
            throw new HttpException($error->reason === 'apn_download_failed' ? 500 : 404, 'download_unavailable');
        }
    }
}
