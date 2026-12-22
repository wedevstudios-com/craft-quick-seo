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
    /**
     * Does everything that's due. Safe to run as often as you like, such as every five minutes from cron;
     * overlapping runs skip.
     */
    public function actionRun(): int
    {
        $result = Plugin::getInstance()->getScheduler()->run();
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
}
