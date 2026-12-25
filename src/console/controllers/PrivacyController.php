<?php

namespace wedevstudios\quickseo\console\controllers;

use Craft;
use craft\console\Controller;
use craft\elements\User;
use craft\helpers\Console;
use craft\helpers\Json;
use wedevstudios\quickseo\Plugin;
use yii\console\ExitCode;

/**
 * Answers people who ask what's stored about them.
 */
class PrivacyController extends Controller
{
    /**
     * Shows what Quick SEO holds about a person, as JSON.
     *
     * @param string $who A user's email address or username, or an address that gets alerts
     */
    public function actionExport(string $who): int
    {
        $user = Craft::$app->getUsers()->getUserByUsernameOrEmail($who);
        $this->stdout(Json::encode(Plugin::getInstance()->getPersonalData()->of($user, self::email($user, $who)), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        if ($user === null) {
            // Not a part of the answer, which may go to a file.
            $this->stderr("There’s no user “{$who}”, so this is only about alerts.\n", Console::FG_YELLOW);
        }

        return ExitCode::OK;
    }

    /**
     * Takes a person out of everything Quick SEO holds. What they did stays, without who did it.
     *
     * @param string $who A user's email address or username, or an address that gets alerts
     */
    public function actionForget(string $who): int
    {
        $user = Craft::$app->getUsers()->getUserByUsernameOrEmail($who);
        if ($this->interactive && !$this->confirm("Take “{$who}” out of Quick SEO’s activity log, AI usage, suggestions, imports and alerts? This can’t be undone.")) {
            return ExitCode::OK;
        }
        $result = Plugin::getInstance()->getPersonalData()->forget($user, self::email($user, $who));
        $this->stdout("Taken out of $result[number] entries.\n", Console::FG_GREEN);
        if ($result['getsAlerts']) {
            $this->stderr("Alerts still go there: the address is in an environment variable or config file, or settings can’t be changed here.\n", Console::FG_YELLOW);

            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }

    private static function email(?User $user, string $who): string
    {
        return (string)($user->email ?? $who);
    }
}
