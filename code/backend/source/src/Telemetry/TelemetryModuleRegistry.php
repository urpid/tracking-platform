<?php

declare(strict_types=1);

namespace TrackingPlatform\Telemetry;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use Throwable;
use TrackingPlatform\Shared\Logging\Logger;

final class TelemetryModuleRegistry
{
    /** @var array<string, TelemetryModuleInterface>|null */
    private ?array $modules = null;

    public function __construct(
        private readonly string $moduleDirectory = __DIR__ . '/Modules',
        private readonly ?Logger $logger = null,
    ) {}

    /** @return array<string, TelemetryModuleInterface> */
    public function all(): array
    {
        if ($this->modules !== null) {
            return $this->modules;
        }
        if (!is_dir($this->moduleDirectory) || !is_readable($this->moduleDirectory)) {
            throw new TelemetryException('module_directory');
        }
        $modules = [];
        foreach (glob($this->moduleDirectory . '/*Module.php') ?: [] as $file) {
            $name = basename($file, '.php');
            if (preg_match('/^[A-Z][A-Za-z0-9]*Module$/D', $name) !== 1) {
                continue;
            }
            $class = __NAMESPACE__ . '\\Modules\\' . $name;
            try {
                if (!class_exists($class) || !is_subclass_of($class, TelemetryModuleInterface::class)) {
                    $this->reportFailure($name, 'module_class');
                    continue;
                }
                $module = new $class();
                $key = $module->key();
                if ($key === '' || !mb_check_encoding($key, 'UTF-8') || mb_strlen($key, 'UTF-8') > 128 || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
                    $this->reportFailure($name, 'module_key');
                    continue;
                }
                if (isset($modules[$key])) {
                    throw new TelemetryException('duplicate_module_key');
                }
                $modules[$key] = $module;
            } catch (Throwable $exception) {
                if ($exception instanceof TelemetryException && $exception->reason === 'duplicate_module_key') {
                    throw $exception;
                }
                $this->reportFailure($name, 'module_invalid');
            }
        }
        ksort($modules, SORT_STRING);
        return $this->modules = $modules;
    }

    public function find(string $key): ?TelemetryModuleInterface
    {
        return $this->all()[$key] ?? null;
    }

    public function reportFailure(string $module, string $reason): void
    {
        if ($this->logger === null) {
            return;
        }
        try {
            $this->logger->error('telemetry_module_unavailable', ['area' => 'telemetry', 'module' => $module, 'reason' => $reason]);
        } catch (Throwable) {
        }
    }
}
