<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Config;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\Storage\StorageException;

final class RuntimeConfigLoader
{
    public function __construct(private readonly StaticPhpArrayParser $parser = new StaticPhpArrayParser()) {}

    public function load(string $path, ?string $expectedEnvironment = null): RuntimeConfig
    {
        $this->validateSelectedFile($path, $expectedEnvironment);
        try {
            $source = (new ProtectedFileStore(dirname($path)))->read(basename($path));
        } catch (StorageException) {
            throw new ConfigurationException('file_read');
        }

        $values = $this->parser->parse($source);
        $config = $this->fromArray($values, $expectedEnvironment);
        $filename = basename($path);
        if (($filename === 'runtime.test.php' && $config->app->environment !== 'test') || ($filename === 'runtime.php' && $config->app->environment === 'test')) {
            throw new ConfigurationException('filename_environment');
        }

        return $config;
    }

    /** @param array<string|int, mixed> $values */
    public function fromArray(array $values, ?string $expectedEnvironment = null): RuntimeConfig
    {
        $this->validateTopLevel($values);
        $maximumTimeoutSeconds = (new \DateTimeImmutable('9999-12-31T23:59:59Z'))->getTimestamp() - time();
        $app = $this->application($this->group($values['app'], 'app'));
        $database = $this->database($this->group($values['database'], 'database'));
        $session = $this->session($this->group($values['session'], 'session'), $app, $maximumTimeoutSeconds);
        $security = $this->security($this->group($values['security'], 'security'));
        $mail = $this->mail($this->group($values['mail'], 'mail'));
        $legal = $this->legal($this->group($values['legal'], 'legal'));
        $paths = $this->paths($this->group($values['paths'], 'paths'));
        $logging = $this->logging($this->group($values['logging'], 'logging'));
        $limits = $this->limits($this->group($values['limits'], 'limits'), $maximumTimeoutSeconds);

        if ($expectedEnvironment !== null && $app->environment !== $expectedEnvironment) {
            throw new ConfigurationException('environment');
        }

        return new RuntimeConfig($app, $database, $session, $security, $mail, $legal, $paths, $logging, $limits);
    }

    private function validateSelectedFile(string $path, ?string $expectedEnvironment): void
    {
        if (!str_starts_with($path, '/') || is_link($path) || !is_file($path) || !is_readable($path)) {
            throw new ConfigurationException('file');
        }
        $name = basename($path);
        if (!in_array($name, ['runtime.php', 'runtime.test.php'], true)) {
            throw new ConfigurationException('filename');
        }
        if ($expectedEnvironment !== null && !in_array($expectedEnvironment, ['development', 'test', 'production'], true)) {
            throw new ConfigurationException('environment');
        }
        if ($name === 'runtime.test.php' && $expectedEnvironment !== null && $expectedEnvironment !== 'test') {
            throw new ConfigurationException('filename_environment');
        }
        if ($name === 'runtime.php' && $expectedEnvironment === 'test') {
            throw new ConfigurationException('filename_environment');
        }
    }

    /** @param array<string|int, mixed> $values */
    private function validateTopLevel(array $values): void
    {
        $this->validateMap($values, 'root', ['app', 'database', 'session', 'security', 'mail', 'legal', 'paths', 'logging', 'limits']);
    }

    /** @return array<string|int, mixed> */
    private function group(mixed $value, string $group): array
    {
        if (!is_array($value)) {
            throw new ConfigurationException($group . '_type');
        }
        return $value;
    }

    /**
     * @param mixed $value
     * @param list<string> $keys
     * @return array<string|int, mixed>
     */
    private function map(mixed $value, string $group, array $keys): array
    {
        if (!is_array($value)) {
            throw new ConfigurationException($group . '_type');
        }
        $this->validateMap($value, $group, $keys);
        return $value;
    }

    /**
     * @param array<string|int, mixed> $value
     * @param list<string> $keys
     */
    private function validateMap(array $value, string $group, array $keys): void
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $value)) {
                throw new ConfigurationException($group . '_missing');
            }
        }
        foreach ($value as $key => $_) {
            if (!is_string($key) || !in_array($key, $keys, true)) {
                throw new ConfigurationException($group . '_key');
            }
        }
    }

    /** @param array<string|int, mixed> $values */
    private function application(array $values): ApplicationConfig
    {
        $values = $this->map($values, 'app', ['environment', 'debug', 'base_url', 'timezone', 'locale_default', 'locales_supported']);
        $environment = $this->string($values['environment'], 'app_environment');
        if (!in_array($environment, ['development', 'test', 'production'], true)) {
            throw new ConfigurationException('environment');
        }
        $debug = $this->bool($values['debug'], 'app_debug');
        $baseUrl = $this->string($values['base_url'], 'app_base_url');
        $parsedUrl = parse_url($baseUrl);
        if (filter_var($baseUrl, FILTER_VALIDATE_URL) === false || !is_array($parsedUrl) || !in_array($parsedUrl['scheme'] ?? '', ['http', 'https'], true) || !is_string($parsedUrl['host'] ?? null) || ($parsedUrl['user'] ?? null) !== null || ($parsedUrl['pass'] ?? null) !== null) {
            throw new ConfigurationException('base_url');
        }
        if (isset($parsedUrl['query']) || isset($parsedUrl['fragment']) || preg_match('/[\x00-\x20\x7f]/', $baseUrl) === 1
            || str_contains($parsedUrl['path'] ?? '', ';')) {
            throw new ConfigurationException('base_url');
        }
        $timezone = $this->string($values['timezone'], 'app_timezone');
        if ($timezone !== 'UTC') {
            throw new ConfigurationException('timezone');
        }
        $localeDefault = $this->string($values['locale_default'], 'app_locale');
        $locales = $values['locales_supported'];
        if (!is_array($locales) || !array_is_list($locales) || $locales === []) {
            throw new ConfigurationException('locales');
        }
        $localeList = [];
        foreach ($locales as $locale) {
            $localeList[] = $this->string($locale, 'locale_value');
        }
        if (count($localeList) !== count(array_unique($localeList)) || !in_array($localeDefault, $localeList, true)
            || array_diff($localeList, ['de', 'en']) !== [] || count($localeList) !== 2) {
            throw new ConfigurationException('locales');
        }
        if ($environment === 'production' && $debug) {
            throw new ConfigurationException('production_debug');
        }

        return new ApplicationConfig($environment, $debug, $baseUrl, $timezone, $localeDefault, $localeList);
    }

    /** @param array<string|int, mixed> $values */
    private function database(array $values): DatabaseConfig
    {
        $values = $this->map($values, 'database', ['host', 'port', 'name', 'user', 'password', 'charset', 'collation', 'table_prefix']);
        $host = $this->nonEmptyString($values['host'], 'database_host');
        if (preg_match('/[;=\x00-\x20]/', $host) === 1) {
            throw new ConfigurationException('database_host');
        }
        $port = $this->integer($values['port'], 'database_port');
        if ($port < 1 || $port > 65535) {
            throw new ConfigurationException('database_port');
        }
        $name = $this->nonEmptyString($values['name'], 'database_name');
        if (preg_match('/[;=\x00-\x20]/', $name) === 1) {
            throw new ConfigurationException('database_name');
        }
        $user = $this->nonEmptyString($values['user'], 'database_user');
        $password = $this->string($values['password'], 'database_password');
        $charset = $this->string($values['charset'], 'database_charset');
        $collation = $this->string($values['collation'], 'database_collation');
        if ($charset !== 'utf8mb4' || $collation !== 'utf8mb4_unicode_ci') {
            throw new ConfigurationException('database_encoding');
        }
        $tablePrefix = $this->string($values['table_prefix'], 'database_prefix');
        if (!preg_match('/^[a-z][a-z0-9_]{0,15}$/D', $tablePrefix)) {
            throw new ConfigurationException('database_prefix');
        }

        return new DatabaseConfig($host, $port, $name, $user, $password, $charset, $collation, $tablePrefix);
    }

    /** @param array<string|int, mixed> $values */
    private function session(array $values, ApplicationConfig $app, int $maximumTimeoutSeconds): SessionConfig
    {
        $values = $this->map($values, 'session', ['cookie_name', 'cookie_secure', 'cookie_http_only', 'cookie_same_site', 'idle_timeout_seconds', 'absolute_timeout_seconds']);
        $cookieName = $this->string($values['cookie_name'], 'session_cookie_name');
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $cookieName) || in_array($cookieName, ['tracking_locale', 'tracking_form_csrf'], true)) {
            throw new ConfigurationException('session_cookie_name');
        }
        $cookieSecure = $this->bool($values['cookie_secure'], 'session_cookie_secure');
        $cookieHttpOnly = $this->bool($values['cookie_http_only'], 'session_cookie_http_only');
        $sameSite = $this->string($values['cookie_same_site'], 'session_same_site');
        if (!in_array($sameSite, ['Strict', 'Lax', 'None'], true) || ($sameSite === 'None' && !$cookieSecure)) {
            throw new ConfigurationException('session_cookie_policy');
        }
        $lowerCookieName = strtolower($cookieName);
        $hostPrefix = str_starts_with($lowerCookieName, '__host-');
        $httpPrefix = str_starts_with($lowerCookieName, '__http-') || str_starts_with($lowerCookieName, '__host-http-');
        if ((($hostPrefix || $httpPrefix || str_starts_with($lowerCookieName, '__secure-')) && !$cookieSecure)
            || ($httpPrefix && !$cookieHttpOnly)
            || ($hostPrefix && rtrim((string) parse_url($app->baseUrl, PHP_URL_PATH), '/') !== '')) {
            throw new ConfigurationException('session_cookie_policy');
        }
        $idle = $this->positiveInteger($values['idle_timeout_seconds'], 'session_idle');
        $absolute = $this->positiveInteger($values['absolute_timeout_seconds'], 'session_absolute');
        if ($idle > $maximumTimeoutSeconds) {
            throw new ConfigurationException('session_idle');
        }
        if ($absolute > $maximumTimeoutSeconds) {
            throw new ConfigurationException('session_absolute');
        }
        if ($absolute < $idle || ($app->environment === 'production'
            && (!$cookieHttpOnly || (str_starts_with($app->baseUrl, 'https://') && !$cookieSecure)))) {
            throw new ConfigurationException('session_policy');
        }

        return new SessionConfig($cookieName, $cookieSecure, $cookieHttpOnly, $sameSite, $idle, $absolute);
    }

    /** @param array<string|int, mixed> $values */
    private function security(array $values): SecurityConfig
    {
        $values = $this->map($values, 'security', ['bcrypt_pepper']);
        $pepper = $this->string($values['bcrypt_pepper'], 'security_bcrypt_pepper');
        if (preg_match('/^[0-9a-f]{64}$/D', $pepper) !== 1) {
            throw new ConfigurationException('security_bcrypt_pepper');
        }

        return new SecurityConfig($pepper);
    }

    /** @param array<string|int, mixed> $values */
    private function mail(array $values): MailConfig
    {
        $values = $this->map($values, 'mail', ['transport', 'from_address', 'from_name']);
        $transport = $this->string($values['transport'], 'mail_transport');
        if ($transport !== 'mail') {
            throw new ConfigurationException('mail_transport');
        }
        $fromAddress = $this->string($values['from_address'], 'mail_address');
        if (filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false) {
            throw new ConfigurationException('mail_address');
        }
        $fromName = $this->nonEmptyString($values['from_name'], 'mail_name');
        if (preg_match('/[\r\n]/', $fromName) === 1) {
            throw new ConfigurationException('mail_name');
        }
        return new MailConfig($transport, $fromAddress, $fromName);
    }

    /** @param array<string|int, mixed> $values */
    private function legal(array $values): LegalConfig
    {
        $values = $this->map($values, 'legal', ['terms_version', 'privacy_version']);
        $terms = $this->nonEmptyString($values['terms_version'], 'legal_terms');
        $privacy = $this->nonEmptyString($values['privacy_version'], 'legal_privacy');
        foreach ([[$terms, 'legal_terms'], [$privacy, 'legal_privacy']] as [$version, $reason]) {
            if (!mb_check_encoding($version, 'UTF-8') || mb_strlen($version, 'UTF-8') > 128) {
                throw new ConfigurationException($reason);
            }
        }
        return new LegalConfig($terms, $privacy);
    }

    /** @param array<string|int, mixed> $values */
    private function paths(array $values): PathsConfig
    {
        $values = $this->map($values, 'paths', ['storage', 'logs', 'firmware']);
        return new PathsConfig($this->absolutePath($values['storage'], 'path_storage'), $this->absolutePath($values['logs'], 'path_logs'), $this->absolutePath($values['firmware'], 'path_firmware'));
    }

    /** @param array<string|int, mixed> $values */
    private function logging(array $values): LoggingConfig
    {
        $values = $this->map($values, 'logging', ['minimum_level']);
        $level = $this->string($values['minimum_level'], 'logging_level');
        if (!in_array($level, ['debug', 'info', 'warning', 'error', 'critical'], true)) {
            throw new ConfigurationException('logging_level');
        }
        return new LoggingConfig($level);
    }

    /** @param array<string|int, mixed> $values */
    private function limits(array $values, int $maximumTimeoutSeconds): LimitsConfig
    {
        $values += ['suspended_account_retry_seconds' => 900, 'positions_request_max_bytes' => 1000000,
            'command_timeout_seconds' => ['set_time' => 300, 'report_hardware' => 900, 'firmware_update' => 86400], 'map_max_source_points' => 100000,
            'cleanup_retention_days' => 90];
        $values = $this->map($values, 'limits', ['devices_per_private_account', 'positions_batch_max_items', 'suspended_account_retry_seconds', 'positions_request_max_bytes', 'command_timeout_seconds', 'map_max_source_points', 'cleanup_retention_days']);
        $devices = $this->positiveInteger($values['devices_per_private_account'], 'limit_devices');
        $batch = $this->positiveInteger($values['positions_batch_max_items'], 'limit_batch');
        if ($batch > 100) {
            throw new ConfigurationException('limit_batch');
        }
        $retentionDays = $this->integer($values['cleanup_retention_days'], 'limit_cleanup_retention_days');
        if ($retentionDays < 0 || $retentionDays > 3650) {
            throw new ConfigurationException('limit_cleanup_retention_days');
        }
        if (is_array($values['command_timeout_seconds'])) {
            if (!array_key_exists('set_operation_mode', $values['command_timeout_seconds']) &&
                array_key_exists('set_debug', $values['command_timeout_seconds'])) {
                $values['command_timeout_seconds']['set_operation_mode'] = $values['command_timeout_seconds']['set_debug'];
                unset($values['command_timeout_seconds']['set_debug']);
            }
            $values['command_timeout_seconds'] += ['set_operation_mode' => 300];
        }
        $timeouts = $this->map($values['command_timeout_seconds'], 'command_timeouts', ['set_time', 'report_hardware', 'firmware_update', 'set_operation_mode']);
        $validatedTimeouts = [];
        foreach (['set_time', 'report_hardware', 'firmware_update', 'set_operation_mode'] as $type) {
            $validatedTimeouts[$type] = $this->positiveInteger($timeouts[$type], 'command_timeout_' . $type);
            if ($validatedTimeouts[$type] > $maximumTimeoutSeconds) {
                throw new ConfigurationException('command_timeout_' . $type);
            }
        }
        return new LimitsConfig(
            $devices,
            $batch,
            $this->positiveInteger($values['suspended_account_retry_seconds'], 'limit_suspension_retry'),
            $this->positiveInteger($values['positions_request_max_bytes'], 'limit_request_bytes'),
            $validatedTimeouts,
            $this->positiveInteger($values['map_max_source_points'], 'limit_map_source_points'),
            $retentionDays,
        );
    }

    private function string(mixed $value, string $reason): string
    {
        if (!is_string($value) || str_contains($value, "\0")) {
            throw new ConfigurationException($reason);
        }
        return $value;
    }

    private function nonEmptyString(mixed $value, string $reason): string
    {
        $value = $this->string($value, $reason);
        if ($value === '') {
            throw new ConfigurationException($reason);
        }
        return $value;
    }

    private function bool(mixed $value, string $reason): bool
    {
        if (!is_bool($value)) {
            throw new ConfigurationException($reason);
        }
        return $value;
    }

    private function integer(mixed $value, string $reason): int
    {
        if (!is_int($value)) {
            throw new ConfigurationException($reason);
        }
        return $value;
    }

    private function positiveInteger(mixed $value, string $reason): int
    {
        $value = $this->integer($value, $reason);
        if ($value < 1) {
            throw new ConfigurationException($reason);
        }
        return $value;
    }

    private function absolutePath(mixed $value, string $reason): string
    {
        $value = $this->nonEmptyString($value, $reason);
        if (!str_starts_with($value, '/')) {
            throw new ConfigurationException($reason);
        }
        return $value;
    }
}
