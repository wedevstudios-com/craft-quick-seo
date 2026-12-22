<?php

namespace wedevstudios\quickseo\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use wedevstudios\quickseo\helpers\Hosts;
use wedevstudios\quickseo\Plugin;
use yii\console\ExitCode;

/**
 * Makes sitemaps ahead of time, for sites with many pages.
 */
class SitemapsController extends Controller
{
    /**
     * @var string|null Only the site with this handle.
     */
    public ?string $site = null;

    public function options($actionID): array
    {
        return [...parent::options($actionID), 'site'];
    }

    /**
     * Makes every sitemap that isn't up to date, and lists them.
     */
    public function actionBuild(): int
    {
        $sites = array_filter(Craft::$app->getSites()->getAllSites(), fn(object $site): bool => $site->hasUrls && $site->getEnabled() && ($this->site === null || $site->handle === $this->site));
        if ($sites === []) {
            $this->stderr($this->site !== null ? "There’s no site “{$this->site}” with pages.\n" : "There’s no site with pages.\n", Console::FG_RED);

            return ExitCode::USAGE;
        }
        $sitemaps = Plugin::getInstance()->getSitemaps();
        foreach ($sites as $site) {
            if (!Hosts::isKnown($site)) {
                $this->stderr("The base URL of “{$site->handle}” has no host here, so its sitemaps can’t be made in the console. Set it to a full URL, such as with an environment variable.\n", Console::FG_YELLOW);
                continue;
            }
            foreach ($sitemaps->files($site) as $file) {
                if ($file['siteId'] === $site->id) {
                    $start = microtime(true);
                    $size = strlen((string)$sitemaps->file($site, $file['name']));
                    $this->stdout(sprintf("%s  %d URLs, %s KB, %d ms\n", $file['url'], $file['count'], number_format($size / 1024), (microtime(true) - $start) * 1000));
                }
            }
        }

        return ExitCode::OK;
    }
}
