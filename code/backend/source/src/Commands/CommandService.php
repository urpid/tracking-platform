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

use Closure;
use TrackingPlatform\ApnData\ApnDataDescriptor;
use TrackingPlatform\ApnData\ApnDataException;
use DateTimeImmutable;
use DateTimeZone;
use TrackingPlatform\Devices\PdoOperationModeConfigurationRepository;
use TrackingPlatform\Shared\Json\CanonicalJson;
use TrackingPlatform\Shared\Time\Clock;

final class CommandService
{
    public function __construct(private readonly PdoCommandRepository $repository, private readonly Clock $clock, private readonly CanonicalJson $canonicalJson = new CanonicalJson(true), private readonly ?PdoOperationModeConfigurationRepository $operationModes = null) {}

    /** @return array<string, mixed>|null */
    public function forPoll(int $deviceId, bool $needsTime): ?array
    {
        $result = $this->repository->transaction(function () use ($deviceId, $needsTime): ?array {
            $delivery = $this->forIngest($deviceId, $needsTime);
            $this->repository->recordPollContact($deviceId, $this->now());
            return $delivery;
        });
        if ($result !== null && !is_array($result)) {
            throw new CommandException('command_poll');
        }
        return $result === null ? null : $this->payload($result);
    }

    /** @return array<string, mixed>|null */
    public function forIngest(int $deviceId, bool $needsTime): ?array
    {
        $device = $this->repository->lockDevice($deviceId);
        if ($device === null) {
            throw new CommandException('device_not_found');
        }
        $openId = $device['open_command_id'] ?? null;
        if ($openId !== null) {
            $command = $this->repository->openCommand($deviceId, $this->numeric($openId));
            if ($command !== null) {
                if ($this->timedOut($command)) {
                    $this->repository->markTimedOut($deviceId, $this->numeric($command['id'] ?? null), $this->now());
                } else {
                    $commandId = $this->numeric($command['id'] ?? null);
                    $commandType = $this->string($command['command_type'] ?? null);
                    $this->repository->markDelivered($commandId, $this->now(), $commandType);
                    $payload = json_decode($this->string($command['command_payload'] ?? '{}'), true, 8, JSON_THROW_ON_ERROR);
                    return (new CommandDelivery($this->string($command['public_id'] ?? null), $commandType, $this->payload($payload), $commandId))->toArray();
                }
            }
        }
        if ($needsTime) {
            $delivery = $this->repository->createCommand($deviceId, null, 'set_time', ['timestamp' => $this->now()->format('Y-m-d\TH:i:s.v\Z')], $this->now());
            $this->markCreatedAsDelivered($delivery);
            return $delivery->toArray();
        }
        $operationMode = $this->operationModes?->duePayload($deviceId, $this->now());
        if ($operationMode !== null) {
            $delivery = $this->repository->createCommand($deviceId, null, 'set_operation_mode', $operationMode, $this->now());
            $this->operationModes->attempted($deviceId, $delivery->internalId ?? throw new CommandException('command_create'));
            $this->markCreatedAsDelivered($delivery);
            return $delivery->toArray();
        }
        $hardware = $this->repository->hardwareState($deviceId);
        $reportedAt = $hardware['reported_at'] ?? null;
        $reported = null;
        $due = $reportedAt === null;
        if (is_string($reportedAt)) {
            $reported = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $reportedAt, new DateTimeZone('UTC'));
            $due = $reported === false || $reported->modify('+24 hours') <= $this->now();
        }
        $firmwareUpdatedAt = $this->repository->firmwareStateUpdatedAt($deviceId);
        if (is_string($firmwareUpdatedAt)) {
            $firmwareUpdated = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $firmwareUpdatedAt, new DateTimeZone('UTC'));
            if ($firmwareUpdated !== false && ($reported === null || $firmwareUpdated > $reported)) {
                $due = true;
            }
        }
        if (!$due) {
            return null;
        }
        $delivery = $this->repository->createCommand($deviceId, null, 'report_hardware', [], $this->now());
        $this->markCreatedAsDelivered($delivery);
        return $delivery->toArray();
    }

    /** @param array<string, mixed> $payload */
    public function createManual(int $deviceId, int $createdByUserId, string $type, array $payload): CommandDelivery
    {
        $result = $this->repository->transaction(function () use ($deviceId, $createdByUserId, $type, $payload): CommandDelivery {
            $device = $this->repository->lockDevice($deviceId);
            if ($device === null) {
                throw new CommandException('device_not_found');
            }
            if (($device['open_command_id'] ?? null) !== null) {
                throw new CommandException('command_open');
            }
            return $this->repository->createCommand($deviceId, $createdByUserId, $type, $payload, $this->now());
        });
        if (!$result instanceof CommandDelivery) {
            throw new CommandException('command_create');
        }
        return $result;
    }

    public function consumeResultRateLimit(string $tokenHash): ?int
    {
        $result = $this->repository->transaction(fn(): ?int => $this->repository->consumeResultRateLimit($tokenHash, $this->now()));
        if ($result === null || is_int($result)) {
            return $result;
        }
        throw new CommandException('command_rate_limit');
    }

    public function consumePollRateLimit(string $tokenHash): ?int
    {
        $result = $this->repository->transaction(fn(): ?int => $this->repository->consumePollRateLimit($tokenHash, $this->now()));
        if ($result === null || is_int($result)) {
            return $result;
        }
        throw new CommandException('command_rate_limit');
    }

    /**
     * @param array<string, mixed>|\stdClass $result
     * @param null|Closure(array<string, mixed>):list<string> $validator
     * @param null|Closure():void $afterStore
     */
    public function receiveResult(int $deviceId, string $publicCommandId, bool $success, ?string $error, array|\stdClass $result, ?Closure $validator = null, ?Closure $afterStore = null, bool $resultProvided = false): string
    {
        $stored = $this->repository->transaction(function () use ($deviceId, $publicCommandId, $success, $error, $result, $validator, $afterStore, $resultProvided): string {
            if ($this->repository->lockDevice($deviceId) === null) {
                throw new CommandException('command_not_found');
            }
            $command = $this->repository->commandByPublicId($deviceId, $publicCommandId);
            if ($command === null) {
                throw new CommandException('command_not_found');
            }
            $json = $this->rawResultJson($result, $resultProvided);
            $hash = hash('sha256', $this->canonicalResultJson($result, $resultProvided), true);
            $validationResult = $this->validationResult($result);
            $validationErrors = [];
            if ($validator !== null) {
                $extraErrors = $validator($validationResult);
                foreach ($extraErrors as $validationError) {
                    if (!is_string($validationError) || $validationError === '') {
                        throw new CommandException('result_validation');
                    }
                    $validationErrors[] = $validationError;
                }
            }
            if ($success && $this->string($command['command_type'] ?? null) === 'report_hardware' && !$this->validHardwareResult($validationResult)) {
                $validationErrors[] = 'invalid_hardware_result';
            }
            $removedApn = null;
            if ($success && ($command['command_type'] ?? null) === 'apn_data_remove') {
                try {
                    $descriptor = ApnDataDescriptor::parse($validationResult);
                    if ($descriptor->source === 'embedded') {
                        $removedApn = $descriptor;
                    }
                } catch (ApnDataException) {
                    // Invalid results are recorded with the original payload below.
                }
                if ($removedApn === null) {
                    $validationErrors[] = 'invalid_apn_data_result';
                }
            }
            $operationModePayload = null;
            if ($success && ($command['command_type'] ?? null) === 'set_operation_mode') {
                $operationModePayload = json_decode($this->string($command['command_payload'] ?? '{}'), true, 8, JSON_THROW_ON_ERROR);
                if ($this->operationModes === null || !is_array($operationModePayload)
                    || !$this->validOperationModePayload($operationModePayload) || !$this->validOperationModePayload($validationResult)
                    || $operationModePayload['operation_revision'] !== $validationResult['operation_revision']
                    || $operationModePayload['operation_mode'] !== $validationResult['operation_mode']) {
                    $validationErrors[] = 'invalid_operation_mode_result';
                    $operationModePayload = null;
                }
            }
            $validationErrors = array_values(array_unique($validationErrors));
            $validationStatus = $validationErrors === [] ? 'valid' : 'invalid';
            $validationErrorsJson = $validationErrors === [] ? null : json_encode($validationErrors, JSON_THROW_ON_ERROR);
            $status = $this->repository->storeResult($deviceId, $this->numeric($command['id'] ?? null), $success, $error, $json, $hash, $this->now(), $validationStatus, $validationErrorsJson);
            if ($status !== 'duplicate' && $success && $validationStatus === 'valid' && $this->string($command['command_type'] ?? null) === 'report_hardware') {
                $this->repository->applyHardwareReport($deviceId, $validationResult, $this->now());
            }
            if ($status !== 'duplicate' && $success && $validationStatus === 'valid' && is_array($operationModePayload)) {
                $this->operationModes?->applied($deviceId, $operationModePayload, $this->now());
            }
            if ($status !== 'duplicate' && $validationStatus === 'valid' && $removedApn !== null) {
                $this->repository->storeApnDescriptor($deviceId, $removedApn, $this->now());
            }
            if ($status !== 'duplicate' && $afterStore !== null) {
                $afterStore();
            }
            return $status;
        });
        if (!is_string($stored)) {
            throw new CommandException('result_store');
        }
        return $stored;
    }

    /** @param array<array-key, mixed> $payload
     * @phpstan-assert-if-true array{operation_revision: string, operation_mode: string} $payload
     */
    private function validOperationModePayload(array $payload): bool
    {
        $revision = $payload['operation_revision'] ?? null;
        return count($payload) === 2 && is_string($revision) && preg_match('/^[1-9][0-9]{0,19}$/D', $revision) === 1
            && (strlen($revision) < 20 || strcmp($revision, '18446744073709551615') <= 0)
            && is_string($payload['operation_mode'] ?? null)
            && in_array($payload['operation_mode'], ['off', 'heartbeat', 'debug', 'debug_awake'], true);
    }

    /** @param array<string, mixed>|\stdClass $result */
    private function rawResultJson(array|\stdClass $result, bool $resultProvided): ?string
    {
        if ($result instanceof \stdClass) {
            return json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if ($result === []) {
            return $resultProvided ? '{}' : null;
        }
        return json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string, mixed>|\stdClass $result */
    private function canonicalResultJson(array|\stdClass $result, bool $resultProvided): string
    {
        if ($result instanceof \stdClass) {
            return $this->canonicalJson->encode($result);
        }
        if ($result === []) {
            return $resultProvided ? '{}' : '';
        }
        return $this->canonicalJson->encode($result);
    }

    /** @param array<string, mixed>|\stdClass $result
     *  @return array<string, mixed>
     */
    private function validationResult(array|\stdClass $result): array
    {
        if (is_array($result)) {
            return $result;
        }
        $values = [];
        foreach (get_object_vars($result) as $key => $value) {
            $values[(string) $key] = $value;
        }
        return $values;
    }

    private function numeric(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1) {
            return (int) $value;
        }
        throw new CommandException('command_field');
    }

    private function string(mixed $value): string
    {
        if (!is_string($value)) {
            throw new CommandException('command_field');
        }
        return $value;
    }

    /** @return array<string, mixed> */
    private function payload(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $payload = [];
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $payload[$key] = $item;
            }
        }
        return $payload;
    }

    /** @param array<string, mixed> $result */
    private function validHardwareResult(array $result): bool
    {
        foreach (['hardware_instance' => 128, 'board' => 64, 'board_revision' => 64, 'mcu' => 128, 'modem' => 128, 'modem_firmware' => 255, 'firmware_version' => 64, 'firmware_build' => 255] as $key => $maximumLength) {
            if (array_key_exists($key, $result) && $result[$key] !== null && (!is_string($result[$key]) || mb_strlen($result[$key], 'UTF-8') > $maximumLength)) {
                return false;
            }
        }
        foreach (['mcu_revision', 'flash_bytes', 'psram_bytes'] as $key) {
            if (array_key_exists($key, $result) && $result[$key] !== null && (!is_int($result[$key]) || $result[$key] < 0)) {
                return false;
            }
        }
        if (isset($result['mcu_revision']) && $result['mcu_revision'] > 2147483647) {
            return false;
        }
        if (isset($result['apn_data'])) {
            try {
                ApnDataDescriptor::parse($result['apn_data']);
            } catch (ApnDataException) {
                return false;
            }
        }
        if (array_key_exists('history_evidence', $result) && !$this->validHistoryEvidence($result['history_evidence'])) {
            return false;
        }
        return true;
    }

    private function validHistoryEvidence(mixed $value): bool
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return false;
        }
        $counterKeys = [
            'damage_observations', 'last_damage_block', 'rotated_pending', 'last_rotated_block',
            'rotation_uncertain', 'last_uncertain_block', 'rotation_intent_count', 'rotation_intent_block',
        ];
        $mediumKeys = [
            'last_damage_medium', 'last_rotated_medium', 'last_uncertain_medium', 'rotation_intent_medium',
        ];
        $keys = array_keys($value);
        sort($keys);
        $expected = [...$counterKeys, ...$mediumKeys, 'error'];
        sort($expected);
        if ($keys !== $expected) {
            return false;
        }
        foreach ($counterKeys as $key) {
            $counter = $value[$key] ?? null;
            if (!is_string($counter) || preg_match('/^(0|[1-9][0-9]{0,19})$/D', $counter) !== 1 ||
                (strlen($counter) === 20 && strcmp($counter, '18446744073709551615') > 0)) {
                return false;
            }
        }
        foreach ($mediumKeys as $key) {
            if (!is_int($value[$key] ?? null) || $value[$key] < 0 || $value[$key] > 2) {
                return false;
            }
        }
        foreach (['last_damage_block', 'last_rotated_block', 'last_uncertain_block', 'rotation_intent_block'] as $key) {
            $block = $value[$key] ?? null;
            if (!is_string($block) || strlen($block) > 14 ||
                (strlen($block) === 14 && strcmp($block, '35184372088831') > 0)) {
                return false;
            }
        }
        $intentCount = $value['rotation_intent_count'] ?? null;
        if (!is_string($intentCount) || strlen($intentCount) > 3 ||
            (strlen($intentCount) === 3 && strcmp($intentCount, '256') > 0)) {
            return false;
        }
        if (!is_string($value['error'] ?? null) || !in_array($value['error'], [
            'none', 'history_evidence_invalid', 'history_evidence_storage', 'history_evidence_memory',
            'history_evidence_overflow', 'history_evidence_pending',
        ], true)) {
            return false;
        }
        foreach ([['damage_observations', 'last_damage_medium', 'last_damage_block'],
            ['rotated_pending', 'last_rotated_medium', 'last_rotated_block'],
            ['rotation_uncertain', 'last_uncertain_medium', 'last_uncertain_block'],
            ['rotation_intent_count', 'rotation_intent_medium', 'rotation_intent_block']] as [$counterKey, $mediumKey, $blockKey]) {
            $zero = $value[$counterKey] === '0';
            if ($zero !== ($value[$mediumKey] === 0 && $value[$blockKey] === '0') ||
                (!$zero && $value[$mediumKey] === 0)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, mixed> $command */
    private function timedOut(array $command): bool
    {
        $timeout = $command['timeout_at'] ?? null;
        if (!is_string($timeout)) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $timeout, new DateTimeZone('UTC'));
        return $date !== false && $date <= $this->now();
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
    }

    private function markCreatedAsDelivered(CommandDelivery $delivery): void
    {
        if ($delivery->internalId === null) {
            throw new CommandException('command_create');
        }
        $this->repository->markDelivered($delivery->internalId, $this->now(), $delivery->type);
    }
}
