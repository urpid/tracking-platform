<?php

declare(strict_types=1);

namespace TrackingPlatform\Setup;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use PDO;
use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Shared\Config\ConfigurationException;
use TrackingPlatform\Shared\Config\RuntimeConfig;
use TrackingPlatform\Shared\Config\RuntimeConfigLoader;
use TrackingPlatform\Shared\Config\StaticPhpArrayParser;
use TrackingPlatform\Shared\Database\MigrationCatalog;
use TrackingPlatform\Shared\Database\MigrationRunnerFactory;
use TrackingPlatform\Shared\Database\PdoConnectionFactory;
use TrackingPlatform\Shared\Database\ProtectedMigrationSourceReader;
use TrackingPlatform\Shared\Database\TableNameResolver;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Id\PublicIdGenerator;
use TrackingPlatform\Shared\Legal\LegalDocumentLoader;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\System\BackendUpdateHistory;
use TrackingPlatform\System\BackendUpdatePackage;

final class SetupService
{
    public function __construct(private readonly string $serverDirectory) {}

    public function serverDirectory(): string
    {
        return $this->serverDirectory;
    }

    /** @return array{terms: string, privacy: string} */
    public function legalVersions(): array
    {
        $source = @file_get_contents($this->serverDirectory . '/config/runtime.example.php');
        if ($source === false) {
            throw new HttpException(500, 'setup_configuration');
        }
        try {
            $values = (new StaticPhpArrayParser())->parse($source);
        } catch (\Throwable) {
            throw new HttpException(500, 'setup_configuration');
        }
        $legal = $values['legal'] ?? null;
        if (!is_array($legal)) {
            throw new HttpException(500, 'setup_configuration');
        }
        $terms = $legal['terms_version'] ?? null;
        $privacy = $legal['privacy_version'] ?? null;
        if (!is_string($terms) || $terms === '' || strlen($terms) > 64 || !is_string($privacy) || $privacy === '' || strlen($privacy) > 64) {
            throw new HttpException(500, 'setup_configuration');
        }

        return ['terms' => $terms, 'privacy' => $privacy];
    }

    /** @phpstan-impure Other setup requests may publish the file while this request is running. */
    public function isInstalled(): bool
    {
        $path = $this->serverDirectory . '/config/runtime.php';

        return file_exists($path) || is_link($path);
    }

    /** @param array<string, string> $input */
    public function install(array $input): RuntimeConfig
    {
        if ($this->isInstalled()) {
            throw new HttpException(403, 'setup_locked');
        }
        $operatorLocale = $input['locale'] ?? 'en';
        if (!in_array($operatorLocale, ['de', 'en'], true)) {
            throw new HttpException(422, 'setup_config_locale');
        }
        try {
            $values = $this->configuration($input);
            $config = (new RuntimeConfigLoader())->fromArray($values);
            $release = $this->installationRelease();
        } catch (HttpException $error) {
            throw $error;
        } catch (ConfigurationException $error) {
            throw $this->configurationError($error);
        } catch (\Throwable $error) {
            throw new HttpException(500, 'setup_configuration');
        }
        $email = mb_strtolower(trim($input['operator_email'] ?? ''), 'UTF-8');
        $password = $input['operator_password'] ?? '';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 320) {
            throw new HttpException(422, 'setup_operator_email');
        }
        if (!mb_check_encoding($password, 'UTF-8') || mb_strlen($password, 'UTF-8') < 12 || mb_strlen($password, 'UTF-8') > 1024) {
            throw new HttpException(422, 'setup_operator_password');
        }
        if ($password !== ($input['operator_password_repeat'] ?? '')) {
            throw new HttpException(422, 'setup_operator_password_confirmation');
        }
        if (($input['terms_accepted'] ?? '') !== '1' || ($input['privacy_accepted'] ?? '') !== '1') {
            throw new HttpException(422, 'setup_legal_consent');
        }
        if (($input['terms_version'] ?? '') !== $config->legal->termsVersion || ($input['privacy_version'] ?? '') !== $config->legal->privacyVersion) {
            throw new HttpException(422, 'setup_legal_version');
        }
        $dropExistingTables = ($input['drop_existing_tables'] ?? '') === '1';

        $configDirectory = $this->serverDirectory . '/config';
        $lockPath = $configDirectory . '/setup.lock.php';
        if (is_link($lockPath)) {
            throw new HttpException(500, 'setup_configuration');
        }
        // c+b creates atomically without replacing the inode another request may have locked.
        $lock = @fopen($lockPath, 'c+b');
        if ($lock === false) {
            throw new HttpException(500, 'setup_storage');
        }
        if (!@flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new HttpException(503, 'setup_busy', ['Retry-After' => '5']);
        }
        try {
            $lockContents = stream_get_contents($lock);
            if ($lockContents === '') {
                if (fwrite($lock, ProtectedFileStore::prefix()) !== strlen(ProtectedFileStore::prefix()) || !fflush($lock)) {
                    throw new HttpException(500, 'setup_storage');
                }
            } elseif ($lockContents !== ProtectedFileStore::prefix()) {
                throw new HttpException(500, 'setup_configuration');
            }
            if ($this->isInstalled()) {
                throw new HttpException(403, 'setup_locked');
            }
            $pendingPath = $configDirectory . '/setup-' . hash('sha256', implode("\0", [
                $config->database->host, (string) $config->database->port, $config->database->name, $config->database->tablePrefix,
            ])) . '.pending.php';
            if (is_link($pendingPath)) {
                throw new HttpException(500, 'setup_configuration');
            }
            if (is_file($pendingPath)) {
                try {
                    $source = (new ProtectedFileStore($configDirectory))->read(basename($pendingPath));
                } catch (\Throwable) {
                    throw new HttpException(500, 'setup_configuration');
                }
                try {
                    $pending = (new RuntimeConfigLoader())->fromArray((new StaticPhpArrayParser())->parse($source));
                } catch (\Throwable) {
                    throw new HttpException(500, 'setup_configuration');
                }
                $values['security'] = ['bcrypt_pepper' => $pending->security->bcryptPepper];
            }

            try {
                $config = (new RuntimeConfigLoader())->fromArray($values);
            } catch (ConfigurationException $error) {
                throw $this->configurationError($error);
            } catch (\Throwable) {
                throw new HttpException(500, 'setup_configuration');
            }

            try {
                foreach ([$config->paths->storage, $config->paths->logs, $config->paths->firmware] as $directory) {
                    if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, 0770, true)) || !is_writable($directory)) {
                        throw new \RuntimeException('Storage preflight failed.');
                    }
                }
            } catch (\Throwable) {
                throw new HttpException(500, 'setup_storage');
            }
            $database = $config->database;
            try {
                $pdo = (new PdoConnectionFactory())->connect(
                    'mysql:host=' . $database->host . ';port=' . $database->port . ';dbname=' . $database->name . ';charset=utf8mb4',
                    $database->user,
                    $database->password,
                );
            } catch (\Throwable $error) {
                throw $this->databaseError($error);
            }

            try {
                $tables = new TableNameResolver($database->tablePrefix);
                if ($dropExistingTables) {
                    $this->dropExistingTables($pdo, $tables);
                }
                $runner = MigrationRunnerFactory::create($pdo, $tables, $this->serverDirectory . '/database/migrations');
                if ($runner->plan()->pending === [] && !$this->tableExists($pdo, $tables->resolve('users'))) {
                    throw new \RuntimeException('Application migrations unavailable.');
                }
                $runner->apply();
            } catch (HttpException $error) {
                throw $error;
            } catch (\Throwable $error) {
                throw $this->databaseMigrationError($error);
            }
            // A protected temporary config preserves the pepper if the process stops after
            // account creation. Only runtime.php determines whether setup is locked.
            try {
                $this->writePendingConfiguration($values, $pendingPath);
            } catch (\Throwable) {
                throw new HttpException(500, 'setup_configuration');
            }
            try {
                $this->finishInstallation($pdo, $tables, $config, $email, $password, $operatorLocale, $release);
            } catch (HttpException $error) {
                throw $error;
            } catch (\Throwable $error) {
                throw $this->databaseMigrationError($error);
            }
            if ($this->isInstalled()) {
                throw new HttpException(403, 'setup_locked');
            }
            try {
                LegalDocumentLoader::seedDefaults($configDirectory, $config->legal->termsVersion, $config->legal->privacyVersion);
            } catch (\Throwable) {
                throw new HttpException(500, 'setup_configuration');
            }
            if (!@rename($pendingPath, $configDirectory . '/runtime.php')) {
                throw new HttpException(500, 'setup_configuration');
            }

            return $config;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function databaseError(\Throwable $error): HttpException
    {
        $code = $this->driverCode($error);

        return match ($code) {
            1044, 1045, 1046, 1142, 1698 => new HttpException(422, 'setup_database_access_denied'),
            1049 => new HttpException(422, 'setup_database_missing'),
            2002, 2003, 2005, 2006, 2013 => new HttpException(422, 'setup_database_connection'),
            default => new HttpException(422, 'setup_database_connection'),
        };
    }

    private function configurationError(ConfigurationException $error): HttpException
    {
        $reason = match ($error->reason) {
            'base_url', 'app_base_url' => 'setup_config_base_url',
            'environment', 'app_environment', 'production_debug' => 'setup_config_environment',
            'locales', 'locale_value', 'app_locale' => 'setup_config_locale',
            'database_host' => 'setup_config_database_host',
            'database_port' => 'setup_config_database_port',
            'database_name' => 'setup_config_database_name',
            'database_user' => 'setup_config_database_user',
            'database_prefix' => 'setup_config_database_prefix',
            'mail_address' => 'setup_config_mail_address',
            default => 'invalid_configuration',
        };

        return new HttpException(422, $reason);
    }

    private function databaseMigrationError(\Throwable $error): HttpException
    {
        if ($error instanceof HttpException) {
            return $error;
        }

        $code = $this->driverCode($error);
        if (in_array($code, [1044, 1045, 1046, 1142, 1698], true)) {
            return new HttpException(422, 'setup_database_access_denied');
        }
        if ($code === 1049) {
            return new HttpException(422, 'setup_database_missing');
        }
        if (in_array($code, [2002, 2003, 2005, 2006, 2013], true)) {
            return new HttpException(422, 'setup_database_connection');
        }
        if ($error instanceof \PDOException || ($code !== null && $code >= 1000 && $code < 2000)) {
            return new HttpException(422, 'setup_database_ddl');
        }

        return new HttpException(500, 'setup_migration');
    }

    private function driverCode(\Throwable $error): ?int
    {
        if ($error instanceof \PDOException && is_array($error->errorInfo) && isset($error->errorInfo[1])) {
            $driverCode = $error->errorInfo[1];
            if (is_int($driverCode) || (is_string($driverCode) && ctype_digit($driverCode))) {
                return (int) $driverCode;
            }
        }
        $code = $error->getCode();

        return is_int($code) || (is_string($code) && ctype_digit($code)) ? (int) $code : null;
    }

    /** @param array<string, string> $input
     *  @return array<string|int, mixed>
     */
    private function configuration(array $input): array
    {
        $source = file_get_contents($this->serverDirectory . '/config/runtime.example.php');
        if ($source === false) {
            throw new \RuntimeException('Configuration template unavailable.');
        }
        $values = (new StaticPhpArrayParser())->parse($source);
        $environment = $input['environment'] ?? 'production';
        if (!in_array($environment, ['development', 'production'], true)) {
            throw new HttpException(422, 'setup_config_environment');
        }
        if (preg_match('/^[0-9]{1,5}$/D', $input['database_port'] ?? '') !== 1) {
            throw new HttpException(422, 'setup_config_database_port');
        }
        foreach (['database_host' => 'setup_config_database_host', 'database_name' => 'setup_config_database_name'] as $field => $reason) {
            if (preg_match('/[;=\x00-\x20]/', $input[$field] ?? '') === 1) {
                throw new HttpException(422, $reason);
            }
        }
        $values['app'] = [
            'environment' => $environment, 'debug' => false, 'base_url' => $input['base_url'] ?? '',
            'timezone' => 'UTC', 'locale_default' => 'en', 'locales_supported' => ['de', 'en'],
        ];
        $values['database'] = [
            'host' => $input['database_host'] ?? '', 'port' => (int) $input['database_port'],
            'name' => $input['database_name'] ?? '', 'user' => $input['database_user'] ?? '',
            'password' => $input['database_password'] ?? '', 'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci', 'table_prefix' => $input['table_prefix'] ?? 'tp_',
        ];
        $values['session'] = [
            'cookie_name' => 'tracking_platform_session', 'cookie_secure' => str_starts_with($values['app']['base_url'], 'https://'),
            'cookie_http_only' => true, 'cookie_same_site' => 'Lax',
            'idle_timeout_seconds' => 604800, 'absolute_timeout_seconds' => 2592000,
        ];
        $values['security'] = ['bcrypt_pepper' => bin2hex(random_bytes(32))];
        $values['mail'] = ['transport' => 'mail', 'from_address' => $input['mail_from'] ?? '', 'from_name' => 'Tracking Platform'];
        $values['paths'] = [
            'storage' => $this->serverDirectory . '/storage',
            'logs' => $this->serverDirectory . '/logs',
            'firmware' => $this->serverDirectory . '/firmware',
        ];
        $values['logging'] = ['minimum_level' => $environment === 'production' ? 'info' : 'debug'];

        return $values;
    }

    /** @return array{version:string, checksum:string, commit:?string, code_files:?int} */
    private function installationRelease(): array
    {
        $marker = @file_get_contents($this->serverDirectory . '/backend-release.json');
        if ($marker === false) {
            throw new HttpException(500, 'setup_configuration');
        }
        $release = json_decode($marker, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($release) || ($release['schema'] ?? null) !== 1 || ($release['component'] ?? null) !== 'backend'
            || !is_string($release['version'] ?? null) || !BackendUpdatePackage::validVersion($release['version'])) {
            throw new HttpException(500, 'setup_configuration');
        }
        $result = ['version' => $release['version'], 'checksum' => hash('sha256', $marker), 'commit' => null, 'code_files' => null];
        $path = $this->serverDirectory . '/BUILD.json';
        if (!file_exists($path) && !is_link($path)) {
            return $result;
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new HttpException(500, 'setup_configuration');
        }
        $build = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($build) || !is_string($build['commit'] ?? null) || preg_match('/\A[a-f0-9]{40}\z/D', $build['commit']) !== 1
            || !is_array($build['sha256'] ?? null) || ($build['sha256']['backend-release.json'] ?? null) !== $result['checksum']) {
            throw new HttpException(500, 'setup_configuration');
        }
        $codeFiles = 0;
        foreach ($build['sha256'] as $name => $hash) {
            if (!is_string($name) || !is_string($hash) || preg_match('/\A[a-f0-9]{64}\z/D', $hash) !== 1) {
                throw new HttpException(500, 'setup_configuration');
            }
            if (!str_starts_with($name, 'database/')) {
                ++$codeFiles;
            }
        }
        $result['checksum'] = hash('sha256', $bytes);
        $result['commit'] = $build['commit'];
        $result['code_files'] = $codeFiles;

        return $result;
    }

    /** @param array{version:string, checksum:string, commit:?string, code_files:?int} $release */
    private function finishInstallation(PDO $pdo, TableNameResolver $tables, RuntimeConfig $config, string $email, string $password, string $operatorLocale, array $release): void
    {
        $passwords = new PasswordService($config->security->bcryptPepper);
        $users = $tables->resolve('users');
        $roles = $tables->resolve('user_roles');
        $consents = $tables->resolve('user_legal_consents');
        $now = gmdate('Y-m-d H:i:s') . '.000';
        $pdo->beginTransaction();
        try {
            $statement = $pdo->query('SELECT id, email, password_hash FROM `' . $users . '` ORDER BY id FOR UPDATE');
            if ($statement === false) {
                throw new \RuntimeException('Account state could not be read.');
            }
            $existing = $statement->fetchAll();
            if ($existing !== []) {
                $row = $existing[0];
                if (count($existing) !== 1 || !is_array($row) || ($row['email'] ?? '') !== $email
                    || !is_string($row['password_hash'] ?? null) || !$passwords->verify($password, $row['password_hash'])) {
                    throw new HttpException(409, 'setup_database_in_use');
                }
                $operatorIdValue = $row['id'] ?? null;
                if (is_int($operatorIdValue)) {
                    $operatorUserId = $operatorIdValue;
                } elseif (is_string($operatorIdValue) && preg_match('/\A[1-9][0-9]*\z/D', $operatorIdValue) === 1) {
                    $operatorUserId = (int) $operatorIdValue;
                } else {
                    throw new HttpException(409, 'setup_database_in_use');
                }
                $check = $pdo->prepare('SELECT COUNT(*) FROM `' . $roles . '` WHERE user_id = ? AND role_key = ? AND revoked_at IS NULL');
                $check->execute([$operatorUserId, 'operator']);
                if ((int) $check->fetchColumn() < 1) {
                    throw new HttpException(409, 'setup_database_in_use');
                }
            } else {
                $statement = $pdo->prepare('INSERT INTO `' . $users . '` (public_id,email,password_hash,status,email_verified_at,preferred_locale,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)');
                $statement->execute([(new PublicIdGenerator())->generate('usr_'), $email, $passwords->hash($password), 'active', $now, $operatorLocale, $now, $now]);
                $operatorUserId = (int) $pdo->lastInsertId();
                $statement = $pdo->prepare('INSERT INTO `' . $roles . '` (user_id,role_key,granted_by_user_id,granted_at) VALUES (?,?,?,?)');
                $statement->execute([$operatorUserId, 'operator', $operatorUserId, $now]);
            }
            foreach ([['terms', $config->legal->termsVersion], ['privacy', $config->legal->privacyVersion]] as [$kind, $version]) {
                $consentCheck = $pdo->prepare('SELECT 1 FROM `' . $consents . '` WHERE user_id = ? AND consent_kind = ? AND BINARY version = BINARY ? LIMIT 1');
                $consentCheck->execute([$operatorUserId, $kind, $version]);
                if ($consentCheck->fetchColumn() === false) {
                    $consentInsert = $pdo->prepare('INSERT INTO `' . $consents . '` (user_id,consent_kind,version,accepted_at,source) VALUES (?,?,?,?,?)');
                    $consentInsert->execute([$operatorUserId, $kind, $version, $now, 'setup']);
                }
            }
            (new BackendUpdateHistory($pdo, $tables))->recordInstallation(
                $release['version'],
                $release['checksum'],
                $release['commit'],
                $release['code_files'],
            );
            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    /** @param array<string|int, mixed> $values */
    private function writePendingConfiguration(array $values, string $pendingPath): void
    {
        $source = "<?php\ndeclare(strict_types=1);\nreturn " . $this->phpLiteral($values) . ";\n";
        try {
            (new ProtectedFileStore(dirname($pendingPath)))->write(basename($pendingPath), $source);
        } catch (\Throwable $exception) {
            throw new \RuntimeException('Pending configuration write failed.', 0, $exception);
        }
    }

    private function phpLiteral(mixed $value): string
    {
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $key => $item) {
                $parts[] = $this->phpLiteral($key) . ' => ' . $this->phpLiteral($item);
            }

            return '[' . implode(",\n", $parts) . ']';
        }
        if (is_string($value)) {
            return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
        }
        if (is_int($value) || is_bool($value) || $value === null) {
            return var_export($value, true);
        }
        throw new \InvalidArgumentException('Unsupported configuration value.');
    }

    private function dropExistingTables(PDO $pdo, TableNameResolver $tables): void
    {
        $migrationDirectory = $this->serverDirectory . '/database/migrations';
        $catalog = new MigrationCatalog($migrationDirectory, new ProtectedMigrationSourceReader(new ProtectedFileStore($migrationDirectory)));
        $migrations = $catalog->all();
        $logicalNames = [];
        foreach ($migrations as $migration) {
            if (preg_match_all('/\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?\{\{table_prefix\}\}([a-z][a-z0-9_]{0,63})`?/i', $migration->sql, $matches) > 0) {
                foreach ($matches[1] as $logicalName) {
                    $logicalNames[] = strtolower($logicalName);
                }
            }
        }
        if ($migrations === [] || $logicalNames === []) {
            throw new \RuntimeException('Application migrations unavailable.');
        }
        $logicalNames[] = 'schema_migration_steps';
        $logicalNames[] = 'schema_migrations';
        $logicalNames = array_values(array_unique($logicalNames));

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($logicalNames as $logicalName) {
                $pdo->exec('DROP TABLE IF EXISTS `' . $tables->resolve($logicalName) . '`');
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    private function tableExists(PDO $pdo, string $name): bool
    {
        $statement = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $statement->execute([$name]);

        return (int) $statement->fetchColumn() === 1;
    }
}
