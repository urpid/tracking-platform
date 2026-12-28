<?php

declare(strict_types=1);

namespace TrackingPlatform\Commands;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use DateTimeImmutable;
use JsonException;
use TrackingPlatform\ApnData\ApnDataException;
use TrackingPlatform\ApnData\ApnDataService;
use TrackingPlatform\Devices\PdoDeviceRepository;
use TrackingPlatform\Firmware\FirmwareException;
use TrackingPlatform\Firmware\FirmwareService;
use TrackingPlatform\Positions\PdoPositionRepository;
use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;
use TrackingPlatform\Shared\Http\Router;
use TrackingPlatform\Shared\Json\CanonicalJson;
use TrackingPlatform\Shared\Json\CanonicalJsonException;
use TrackingPlatform\Shared\Security\TokenService;

final class CommandController
{
    public function __construct(
        private readonly CommandService $commands,
        private readonly FirmwareService $firmware,
        private readonly PdoPositionRepository $deviceAuthentication,
        private readonly PdoDeviceRepository $devices,
        private readonly TokenService $tokens = new TokenService(),
        private readonly CanonicalJson $json = new CanonicalJson(true),
        private readonly int $accountSuspensionRetryAfter = 900,
        private readonly ?ApnDataService $apnData = null,
    ) {}

    public function registerRoutes(Router $router): void
    {
        $router->add('POST', 'api/v1/commands/poll', $this->poll(...));
        $router->add('POST', 'api/v1/commands/{command_id}/result', $this->result(...));
    }

    private function poll(Request $request): Response
    {
        try {
            $request->requireJsonContentType();
            $token = $this->bearer($request);
            $authentication = $this->authenticate($token);
            $retry = $this->commands->consumePollRateLimit($this->tokens->hash($token));
            if ($retry !== null) {
                return Response::json(['success' => false], 429)->withHeader('Retry-After', (string) $retry);
            }
            $value = $this->json->decode($request->body(1024));
            if (!$value instanceof \stdClass) {
                return Response::json(['success' => false], 422);
            }
            $fields = get_object_vars($value);
            if (count($fields) > 2 || !is_bool($fields['needs_time'] ?? null)
                || array_diff_key($fields, ['needs_time' => true, 'boot_report' => true]) !== []) {
                return Response::json(['success' => false], 422);
            }
            $bootReport = $this->validateBootReport($fields['boot_report'] ?? null);
            if ($bootReport === false) {
                return Response::json(['success' => false], 422);
            }
            $command = $this->commands->forPoll($authentication->deviceId, $fields['needs_time']);
            if ($bootReport !== null) {
                $this->devices->recordBootReport($authentication->deviceId, $bootReport, new DateTimeImmutable('now', new \DateTimeZone('UTC')));
            }
            return Response::json($command === null ? ['success' => true] : ['success' => true, 'command' => $command]);
        } catch (CanonicalJsonException|JsonException) {
            return Response::json(['success' => false], 400);
        } catch (CommandException $exception) {
            if ($exception->reason === 'unauthorized') {
                return Response::json(['success' => false], 401)->withHeader('Retry-After', '60')->withHeader('WWW-Authenticate', 'Bearer');
            }
            if ($exception->reason === 'account_suspended') {
                return Response::json(['success' => false, 'error' => 'account_suspended'], 403)->withHeader('Retry-After', (string) $this->accountSuspensionRetryAfter);
            }
            return Response::json(['success' => false], 404);
        }
    }

    /**
     * Alpha.130: the firmware attaches a one-shot boot report to the first
     * command poll after a reboot. Exactly three flat fields are accepted;
     * the canonical encoding is stored verbatim on the device row.
     *
     * @param mixed $value
     */
    private function validateBootReport(mixed $value): string|false|null
    {
        if ($value === null) {
            return null;
        }
        if (!$value instanceof \stdClass) {
            return false;
        }
        $fields = get_object_vars($value);
        if (count($fields) !== 3
            || !is_int($fields['reset_reason'] ?? null) || $fields['reset_reason'] < 0 || $fields['reset_reason'] > 255
            || !is_string($fields['watchdog_hint'] ?? null) || preg_match('/\A[a-z_]{1,16}\z/D', $fields['watchdog_hint']) !== 1
            || !is_int($fields['liveness'] ?? null) || $fields['liveness'] < 0 || $fields['liveness'] > 4294967295) {
            return false;
        }
        $encoded = $this->json->encode($value);
        return strlen($encoded) <= 512 ? $encoded : false;
    }

    /** @param array<string, string> $parameters */
    private function result(Request $request, array $parameters): Response
    {
        try {
            $request->requireJsonContentType();
            $token = $this->bearer($request);
            $authentication = $this->authenticate($token);
            $retry = $this->commands->consumeResultRateLimit($this->tokens->hash($token));
            if ($retry !== null) {
                return Response::json(['success' => false], 429)->withHeader('Retry-After', (string) $retry);
            }
            $decodedValue = $this->json->decode($request->body(262144));
            if (!$decodedValue instanceof \stdClass) {
                return Response::json(['success' => false], 422);
            }
            $decoded = get_object_vars($decodedValue);
            if (!is_bool($decoded['success'] ?? null)) {
                return Response::json(['success' => false], 422);
            }
            foreach (array_keys($decoded) as $key) {
                if (!is_string($key) || !in_array($key, ['success', 'error', 'result'], true)) {
                    return Response::json(['success' => false], 422);
                }
            }
            $resultProvided = array_key_exists('result', $decoded);
            $result = $resultProvided ? $decoded['result'] : null;
            if ($resultProvided && !$result instanceof \stdClass) {
                return Response::json(['success' => false], 422);
            }
            $normalizedResult = $result instanceof \stdClass ? $result : [];
            $error = $decoded['error'] ?? null;
            if ($error !== null && (!is_string($error) || mb_strlen($error, 'UTF-8') > 64)) {
                return Response::json(['success' => false], 422);
            }
            if ($this->apnData?->hasAssignment($authentication->deviceId, $parameters['command_id'])) {
                $this->apnData->receiveResult($authentication->deviceId, $parameters['command_id'], $decoded['success'], $error, $normalizedResult, $resultProvided);
            } else {
                $this->firmware->receiveUpdateResult($authentication->deviceId, $parameters['command_id'], $decoded['success'], $error, $normalizedResult, $resultProvided);
            }
            return Response::json(['success' => true]);
        } catch (CanonicalJsonException|JsonException) {
            return Response::json(['success' => false], 400);
        } catch (CommandException|FirmwareException|ApnDataException $exception) {
            $status = match ($exception->reason) {
                'unauthorized' => 401,
                'account_suspended' => 403,
                'result_conflict' => 409,
                default => 404,
            };
            $payload = ['success' => false];
            if ($exception->reason === 'account_suspended') {
                $payload['error'] = 'account_suspended';
            }
            $response = Response::json($payload, $status);
            if ($exception->reason === 'unauthorized') {
                $response = $response->withHeader('Retry-After', '60')->withHeader('WWW-Authenticate', 'Bearer');
            }
            if ($exception->reason === 'account_suspended') {
                $response = $response->withHeader('Retry-After', (string) $this->accountSuspensionRetryAfter);
            }
            return $response;
        }
    }

    private function bearer(Request $request): string
    {
        $authorization = $request->header('authorization') ?? '';
        if (preg_match('/\ABearer\s+(\S+)\z/Di', $authorization, $matches) !== 1 || !$this->tokens->valid($matches[1], 'dvt_')) {
            throw new CommandException('unauthorized');
        }
        return $matches[1];
    }

    private function authenticate(string $token): \TrackingPlatform\Positions\DeviceAuthentication
    {
        $authentication = $this->deviceAuthentication->authenticate($this->tokens->hash($token));
        if ($authentication === null) {
            throw new CommandException('unauthorized');
        }
        if ($authentication->accountSuspended) {
            throw new CommandException('account_suspended');
        }
        return $authentication;
    }

}
