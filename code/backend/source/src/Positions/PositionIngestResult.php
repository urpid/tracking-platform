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

final readonly class PositionIngestResult
{
    /**
     * @param list<int> $conflictBatchIndices
     * @param array<string, mixed>|null $command
     */
    public function __construct(
        public int $status,
        public bool $success,
        public array $conflictBatchIndices = [],
        public ?int $retryAfter = null,
        public ?array $command = null,
        public bool $newUsablePositions = false,
    ) {}

    /** @param array<string, mixed>|null $command */
    public static function accepted(?array $command = null, bool $newUsablePositions = false): self
    {
        return new self(200, true, [], null, $command, $newUsablePositions);
    }

    /** @param list<int> $indices */
    public static function conflict(array $indices): self
    {
        sort($indices, SORT_NUMERIC);
        return new self(409, false, array_values(array_unique($indices)));
    }

    public static function rateLimited(int $retryAfter): self
    {
        return new self(429, false, [], $retryAfter);
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        if ($this->status === 409) {
            return [
                'success' => false,
                'error' => 'position_identity_conflict',
                'conflict_batch_indices' => $this->conflictBatchIndices,
            ];
        }
        if ($this->status === 429) {
            return ['success' => false];
        }
        $payload = ['success' => $this->success];
        if ($this->command !== null) {
            $payload['command'] = $this->command;
        }

        return $payload;
    }
}
