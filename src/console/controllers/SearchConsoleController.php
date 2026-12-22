<?php

namespace wedevstudios\quickseo\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use wedevstudios\quickseo\errors\GoogleException;
use wedevstudios\quickseo\Plugin;
use yii\console\ExitCode;

/**
 * Fetches figures from Google Search Console, now instead of in the queue.
 */
class SearchConsoleController extends Controller
{
    /** @var string|null The handle of the only site to do this for */
    public ?string $site = null;

    /**
     * @param string $actionID
     * @return string[]
     */
    public function options($actionID): array
    {
        return [...parent::options($actionID), 'site'];
    }

    /**
     * Fetches new figures, and older ones that aren't there yet.
     */
    public function actionSync(): int
    {
        return $this->forSites(function(int $siteId): void {
            $searchConsole = Plugin::getInstance()->getSearchConsole();
            $isStart = true;
            while ($searchConsole->syncStep($siteId, $isStart, 1, false)) {
                $isStart = false;
                $this->stdout("\r  back to " . $searchConsole->stateOf($siteId)['oldestDay']);
            }
            $state = $searchConsole->stateOf($siteId);
            $this->stdout("\r  figures from {$state['oldestDay']} to {$state['newestDay']}\n");
        });
    }

    /**
     * Asks Google which pages are in its index, as many as it allows a day.
     */
    public function actionInspect(): int
    {
        return $this->forSites(function(int $siteId, string $property): void {
            $monitor = Plugin::getInstance()->getIndexMonitor();
            while ($monitor->step($property, 1, false)) {
                $this->stdout("\r  " . $monitor->counts($siteId)['asked'] . ' pages');
            }
            $counts = $monitor->counts($siteId);
            $this->stdout("\r  {$counts['indexed']} of {$counts['asked']} pages are in the index\n");
        });
    }

    /**
     * @param callable(int, string): void $do
     */
    private function forSites(callable $do): int
    {
        if (!Plugin::getInstance()->getGoogle()->isConnected()) {
            $this->stderr("Search Console isn’t connected. Do that in the control panel, under SEO → Settings → Search Console.\n", Console::FG_RED);

            return ExitCode::CONFIG;
        }
        $hasFailed = false;
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $state = $this->site === null || $this->site === $site->handle ? Plugin::getInstance()->getSearchConsole()->stateOf((int)$site->id) : null;
            if ($state === null) {
                continue;
            }
            $this->stdout("$site->handle ({$state['property']})\n");
            try {
                $do((int)$site->id, $state['property']);
            } catch (GoogleException $e) {
                $hasFailed = true;
                $this->stderr('  ' . GoogleException::explain($e->reason) . "\n", Console::FG_RED);
            }
        }

        return $hasFailed ? ExitCode::TEMPFAIL : ExitCode::OK;
    }
}
