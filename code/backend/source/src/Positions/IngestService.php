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

use DateTimeImmutable;
use InvalidArgumentException;
use TrackingPlatform\Shared\Json\CanonicalJson;
use TrackingPlatform\Shared\Json\CanonicalJsonException;
use TrackingPlatform\Shared\Security\TokenService;
use TrackingPlatform\Shared\Time\Clock;
use TrackingPlatform\Shared\Time\SystemClock;

final class IngestService
{
    public function __construct(
        private readonly PdoPositionRepository $repository,
        private readonly PositionValidator $validator = new PositionValidator(),
        private readonly CanonicalJson $json = new CanonicalJson(true),
        private readonly TokenService $tokens = new TokenService(),
        private readonly Clock $clock = new SystemClock(),
        int $batchMaxItems = 100,
        private readonly int $accountSuspensionRetryAfter = 900,
    ) {
        if ($batchMaxItems < 1 || $batchMaxItems > 100) {
            throw new InvalidArgumentException('The positions batch limit must be between 1 and 100.');
        }
        $this->batchMaxItems = $batchMaxItems;
    }

    private readonly int $batchMaxItems;

    public function ingest(string $deviceToken, string $rawBody, ?DateTimeImmutable $receivedAt = null): PositionIngestResult
    {
        if (!$this->tokens->valid($deviceToken, 'dvt_')) {
            throw new IngestException(401, 'unauthorized', ['Retry-After' => '60']);
        }
        $tokenHash = $this->tokens->hash($deviceToken);
        $authentication = $this->repository->authenticate($tokenHash);
        if ($authentication === null) {
            throw new IngestException(401, 'unauthorized', ['Retry-After' => '60']);
        }
        if ($authentication->accountSuspended) {
            throw new IngestException(403, 'account_suspended', ['Retry-After' => (string) $this->accountSuspensionRetryAfter]);
        }

        try {
            $decoded = $this->json->decode($rawBody, 'items', $span);
        } catch (CanonicalJsonException) {
            throw new IngestException(400, 'invalid_json');
        }
        if (!$decoded instanceof \stdClass || $span === null || count(get_object_vars($decoded)) !== 2 || !property_exists($decoded, 'current_position')
            || !is_array($decoded->items ?? null) || !array_is_list($decoded->items) || $decoded->items === [] || count($decoded->items) > $this->batchMaxItems) {
            throw new IngestException(422, 'invalid_positions_batch');
        }

        $requestHash = hash('sha256', $rawBody, true);
        $current = $this->validator->currentPosition($decoded->current_position);
        // A new marker on a retry must not change the identities of queued items without a timestamp.
        $identityHash = null;
        $itemsHash = static function () use (&$identityHash, $rawBody, $span): string {
            return $identityHash ??= hash('sha256', substr($rawBody, $span[0], $span[1]), true);
        };
        $items = [];
        foreach ($decoded->items as $index => $item) {
            if (!$item instanceof \stdClass) {
                throw new IngestException(422, 'invalid_positions_batch');
            }
            $items[] = $this->validator->validate($item, $index, $itemsHash);
        }

        $result = $this->repository->persist(
            $authentication,
            $tokenHash,
            $requestHash,
            $receivedAt ?? $this->clock->now(),
            $items,
            $current,
        );
        if ($result->status === 429) {
            throw new IngestException(429, 'rate_limited', ['Retry-After' => (string) $result->retryAfter]);
        }
        return $result;
    }
}
