<?php

namespace wedevstudios\quickseo\console\controllers;

use craft\helpers\Console;
use wedevstudios\quickseo\import\Report;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Imports;
use yii\console\ExitCode;

/**
 * Runs an import in the console and shows what came of it.
 */
trait ShowsImports
{
    /**
     * @param array<mixed> $data
     */
    private function import(string $kind, bool $isDryRun, bool $isReplacing, array $data = []): int
    {
        $imports = Plugin::getInstance()->getImports();
        $run = $imports->run($kind, $isDryRun, $isReplacing, $data, function(array $run) use ($imports): void {
            $this->stdout($imports->progress($run)['text'] . "\n");
        });
        if ($run === null) {
            $this->stderr("An import is already running.\n", Console::FG_RED);

            return ExitCode::TEMPFAIL;
        }
        $report = $run['report'];
        $parts = $imports->importer($kind)::parts();
        $names = [Report::NEW => 'new', Report::REPLACED => $isDryRun ? 'to replace' : 'replaced', Report::KEPT => 'different here, kept', Report::SAME => 'the same already', Report::LEFT => $isDryRun ? 'can’t be imported' : 'not imported'];
        foreach ($parts as $part => $label) {
            $counts = array_filter($report->counts($part));
            if ($counts !== []) {
                $this->stdout("$label: ", Console::BOLD);
                $this->stdout(implode(', ', array_map(static fn(string $outcome, int $number): string => "$number $names[$outcome]", array_keys($counts), $counts)) . "\n");
            }
        }
        foreach ($report->notes() as $note) {
            $more = $note['count'] - count($note['subjects']);
            $this->stdout("- {$parts[$note['part']]}: $note[message]" . ($note['subjects'] !== [] ? ' (' . implode(', ', $note['subjects']) . ($more > 0 ? " and $more more" : '') . ')' : '') . "\n", Console::FG_YELLOW);
        }
        if ($run['state'] !== Imports::DONE) {
            $this->stderr("The import stopped before the end.\n", Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }
        $this->stdout(match (true) {
            !$report->hasChanges() => "There’s nothing to change.\n",
            $isDryRun => "Nothing has changed yet. Run it without --dry-run to import.\n",
            default => "The import is done.\n",
        }, Console::FG_GREEN);

        return ExitCode::OK;
    }
}
