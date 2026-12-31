<?php

declare(strict_types=1);

namespace TrackingPlatform;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Activities\ActivityController;
use TrackingPlatform\Activities\ActivityService;
use TrackingPlatform\Activities\PdoActivityRepository;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Auth\AccountService;
use TrackingPlatform\Auth\AppQuickAuthController;
use TrackingPlatform\Auth\AppQuickAuthService;
use TrackingPlatform\Auth\AuthController;
use TrackingPlatform\Auth\CsrfService;
use TrackingPlatform\Auth\DisposableEmailDomains;
use TrackingPlatform\Auth\Mailer;
use TrackingPlatform\Auth\NativeMailer;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Auth\PdoAccessRepository;
use TrackingPlatform\Auth\PdoAccountStore;
use TrackingPlatform\Auth\PdoSessionStore;
use TrackingPlatform\Auth\SessionService;
use TrackingPlatform\Commands\CommandController;
use TrackingPlatform\Commands\CommandService;
use TrackingPlatform\Commands\CommandTimeoutPolicy;
use TrackingPlatform\Devices\PdoOperationModeConfigurationRepository;
use TrackingPlatform\Devices\PdoDeviceTrackConfigurationRepository;
use TrackingPlatform\Commands\PdoCommandRepository;
use TrackingPlatform\Devices\DeviceController;
use TrackingPlatform\Devices\DeviceDeletionService;
use TrackingPlatform\Devices\DeviceService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\ApnData\ApnDataController;
use TrackingPlatform\ApnData\ApnDataService;
use TrackingPlatform\ApnData\PdoApnDataRepository;
use TrackingPlatform\Firmware\FirmwareController;
use TrackingPlatform\Firmware\FirmwareReadService;
use TrackingPlatform\Firmware\FirmwareService;
use TrackingPlatform\Firmware\PdoFirmwareReadRepository;
use TrackingPlatform\Firmware\PdoFirmwareRepository;
use TrackingPlatform\Positions\IngestService;
use TrackingPlatform\Positions\PdoPositionReadRepository;
use TrackingPlatform\Positions\PdoPositionRepository;
use TrackingPlatform\Positions\PositionApiController;
use TrackingPlatform\Positions\PositionReadService;
use TrackingPlatform\Sharing\PdoSharingRepository;
use TrackingPlatform\Sharing\SharingController;
use TrackingPlatform\Sharing\SharingService;
use TrackingPlatform\Setup\SetupController;
use TrackingPlatform\Setup\SetupService;
use TrackingPlatform\Shared\Config\RuntimeConfigLoader;
use TrackingPlatform\Shared\Database\PdoConnectionFactory;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Http\LocaleNegotiator;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Http\UrlGenerator;
use TrackingPlatform\Shared\Logging\FileLogger;
use TrackingPlatform\Shared\Security\RateLimiter;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\Time\Clock;
use TrackingPlatform\Shared\Time\SystemClock;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Users\OperatorController;
use TrackingPlatform\Users\OperatorService;
use TrackingPlatform\Telemetry\HardwareReadService;
use TrackingPlatform\Telemetry\PdoHardwareReadRepository;
use TrackingPlatform\Telemetry\PdoTelemetryReadRepository;
use TrackingPlatform\Telemetry\TelemetryModuleRegistry;
use TrackingPlatform\Telemetry\TelemetryService;
use TrackingPlatform\Tracking\PdoTrackRepository;
use TrackingPlatform\Tracking\TrackingController;
use TrackingPlatform\Tracking\TrackService;
use TrackingPlatform\DeviceTypes\PdoDeviceTypeRepository;
use TrackingPlatform\DeviceTypes\DeviceTypeController;
use TrackingPlatform\DeviceTypes\DeviceTypeService;
use TrackingPlatform\System\ConfigurationController;
use TrackingPlatform\System\ConfigurationService;
use TrackingPlatform\System\UpdateController;
use TrackingPlatform\System\UpdateService;
use TrackingPlatform\System\BackendUpdateService;
use TrackingPlatform\System\BackendUpdateHistory;

final class Application
{
    public function __construct(
        private readonly string $serverDirectory,
        private readonly ?Mailer $mailer = null,
        private readonly Clock $clock = new SystemClock(),
        private readonly ?string $installationDirectory = null,
    ) {}

    public function handle(Request $request): Response
    {
        $locale = (new LocaleNegotiator())->choose($request);
        $view = new View($this->serverDirectory . '/templates', $locale === 'en' ? 'en' : 'de');
        $setup = new SetupService($this->serverDirectory);
        $preInstallLegalRoutes = [
            'de/agb' => ['de', 'terms'],
            'de/datenschutz' => ['de', 'privacy'],
            'en/terms' => ['en', 'terms'],
            'en/privacy' => ['en', 'privacy'],
        ];
        $installed = $setup->isInstalled();
        if ($request->route === 'installer' || (!$installed && ($request->route === '' || isset($preInstallLegalRoutes[$request->route])))) {
            $controller = new SetupController($setup, $view);
            $router = new Router();
            $router->add('GET', 'installer', $controller->show(...));
            $router->add('POST', 'installer', $controller->install(...));
            $router->add('GET', '', static fn(): Response => Response::redirect('index.php?route=installer'));
            foreach ($preInstallLegalRoutes as $route => [$legalLocale, $legalKind]) {
                $router->add('GET', $route, static fn(Request $req): Response => $controller->legalDocument($req, $legalLocale, $legalKind));
            }

            return $router->dispatch($request);
        }
        if (!$installed) {
            throw new HttpException(503, 'setup_required', ['Retry-After' => '60']);
        }
        $config = (new RuntimeConfigLoader())->load($this->serverDirectory . '/config/runtime.php');
        $database = $config->database;
        $pdo = (new PdoConnectionFactory())->connect(
            'mysql:host=' . $database->host . ';port=' . $database->port . ';dbname=' . $database->name . ';charset=utf8mb4',
            $database->user,
            $database->password,
        );
        $tables = new TableNameResolver($database->tablePrefix);
        $clock = $this->clock;
        $tokens = new TokenService();
        $disposableDomains = new DisposableEmailDomains(new ProtectedFileStore($this->serverDirectory . '/config'));
        $accountStore = new PdoAccountStore($pdo, $tables, disposableDomainChecker: $disposableDomains->contains(...));
        $access = new AccessPolicy(new PdoAccessRepository($pdo, $tables));
        $passwords = new PasswordService($config->security->bcryptPepper);
        $path = parse_url($config->app->baseUrl, PHP_URL_PATH);
        $cookiePath = is_string($path) && $path !== '' ? $path : '/';
        $sessions = new SessionService(
            new PdoSessionStore($pdo, $tables),
            $clock,
            $config->session,
            $tokens,
            hash_hmac('sha256', 'TrackingPlatform:activity-key:v1', $config->security->bcryptPepper, true),
            userStatus: $accountStore,
            cookiePath: $cookiePath,
        );
        $csrf = new CsrfService();
        $mailer = $this->mailer ?? new NativeMailer($config->mail);
        $accounts = new AccountService(
            $accountStore,
            $passwords,
            $sessions,
            $access,
            $clock,
            $tokens,
            $mailer,
            $config->legal,
            $config->app->baseUrl,
        );
        $installationDirectory = $this->installationDirectory ?? $this->serverDirectory;
        $packageUpdates = new BackendUpdateService($pdo, $tables, $access, $installationDirectory);
        $updateRoute = in_array($request->route, ['de/system/aktualisierung', 'en/system/update'], true);
        if ($updateRoute) {
            $router = new Router();
            (new UpdateController(
                new UpdateService(MigrationRunnerFactory::create($pdo, $tables, $this->serverDirectory . '/database/migrations'), $access, new BackendUpdateHistory($pdo, $tables)),
                $sessions,
                $csrf,
                $config->session,
                $this->serverDirectory . '/templates',
                $packageUpdates,
            ))->registerRoutes($router);
            return $router->dispatch($request);
        }
        $deviceRepository = new PdoDeviceRepository($pdo, $tables);
        $devices = new DeviceService(
            $deviceRepository,
            $access,
            $accountStore,
            new DeviceDeletionService($deviceRepository),
            $config->limits,
            $clock,
            $tokens,
        );
        $sharing = new SharingService(new PdoSharingRepository($pdo, $tables), $access, $clock, $tokens);
        $operators = new OperatorService($pdo, $tables, $access, $clock);
        $deviceTypes = new DeviceTypeService(new PdoDeviceTypeRepository($pdo, $tables), $access, $clock);
        $activities = new ActivityService($devices, new PdoActivityRepository($pdo, $tables));
        $logger = new FileLogger(
            new ProtectedFileStore($config->paths->logs),
            $config->logging->minimumLevel,
            criticalFallbackStore: new ProtectedFileStore($config->paths->storage),
        );
        $operationModes = new PdoOperationModeConfigurationRepository($pdo, $tables);
        $trackConfigurations = new PdoDeviceTrackConfigurationRepository($pdo, $tables);
        $commands = new CommandService(new PdoCommandRepository(
            $pdo,
            $tables,
            timeouts: new CommandTimeoutPolicy($config->limits->commandTimeoutSeconds),
        ), $clock, operationModes: $operationModes);
        $firmware = new FirmwareService(
            new PdoFirmwareRepository($pdo, $tables),
            $commands,
            $access,
            new ProtectedFileStore($config->paths->firmware),
            $clock,
            new UrlGenerator($config->app->baseUrl),
        );
        $apnData = new ApnDataService(new PdoApnDataRepository($pdo, $tables), $commands, $access, new ProtectedFileStore($config->paths->firmware), $clock, new UrlGenerator($config->app->baseUrl));
        $firmwareRead = new FirmwareReadService(new PdoFirmwareReadRepository($pdo, $tables), $access);
        $positionReadRepository = new PdoPositionReadRepository($pdo, $tables, $config->limits->mapMaxSourcePoints);
        $positionRead = new PositionReadService($devices, $positionReadRepository);
        $telemetry = new TelemetryService(
            $devices,
            new PdoTelemetryReadRepository($pdo, $tables),
            new TelemetryModuleRegistry(logger: $logger),
            $access,
        );
        $hardware = new HardwareReadService($devices, new PdoHardwareReadRepository($pdo, $tables));
        $tracks = new TrackService($devices, $access, new PdoTrackRepository($pdo, $tables, positionReader: $positionReadRepository));
        $positions = new PdoPositionRepository(
            $pdo,
            $tables,
            logger: $logger,
            commandHook: $commands->forIngest(...),
            recomputeEnqueueHook: $tracks->enqueueForIngest(...),
            accountSuspensionRetryAfter: $config->limits->suspendedAccountRetrySeconds,
        );
        $ingest = new IngestService(
            $positions,
            clock: $clock,
            batchMaxItems: $config->limits->positionsBatchMaxItems,
            accountSuspensionRetryAfter: $config->limits->suspendedAccountRetrySeconds,
        );
        $migrationRunner = MigrationRunnerFactory::create($pdo, $tables, $this->serverDirectory . '/database/migrations');
        $recoveryRoute = preg_match('~^(?:de/(?:anmelden|abmelden|konto|system/aktualisierung)|en/(?:login|logout|account|system/update))$~D', $request->route) === 1;
        try {
            $maintenance = $migrationRunner->plan()->pending !== [];
        } catch (\RuntimeException) {
            $maintenance = true;
        }
        if ($maintenance && !$recoveryRoute && $request->route !== '') {
            throw new HttpException(503, 'maintenance', ['Retry-After' => '60']);
        }
        if (!$maintenance) {
            try {
                $accounts->cleanupExpiredPendingAccounts();
            } catch (\Throwable $error) {
                try {
                    $logger->warning('expired_pending_accounts_cleanup_failed', ['area' => 'accounts', 'exception_class' => get_class($error)]);
                } catch (\Throwable) {
                    error_log('TrackingPlatform expired pending account cleanup failed.');
                }
            }
        }

        $router = new Router();
        $templates = $this->serverDirectory . '/templates';
        (new AuthController(
            $accounts,
            $sessions,
            $csrf,
            $tokens,
            hash_hmac('sha256', 'TrackingPlatform:form-key:v1', $config->security->bcryptPepper, true),
            $config->app,
            $config->legal,
            $config->session,
            $templates,
            $clock,
            $maintenance,
        ))->registerRoutes($router);
        (new AppQuickAuthController(
            new AppQuickAuthService(
                $accountStore,
                $passwords,
                $sessions,
                $tokens,
                $mailer,
                $deviceRepository,
                $config->legal,
                $config->limits,
                $clock,
                $config->app->baseUrl,
            ),
            $sessions,
            $config->app,
            $config->legal,
            $config->session,
            $this->serverDirectory . '/config',
        ))->registerRoutes($router);
        (new DeviceController($devices, $accountStore, $deviceTypes, $firmwareRead, $sessions, $csrf, $config->session, $templates, $positionRead, $telemetry, $tracks, $operationModes, $trackConfigurations))->registerRoutes($router);
        (new SharingController($sharing, $devices, $accountStore, $sessions, $csrf, $config->session, $templates, new UrlGenerator($config->app->baseUrl)))->registerRoutes($router);
        (new OperatorController($operators, $accounts, $sessions, $csrf, $config->session, $templates))->registerRoutes($router);
        (new UpdateController(new UpdateService($migrationRunner, $access, new BackendUpdateHistory($pdo, $tables)), $sessions, $csrf, $config->session, $templates, $packageUpdates))->registerRoutes($router);
        (new ConfigurationController(new ConfigurationService($this->serverDirectory . '/config', $access), $accounts, $sessions, $csrf, $config->session, $templates))->registerRoutes($router);
        (new DeviceTypeController($deviceTypes, $accountStore, $sessions, $csrf, $config->session, $templates))->registerRoutes($router);
        (new TrackingController($devices, $positionRead, $telemetry, $hardware, $tracks, $clock, $sessions, $csrf, $config->session, $templates, $access))->registerRoutes($router);
        (new ActivityController($activities, $devices, $sessions, $csrf, $config->session, $templates, $access))->registerRoutes($router);
        (new CommandController(
            $commands,
            $firmware,
            $positions,
            $deviceRepository,
            $tokens,
            accountSuspensionRetryAfter: $config->limits->suspendedAccountRetrySeconds,
            apnData: $apnData,
        ))->registerRoutes($router);
        (new ApnDataController($apnData, $devices, $access, $positions, $sessions, $csrf, $config->session, $templates, $tokens, $config->limits->suspendedAccountRetrySeconds))->registerRoutes($router);
        (new FirmwareController(
            $firmware,
            $firmwareRead,
            $devices,
            $positions,
            $sessions,
            $csrf,
            $config->session,
            $templates,
            $tokens,
            accountSuspensionRetryAfter: $config->limits->suspendedAccountRetrySeconds,
        ))->registerRoutes($router);
        $router->add('POST', 'api/v1/positions', (new PositionApiController($ingest, $config->limits->positionsRequestMaxBytes))->ingest(...));
        $rawSession = $request->cookies[$config->session->cookieName] ?? null;
        $activity = $request->cookies[$sessions->activityCookieName()] ?? null;
        $session = is_string($rawSession) ? $sessions->authenticate($rawSession, is_string($activity) ? $activity : null) : null;
        $user = $session === null ? null : $accounts->findUser($session->userId);
        $locale = (new LocaleNegotiator())->choose($request, $config->app->localeDefault, $user?->preferredLocale);
        $rootRoute = $maintenance ? ($locale === 'en' ? 'en/account' : 'de/konto') : ($locale === 'en' ? 'en/devices' : 'de/geraete');
        $router->add('GET', '', static fn(): Response => Response::redirect('index.php?route=' . $rootRoute));
        if ($session !== null && !$accounts->hasCurrentLegalConsent($session->userId)
            && (preg_match('~^(?:de/(?:geraete|benutzer|geraetetypen|freigaben|firmware|apn-data|system)|en/(?:devices|users|device-types|shares|firmware|apn-data|system))(?:/|$)~', $request->route) === 1
                || str_starts_with($request->route, 'api/v1/web/'))) {
            return $request->isApi()
                ? Response::json(['success' => false, 'error' => 'legal_consent_required'], 403)
                : Response::redirect($view->route($locale === 'en' ? 'en/account' : 'de/konto'));
        }
        $deviceApi = preg_match('~^api/v1/(?:positions|commands/(?:poll|[^/]+/result)|(?:firmware|apn-data)/[^/]+/download)$~D', $request->route) === 1;
        try {
            $response = $router->dispatch($request);
        } catch (HttpException $error) {
            if (!$deviceApi) {
                throw $error;
            }
            $payload = ['success' => false];
            if ($error->error === 'account_suspended') {
                $payload['error'] = 'account_suspended';
            }
            $response = Response::json($payload, $error->status);
            foreach ($error->headers as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
        }
        if ($deviceApi && $response->status === 401) {
            $rate = (new RateLimiter($pdo, $tables))->consumeSlidingWindow(
                'auth_failures_ip',
                hash('sha256', $request->remoteAddress, true),
                30,
                60,
                $clock->now(),
            );
            if (!$rate['allowed']) {
                $response = Response::json(['success' => false], 429)->withHeader('Retry-After', (string) $rate['retry_after']);
            }
        }
        if ($session !== null && is_string($rawSession)) {
            $headers = $response->headers;
            $cookies = $headers['Set-Cookie'] ?? [];
            $cookies = is_array($cookies) ? $cookies : [$cookies];
            $alreadySet = false;
            foreach ($cookies as $cookie) {
                if (str_starts_with($cookie, $sessions->activityCookieName() . '=')) {
                    $alreadySet = true;
                    break;
                }
            }
            if (!$alreadySet) {
                $cookies[] = $sessions->activityCookieName() . '=' . rawurlencode($sessions->activityCookie($rawSession))
                    . '; Path=' . $sessions->cookiePath() . '; HttpOnly; SameSite=' . $config->session->cookieSameSite
                    . ($config->session->cookieSecure ? '; Secure' : '');
                $headers['Set-Cookie'] = $cookies;
                $response = new Response($response->body, $response->status, $headers);
            }
        }

        return $response;
    }
}
