<?php

namespace wedevstudios\quickseo\tests\Support;

use Illuminate\Foundation\Application;

/**
 * The Craft 6 test site as a Laravel application with its own config and storage folders per test run, so
 * runs never touch the site's project config and can go on at the same time.
 */
final class Craft6Site
{
    public static function application(string $root6, string $runPath): Application
    {
        /** @var Application $app */
        $app = require $root6 . '/bootstrap/app.php';
        $app->useConfigPath($runPath . '/config');
        $app->useStoragePath($runPath . '/storage');
        // Installing Craft writes to the environment file, which must never be the site's own.
        $app->useEnvironmentPath($runPath);
        // The site's own folder can have a copy of the tests' templates from another day.
        $app->booted(static fn() => \CraftCms\Aliases\Aliases::set('@templates', dirname(__DIR__) . '/_craft/templates'));

        return $app;
    }

    /**
     * Copies the site's config into the run's folder, without its project config, licence key and settings for the plugin.
     */
    public static function prepare(string $root6, string $runPath): void
    {
        foreach (['config/craft', 'storage/framework/cache/data', 'storage/framework/views', 'storage/framework/sessions', 'storage/logs', 'storage/app'] as $dir) {
            if (!is_dir("$runPath/$dir")) {
                mkdir("$runPath/$dir", 0775, true);
            }
        }
        if (!is_file("$runPath/.env")) {
            touch("$runPath/.env");
        }
        foreach (['', '/craft'] as $dir) {
            foreach (glob("$root6/config$dir/*.php") ?: [] as $file) {
                // The site's own settings for the plugin aren't the tests' business.
                if (basename($file) !== 'quick-seo.php') {
                    copy($file, "$runPath/config$dir/" . basename($file));
                }
            }
        }
    }
}
