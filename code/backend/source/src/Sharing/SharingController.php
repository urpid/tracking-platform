<?php

declare(strict_types=1);

namespace TrackingPlatform\Sharing;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use JsonException;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Devices\DeviceException;
use TrackingPlatform\Devices\DeviceRecord;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Shared\Config\SessionConfig;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Http\UrlGenerator;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Web\AuthenticatedController;

final class SharingController extends AuthenticatedController
{
    public function __construct(
        private readonly SharingService $sharing,
        private readonly DeviceService $devices,
        private readonly PdoAccountStore $accounts,
        SessionService $sessions,
        CsrfService $csrf,
        SessionConfig $sessionConfiguration,
        string $templateDirectory,
        private readonly UrlGenerator $urls,
    ) {
        parent::__construct($sessions, $csrf, $sessionConfiguration, $templateDirectory);
    }

    public function registerRoutes(Router $router): void
    {
        foreach ([['de', 'de/freigabe', 'registriert', 'anonym', 'widerrufen'], ['en', 'en/share', 'registered', 'anonymous', 'revoke']] as [$locale, $public, $registered, $anonymous, $revoke]) {
            $router->add('GET', $this->managementRoute($locale), fn(Request $request, array $parameters): Response => $this->managementPage($request, $locale));
            $router->add('POST', $this->managementRoute($locale) . '/' . $registered, fn(Request $request, array $parameters): Response => $this->grant($request, $locale));
            $router->add('POST', $this->managementRoute($locale) . '/' . $anonymous, fn(Request $request, array $parameters): Response => $this->createLink($request, $locale));
            $router->add('POST', $this->managementRoute($locale) . '/' . $anonymous . '/{link_id}/' . $revoke, fn(Request $request, array $parameters): Response => $this->revokeLink($request, $locale, $parameters['link_id']));
            $router->add('GET', $public, fn(Request $request, array $parameters): Response => $this->publicPage($request, $locale));
        }
        $router->add('POST', 'api/v1/public/share-position', $this->publicPosition(...));
    }

    private function managementPage(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $view = $this->view($locale);
            $ownedDevices = array_values(array_filter(
                $this->devices->list($session['record']->userId),
                static fn(DeviceRecord $device): bool => $device->ownerUserId === $session['record']->userId,
            ));
            $deviceNames = [];
            foreach ($ownedDevices as $owned) {
                $deviceNames[$owned->id] = $owned->name;
            }
            $grants = array_values(array_filter(
                $this->sharing->listGrantsForOwner($session['record']->userId, $session['record']->userId),
                static fn(GrantRecord $grant): bool => $grant->revokedAt === null,
            ));
            $links = [];
            foreach ($ownedDevices as $owned) {
                foreach ($this->sharing->listAnonymousLinks($session['record']->userId, $owned->id) as $link) {
                    $links[] = $link;
                }
            }
            usort($grants, static function (GrantRecord $a, GrantRecord $b) use ($deviceNames): int {
                $rankA = $a->scopeKind === 'account' ? 0 : 1;
                $rankB = $b->scopeKind === 'account' ? 0 : 1;
                if ($rankA !== $rankB) {
                    return $rankA <=> $rankB;
                }
                $nameA = $a->scopeKind === 'account' ? '' : ($deviceNames[$a->deviceId ?? 0] ?? '');
                $nameB = $b->scopeKind === 'account' ? '' : ($deviceNames[$b->deviceId ?? 0] ?? '');
                $byName = strcasecmp($nameA, $nameB);
                return $byName !== 0 ? $byName : strcasecmp($a->granteeEmail ?? '', $b->granteeEmail ?? '');
            });
            $links = array_values(array_filter($links, static fn(AnonymousLinkRecord $link): bool => $link->revokedAt === null));
            usort($links, static function (AnonymousLinkRecord $a, AnonymousLinkRecord $b) use ($deviceNames): int {
                $byName = strcasecmp($deviceNames[$a->deviceId] ?? '', $deviceNames[$b->deviceId] ?? '');
                return $byName !== 0 ? $byName : strcasecmp($a->name, $b->name);
            });
            $linkRevokeActions = [];
            foreach ($links as $link) {
                $linkRevokeActions[$link->id] = $view->route($this->managementRoute($locale) . '/' . ($locale === 'en' ? 'anonymous' : 'anonym') . '/' . $link->publicId . '/' . ($locale === 'en' ? 'revoke' : 'widerrufen'));
            }
            return Response::html($this->authenticatedPage(
                $view,
                $view->text('sharing.shares'),
                'sharing/manage',
                [
                    'view' => ($request->query['view'] ?? '') === 'add' ? 'add' : 'current',
                    'devices' => $ownedDevices,
                    'device_names' => $deviceNames,
                    'grants' => $grants,
                    'links' => $links,
                    'csrf' => $this->csrf->issue($session['raw']),
                    'management_route' => $this->managementRoute($locale),
                    'grant_action' => $view->route($this->managementRoute($locale) . '/' . ($locale === 'en' ? 'registered' : 'registriert')),
                    'anonymous_action' => $view->route($this->managementRoute($locale) . '/' . ($locale === 'en' ? 'anonymous' : 'anonym')),
                    'link_revoke_actions' => $linkRevokeActions,
                ],
                $locale,
                $session,
                $this->accounts->isOperator($session['record']->userId),
            ));
        } catch (DeviceException|SharingException $exception) {
            throw new HttpException(403, $exception->reason);
        }
    }

    private function grant(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $this->requireCsrf($request, $session['raw']);
            $action = $request->formString('action');
            if (!in_array($action, ['create', 'edit', 'revoke'], true)) {
                throw new SharingException('invalid_action');
            }
            $actorUserId = $session['record']->userId;
            $redirect = $this->view($locale)->route($this->managementRoute($locale));
            if ($action === 'revoke') {
                $this->sharing->revokeGrant($actorUserId, $this->positiveInt($request->formString('grant_id')));
                return Response::redirect($redirect);
            }
            $permission = $request->formString('permission');
            if ($action === 'edit') {
                // Editing changes only the permission; the stored scope and device
                // are authoritative and are never taken from the form.
                $this->sharing->updateGrant($actorUserId, $this->positiveInt($request->formString('grant_id')), $permission);
            } else {
                // The create dropdown carries 'account' or the device public ID.
                $rawScope = $request->formString('scope_kind');
                if ($rawScope === 'account') {
                    $target = null;
                    $scope = 'account';
                    $deviceId = null;
                } else {
                    $target = $this->devices->findByPublicId($rawScope);
                    if ($target === null) {
                        throw new SharingException('grant_values');
                    }
                    $scope = 'device';
                    $deviceId = $target->id;
                }
                $grantee = $this->accounts->findActiveUserByEmail($request->formString('grantee_email'));
                if ($grantee === null) {
                    throw new SharingException('grantee_not_found');
                }
                $this->sharing->grant($actorUserId, $target !== null ? $target->ownerUserId : $actorUserId, $grantee->id, $scope, $deviceId, $permission);
            }
            return Response::redirect($redirect);
        } catch (SharingException $exception) {
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('sharing.share'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
        }
    }

    /** @return DeviceRecord|null Resolved device, or null when the field is empty. */
    private function deviceFromForm(Request $request, string $field): ?DeviceRecord
    {
        $publicId = $request->formString($field);
        if ($publicId === '') {
            return null;
        }
        $device = $this->devices->findByPublicId($publicId);
        if ($device === null) {
            throw new SharingException('device_not_found');
        }
        return $device;
    }

    private function createLink(Request $request, string $locale): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $this->requireCsrf($request, $session['raw']);
            $device = $this->deviceFromForm($request, 'device');
            if ($device === null) {
                throw new SharingException('device_not_found');
            }
            $created = $this->sharing->createAnonymousLink($session['record']->userId, $device->id, $request->formString('name'));
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('sharing.share_link_created'), 'sharing/created', [
                'link' => $this->urls->actionLink($locale === 'en' ? 'en/share' : 'de/freigabe', $created['token']),
                'back_action' => $view->route($this->managementRoute($locale), ['view' => 'add']),
            ], $locale, $session, $this->accounts->isOperator($session['record']->userId)));
        } catch (SharingException $exception) {
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('sharing.share'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
        }
    }

    private function revokeLink(Request $request, string $locale, string $linkId): Response
    {
        $session = $this->session($request);
        if ($session === null) {
            return Response::redirect($this->view($locale)->route($locale === 'en' ? 'en/login' : 'de/anmelden'));
        }
        try {
            $this->requireCsrf($request, $session['raw']);
            $this->sharing->revokeAnonymousLinkByPublicId($session['record']->userId, $linkId);
            return Response::redirect($this->view($locale)->route($this->managementRoute($locale)));
        } catch (SharingException $exception) {
            $view = $this->view($locale);
            return Response::html($this->authenticatedPage($view, $view->text('sharing.share'), 'error', ['status' => 422, 'message' => $this->browserError($view, $exception->reason)], $locale, $session, $this->accounts->isOperator($session['record']->userId)), 422);
        }
    }

    private function publicPage(Request $request, string $locale): Response
    {
        $view = $this->view($locale);
        return $this->publicResponse(Response::html($view->page($view->text('sharing.public_device_position'), 'sharing/public', [])));
    }

    /** @param array<string, string> $parameters */
    private function publicPosition(Request $request, array $parameters): Response
    {
        try {
            $request->requireJsonContentType();
            $decoded = json_decode($request->body(16384), true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || !is_string($decoded['token'] ?? null)) {
                throw new SharingException('share_unavailable');
            }
            $position = $this->sharing->anonymousPosition($decoded['token']);
            return $this->publicResponse(Response::json([
                'success' => true,
                'position' => [
                    'latitude' => $position->latitude,
                    'longitude' => $position->longitude,
                    'measured_at' => $position->measuredAt->format('Y-m-d\TH:i:s.v\Z'),
                ],
            ]));
        } catch (JsonException|SharingException $exception) {
            return $this->publicResponse(Response::json(['success' => false], 404));
        }
    }

    private function publicResponse(Response $response): Response
    {
        return $response->withHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }

    private function view(string $locale): View
    {
        return new View($this->templateDirectory, $locale);
    }

    private function positiveInt(string $value): int
    {
        if (preg_match('/\A[1-9][0-9]*\z/D', $value) !== 1) {
            throw new SharingException('invalid_number');
        }
        return (int) $value;
    }

    private function managementRoute(string $locale): string
    {
        return $locale === 'en' ? 'en/shares' : 'de/freigaben';
    }
}
