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

use TrackingPlatform\Shared\Http\Request;
use TrackingPlatform\Shared\Http\Response;

final class PositionApiController
{
    public function __construct(
        private readonly IngestService $ingest,
        private readonly int $maximumBodyBytes = 1_000_000,
    ) {}

    public function ingest(Request $request): Response
    {
        $request->requireJsonContentType();
        $authorization = $request->header('authorization') ?? '';
        $token = preg_match('/^Bearer\s+(\S+)$/Di', $authorization, $matches) === 1 ? $matches[1] : '';
        try {
            $result = $this->ingest->ingest($token, $request->body($this->maximumBodyBytes));
        } catch (IngestException $exception) {
            $payload = ['success' => false];
            if (in_array($exception->error, ['account_suspended', 'invalid_current_position', 'invalid_positions_batch'], true)) {
                $payload['error'] = $exception->error;
            }
            $response = Response::json($payload, $exception->status);
            if ($exception->status === 401) {
                $response = $response->withHeader('WWW-Authenticate', 'Bearer');
            }
            foreach ($exception->headers as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
            return $response;
        }

        $response = Response::json($result->payload(), $result->status);
        if ($result->retryAfter !== null) {
            $response = $response->withHeader('Retry-After', (string) $result->retryAfter);
        }
        return $response;
    }
}
