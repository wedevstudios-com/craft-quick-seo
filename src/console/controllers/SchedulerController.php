<?php

namespace wedevstudios\quickseo\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use wedevstudios\quickseo\Plugin;
use yii\console\ExitCode;

/**
 * Runs the plugin's scheduled work.
 */
class SchedulerController extends Controller
{
    public const ABOUT = [
        'indexNow' => 'Tells search engines about changed pages, with IndexNow.',
        'notFound' => 'Tidies the list of missing addresses.',
        'searchConsole' => 'Fetches new figures from Search Console.',
        'searchConsoleDays' => 'Deletes figures older than the settings keep them.',
        'searchConsoleEndings' => 'Ends connections with Search Console that couldn’t be ended before.',
        'indexMonitor' => 'Asks Google which pages are in its index.',
        'audits' => 'Starts audits that are due.',
        'alerts' => 'Checks for trouble, and sends alerts.',
        'aiTraffic' => 'Deletes old counts of AI crawlers and visits.',
        'activity' => 'Deletes old entries of the activity log.',
        'suggestions' => 'Deletes old suggestions nobody took.',
    ];

    /**
     * Does everything that's due. Safe to run as often as you like, such as every five minutes from cron;
     * overlapping runs skip.
     *
     * @param string|null $steps Only some of the steps, such as `alerts,audits`. `quick-seo/scheduler/steps` lists them.
     */
    public function actionRun(?string $steps = null): int
    {
        $scheduler = Plugin::getInstance()->getScheduler();
        $only = $steps !== null ? array_map(trim(...), explode(',', $steps)) : null;
        $unknown = array_diff($only ?? [], array_keys($scheduler->steps()));
        if ($unknown !== []) {
            $this->stderr('There’s no step ' . implode(', ', $unknown) . '. These are: ' . implode(', ', array_keys($scheduler->steps())) . ".\n", Console::FG_RED);

            return ExitCode::USAGE;
        }
        $result = $scheduler->run($only);
        if ($result === null) {
            $this->stdout("Another run is in progress; nothing to do.\n", Console::FG_YELLOW);

            return ExitCode::OK;
        }
        $hasFailed = false;
        foreach ($result as $step => $done) {
            if (is_string($done)) {
                $hasFailed = true;
                $this->stderr("$step failed: $done\n", Console::FG_RED);
            } else {
                $this->stdout("$step: $done\n");
            }
        }

        return $hasFailed ? ExitCode::TEMPFAIL : ExitCode::OK;
    }

    /**
     * Lists the steps of the scheduled work.
     */
    public function actionSteps(): int
    {
        foreach (self::ABOUT as $step => $about) {
            $this->stdout(str_pad($step, 20), Console::BOLD);
            $this->stdout("$about\n");
        }

        return ExitCode::OK;
    }
}
