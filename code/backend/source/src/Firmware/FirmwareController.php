<?php

declare(strict_types=1);

namespace TrackingPlatform\Firmware;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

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

final class FirmwareController extends AuthenticatedController
{
    public function __construct(
        private readonly FirmwareService $firmware,
        private readonly FirmwareReadService $read,
        private readonly DeviceService $devices,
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
        foreach ([['de', 'de/firmware'], ['en', 'en/firmware']] as [$locale, $route]) {
            $router->add('GET', $route, fn(Request $request, array $parameters): Response => $this->catalog($request, $locale));
            $router->add('POST', $route . '/upload', fn(Request $request, array $parameters): Response => $this->upload($request, $locale));
            $router->add('POST', $route . '/status', fn(Request $request, array $parameters): Response => $this->status($request, $locale));
        }
        $router->add('POST', 'de/geraete/{device_id}/firmware', $this->assignBrowser(...));
        $router->add('POST', 'en/devices/{device_id}/firmware', $this->assignBrowser(...));
        $router->add('GET', 'api/v1/firmware/{assignment_id}/download', $this->download(...));
    }

    private function catalog(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        $view = $this->view($locale);
        $base = $locale === 'en' ? 'en/firmware' : 'de/firmware';
        try {
            $releases = $this->read->catalog($session['record']->userId);
        } catch (FirmwareException $exception) {
            throw new HttpException(403, $exception->reason);
        }
        return Response::html($this->authenticatedPage($view, $view->text('firmware.firmware_catalog'), 'firmware/catalog', ['csrf' => $this->csrf->issue($session['raw']), 'upload_action' => $view->route($base . '/upload'), 'status_action' => $view->route($base . '/status'), 'releases' => $releases], $locale, $session, $this->read->isOperator($session['record']->userId)));
    }

    private function upload(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $this->requireCsrf($request, $session['raw']);
            $file = $request->files['package'] ?? null;
            if (!is_array($file) || !is_string($file['tmp_name'] ?? null) || !is_string($file['name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
                throw new FirmwareException('upload');
            }
            $bytes = file_get_contents($file['tmp_name']);
            if ($bytes === false) {
                throw new FirmwareException('upload');
            }
            $buildReference = $request->formString('build_reference');
            $releaseNotes = $request->formString('release_notes');
            $this->firmware->upload($session['record']->userId, $file['name'], $bytes, $buildReference === '' ? null : $buildReference, $releaseNotes === '' ? null : $releaseNotes);
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/firmware' : 'de/firmware'));
        } catch (FirmwareException $exception) {
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('firmware.firmware'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->read->isOperator($session['record']->userId)), 422);
        }
    }

    private function status(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $this->requireCsrf($request, $session['raw']);
            $release = $request->formString('release_public_id');
            $status = $request->formString('status');
            if (!in_array($status, ['published', 'withdrawn'], true)) {
                throw new FirmwareException('release_status');
            }
            if ($status === 'published') {
                $this->firmware->publish($session['record']->userId, $release);
            } else {
                $this->firmware->withdraw($session['record']->userId, $release);
            }
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/firmware' : 'de/firmware'));
        } catch (FirmwareException $exception) {
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('firmware.firmware'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->read->isOperator($session['record']->userId)), 422);
        }
    }

    /** @param array<string, string> $parameters */
    private function assignBrowser(Request $request, array $parameters): Response
    {
        $locale = str_starts_with($request->route, 'en/') ? 'en' : 'de';
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $this->requireCsrf($request, $session['raw']);
            $device = $this->devices->findByPublicId($parameters['device_id']);
            if ($device === null) {
                throw new FirmwareException('device_not_found');
            }
            $this->firmware->assign($session['record']->userId, $device->id, $request->formString('release_public_id'), $request->formString('update_policy'));
            $deviceRoute = str_starts_with($request->route, 'en/') ? 'en/devices/' . $parameters['device_id'] : 'de/geraete/' . $parameters['device_id'];
            return Response::redirect($this->view($locale)->route($deviceRoute . '/firmware'));
        } catch (FirmwareException|CommandException $exception) {
            if ($exception instanceof CommandException && $exception->reason !== 'command_open') {
                throw $exception;
            }
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('firmware.firmware'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->read->isOperator($session['record']->userId)), 422);
        }
    }

    /** @param array<string, string> $parameters */
    private function download(Request $request, array $parameters): Response
    {
        if ($request->method === 'HEAD') {
            throw new HttpException(405, 'method_not_allowed', ['Allow' => 'GET']);
        }
        try {
            $authentication = $this->authenticateBearer($request);
            $download = $this->firmware->download($authentication->deviceId, $parameters['assignment_id']);
            return new Response($download['bytes'], 200, ['Content-Type' => 'application/octet-stream', 'Content-Length' => (string) strlen($download['bytes']), 'Content-Disposition' => 'attachment; filename="firmware.gtfw"']);
        } catch (FirmwareException $exception) {
            $status = match ($exception->reason) {
                'unauthorized' => 401,
                'account_suspended' => 403,
                'download_failed' => 500,
                default => 404,
            };
            $headers = [];
            if ($exception->reason === 'unauthorized') {
                $headers['Retry-After'] = '60';
                $headers['WWW-Authenticate'] = 'Bearer';
            }
            if ($exception->reason === 'account_suspended') {
                $headers['Retry-After'] = (string) $this->accountSuspensionRetryAfter;
            }
            $error = $exception->reason === 'account_suspended' ? 'account_suspended' : 'download_unavailable';
            throw new HttpException($status, $error, $headers);
        }
    }

    private function authenticateBearer(Request $request): \TrackingPlatform\Positions\DeviceAuthentication
    {
        $authorization = $request->header('authorization') ?? '';
        if (preg_match('/\ABearer\s+(\S+)\z/Di', $authorization, $matches) !== 1 || !$this->tokens->valid($matches[1], 'dvt_')) {
            throw new FirmwareException('unauthorized');
        }
        $authentication = $this->deviceAuthentication->authenticate($this->tokens->hash($matches[1]));
        if ($authentication === null) {
            throw new FirmwareException('unauthorized');
        }
        if ($authentication->accountSuspended) {
            throw new FirmwareException('account_suspended');
        }
        return $authentication;
    }

    private function view(string $locale): View
    {
        return new View($this->templateDirectory, $locale);
    }
}
