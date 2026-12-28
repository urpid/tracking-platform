<?php

declare(strict_types=1);

namespace TrackingPlatform\Positions;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOStatement;
use Throwable;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Database\TransactionRunner;
use TrackingPlatform\Shared\Logging\Logger;

final class PdoPositionRepository
{
    private readonly string $devicesTable;
    private readonly string $usersTable;
    private readonly string $tokensTable;
    private readonly string $positionsTable;
    private readonly string $conflictsTable;
    private readonly string $rateLimitsTable;

    public function __construct(
        private readonly PDO $pdo,
        TableNameResolver $tables,
        private readonly TransactionRunner $transactions = new TransactionRunner(),
        private readonly ?Logger $logger = null,
        private readonly ?Closure $commandHook = null,
        private readonly ?Closure $recomputeEnqueueHook = null,
        private readonly int $accountSuspensionRetryAfter = 900,
    ) {
        $this->devicesTable = $tables->resolve('devices');
        $this->usersTable = $tables->resolve('users');
        $this->tokensTable = $tables->resolve('device_tokens');
        $this->positionsTable = $tables->resolve('positions');
        $this->conflictsTable = $tables->resolve('position_conflicts');
        $this->rateLimitsTable = $tables->resolve('rate_limit_buckets');
    }

    public function authenticate(string $tokenHash): ?DeviceAuthentication
    {
        $statement = $this->pdo->prepare(
            'SELECT t.id AS token_id, t.device_id, d.owner_user_id, u.status, u.suspended_at'
            . ' FROM ' . $this->tokensTable . ' t'
            . ' INNER JOIN ' . $this->devicesTable . ' d ON d.id = t.device_id'
            . ' INNER JOIN ' . $this->usersTable . ' u ON u.id = d.owner_user_id'
            . ' WHERE t.token_hash = :token_hash AND t.status = :token_status LIMIT 1',
        );
        $statement->execute(['token_hash' => $tokenHash, 'token_status' => 'active']);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return new DeviceAuthentication(
            $this->intValue($row['device_id'] ?? null),
            $this->intValue($row['owner_user_id'] ?? null),
            $this->intValue($row['token_id'] ?? null),
            ($row['status'] ?? null) !== 'active' || ($row['suspended_at'] ?? null) !== null,
        );
    }

    /** @param list<PositionValidationResult> $items */
    public function persist(
        DeviceAuthentication $authentication,
        string $tokenHash,
        string $requestHash,
        DateTimeImmutable $receivedAt,
        array $items,
        ?CurrentPosition $current = null,
    ): PositionIngestResult {
        $result = $this->transactions->run($this->pdo, function () use ($authentication, $tokenHash, $requestHash, $receivedAt, $items, $current): PositionIngestResult {
            $locked = $this->lockAuthentication($authentication, $tokenHash);
            if ($locked === null) {
                throw new IngestException(401, 'unauthorized', ['Retry-After' => '60']);
            }
            if ($locked->accountSuspended) {
                throw new IngestException(403, 'account_suspended', ['Retry-After' => (string) $this->accountSuspensionRetryAfter]);
            }

            $rate = $this->consumeRateLimit($tokenHash, $receivedAt);
            if (!$rate['allowed']) {
                return PositionIngestResult::rateLimited($rate['retry_after']);
            }
            $this->touchToken($authentication->deviceTokenId, $receivedAt);

            /** @var list<list<PositionValidationResult>> $groups */
            $groups = $this->groupItems($items);
            /** @var list<array{items:list<PositionValidationResult>, existing:array<string,mixed>|null}> $conflictGroups */
            $conflictGroups = [];
            /** @var list<PositionValidationResult> $newItems */
            $newItems = [];
            foreach ($groups as $group) {
                $existing = $this->existingPosition($authentication->deviceId, $group[0]->identityHash);
                $payloads = [];
                foreach ($group as $item) {
                    $payloads[bin2hex($item->payloadHash)] = $item;
                }
                if ($existing !== null) {
                    $different = array_filter($group, static fn(PositionValidationResult $item): bool => $item->payloadHash !== $existing['payload_hash']);
                    if ($different !== []) {
                        $conflictGroups[] = ['items' => $group, 'existing' => $existing];
                    }
                    continue;
                }
                if (count($payloads) > 1) {
                    $conflictGroups[] = ['items' => $group, 'existing' => null];
                    continue;
                }
                $newItems[] = $group[0];
            }

            if ($conflictGroups !== []) {
                foreach ($conflictGroups as $conflictGroup) {
                    $this->storeConflicts($authentication, $requestHash, $receivedAt, $conflictGroup['items'], $conflictGroup['existing']);
                }
                $this->touchDevice($authentication->deviceId, $receivedAt);
                return PositionIngestResult::conflict($this->conflictIndices($conflictGroups));
            }

            /** @var list<PositionValidationResult> $newUsableItems */
            $newUsableItems = [];
            foreach ($newItems as $item) {
                $this->insertPosition($authentication, $requestHash, $receivedAt, $item);
                if ($item->usablePosition) {
                    $newUsableItems[] = $item;
                }
            }
            if ($current !== null) {
                $measured = $this->formatDate($current->measuredAt);
                $update = $this->pdo->prepare("UPDATE {$this->devicesTable} SET current_measured_at=?, current_latitude=?, current_longitude=?
                    WHERE id=? AND (current_measured_at IS NULL OR current_measured_at < ?)");
                $update->execute([$measured, $current->latitude, $current->longitude, $authentication->deviceId, $measured]);
            }
            $lastValidId = $newUsableItems === [] ? null : $this->latestValidPositionId($authentication->deviceId);
            $this->touchDevice($authentication->deviceId, $receivedAt, $lastValidId);
            if ($this->recomputeEnqueueHook !== null && $newUsableItems !== []) {
                ($this->recomputeEnqueueHook)($authentication->deviceId, $newUsableItems, $receivedAt);
            }
            /** @var array<string, mixed>|null $command */
            $command = null;
            if ($this->commandHook !== null) {
                $needsTime = false;
                foreach ($items as $item) {
                    if ($item->identityKind === 'fallback' && $item->measuredAt === null) {
                        $needsTime = true;
                        break;
                    }
                }
                $command = $this->normalizeCommand(($this->commandHook)($authentication->deviceId, $needsTime));
            }

            return PositionIngestResult::accepted($command, $newUsableItems !== []);
        });

        if ($result->status === 409 && $this->logger !== null) {
            try {
                $this->logger->warning('position_identity_conflict', ['area' => 'positions', 'conflict_batch_indices' => $result->conflictBatchIndices]);
            } catch (Throwable) {
                // The conflict transaction is already committed; logging cannot change its response.
            }
        }

        return $result;
    }

    /**
     * @param list<PositionValidationResult> $items
     * @return list<list<PositionValidationResult>>
     */
    private function groupItems(array $items): array
    {
        $groups = [];
        foreach ($items as $item) {
            $key = bin2hex($item->identityHash);
            $groups[$key][] = $item;
        }
        return array_values($groups);
    }

    /**
     * @param list<array{items:list<PositionValidationResult>, existing:array<string,mixed>|null}> $groups
     * @return list<int>
     */
    private function conflictIndices(array $groups): array
    {
        $indices = [];
        foreach ($groups as $group) {
            foreach ($group['items'] as $item) {
                $indices[] = $item->batchIndex;
            }
        }
        sort($indices, SORT_NUMERIC);
        return array_values(array_unique($indices));
    }

    private function lockAuthentication(DeviceAuthentication $authentication, string $tokenHash): ?DeviceAuthentication
    {
        $owner = $this->pdo->prepare('SELECT id FROM ' . $this->usersTable . ' WHERE id = :owner FOR UPDATE');
        $owner->execute(['owner' => $authentication->ownerUserId]);
        if ($owner->fetchColumn() === false) {
            return null;
        }
        $device = $this->pdo->prepare('SELECT id FROM ' . $this->devicesTable . ' WHERE id = :device AND owner_user_id = :owner FOR UPDATE');
        $device->execute(['device' => $authentication->deviceId, 'owner' => $authentication->ownerUserId]);
        if ($device->fetchColumn() === false) {
            return null;
        }
        $statement = $this->pdo->prepare(
            'SELECT t.id AS token_id, t.device_id, d.owner_user_id, u.status, u.suspended_at'
            . ' FROM ' . $this->tokensTable . ' t'
            . ' INNER JOIN ' . $this->devicesTable . ' d ON d.id = t.device_id'
            . ' INNER JOIN ' . $this->usersTable . ' u ON u.id = d.owner_user_id'
            . ' WHERE t.id = :token_id AND t.device_id = :device_id AND t.token_hash = :token_hash AND t.status = :token_status FOR UPDATE',
        );
        $statement->execute([
            'token_id' => $authentication->deviceTokenId,
            'device_id' => $authentication->deviceId,
            'token_hash' => $tokenHash,
            'token_status' => 'active',
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return new DeviceAuthentication(
            $this->intValue($row['device_id'] ?? null),
            $this->intValue($row['owner_user_id'] ?? null),
            $this->intValue($row['token_id'] ?? null),
            ($row['status'] ?? null) !== 'active' || ($row['suspended_at'] ?? null) !== null,
        );
    }

    /** @return array{allowed:bool,retry_after:int} */
    private function consumeRateLimit(string $scopeHash, DateTimeImmutable $now): array
    {
        $class = 'positions_device';
        $nowSql = $this->formatDate($now);
        $capacity = 60.0;
        $refill = 10.0 / 60.0;
        $insert = $this->pdo->prepare('INSERT INTO ' . $this->rateLimitsTable . ' (bucket_class, scope_hash, token_balance, capacity, refill_per_second, last_refilled_at, updated_at) VALUES (:class, :scope, :balance, :capacity, :refill, :refilled, :updated) ON DUPLICATE KEY UPDATE bucket_class = VALUES(bucket_class)');
        $insert->execute(['class' => $class, 'scope' => $scopeHash, 'balance' => '60.000000', 'capacity' => '60.000000', 'refill' => sprintf('%.6F', $refill), 'refilled' => $nowSql, 'updated' => $nowSql]);
        $statement = $this->pdo->prepare('SELECT token_balance, capacity, refill_per_second, last_refilled_at FROM ' . $this->rateLimitsTable . ' WHERE bucket_class = :class AND scope_hash = :scope FOR UPDATE');
        $statement->execute(['class' => $class, 'scope' => $scopeHash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new IngestException(500, 'internal_error');
        }
        $balanceValue = $row['token_balance'] ?? 0;
        if (!is_int($balanceValue) && !is_float($balanceValue) && !is_string($balanceValue)) {
            throw new IngestException(500, 'internal_error');
        }
        $balance = (float) $balanceValue;
        $last = $this->parseDate($row['last_refilled_at'] ?? null);
        $nowSql = $this->formatDate($now < $last ? $last : $now);
        $elapsed = max(0.0, $now->getTimestamp() - $last->getTimestamp() + ((int) $now->format('v') - (int) $last->format('v')) / 1000);
        $balance = min($capacity, $balance + ($elapsed * $refill));
        if ($balance < 1.0) {
            $retry = max(1, (int) ceil((1.0 - $balance) / $refill));
            return ['allowed' => false, 'retry_after' => $retry];
        }
        $balance -= 1.0;
        $update = $this->pdo->prepare('UPDATE ' . $this->rateLimitsTable . ' SET token_balance = :balance, last_refilled_at = :refilled, updated_at = :updated WHERE bucket_class = :class AND scope_hash = :scope');
        $update->execute(['balance' => sprintf('%.6F', $balance), 'refilled' => $nowSql, 'updated' => $nowSql, 'class' => $class, 'scope' => $scopeHash]);
        return ['allowed' => true, 'retry_after' => 0];
    }

    /** @return array<string,mixed>|null */
    private function existingPosition(int $deviceId, string $identityHash): ?array
    {
        // The device lock already serializes its immutable raw positions.
        // A missing-row FOR UPDATE also locks gaps shared by unrelated devices.
        $statement = $this->pdo->prepare('SELECT id, device_token_id, identity_kind, recording_id, identity_hash, measured_at, sequence, capture_uptime_ms, raw_payload, payload_hash FROM ' . $this->positionsTable . ' WHERE device_id = :device AND identity_hash = :identity');
        $statement->execute(['device' => $deviceId, 'identity' => $identityHash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function insertPosition(DeviceAuthentication $authentication, string $requestHash, DateTimeImmutable $receivedAt, PositionValidationResult $item): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . $this->positionsTable
            . ' (device_id, device_token_id, identity_kind, recording_id, identity_hash, measured_at, sequence, capture_uptime_ms, received_at, latitude, longitude, satellites, hdop, raw_payload, payload_hash, ingest_request_hash, batch_index, validation_status, validation_errors, usable_position, created_at)'
            . ' VALUES (:device, :token, :kind, :recording, :identity, :measured, :sequence, :uptime, :received, :latitude, :longitude, :satellites, :hdop, :raw, :payload_hash, :request_hash, :batch_index, :status, :errors, :usable, :created)',
        );
        $statement->execute([
            'device' => $authentication->deviceId,
            'token' => $authentication->deviceTokenId,
            'kind' => $item->identityKind,
            'recording' => $item->recordingIdBytes,
            'identity' => $item->identityHash,
            'measured' => $item->measuredAt === null ? null : $this->formatMeasuredAt($item->measuredAt),
            'sequence' => $item->sequence,
            'uptime' => $item->captureUptimeMs,
            'received' => $this->formatDate($receivedAt),
            'latitude' => $item->latitude,
            'longitude' => $item->longitude,
            'satellites' => $item->satellites,
            'hdop' => $item->hdop,
            'raw' => $item->canonicalPayload,
            'payload_hash' => $item->payloadHash,
            'request_hash' => $requestHash,
            'batch_index' => $item->batchIndex,
            'status' => $item->validationStatus,
            'errors' => json_encode($item->validationCodes, JSON_THROW_ON_ERROR),
            'usable' => $item->usablePosition ? 1 : 0,
            'created' => $this->formatDate($receivedAt),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param list<PositionValidationResult> $items
     * @param array<string, mixed>|null $existing
     */
    private function storeConflicts(DeviceAuthentication $authentication, string $requestHash, DateTimeImmutable $receivedAt, array $items, ?array $existing): void
    {
        $baselineHash = $existing['payload_hash'] ?? null;
        $baselineRaw = $existing['raw_payload'] ?? null;
        $baselineItem = $items[0];
        if (!is_string($baselineHash)) {
            $baselineItem = array_reduce($items, static fn(PositionValidationResult $carry, PositionValidationResult $candidate): PositionValidationResult => strcmp($candidate->payloadHash, $carry->payloadHash) < 0 ? $candidate : $carry, $items[0]);
            $baselineHash = $baselineItem->payloadHash;
            $baselineRaw = $baselineItem->canonicalPayload;
        }
        $identityItem = $existing === null ? $baselineItem : $items[0];
        $conflicts = [];
        foreach ($items as $item) {
            if ($item->payloadHash === $baselineHash) {
                continue;
            }
            $conflicts[bin2hex($item->payloadHash)][] = $item;
        }
        foreach ($conflicts as $samePayload) {
            $first = $samePayload[0];
            $last = $samePayload[count($samePayload) - 1];
            $statement = $this->pdo->prepare(
                'INSERT INTO ' . $this->conflictsTable
                . ' (position_id, device_id, first_device_token_id, last_device_token_id, identity_kind, recording_id, identity_hash, measured_at, sequence, capture_uptime_ms, baseline_payload_hash, baseline_raw_payload, conflicting_payload_hash, conflicting_raw_payload, first_ingest_request_hash, first_batch_index, first_received_at, last_ingest_request_hash, last_batch_index, last_received_at, occurrence_count)'
                . ' VALUES (:position, :device, :first_token, :last_token, :kind, :recording, :identity, :measured, :sequence, :uptime, :baseline_hash, :baseline_raw, :conflicting_hash, :conflicting_raw, :first_request, :first_index, :first_received, :last_request, :last_index, :last_received, 1)'
                . ' ON DUPLICATE KEY UPDATE'
                . ' last_device_token_id = IF(VALUES(last_received_at) >= last_received_at, VALUES(last_device_token_id), last_device_token_id),'
                . ' last_ingest_request_hash = IF(VALUES(last_received_at) >= last_received_at, VALUES(last_ingest_request_hash), last_ingest_request_hash),'
                . ' last_batch_index = IF(VALUES(last_received_at) >= last_received_at, VALUES(last_batch_index), last_batch_index),'
                . ' last_received_at = GREATEST(last_received_at, VALUES(last_received_at)), occurrence_count = occurrence_count + 1',
            );
            $statement->execute([
                'position' => $existing['id'] ?? null,
                'device' => $authentication->deviceId,
                'first_token' => $authentication->deviceTokenId,
                'last_token' => $authentication->deviceTokenId,
                'kind' => $identityItem->identityKind,
                'recording' => $existing['recording_id'] ?? $identityItem->recordingIdBytes,
                'identity' => $identityItem->identityHash,
                'measured' => $existing !== null ? $existing['measured_at'] : ($identityItem->measuredAt === null ? null : $this->formatMeasuredAt($identityItem->measuredAt)),
                'sequence' => $existing['sequence'] ?? $identityItem->sequence,
                'uptime' => $existing['capture_uptime_ms'] ?? $identityItem->captureUptimeMs,
                'baseline_hash' => $baselineHash,
                'baseline_raw' => $baselineRaw,
                'conflicting_hash' => $first->payloadHash,
                'conflicting_raw' => $first->canonicalPayload,
                'first_request' => $requestHash,
                'first_index' => $first->batchIndex,
                'first_received' => $this->formatDate($receivedAt),
                'last_request' => $requestHash,
                'last_index' => $last->batchIndex,
                'last_received' => $this->formatDate($receivedAt),
            ]);
        }
    }

    private function touchDevice(int $deviceId, DateTimeImmutable $receivedAt, ?int $lastValidPositionId = null): void
    {
        $contact = $this->formatDate($receivedAt);
        if ($lastValidPositionId === null) {
            $statement = $this->pdo->prepare('UPDATE ' . $this->devicesTable . ' SET last_contact_at = COALESCE(GREATEST(last_contact_at, :contact), :first_contact), updated_at = GREATEST(updated_at, :updated) WHERE id = :id');
            $statement->execute(['contact' => $contact, 'first_contact' => $contact, 'updated' => $contact, 'id' => $deviceId]);
            return;
        }
        $statement = $this->pdo->prepare('UPDATE ' . $this->devicesTable . ' SET last_contact_at = COALESCE(GREATEST(last_contact_at, :contact), :first_contact), last_valid_position_id = :position, updated_at = GREATEST(updated_at, :updated) WHERE id = :id');
        $statement->execute(['contact' => $contact, 'first_contact' => $contact, 'position' => $lastValidPositionId, 'updated' => $contact, 'id' => $deviceId]);
    }

    private function latestValidPositionId(int $deviceId): ?int
    {
        $statement = $this->pdo->prepare('SELECT id FROM ' . $this->positionsTable . ' WHERE device_id = :device AND usable_position = 1 AND measured_at IS NOT NULL ORDER BY measured_at DESC, id DESC LIMIT 1');
        $statement->execute(['device' => $deviceId]);
        $value = $statement->fetchColumn();
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]*$/D', $value) === 1) {
            return (int) $value;
        }
        return null;
    }

    private function touchToken(int $tokenId, DateTimeImmutable $receivedAt): void
    {
        $statement = $this->pdo->prepare('UPDATE ' . $this->tokensTable . ' SET last_used_at = COALESCE(GREATEST(last_used_at, :last_used), :first_used) WHERE id = :id');
        $statement->execute(['last_used' => $this->formatDate($receivedAt), 'first_used' => $this->formatDate($receivedAt), 'id' => $tokenId]);
    }

    /** @return array<string, mixed>|null */
    private function normalizeCommand(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value)) {
            throw new IngestException(500, 'internal_error');
        }
        $command = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new IngestException(500, 'internal_error');
            }
            $command[$key] = $item;
        }
        return $command;
    }

    private function formatMeasuredAt(string $timestamp): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $timestamp, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new IngestException(500, 'internal_error');
        }
        return $date->format('Y-m-d H:i:s.v');
    }

    private function formatDate(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    private function parseDate(mixed $value): DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new IngestException(500, 'internal_error');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            throw new IngestException(500, 'internal_error');
        }
        return $date;
    }

    private function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1) {
            return (int) $value;
        }
        throw new IngestException(500, 'internal_error');
    }
}
