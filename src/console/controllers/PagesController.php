<?php

namespace wedevstudios\quickseo\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use wedevstudios\quickseo\Plugin;
use yii\console\ExitCode;

/**
 * Keeps the index of pages, which sitemaps and lists are made from.
 */
class PagesController extends Controller
{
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
}
