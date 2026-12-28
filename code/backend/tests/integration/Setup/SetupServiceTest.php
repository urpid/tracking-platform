<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Setup;

use TrackingPlatform\Auth\PasswordService;
use TrackingPlatform\Setup\SetupService;
use TrackingPlatform\Shared\Config\RuntimeConfigLoader;
use TrackingPlatform\Shared\Http\HttpException;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\System\BackendUpdateHistory;
use TrackingPlatform\Tests\Support\DatabaseTestCase;

final class SetupServiceTest extends DatabaseTestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/tracking-setup-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/config', 0770, true);
        mkdir($this->directory . '/database/migrations', 0770, true);
        $server = dirname(__DIR__, 3) . '/source';
        copy($server . '/config/runtime.example.php', $this->directory . '/config/runtime.example.php');
        file_put_contents($this->directory . '/backend-release.json', '{"schema":1,"component":"backend","version":"0.1.20"}');
        copy($server . '/database/known-schema.php', $this->directory . '/database/known-schema.php');
        copy($server . '/database/known-schema-steps.php', $this->directory . '/database/known-schema-steps.php');
        foreach (glob($server . '/database/migrations/*.sql.php') ?: [] as $file) {
            copy($file, $this->directory . '/database/migrations/' . basename($file));
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->directory) && is_dir($this->directory)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    public function testFreshInstallationCreatesSchemaAndOperatorThenLocksSetup(): void
    {
        file_put_contents($this->directory . '/BUILD.json', json_encode([
            'commit' => str_repeat('a', 40),
            'sha256' => [
                'backend-release.json' => hash_file('sha256', $this->directory . '/backend-release.json'),
                'config/runtime.example.php' => hash_file('sha256', $this->directory . '/config/runtime.example.php'),
                'database/migrations/0.2.0.sql.php' => hash_file('sha256', $this->directory . '/database/migrations/0.2.0.sql.php'),
            ],
        ], JSON_THROW_ON_ERROR));
        $setup = new SetupService($this->directory);
        self::assertFalse($setup->isInstalled());
        $config = $setup->install($this->input());
        self::assertTrue($setup->isInstalled());
        self::assertSame($this->tables->prefix(), $config->database->tablePrefix);
        $loaded = (new RuntimeConfigLoader())->load($this->directory . '/config/runtime.php', 'development');
        self::assertSame('en', $loaded->app->localeDefault);
        self::assertSame(604800, $loaded->session->idleTimeoutSeconds);
        self::assertSame($config->security->bcryptPepper, $loaded->security->bcryptPepper);
        self::assertStringStartsWith(ProtectedFileStore::prefix(), (string) file_get_contents($this->directory . '/config/runtime.php'));
        self::assertStringStartsWith(ProtectedFileStore::prefix(), (string) file_get_contents($this->directory . '/config/setup.lock.php'));
        self::assertSame([], glob($this->directory . '/config/*.tmp.*.php') ?: []);
        self::assertSame('active', $this->pdo->query('SELECT status FROM ' . $this->tables->resolve('users'))->fetchColumn());
        self::assertSame('de', $this->pdo->query('SELECT preferred_locale FROM ' . $this->tables->resolve('users'))->fetchColumn());
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('user_roles') . " WHERE role_key='operator' AND revoked_at IS NULL")->fetchColumn());
        self::assertSame(
            [['consent_kind' => 'privacy', 'version' => 'v1', 'source' => 'setup'], ['consent_kind' => 'terms', 'version' => 'v1', 'source' => 'setup']],
            $this->pdo->query('SELECT consent_kind, version, source FROM ' . $this->tables->resolve('user_legal_consents') . ' ORDER BY consent_kind')->fetchAll(\PDO::FETCH_ASSOC),
        );
        self::assertSame([], glob($this->directory . '/config/*.pending.php'));
        $history = (new BackendUpdateHistory($this->pdo, $this->tables))->page(1)['entries'];
        self::assertCount(1, $history);
        self::assertNull($history[0]['from']);
        self::assertSame('0.1.20', $history[0]['version']);
        self::assertSame('mixed', $history[0]['kind']);
        self::assertSame('complete', $history[0]['status']);
        self::assertSame(count(glob($this->directory . '/database/migrations/*.sql.php') ?: []), $history[0]['migration_count']);
        self::assertSame([2, 0, 0], $history[0]['code_changes']);
        $html = (new View(dirname(__DIR__, 3) . '/source/templates', 'de'))->render('system/update-history', ['history' => $history]);
        self::assertStringContainsString('→ 0.1.20', $html);
        self::assertStringContainsString('>Code + SQL</td>', $html);
        $this->expectException(HttpException::class);
        $setup->install($this->input());
    }

    public function testProductionSetupWithHttpLanNameUsesHttpOnlyCookiesOnPlainHttp(): void
    {
        $input = $this->input();
        $input['environment'] = 'production';
        $input['base_url'] = 'http://tracker.lan:8080/track/';
        $config = (new SetupService($this->directory))->install($input);
        self::assertSame('http://tracker.lan:8080/track', rtrim($config->app->baseUrl, '/'));
        self::assertFalse($config->session->cookieSecure);
        self::assertTrue($config->session->cookieHttpOnly);
    }

    public function testRetryAfterAccountCommitPreservesPepperAndDoesNotDuplicateOperator(): void
    {
        $setup = new SetupService($this->directory);
        $input = $this->input();
        $config = $setup->install($input);
        $history = new BackendUpdateHistory($this->pdo, $this->tables);
        $before = $history->page(1)['entries'];
        self::assertCount(1, $before);
        self::assertSame('mixed', $before[0]['kind']);
        self::assertNull($before[0]['code_changes']);
        // Model the durable state after account commit but before publishing runtime.php.
        $pending = $this->directory . '/config/setup-' . hash('sha256', implode("\0", [
            $input['database_host'], $input['database_port'], $input['database_name'], $input['table_prefix'],
        ])) . '.pending.php';
        rename($this->directory . '/config/runtime.php', $pending);
        self::assertStringStartsWith(ProtectedFileStore::prefix(), (string) file_get_contents($pending));
        $output = [];
        $status = 1;
        exec(PHP_BINARY . ' ' . escapeshellarg($pending), $output, $status);
        self::assertSame(0, $status);
        self::assertSame([], $output);
        $bcrypt = (new PasswordService($config->security->bcryptPepper, false))->hash($input['operator_password']);
        $statement = $this->pdo->prepare('UPDATE ' . $this->tables->resolve('users') . ' SET password_hash=?');
        $statement->execute([$bcrypt]);
        self::assertFalse($setup->isInstalled());
        $recovered = $setup->install($input);
        self::assertTrue($setup->isInstalled());
        self::assertSame($config->security->bcryptPepper, $recovered->security->bcryptPepper);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('users'))->fetchColumn());
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('user_roles'))->fetchColumn());
        self::assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('user_legal_consents'))->fetchColumn());
        self::assertFileDoesNotExist($pending);
        self::assertSame($before, $history->page(1)['entries']);
    }

    public function testDropExistingTablesReplacesPrefixedSchemaWithoutTouchingOtherPrefixes(): void
    {
        $setup = new SetupService($this->directory);
        $setup->install($this->input());
        $otherTable = 'z' . bin2hex(random_bytes(4)) . '_keep';
        $this->pdo->exec("CREATE TABLE `{$otherTable}` (id INT PRIMARY KEY, marker VARCHAR(32) NOT NULL)");
        $this->pdo->exec("INSERT INTO `{$otherTable}` (id, marker) VALUES (1, 'keep-me')");
        try {
            unlink($this->directory . '/config/runtime.php');
            $reinstall = $this->input();
            $reinstall['operator_email'] = 'reinstall@example.invalid';
            $reinstall['drop_existing_tables'] = '';
            try {
                $setup->install($reinstall);
                self::fail('Reinstall without drop_existing_tables must reject a different operator.');
            } catch (HttpException $error) {
                self::assertSame(409, $error->status);
                self::assertSame('setup_database_in_use', $error->error);
            }

            $reinstall['drop_existing_tables'] = '1';
            $setup->install($reinstall);
            self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('users'))->fetchColumn());
            self::assertSame('reinstall@example.invalid', $this->pdo->query('SELECT email FROM ' . $this->tables->resolve('users'))->fetchColumn());
            self::assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->resolve('user_legal_consents'))->fetchColumn());
            self::assertSame('keep-me', $this->pdo->query("SELECT marker FROM `{$otherTable}` WHERE id = 1")->fetchColumn());
        } finally {
            $this->pdo->exec("DROP TABLE IF EXISTS `{$otherTable}`");
        }
    }

    public function testAnyExistingConfigurationLocksSetupEvenWhenInvalid(): void
    {
        (new ProtectedFileStore($this->directory . '/config'))->write('runtime.php', '<?php return false;');
        $setup = new SetupService($this->directory);
        self::assertTrue($setup->isInstalled());
        try {
            $setup->install($this->input());
            self::fail('Invalid existing config must not reopen setup.');
        } catch (HttpException $error) {
            self::assertSame(403, $error->status);
        }
    }

    /** @return array<string, string> */
    private function input(): array
    {
        $database = require dirname(__DIR__, 2) . '/fixtures/config/database.php';
        $databaseName = $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        self::assertIsString($databaseName);

        return [
            'environment' => 'development', 'base_url' => 'http://127.0.0.1/tracker/', 'locale' => 'de',
            'database_host' => '127.0.0.1', 'database_port' => '3306', 'database_name' => $databaseName,
            'database_user' => $database['user'], 'database_password' => $database['password'], 'table_prefix' => $this->tables->prefix(),
            'operator_email' => 'operator@example.invalid', 'operator_password' => 'A long synthetic test password',
            'operator_password_repeat' => 'A long synthetic test password', 'mail_from' => 'noreply@example.invalid',
            'terms_accepted' => '1', 'privacy_accepted' => '1', 'terms_version' => 'v1', 'privacy_version' => 'v1',
        ];
    }
}
