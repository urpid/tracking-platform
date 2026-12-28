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

final readonly class MigrationFile
{
    public const BUILD_VERSION = '(?:0|[1-9][0-9]*)[.](?:0|[1-9][0-9]*)[.](?:0|[1-9][0-9]*)(?:-(?:0|[1-9][0-9]*|[0-9A-Za-z-]*[A-Za-z-][0-9A-Za-z-]*)(?:[.](?:0|[1-9][0-9]*|[0-9A-Za-z-]*[A-Za-z-][0-9A-Za-z-]*))*)?(?:[+][0-9A-Za-z-]+(?:[.][0-9A-Za-z-]+)*)?';

    public function __construct(
        public string $logicalFilename,
        public string $physicalPath,
        public string $sql,
    ) {
        if (preg_match('/\A(' . self::BUILD_VERSION . ')[.]sql\z/D', $logicalFilename, $matches) !== 1) {
            throw new InvalidArgumentException('The migration filename is invalid.');
        }

        $this->version = $matches[1];
        $this->checksumSha256 = hash('sha256', $sql);
    }

    /** SemVer precedence: arbitrarily long numeric components and no ordering by build metadata. */
    public static function compareVersions(string $left, string $right): int
    {
        $a = explode('-', explode('+', $left, 2)[0], 2);
        $b = explode('-', explode('+', $right, 2)[0], 2);
        $core = explode('.', $b[0]);
        foreach (explode('.', $a[0]) as $i => $part) {
            $order = strlen($part) <=> strlen($core[$i]) ?: strcmp($part, $core[$i]);
            if ($order !== 0) {
                return $order;
            }
        }
        if (!isset($a[1]) || !isset($b[1])) {
            return count($b) <=> count($a);
        }
        $a = explode('.', $a[1]);
        $b = explode('.', $b[1]);
        foreach ($a as $i => $part) {
            if (!isset($b[$i])) {
                return 1;
            }
            $numeric = ctype_digit($part);
            $otherNumeric = ctype_digit($b[$i]);
            if ($numeric !== $otherNumeric) {
                return $numeric ? -1 : 1;
            }
            $order = $numeric ? strlen($part) <=> strlen($b[$i]) : 0;
            $order = $order ?: strcmp($part, $b[$i]);
            if ($order !== 0) {
                return $order;
            }
        }
        return count($a) <=> count($b);
    }

    public readonly string $version;
    public readonly string $checksumSha256;
}
