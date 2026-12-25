<?php

namespace wedevstudios\quickseo\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use craft\models\Site;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Imports;
use yii\console\ExitCode;

/**
 * Keeps the index of pages, which sitemaps and lists are made from, and exports and imports what's set for them.
 */
class PagesController extends Controller
{
    use ShowsImports;

    /**
     * @var string|null The handle of the site to export, or of rows that don't say one. The primary site when it's left out.
     */
    public ?string $site = null;

    /**
     * @var bool Whether to only show what an import would do.
     */
    public bool $dryRun = false;

    public function options($actionID): array
    {
        return [...parent::options($actionID), ...match ($actionID) {
            'import' => ['site', 'dryRun'],
            'export' => ['site'],
            default => [],
        }];
    }

    /**
     * Looks at every page again, now instead of in the queue. For after an import that didn't go through Craft.
     */
    public function actionIndex(): int
    {
        $start = microtime(true);
        $count = Plugin::getInstance()->getPageIndex()->rebuildNow(function(int $done): void {
            $this->stdout("\r$done elements");
        });
        $this->stdout(sprintf("\r%d elements looked at in %d seconds.\n", $count, microtime(true) - $start), Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * Exports what's set in the SEO field of a site's pages, to a CSV file or the screen.
     *
     * @param string|null $file The file's path
     */
    public function actionExport(?string $file = null): int
    {
        $site = $this->chosenSite();
        if ($site === null) {
            return ExitCode::USAGE;
        }
        $csv = Plugin::getInstance()->getPageFiles()->csv($site);
        if ($file === null) {
            $this->stdout($csv);
        } elseif (file_put_contents($file, $csv) === false) {
            $this->stderr("Can’t write $file.\n", Console::FG_RED);

            return ExitCode::CANTCREAT;
        } else {
            $this->stdout("Exported to $file.\n");
        }

        return ExitCode::OK;
    }

    /**
     * Imports a CSV file like the ones that are exported. What's in it replaces what's set, and an empty cell removes a value.
     *
     * @param string $file The file's path
     */
    public function actionImport(string $file): int
    {
        $site = $this->chosenSite();
        if ($site === null) {
            return ExitCode::USAGE;
        }
        $csv = is_file($file) ? file_get_contents($file) : false;
        if ($csv === false) {
            $this->stderr("Can’t read $file.\n", Console::FG_RED);

            return ExitCode::NOINPUT;
        }

        return $this->import(Imports::PAGES, $this->dryRun, true, Plugin::getInstance()->getPageFiles()->read($csv, $site));
    }

    private function chosenSite(): ?Site
    {
        $sites = Craft::$app->getSites();
        $site = $this->site !== null ? $sites->getSiteByHandle($this->site) : $sites->getPrimarySite();
        if ($site === null) {
            $this->stderr("There’s no site “{$this->site}”.\n", Console::FG_RED);
        }

        return $site;
    }
}
