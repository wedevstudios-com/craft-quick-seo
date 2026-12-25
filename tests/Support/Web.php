<?php

namespace wedevstudios\quickseo\tests\Support;

use Craft;
use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Requests to the test site over HTTP. The first one starts PHP's web server on the same database, config and
 * storage as the tests, and it stops with them.
 *
 * The server only sees what was committed: call `withoutTransaction()` first, and undo what the test changes.
 */
final class Web
{
    /** @var array<string, array{resource, int}> Servers by the environment they run in */
    private static array $servers = [];

    /**
     * @param string $url With the host of one of the test sites
     * @param array<string, string> $headers
     * @param string $environment The name of the environment the site says it runs in. `locked` allows no admin changes;
     *   `visitors` is like a live site, without developer mode and with a cache that lasts, which the tests can't clear;
     *   `main` has `@web` set to `https://main.example.test`
     */
    public static function get(string $url, array $headers = [], string $environment = 'production', string $method = 'GET'): ResponseInterface
    {
        // What tests change in project config, which the server reads from the database.
        Craft::$app->getProjectConfig()->saveModifiedConfigData();

        $parts = parse_url($url);
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? "?{$parts['query']}" : '');

        return (new Client())->request($method, 'http://127.0.0.1:' . self::port($environment) . $path, [
            'headers' => $headers + ['Host' => $parts['host'], 'X-Forwarded-Proto' => 'https'],
            'allow_redirects' => false,
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    /**
     * Opens a control panel screen or sends a form or JSON to an action, as a user.
     *
     * @param array<string, mixed>|null $form
     * @param array<string, mixed>|null $json
     * @param array<string, string> $headers
     */
    public static function cp(string $username, string $path, ?array $form = null, ?array $json = null, string $environment = 'production', array $headers = []): ResponseInterface
    {
        Craft::$app->getProjectConfig()->saveModifiedConfigData();

        return (new Client())->request($form === null && $json === null ? 'GET' : 'POST', 'http://127.0.0.1:' . self::port($environment) . "/admin/$path", array_filter([
            'form_params' => $form,
            'json' => $json,
        ], is_array(...)) + [
            'headers' => $headers + [
                'Host' => 'test.example.test',
                'X-Forwarded-Proto' => 'https',
                'X-Test-User' => $username,
                // What a browser says about a form of the site itself; Craft 6 asks for nothing more.
                'Sec-Fetch-Site' => 'same-origin',
                'Origin' => 'https://test.example.test',
            ] + ($json !== null ? ['Accept' => 'application/json'] : []),
            'allow_redirects' => false,
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    /**
     * Sends a form with files to an action, as a user.
     *
     * @param array<int, array{name: string, contents: string, filename?: string}> $parts
     */
    public static function upload(string $username, string $path, array $parts): ResponseInterface
    {
        return (new Client())->request('POST', 'http://127.0.0.1:' . self::port('production') . "/admin/$path", [
            'multipart' => $parts,
            'headers' => ['Host' => 'test.example.test', 'X-Forwarded-Proto' => 'https', 'X-Test-User' => $username, 'Accept' => 'application/json', 'Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://test.example.test'],
            'allow_redirects' => false,
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    /**
     * The database queries that a request runs, as SQL.
     *
     * @return string[]
     */
    public static function queries(string $url, array $headers = []): array
    {
        $file = getenv('QS_TEST_RUN') . '/storage/' . ($name = 'queries-' . bin2hex(random_bytes(6)) . '.json');
        self::get($url, ['X-Test-Queries' => $name] + $headers, 'visitors');
        for ($i = 0; $i < 100 && !is_file($file); $i++) {
            usleep(20000);
        }
        $queries = json_decode((string)file_get_contents($file), true);
        unlink($file);

        return $queries;
    }

    private static function port(string $environment): int
    {
        if (isset(self::$servers[$environment])) {
            return self::$servers[$environment][1];
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $log = getenv('QS_TEST_RUN') . "/storage/logs/web-$environment.log";
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=512M', '-S', "127.0.0.1:$port", dirname(__DIR__) . '/web.php'],
            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            null,
            [
                'QS_TEST_ENVIRONMENT' => $environment,
                'APP_ENV' => $environment,
                'QS_TEST_AUTOLOAD' => CraftApp::isCraft6() ? getenv('QS_CRAFT6_ROOT') . '/vendor/autoload.php' : dirname(__DIR__, 2) . '/vendor/autoload.php',
                // The tests have no session to keep a token in.
                'CRAFT_ENABLE_CSRF_PROTECTION' => 'false',
                'SESSION_DRIVER' => 'file',
                'CRAFT_ALLOW_ADMIN_CHANGES' => $environment === 'locked' ? 'false' : 'true',
            ] + ($environment === 'visitors' ? ['CRAFT_DEV_MODE' => 'false', 'APP_DEBUG' => 'false', 'CACHE_STORE' => 'file'] : []) + ($environment === 'main' ? ['CRAFT_WEB_URL' => 'https://main.example.test'] : []) + getenv(),
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the web server.');
        }
        self::$servers[$environment] = [$process, $port];
        if (count(self::$servers) === 1) {
            register_shutdown_function(static function(): void {
                foreach (self::$servers as [$server]) {
                    proc_terminate($server);
                }
            });
        }
        for ($i = 0; $i < 100; $i++) {
            $connection = @fsockopen('127.0.0.1', $port, $code, $message, 0.1);
            if ($connection) {
                fclose($connection);

                return $port;
            }
            usleep(50000);
        }
        throw new RuntimeException("The web server didn’t start; see $log.");
    }
}
