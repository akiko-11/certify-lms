<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Env;
use PDO;
use PDOException;
use RuntimeException;

final class TestEnvironment
{
    private const USER = 'certify_lms_test';

    private const STORAGE_VARIABLE = 'CERTIFY_TEST_STORAGE';

    private static ?PDO $session = null;

    public static function start(): void
    {
        if (posix_geteuid() === 0) {
            throw new RuntimeException('Run tests as the non-root Sail user.');
        }

        if (getenv('LARAVEL_PARALLEL_TESTING')) {
            throw new RuntimeException('Run the test suite without --parallel on the shared testing database.');
        }

        $path = sys_get_temp_dir().'/certify-lms-test-'.bin2hex(random_bytes(16));

        if (! mkdir($path, 0700)) {
            throw new RuntimeException('Could not create the test storage directory.');
        }

        register_shutdown_function(static function () use ($path): void {
            (new Filesystem)->deleteDirectory($path);
            self::$session = null;
        });

        foreach (['framework/views', 'framework/cache/data', 'framework/sessions', 'app/public', 'app/private', 'logs'] as $directory) {
            if (! mkdir($path.'/'.$directory, 0700, true)) {
                throw new RuntimeException('Could not initialize test storage.');
            }
        }

        putenv(self::STORAGE_VARIABLE.'='.$path);
        $_ENV[self::STORAGE_VARIABLE] = $path;
        $_SERVER[self::STORAGE_VARIABLE] = $path;
    }

    public static function configure(Application $app, bool $lockDatabase): void
    {
        $storage = getenv(self::STORAGE_VARIABLE);

        if ($storage === false || ! is_dir($storage) || ! is_writable($storage) || posix_geteuid() === 0) {
            throw new RuntimeException('Start tests through the non-root PHPUnit bootstrap.');
        }

        if ($app->configurationIsCached()) {
            throw new RuntimeException('Laravel configuration is cached. Clear it before running tests.');
        }

        $app->useStoragePath($storage);

        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($lockDatabase, $storage): void {
            $config = $app['config'];
            $mysql = $config->get('database.connections.mysql');

            if ($app->configurationIsCached() || ! $app->environment('testing') || Env::get('APP_ENV') !== 'testing'
                || $config->get('database.default') !== 'mysql'
                || $mysql['driver'] !== 'mysql' || $mysql['host'] !== 'mysql' || (int) $mysql['port'] !== 3306
                || $mysql['database'] !== 'testing' || ! empty($mysql['url']) || ! empty($mysql['unix_socket'])) {
                throw new RuntimeException('Tests require uncached testing configuration and mysql:3306/testing.');
            }

            if ($config->get('mail.default') !== 'array' || $config->get('cache.default') !== 'array'
                || $config->get('session.driver') !== 'array' || $config->get('broadcasting.default') !== 'log'
                || $config->get('filesystems.default') !== 'local' || $config->get('queue.default') !== 'sync') {
                throw new RuntimeException('Unsafe test mail, cache, session, broadcast, filesystem or queue configuration.');
            }

            $password = Env::get('TEST_DB_PASSWORD');

            if (! is_string($password) || $password === '') {
                throw new RuntimeException('Set TEST_DB_PASSWORD in the local .env after provisioning the dedicated test account.');
            }

            $mysql['username'] = self::USER;
            $mysql['password'] = $password;
            $config->set('database.connections.mysql', $mysql);
            $config->set('view.compiled', $storage.'/framework/views');
            $config->set('filesystems.links', []);
            $config->set('filesystems.disks.s3', null);

            if (self::$session === null) {
                self::verifyAccount($mysql, $lockDatabase);
            }
        });
    }

    private static function verifyAccount(array $mysql, bool $lockDatabase): void
    {
        try {
            $session = (new MySqlConnector)->connect($mysql);
            $identity = $session->query('SELECT DATABASE(), CURRENT_USER()')->fetch(PDO::FETCH_NUM);
            $grants = $session->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);

            if ($identity !== ['testing', self::USER.'@%'] || count($grants) !== 2) {
                throw new RuntimeException('Unexpected MySQL test identity or grants.');
            }

            foreach ($grants as $grant) {
                if (! preg_match('/^GRANT (?:USAGE ON \*\.\*|[A-Z, ]+ ON `testing`\.\*) TO `certify_lms_test`@`%`$/D', $grant)) {
                    throw new RuntimeException('The MySQL test account has unexpected grants.');
                }
            }

            if ($lockDatabase && (int) $session->query("SELECT GET_LOCK('certify-lms:testing', 0)")->fetchColumn() !== 1) {
                throw new RuntimeException('Another test run is already using the testing database.');
            }

            self::$session = $session;
        } catch (PDOException) {
            throw new RuntimeException('Could not verify the dedicated MySQL test account. Check its password and grants.');
        }
    }
}
