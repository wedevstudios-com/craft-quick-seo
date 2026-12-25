<?php

namespace wedevstudios\quickseo\tests\Support;

use Craft;
use craft\elements\User;
use craft\enums\CmsEdition;
use Dotenv\Dotenv;
use FilesystemIterator;
use Illuminate\Contracts\Console\Kernel;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\Plugin;

/**
 * Boots a real Craft application against a dedicated test database.
 *
 * - Craft 5: Craft's console application, with the plugin's own `vendor` folder and `tests/_craft`.
 * - Craft 6: the Craft 6 test site's packages (a Laravel app with the Yii 2 adapter). Run with
 *   `composer test:craft6`.
 *
 * The first boot in a test process drops everything in the test database, installs Craft and Quick SEO and
 * adds the seed project (see SeedProject), so every run starts from the plugin's Install migration. Each
 * combination of Craft version and database has its own folder in `.test-runs`, so all four can run at
 * the same time. Set QS_TEST_FRESH=0 to reuse an existing install while iterating on tests. QS_TEST_PART=2 uses
 * a second database, with “_2” after its name, for running different tests of one combination at once.
 */
final class CraftApp
{
    private static bool $booted = false;

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        $root = self::pluginRoot();
        if (is_file($root . '/tests/.env')) {
            Dotenv::createUnsafeImmutable($root . '/tests')->safeLoad();
        }

        $driver = self::env('QS_TEST_DB') ?? 'pgsql';
        if (!in_array($driver, ['pgsql', 'mysql'], true)) {
            throw new RuntimeException("QS_TEST_DB must be pgsql or mysql, got $driver.");
        }
        $fresh = (self::env('QS_TEST_FRESH') ?? '1') !== '0';
        $runPath = $root . '/.test-runs/' . (self::isCraft6() ? 'craft6' : 'craft5') . "-$driver" . self::part('-');
        if ($fresh) {
            self::removeDirectory($runPath);
        }

        if (self::isCraft6()) {
            self::bootCraft6($driver, $runPath, $fresh);
        } else {
            self::bootCraft5($driver, $runPath, $fresh);
        }

        if (!Craft::$app->getDb()->tableExists(Table::SITES)) {
            throw new RuntimeException('Quick SEO did not install.');
        }
        if ($fresh) {
            SeedProject::create($runPath . '/web');
        }

        self::$booted = true;
    }

    public static function isCraft6(): bool
    {
        return class_exists(\CraftCms\Cms\Cms::class);
    }

    /**
     * Answers one web request of the server that Support\Web starts, on the same database, config and storage
     * as the tests.
     */
    public static function serve(): void
    {
        $runPath = (string)getenv('QS_TEST_RUN');
        if (self::isCraft6()) {
            $app = Craft6Site::application((string)getenv('QS_CRAFT6_ROOT'), $runPath);
            $app->booted(static function(): void {
                IntegrationTestCase::stayOffline();
                Compat::$httpHandler = FakeGoogle::forServer();
                Plugin::getInstance()->getWriter()->generator = new FakeGenerator();
                $user = self::webUser();
                if ($user !== null) {
                    \Illuminate\Support\Facades\Auth::onceUsingId($user->id);
                }
            });
            $app->booted(static function() use ($runPath): void {
                self::recordQueries($runPath);
            });
            $app->handleRequest(\Illuminate\Http\Request::capture());

            return;
        }
        self::definePaths($runPath);
        IntegrationTestCase::stayOffline();
        Compat::$httpHandler = FakeGoogle::forServer();
        $app = require self::pluginRoot() . '/vendor/craftcms/cms/bootstrap/web.php';
        Plugin::getInstance()->getWriter()->generator = new FakeGenerator();
        $user = self::webUser();
        if ($user !== null) {
            $app->getUser()->setIdentity($user);
        }
        self::recordQueries($runPath);
        $app->run();
    }

    /**
     * Writes down every query of a request, when Support\Web asks for it in a header.
     */
    private static function recordQueries(string $runPath): void
    {
        $name = basename((string)($_SERVER['HTTP_X_TEST_QUERIES'] ?? ''));
        if ($name === '') {
            return;
        }
        $logger = new class() extends \yii\log\Logger {
            /** @var string[] */
            public array $queries = [];

            public function log($message, $level, $category = 'application'): void
            {
                if ($level === self::LEVEL_PROFILE_BEGIN && str_starts_with($category, 'yii\\db\\Command::')) {
                    $this->queries[] = (string)$message;
                }
            }
        };
        Craft::setLogger($logger);
        $db = Craft::$app->getDb();
        $db->enableLogging = $db->enableProfiling = true;
        if (self::isCraft6()) {
            \Illuminate\Support\Facades\DB::listen(static function($query) use ($logger): void {
                $logger->queries[] = $query->sql;
            });
        }
        register_shutdown_function(static function() use ($logger, $runPath, $name): void {
            file_put_contents("$runPath/storage/$name.tmp", json_encode($logger->queries));
            rename("$runPath/storage/$name.tmp", "$runPath/storage/$name");
        });
    }

    /**
     * Who a request to the test server is from: Support\Web names the user in a header, instead of signing in.
     */
    private static function webUser(): mixed
    {
        $username = $_SERVER['HTTP_X_TEST_USER'] ?? null;

        return $username !== null ? User::find()->username($username)->status(null)->one() : null;
    }

    private static function definePaths(string $runPath): void
    {
        defined('CRAFT_BASE_PATH') || define('CRAFT_BASE_PATH', self::pluginRoot() . '/tests/_craft');
        defined('CRAFT_VENDOR_PATH') || define('CRAFT_VENDOR_PATH', self::pluginRoot() . '/vendor');
        defined('CRAFT_CONFIG_PATH') || define('CRAFT_CONFIG_PATH', "$runPath/config");
        defined('CRAFT_STORAGE_PATH') || define('CRAFT_STORAGE_PATH', "$runPath/storage");
        defined('CRAFT_ENVIRONMENT') || define('CRAFT_ENVIRONMENT', getenv('QS_TEST_ENVIRONMENT') ?: 'test');
        defined('CRAFT_DOTENV_PATH') || define('CRAFT_DOTENV_PATH', "$runPath/.env.none");
    }

    private static function bootCraft5(string $driver, string $runPath, bool $fresh): void
    {
        $root = self::pluginRoot();
        $craftPath = $root . '/tests/_craft';
        [$host, $port, $database, $user, $password] = self::credentials($driver, '');

        self::setEnv('CRAFT_DB_DRIVER', $driver);
        self::setEnv('CRAFT_DB_SERVER', $host);
        self::setEnv('CRAFT_DB_PORT', $port);
        self::setEnv('CRAFT_DB_DATABASE', $database);
        self::setEnv('CRAFT_DB_USER', $user);
        self::setEnv('CRAFT_DB_PASSWORD', $password);
        self::setEnv('CRAFT_DB_SCHEMA', 'public');
        self::setEnv('CRAFT_DB_TABLE_PREFIX', '');
        self::setEnv('CRAFT_SECURITY_KEY', 'quick-seo-test-security-key-not-secret');
        self::setEnv('CRAFT_APP_ID', "quick-seo-tests-$driver" . self::part('-'));

        foreach (['config/project', 'storage/runtime', 'storage/logs', 'web'] as $dir) {
            if (!is_dir("$runPath/$dir")) {
                mkdir("$runPath/$dir", 0775, true);
            }
        }
        foreach (glob("$craftPath/config/*.php") ?: [] as $file) {
            // The site's own settings for the plugin aren't the tests' business.
            if (basename($file) !== 'quick-seo.php') {
                copy($file, "$runPath/config/" . basename($file));
            }
        }

        self::setEnv('QS_TEST_RUN', $runPath);
        self::definePaths($runPath);

        // Wipe the database before Craft boots, so no service caches state from the previous run.
        if ($fresh) {
            self::emptyDatabase($driver, '');
        }

        $app = require $root . '/vendor/craftcms/cms/bootstrap/console.php';

        if (!$fresh) {
            if (!$app->getIsInstalled(true)) {
                throw new RuntimeException('QS_TEST_FRESH=0, but the test database has no Craft install.');
            }

            return;
        }

        ob_start();
        try {
            $exitCode = Craft::$app->runAction('install/craft', [
                'interactive' => false,
                'username' => 'admin',
                'email' => 'admin@example.test',
                'password' => 'test-password-not-secret',
                'siteName' => 'Quick SEO Tests',
                'siteUrl' => 'https://test.example.test/',
                'language' => 'en-US',
            ]);
        } finally {
            $output = (string)ob_get_clean();
        }
        if ($exitCode !== 0) {
            throw new RuntimeException("Craft install failed:\n$output");
        }

        Craft::$app->setIsInstalled(true);
        // Pro, so tests can create users with their own permissions (on Solo every user is an admin).
        Craft::$app->setEdition(CmsEdition::Pro);
        ob_start();
        try {
            foreach (['commerce', 'ckeditor'] as $handle) {
                if (Craft::$app->getPlugins()->getComposerPluginInfo($handle) !== null) {
                    Craft::$app->getPlugins()->installPlugin($handle);
                }
            }
            Craft::$app->getPlugins()->installPlugin(Plugin::HANDLE);
        } finally {
            ob_end_clean();
        }
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    }

    private static function bootCraft6(string $driver, string $runPath, bool $fresh): void
    {
        $root6 = self::env('QS_CRAFT6_ROOT') ?? dirname(self::pluginRoot(), 2) . '/craft6';
        if (!is_file($root6 . '/bootstrap/app.php')) {
            throw new RuntimeException("Craft 6 test site not found at $root6. Set QS_CRAFT6_ROOT.");
        }
        [$host, $port, $database, $user, $password] = self::credentials($driver, '6');

        // Environment values set here win over the test site's own .env file.
        self::setEnv('QS_CRAFT6_ROOT', $root6);
        self::setEnv('QS_TEST_RUN', $runPath);
        self::setEnv('APP_ENV', 'test');
        self::setEnv('DB_CONNECTION', $driver === 'pgsql' ? 'pgsql' : 'mariadb');
        self::setEnv('DB_HOST', $host);
        self::setEnv('DB_PORT', $port);
        self::setEnv('DB_DATABASE', $database);
        self::setEnv('DB_USERNAME', $user);
        self::setEnv('DB_PASSWORD', $password);
        self::setEnv('APP_KEY', 'base64:' . base64_encode('quick-seo-test-key-not-a-secret!'));
        self::setEnv('CACHE_STORE', 'array');
        self::setEnv('SESSION_DRIVER', 'array');
        // As on Craft 5: jobs wait until a test runs them.
        self::setEnv('QUEUE_CONNECTION', 'database');
        self::setEnv('MAIL_MAILER', 'array');

        Craft6Site::prepare($root6, $runPath);
        if ($fresh) {
            // Install in child processes, so the app that runs the tests boots on a finished install.
            self::emptyDatabase($driver, '6');
            self::artisan([
                'craft:install', '--no-interaction',
                '--email=admin@example.test',
                '--username=admin',
                '--password=test-password-not-secret',
                '--siteName=Quick SEO Tests',
                '--siteUrl=https://test.example.test/',
                '--language=en-US',
            ]);
            self::artisan(['craft:plugin:install', Plugin::HANDLE, '--no-interaction']);
            self::artisan(['craft:project-config:set', 'system.edition', 'pro', '--no-interaction']);
        }

        $app = Craft6Site::application($root6, $runPath);
        $app->make(Kernel::class)->bootstrap();

        // Resolving the binding creates the legacy Yii application and sets Craft::$app.
        $app->make('Craft');
    }

    /**
     * @param string[] $args
     */
    private static function artisan(array $args): void
    {
        $process = proc_open(
            [PHP_BINARY, self::pluginRoot() . '/tests/craft6-artisan', ...$args],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            getenv(),
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start artisan.');
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('artisan ' . implode(' ', $args) . " failed:\n" . $output);
        }
    }

    /**
     * @return array{string, string, string, string, string}
     */
    private static function credentials(string $driver, string $suffix): array
    {
        $prefix = 'QS_TEST_' . strtoupper($driver) . '_';

        return [
            self::env($prefix . 'HOST') ?? '127.0.0.1',
            self::env($prefix . 'PORT') ?? ($driver === 'pgsql' ? '5432' : '3306'),
            (self::env($prefix . 'DATABASE' . $suffix) ?? "quickseo_test$suffix") . self::part('_'),
            self::env($prefix . 'USER') ?? 'qs_test',
            self::env($prefix . 'PASSWORD') ?? '',
        ];
    }

    private static function part(string $separator): string
    {
        $part = (int)(self::env('QS_TEST_PART') ?? 1);

        return $part > 1 ? $separator . $part : '';
    }

    /**
     * Drops everything in the test database, with a plain PDO connection.
     */
    private static function emptyDatabase(string $driver, string $suffix): void
    {
        [$host, $port, $database, $user, $password] = self::credentials($driver, $suffix);
        if (!str_contains($database, 'test')) {
            throw new RuntimeException("Refusing to empty $database: a test database has “test” in its name.");
        }
        $pdo = new PDO("$driver:host=$host;port=$port;dbname=$database", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        if ($driver === 'pgsql') {
            $pdo->exec('DROP SCHEMA IF EXISTS public CASCADE');
            $pdo->exec('CREATE SCHEMA public');

            return;
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$table, $type]) {
            $pdo->exec(($type === 'VIEW' ? 'DROP VIEW ' : 'DROP TABLE ') . '`' . str_replace('`', '``', $table) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }

    private static function pluginRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        if ($value === false) {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? null;
        }

        return $value === null || $value === '' ? null : (string)$value;
    }

    private static function setEnv(string $name, string $value): void
    {
        putenv("$name=$value");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
