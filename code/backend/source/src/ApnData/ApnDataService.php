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
use TrackingPlatform\Commands\CommandDelivery;
use TrackingPlatform\Commands\CommandService;
use TrackingPlatform\Shared\Http\UrlGenerator;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\Time\Clock;

final class ApnDataService
{
    public function __construct(
        private readonly PdoApnDataRepository $repository,
        private readonly CommandService $commands,
        private readonly AccessPolicy $access,
        private readonly ProtectedFileStore $storage,
        private readonly Clock $clock,
        private readonly UrlGenerator $urls,
        private readonly GtapParser $parser = new GtapParser(),
        private readonly PublicIdGenerator $ids = new PublicIdGenerator(),
    ) {}

    public function upload(int $actor, string $filename, string $bytes, ?string $notes = null): ApnDataRelease
    {
        if (!$this->access->isOperator($actor)) {
            throw new ApnDataException('forbidden');
        }
        $filename = basename($filename);
        if ($filename === '' || !mb_check_encoding($filename, 'UTF-8') || mb_strlen($filename, 'UTF-8') > 255) {
            throw new ApnDataException('apn_filename');
        }
        if ($notes !== null && (!mb_check_encoding($notes, 'UTF-8') || mb_strlen($notes, 'UTF-8') > 65535)) {
            throw new ApnDataException('apn_notes');
        }
        $package = $this->parser->parse($bytes);
        $key = 'apr_' . bin2hex(random_bytes(16)) . '.gtap.php';
        $this->storage->write($key, $bytes);
        try {
            return $this->repository->transaction(fn(): ApnDataRelease => $this->repository->insertRelease($actor, $package, $filename, $key, $notes, $this->clock->now()));
        } catch (\Throwable $error) {
            $this->storage->delete($key);
            if ($error instanceof \PDOException && ($error->errorInfo[0] ?? null) === '23000' && ($error->errorInfo[1] ?? null) === 1062 && str_contains($error->getMessage(), 'uq_apn_data_releases_package')) {
                throw new ApnDataException('apn_duplicate');
            }
            throw $error;
        }
    }

    public function changeStatus(int $actor, string $releaseId, string $status): void
    {
        if (!$this->access->isOperator($actor)) {
            throw new ApnDataException('forbidden');
        }
        if (!in_array($status, ['published', 'withdrawn'], true)) {
            throw new ApnDataException('apn_status');
        }
        $this->repository->transaction(function () use ($actor, $releaseId, $status): void {
            $release = $this->repository->release($releaseId, lock: true) ?? throw new ApnDataException('apn_unavailable');
            $this->repository->changeStatus($release->id, $actor, $status, $this->clock->now());
        });
    }

    /** @return list<ApnDataRelease> */
    public function catalog(int $actor): array
    {
        if (!$this->access->isOperator($actor)) {
            throw new ApnDataException('forbidden');
        }
        return $this->repository->releases();
    }

    /** @return array{state: ApnDataDescriptor|null, releases: list<ApnDataRelease>, assignments: list<ApnDataAssignment>, removal: array{status:string, error:?string}|null, manage: bool} */
    public function snapshot(int $actor, int $deviceId): array
    {
        $owner = $this->repository->deviceOwner($deviceId);
        if ($owner === null || !$this->access->canReadDevice($actor, $owner, $deviceId)) {
            throw new ApnDataException('forbidden');
        }
        $manage = $this->access->canManageDevice($actor, $owner, $deviceId);
        return ['state' => $this->repository->descriptor($deviceId), 'releases' => $manage ? $this->repository->releases($deviceId) : [], 'assignments' => $this->repository->assignments($deviceId), 'removal' => $this->repository->latestRemoval($deviceId), 'manage' => $manage];
    }

    public function remove(int $actor, int $deviceId): CommandDelivery
    {
        return $this->repository->transaction(function () use ($actor, $deviceId): CommandDelivery {
            $owner = $this->repository->deviceOwner($deviceId, true);
            if ($owner === null || !$this->access->canManageDevice($actor, $owner, $deviceId)) {
                throw new ApnDataException('forbidden');
            }
            if ($this->repository->descriptor($deviceId) === null) {
                throw new ApnDataException('apn_package_incompatible');
            }
            return $this->commands->createManual($deviceId, $actor, 'apn_data_remove', []);
        });
    }

    public function assign(int $actor, int $deviceId, string $releaseId, string $policy): CommandDelivery
    {
        if (!in_array($policy, ['wifi_only', 'any_network'], true)) {
            throw new ApnDataException('update_policy');
        }
        return $this->repository->transaction(function () use ($actor, $deviceId, $releaseId, $policy): CommandDelivery {
            $owner = $this->repository->deviceOwner($deviceId, true);
            if ($owner === null || !$this->access->canManageDevice($actor, $owner, $deviceId)) {
                throw new ApnDataException('forbidden');
            }
            $release = $this->repository->release($releaseId, lock: true);
            if ($release === null || $release->status !== 'published') {
                throw new ApnDataException('apn_unavailable');
            }
            $descriptor = $this->repository->descriptor($deviceId);
            if ($descriptor === null || $descriptor->logicSha256 !== $release->logicSha256 || $descriptor->providerSchema !== $release->providerSchema) {
                throw new ApnDataException('apn_package_incompatible');
            }
            $assignmentId = $this->ids->generate('apa_');
            $command = $this->commands->createManual($deviceId, $actor, 'apn_data_update', [
                'logic_sha256' => $release->logicSha256, 'provider_schema' => $release->providerSchema,
                'size' => $release->packageSize, 'sha256' => $release->packageSha256,
                'download_url' => $this->urls->route('api/v1/apn-data/' . $assignmentId . '/download'), 'update_policy' => $policy,
            ]);
            if ($command->internalId === null) {
                throw new ApnDataException('apn_assignment_create');
            }
            $this->repository->insertAssignment($assignmentId, $deviceId, $release->id, $actor, $command->internalId, $policy, $this->clock->now());
            return $command;
        });
    }

    public function download(int $deviceId, string $assignmentId): string
    {
        return $this->repository->transaction(function () use ($deviceId, $assignmentId): string {
            if ($this->repository->deviceOwner($deviceId, true) === null) {
                throw new ApnDataException('apn_download_unavailable');
            }
            $assignment = $this->repository->assignment($deviceId, $assignmentId, lock: true) ?? throw new ApnDataException('apn_download_unavailable');
            $release = $this->repository->release($assignment->releaseId, true, true);
            if ($release === null || ($release->status !== 'published' && $assignment->downloadStartedAt === null)) {
                throw new ApnDataException('apn_download_unavailable');
            }
            try {
                $bytes = $this->storage->read($release->storageKey);
            } catch (\Throwable) {
                throw new ApnDataException('apn_download_failed');
            }
            if (strlen($bytes) !== $release->packageSize || !hash_equals($release->packageSha256, hash('sha256', $bytes))) {
                throw new ApnDataException('apn_download_failed');
            }
            $this->repository->markDownloadStarted($assignment->id, $this->clock->now());
            return $bytes;
        });
    }

    public function hasAssignment(int $deviceId, string $commandId): bool
    {
        return $this->repository->assignment($deviceId, $commandId, true) !== null;
    }

    /** @param array<string, mixed>|\stdClass $result */
    public function receiveResult(int $deviceId, string $commandId, bool $success, ?string $error, array|\stdClass $result, bool $provided = false): string
    {
        $assignment = null;
        $descriptor = null;
        $validator = /** @param array<string, mixed> $candidate */ function (array $candidate) use ($deviceId, $commandId, $success, &$assignment, &$descriptor): array {
            $assignment = $this->repository->assignment($deviceId, $commandId, true, true) ?? throw new ApnDataException('apn_download_unavailable');
            if (!$success) {
                return [];
            }
            $release = $this->repository->release($assignment->releaseId, true, true) ?? throw new ApnDataException('apn_unavailable');
            try {
                $observed = ApnDataDescriptor::parse($candidate);
            } catch (ApnDataException) {
                return ['invalid_apn_data_result'];
            }
            if ($observed->source !== 'package' || $observed->packageSha256 !== $release->packageSha256 || $observed->logicSha256 !== $release->logicSha256 || $observed->providerSchema !== $release->providerSchema || $observed->datasetSha256 !== $release->datasetSha256 || $observed->apnVersion !== $release->apnVersion || $observed->carrierVersion !== $release->carrierVersion) {
                return ['invalid_apn_data_result'];
            }
            $descriptor = $observed;
            return [];
        };
        $afterStore = function () use ($deviceId, $success, $error, &$assignment, &$descriptor): void {
            if (!$assignment instanceof ApnDataAssignment) {
                throw new ApnDataException('apn_assignment_create');
            }
            $valid = $success && $descriptor instanceof ApnDataDescriptor;
            $this->repository->complete($assignment->id, $valid, $success && !$valid ? 'invalid_result' : $error, $this->clock->now());
            if ($valid) {
                $this->repository->storeDescriptor($deviceId, $descriptor, $this->clock->now());
            }
        };
        return $this->commands->receiveResult($deviceId, $commandId, $success, $error, $result, $validator, $afterStore, $provided);
    }
}
