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

use Closure;
use DateTimeImmutable;
use TrackingPlatform\Auth\AccessPolicy;
use TrackingPlatform\Commands\CommandDelivery;
use TrackingPlatform\Commands\CommandService;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\Time\Clock;
use TrackingPlatform\Shared\Http\UrlGenerator;

final class FirmwareService
{
    public function __construct(
        private readonly PdoFirmwareRepository $repository,
        private readonly CommandService $commands,
        private readonly AccessPolicy $access,
        private readonly ProtectedFileStore $storage,
        private readonly Clock $clock,
        private readonly UrlGenerator $urls,
        private readonly GtfwParser $parser = new GtfwParser(),
        private readonly PublicIdGenerator $publicIds = new PublicIdGenerator(),
    ) {}

    public function upload(int $operatorUserId, string $originalFilename, string $bytes, ?string $buildReference = null, ?string $releaseNotes = null): FirmwareReleaseRecord
    {
        if (!$this->access->isOperator($operatorUserId)) {
            throw new FirmwareException('forbidden');
        }
        $package = $this->parser->parse($bytes);
        $bytes = $package->otaBytes();
        $filename = basename($originalFilename);
        if ($filename === '' || !mb_check_encoding($filename, 'UTF-8') || mb_strlen($filename, 'UTF-8') > 255) {
            throw new FirmwareException('filename');
        }
        if ($buildReference !== null && (!mb_check_encoding($buildReference, 'UTF-8') || mb_strlen($buildReference, 'UTF-8') > 255)) {
            throw new FirmwareException('build_reference');
        }
        if ($releaseNotes !== null && (!mb_check_encoding($releaseNotes, 'UTF-8') || mb_strlen($releaseNotes, 'UTF-8') > 65535)) {
            throw new FirmwareException('release_notes');
        }
        $storageKey = 'fwr_' . bin2hex(random_bytes(16)) . '.gtfw.php';
        $this->storage->write($storageKey, $bytes);
        try {
            $result = $this->repository->transaction(fn(): FirmwareReleaseRecord => $this->repository->insertRelease(
                $operatorUserId,
                $this->manifestString($package->manifest, 'firmware_version'),
                'draft',
                $this->manifestString($package->manifest, 'board_target'),
                $package->manifest['board_revision'] === null ? '' : $this->manifestString($package->manifest, 'board_revision'),
                $filename,
                $storageKey,
                strlen($bytes),
                $package->hasFactory ? hash('sha256', $bytes) : $package->packageSha256,
                strlen($package->payload),
                $package->payloadSha256,
                $buildReference,
                $releaseNotes,
                $this->now(),
            ));
            if (!$result instanceof FirmwareReleaseRecord) {
                throw new FirmwareException('release_create');
            }
            return $result;
        } catch (\Throwable $exception) {
            $this->storage->delete($storageKey);
            if ($exception instanceof \PDOException
                && ($exception->errorInfo[0] ?? null) === '23000'
                && ($exception->errorInfo[1] ?? null) === 1062
                && str_contains($exception->getMessage(), 'uq_firmware_releases_target_version')) {
                throw new FirmwareException('release_duplicate');
            }
            throw $exception;
        }
    }

    public function publish(int $operatorUserId, string $releasePublicId): void
    {
        $this->changeStatus($operatorUserId, $releasePublicId, 'published');
    }

    public function withdraw(int $operatorUserId, string $releasePublicId): void
    {
        $this->changeStatus($operatorUserId, $releasePublicId, 'withdrawn');
    }

    public function assign(int $actorUserId, int $deviceId, string $releasePublicId, string $policy): CommandDelivery
    {
        if (!in_array($policy, ['wifi_only', 'any_network'], true)) {
            throw new FirmwareException('update_policy');
        }
        $assignmentPublicId = $this->publicIds->generate('fua_');
        $result = $this->repository->transaction(function () use ($actorUserId, $deviceId, $releasePublicId, $policy, $assignmentPublicId): CommandDelivery {
            $device = $this->repository->lockDevice($deviceId);
            $release = $this->repository->findReleaseByPublicId($releasePublicId, true);
            if ($release === null || $release->status !== 'published') {
                throw new FirmwareException('release_unavailable');
            }
            if ($device === null) {
                throw new FirmwareException('forbidden');
            }
            $deviceOwner = $this->rowInt($device, 'owner_user_id');
            if (!$this->access->canManageDevice($actorUserId, $deviceOwner, $deviceId)) {
                throw new FirmwareException('forbidden');
            }
            $hardware = $this->repository->hardware($deviceId);
            if ($hardware === null || !is_string($hardware['board_target'] ?? null) || $hardware['board_target'] !== $release->boardTarget) {
                throw new FirmwareException('board_mismatch');
            }
            $observedRevision = is_string($hardware['board_revision'] ?? null) ? $hardware['board_revision'] : null;
            if ($release->boardRevision !== '' && $observedRevision !== $release->boardRevision) {
                throw new FirmwareException('board_revision_mismatch');
            }
            $payload = [
                'version' => $release->version,
                'board_target' => $release->boardTarget,
                'board_revision' => $release->boardRevision === '' ? null : $release->boardRevision,
                'size' => $release->packageSizeBytes,
                'sha256' => $release->packageSha256,
                'download_url' => $this->urls->route('api/v1/firmware/' . $assignmentPublicId . '/download'),
                'update_policy' => $policy,
            ];
            $command = $this->commands->createManual($deviceId, $actorUserId, 'firmware_update', $payload);
            if ($command->internalId === null) {
                throw new FirmwareException('command_create');
            }
            $this->repository->insertAssignment($assignmentPublicId, $deviceId, $release->id, $actorUserId, $command->internalId, $policy, $this->hardwareString($hardware, 'board_target'), $observedRevision, $this->now());
            return $command;
        });
        if (!$result instanceof CommandDelivery) {
            throw new FirmwareException('assignment_create');
        }
        return $result;
    }

    /** @return array{bytes: string, package_sha256: string} */
    public function download(int $deviceId, string $assignmentPublicId): array
    {
        $assignment = $this->repository->transaction(function () use ($assignmentPublicId, $deviceId): array {
            $assignment = $this->repository->assignmentWithRelease($assignmentPublicId, true);
            if ($assignment === null || $this->rowInt($assignment, 'device_id') !== $deviceId) {
                throw new FirmwareException('download_unavailable');
            }
            $started = $assignment['download_started_at'] ?? null;
            if (($assignment['release_status'] ?? null) === 'withdrawn' && $started === null) {
                throw new FirmwareException('download_unavailable');
            }
            if (!is_string($assignment['storage_key'] ?? null)) {
                throw new FirmwareException('download_unavailable');
            }
            $this->repository->markDownloadStarted($this->rowInt($assignment, 'id'), $this->now());
            return $assignment;
        });
        if (!is_array($assignment)) {
            throw new FirmwareException('download_unavailable');
        }
        $storageKey = $assignment['storage_key'];
        if (!is_string($storageKey)) {
            throw new FirmwareException('download_unavailable');
        }
        try {
            $bytes = $this->storage->read($storageKey);
        } catch (\Throwable $exception) {
            throw new FirmwareException('download_failed');
        }
        $expectedSize = $this->rowInt($assignment, 'package_size_bytes');
        $expectedHash = bin2hex($this->rowBinary($assignment, 'package_sha256'));
        if (strlen($bytes) !== $expectedSize || !hash_equals($expectedHash, hash('sha256', $bytes))) {
            throw new FirmwareException('download_failed');
        }
        return ['bytes' => $bytes, 'package_sha256' => $expectedHash];
    }

    /** @param array<string, mixed>|\stdClass $result */
    public function receiveUpdateResult(int $deviceId, string $commandPublicId, bool $success, ?string $error, array|\stdClass $result, bool $resultProvided = false): string
    {
        $validatedResult = $result instanceof \stdClass ? $this->resultArray($result) : $result;
        /** @var array<string, mixed>|null $assignment */
        $assignment = null;
        $validator = /** @param array<string, mixed> $candidate */ function (array $candidate) use (&$assignment, $deviceId, $commandPublicId, $success): array {
            $assignment = $this->repository->assignmentByCommand($deviceId, $commandPublicId);
            if (!$success || $assignment === null || $this->validUpdateResult($assignment, $candidate)) {
                return [];
            }
            return ['invalid_update_result'];
        };
        $afterStore = function () use (&$assignment, $deviceId, $commandPublicId, $success, $error, $validatedResult): void {
            if ($assignment === null) {
                $assignment = $this->repository->assignmentByCommand($deviceId, $commandPublicId);
            }
            if ($assignment === null) {
                return;
            }
            if (!$success) {
                $this->repository->completeAssignment($this->rowInt($assignment, 'id'), $error === 'rollback' ? 'rolled_back' : 'failed', $error, $this->now());
                return;
            }
            if (!$this->validUpdateResult($assignment, $validatedResult)) {
                $this->repository->completeAssignment($this->rowInt($assignment, 'id'), 'failed', 'invalid_result', $this->now());
                return;
            }
            $rolledBack = $validatedResult['rollback'];
            $assignmentStatus = $rolledBack ? 'rolled_back' : 'successful';
            $this->repository->completeAssignment($this->rowInt($assignment, 'id'), $assignmentStatus, $rolledBack ? 'rollback' : null, $this->now());
            if (!$rolledBack) {
                $this->repository->updateInstalledState($deviceId, $this->rowInt($assignment, 'firmware_release_id'), $validatedResult, $this->now());
            }
        };
        return $this->commands->receiveResult($deviceId, $commandPublicId, $success, $error, $result, $validator, $afterStore, $resultProvided);
    }

    /** @return array<string, mixed> */
    private function resultArray(\stdClass $result): array
    {
        $values = [];
        foreach (get_object_vars($result) as $key => $value) {
            $values[(string) $key] = $value;
        }
        return $values;
    }

    private function changeStatus(int $operatorUserId, string $releasePublicId, string $status): void
    {
        if (!$this->access->isOperator($operatorUserId)) {
            throw new FirmwareException('forbidden');
        }
        $this->repository->transaction(function () use ($releasePublicId, $status, $operatorUserId): void {
            $release = $this->repository->findReleaseByPublicId($releasePublicId, true);
            if ($release === null) {
                throw new FirmwareException('release_not_found');
            }
            $this->repository->changeReleaseStatus($release->id, $status, $operatorUserId, $this->now());
        });
    }

    /** @param array<string, mixed> $manifest */
    private function manifestString(array $manifest, string $key): string
    {
        $value = $manifest[$key] ?? null;
        if (!is_string($value)) {
            throw new FirmwareException('invalid_manifest');
        }
        return $value;
    }

    /** @param array<string, mixed> $row */
    private function hardwareString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new FirmwareException('hardware_report');
        }
        return $value;
    }

    /** @param array<string, mixed> $row */
    private function rowInt(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A[0-9]+\z/D', $value) === 1) {
            return (int) $value;
        }
        throw new FirmwareException('firmware_field');
    }

    /** @param array<string, mixed> $row */
    private function rowBinary(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value) || strlen($value) !== 32) {
            throw new FirmwareException('firmware_field');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $assignment
     * @param array<mixed, mixed> $result
     */
    private function validUpdateResult(array $assignment, array $result): bool
    {
        if (!is_bool($result['rollback'] ?? null) || !is_string($result['installed_version'] ?? null) || $result['installed_version'] !== ($assignment['version'] ?? null) || !is_string($result['board_target'] ?? null) || $result['board_target'] !== ($assignment['release_board_target'] ?? null)) {
            return false;
        }
        if (array_key_exists('board_revision', $result) && $result['board_revision'] !== null && (!is_string($result['board_revision']) || mb_strlen($result['board_revision'], 'UTF-8') > 64)) {
            return false;
        }
        if (array_key_exists('firmware_build', $result) && $result['firmware_build'] !== null && (!is_string($result['firmware_build']) || mb_strlen($result['firmware_build'], 'UTF-8') > 255)) {
            return false;
        }
        if (($assignment['release_board_revision'] ?? '') !== '' && ($result['board_revision'] ?? null) !== ($assignment['release_board_revision'] ?? null)) {
            return false;
        }
        if (!is_string($result['sha256'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $result['sha256']) !== 1) {
            return false;
        }
        $expected = $assignment['release_payload_sha256'] ?? null;
        $binaryHash = hex2bin($result['sha256']);
        return is_string($expected) && strlen($expected) === 32 && is_string($binaryHash) && hash_equals($expected, $binaryHash);
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }
}
