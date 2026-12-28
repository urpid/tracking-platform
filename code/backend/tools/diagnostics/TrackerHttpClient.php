<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/** HTTP and retry state for the synthetic tracker, outside the upload package. */
final class TrackerHttpClient
{
    /** @var list<array{url:string,method:string,body:string,status:int}> */
    public array $isolatedRequests = [];

    /**
     * @param null|Closure(string,string,string,string,string,int): array{status:int,body:string,headers:list<string>} $transport
     * @param null|Closure(float): void $wait
     * @param null|Closure(): float $randomFraction
     * @param null|Closure(int,float): void $retryNotice
     */
    public function __construct(
        private readonly float $baseSeconds = 5,
        private readonly float $capSeconds = 300,
        private readonly float $jitterPercent = 20,
        private readonly ?Closure $transport = null,
        private readonly ?Closure $wait = null,
        private readonly ?Closure $randomFraction = null,
        private readonly ?Closure $retryNotice = null,
    ) {
        if (!is_finite($baseSeconds) || !is_finite($capSeconds) || !is_finite($jitterPercent)
            || $baseSeconds <= 0 || $capSeconds < $baseSeconds || $jitterPercent < 0
            || !is_finite($capSeconds * (1 + $jitterPercent / 100))) {
            throw new InvalidArgumentException('Retry settings require positive base/cap, cap >= base and nonnegative finite jitter.');
        }
    }

    /** @return array{status:int,body:string} */
    public function send(string $url, string $token, string $method, string $body = '', string $accept = 'application/json', int $timeout = 15): array
    {
        $backoff = $this->baseSeconds;
        while (true) {
            $response = $this->transport === null
                ? $this->exchange($url, $token, $method, $body, $accept, $timeout)
                : ($this->transport)($url, $token, $method, $body, $accept, $timeout);
            $status = $response['status'];
            $retryAfter = null;
            foreach ($response['headers'] as $header) {
                if (preg_match('/\ARetry-After:\s*([0-9]+)\s*\z/iD', $header, $match) === 1) {
                    $seconds = filter_var($match[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    $retryAfter = $seconds === false ? null : $seconds;
                }
            }
            $decoded = json_decode($response['body'], true);
            $suspended = $status === 403 && is_array($decoded) && ($decoded['error'] ?? null) === 'account_suspended';
            if ($status === 401) {
                $delay = max(60, $retryAfter ?? 60);
            } elseif ($suspended) {
                $delay = $retryAfter ?? 900;
            } elseif ($status === 429) {
                $delay = $retryAfter ?? $backoff;
            } elseif ($status === 0 || ($status >= 500 && $status <= 599)) {
                $delay = max($backoff, $retryAfter ?? 0);
            } else {
                if ($status < 200 || $status >= 300) {
                    $this->isolatedRequests[] = ['url' => $url, 'method' => $method, 'body' => $body, 'status' => $status];
                }
                return ['status' => $status, 'body' => $response['body']];
            }
            $fraction = $this->randomFraction === null ? random_int(0, 1_000_000) / 1_000_000 : ($this->randomFraction)();
            if (!is_finite($fraction) || $fraction < 0 || $fraction > 1) {
                throw new RuntimeException('The jitter source must return a fraction between zero and one.');
            }
            $delay *= 1 + $this->jitterPercent / 100 * $fraction;
            if (!is_finite($delay)) {
                throw new RuntimeException('The retry delay exceeds the supported numeric range.');
            }
            if ($this->retryNotice !== null) {
                ($this->retryNotice)($status, $delay);
            }
            if ($this->wait !== null) {
                ($this->wait)($delay);
            } else {
                $deadline = hrtime(true) / 1_000_000_000 + $delay;
                while (($remaining = $deadline - hrtime(true) / 1_000_000_000) > 0) {
                    usleep((int) ceil(min(1, $remaining) * 1_000_000));
                }
            }
            $backoff = min($this->capSeconds, $backoff * 2);
        }
    }

    /** @return array{status:int,body:string,headers:list<string>} */
    private function exchange(string $url, string $token, string $method, string $body, string $accept, int $timeout): array
    {
        $headers = ['Authorization: Bearer ' . $token, 'Accept: ' . $accept];
        if ($method !== 'GET') {
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'Content-Length: ' . strlen($body);
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'timeout' => $timeout,
            'ignore_errors' => true,
            'follow_location' => 0,
            'protocol_version' => 1.1,
        ]]);
        $http_response_header = [];
        $bytes = @file_get_contents($url, false, $context);
        $responseHeaders = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : $http_response_header;
        if (!is_array($responseHeaders)) {
            return ['status' => 0, 'body' => '', 'headers' => []];
        }
        $status = 0;
        $length = null;
        $finalHeaders = [];
        foreach ($responseHeaders as $header) {
            if (!is_string($header)) {
                return ['status' => 0, 'body' => '', 'headers' => []];
            }
            if (preg_match('/\AHTTP\/\S+\s+(\d{3})\b/', $header, $match) === 1) {
                $status = (int) $match[1];
                $length = null;
                $finalHeaders = [];
            } elseif (preg_match('/\AContent-Length:\s*([0-9]+)\s*\z/iD', $header, $match) === 1) {
                $length = filter_var($match[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            }
            $finalHeaders[] = $header;
        }
        if (!is_string($bytes) || (is_int($length) && strlen($bytes) !== $length)) {
            return ['status' => 0, 'body' => '', 'headers' => []];
        }
        return ['status' => $status, 'body' => $bytes, 'headers' => $finalHeaders];
    }
}
