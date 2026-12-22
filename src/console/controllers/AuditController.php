<?php

namespace wedevstudios\quickseo\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use wedevstudios\quickseo\audit\Kinds;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\AuditIssues;
use wedevstudios\quickseo\services\Audits;
use yii\console\ExitCode;

/**
 * Audits sites, now instead of in the queue.
 */
class AuditController extends Controller
{
    /** @var string|null The handle of the only site to audit */
    public ?string $site = null;

    /** @var string|null Ends with an error when there are findings: `bad` for important ones, `warn` for any */
    public ?string $failOn = null;

    /**
     * @param string $actionID
     * @return string[]
     */
    public function options($actionID): array
    {
        return [...parent::options($actionID), 'site', 'failOn'];
    }

    /**
     * Opens all pages and lists what's wrong with them.
     */
    public function actionRun(): int
    {
        if (!in_array($this->failOn, [null, Kinds::BAD, Kinds::WARN], true)) {
            $this->stderr("--fail-on can be “bad” or “warn”.\n", Console::FG_RED);

            return ExitCode::USAGE;
        }
        $sites = array_filter(Craft::$app->getSites()->getAllSites(), fn($site): bool => $site->getEnabled() && $site->hasUrls && ($this->site === null || $site->handle === $this->site));
        if ($sites === []) {
            $this->stderr("There’s no such site.\n", Console::FG_RED);

            return ExitCode::USAGE;
        }
        $code = ExitCode::OK;
        foreach ($sites as $site) {
            $this->stdout($site->getName() . "\n", Console::BOLD);
            $audit = Plugin::getInstance()->getAudits()->runNow($site, function(array $audit): void {
                $this->stdout("\r  $audit[done] of $audit[total] pages");
            });
            if ($audit === null) {
                $this->stdout("  An audit is already running.\n");
                $code = ExitCode::TEMPFAIL;
                continue;
            }
            if ($audit['state'] !== Audits::DONE) {
                $this->stderr("\r  The server can’t open its own pages.\n", Console::FG_RED);
                $code = ExitCode::UNAVAILABLE;
                continue;
            }
            $this->stdout("\r  $audit[done] pages, health $audit[score]\n");
            if ($this->show((int)$site->id) && $code === ExitCode::OK) {
                $code = ExitCode::UNSPECIFIED_ERROR;
            }
        }

        return $code;
    }

    /**
     * @return bool Whether there's something that counts as failing
     */
    private function show(int $siteId): bool
    {
        $issues = Plugin::getInstance()->getAuditIssues();
        $fails = false;
        foreach ($issues->counts($siteId) as $kind => $count) {
            $isBad = Kinds::level($kind) === Kinds::BAD;
            $fails = $fails || $this->failOn === Kinds::WARN || ($this->failOn === Kinds::BAD && $isBad);
            $this->stdout('  ' . Kinds::describe($kind)['title'], $isBad ? Console::FG_RED : Console::FG_YELLOW);
            $this->stdout(' ' . Kinds::count($kind, $count['number'], $count['pages']) . "\n");
            foreach ($issues->rows($siteId, $kind, limit: 5) as $row) {
                $this->stdout('    ' . implode('  ', array_filter([$row['title'], $row['data']['url'] ?? null, AuditIssues::detail($row)])) . "\n", Console::FG_GREY);
            }
        }

        return $fails;
    }
}
