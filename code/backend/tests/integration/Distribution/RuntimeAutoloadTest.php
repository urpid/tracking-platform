<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Distribution;

use PHPUnit\Framework\TestCase;

final class RuntimeAutoloadTest extends TestCase
{
    public function testRuntimeLoadsWithoutDevelopmentPackages(): void
    {
        $server = dirname(__DIR__, 3) . '/source';
        $code = 'require $argv[1] . "/vendor/autoload.php"; '
            . 'echo json_encode([class_exists("TrackingPlatform\\\\Shared\\\\Http\\\\Request"), '
            . 'class_exists("PHPUnit\\\\Framework\\\\TestCase"), '
            . '(new ReflectionClass("TrackingPlatform\\\\Shared\\\\Http\\\\Request"))->getFileName(), '
            . '\\Composer\\InstalledVersions::getRootPackage()["name"]]);';
        $process = proc_open([PHP_BINARY, '-r', $code, $server], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), (string) $error);
        self::assertSame([true, false, $server . '/src/Shared/Http/Request.php', 'tracking-platform/server-runtime'], json_decode((string) $output, true, 512, JSON_THROW_ON_ERROR));
    }
}
