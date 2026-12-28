<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Database;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use InvalidArgumentException;

final class TableNameResolver
{
    private const PREFIX_PATTERN = '/\A[a-z][a-z0-9_]{0,15}\z/D';
    private const LOGICAL_NAME_PATTERN = '/\A[a-z][a-z0-9_]{0,63}\z/D';

    public function __construct(private readonly string $prefix)
    {
        if (preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
            throw new InvalidArgumentException('The database table prefix is invalid.');
        }
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function resolve(string $logicalName): string
    {
        if (preg_match(self::LOGICAL_NAME_PATTERN, $logicalName) !== 1) {
            throw new InvalidArgumentException('The logical table name is invalid.');
        }

        return $this->prefix . $logicalName;
    }

    public function replacePlaceholder(string $sql): string
    {
        $rendered = str_replace('{{table_prefix}}', $this->prefix, $sql);

        if (preg_match('/\{\{[^}]*\}\}/', $rendered) === 1) {
            throw new InvalidArgumentException('The SQL contains an unresolved template placeholder.');
        }

        return $rendered;
    }
}
