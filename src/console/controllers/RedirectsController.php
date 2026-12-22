<?php

namespace wedevstudios\quickseo\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use wedevstudios\quickseo\Plugin;
use yii\console\ExitCode;

/**
 * Imports and exports redirects.
 */
class RedirectsController extends Controller
{
    /**
     * @var string|null The handle of the site for rows that don't say one. All sites when it's left out.
     */
    public ?string $site = null;

    /**
     * @var bool Whether rows replace the redirects there are for the same address.
     */
    public bool $replace = false;

    /**
     * @var string What to export: `csv`, or `cloud` for a craft-cloud.yaml file.
     */
    public string $format = 'csv';

    public function options($actionID): array
    {
        return [...parent::options($actionID), ...match ($actionID) {
            'import' => ['site', 'replace'],
            'export' => ['format'],
            default => [],
        }];
    }

    /**
     * Imports a CSV file.
     *
     * @param string $file The file's path
     */
    public function actionImport(string $file): int
    {
        $site = $this->site !== null ? Craft::$app->getSites()->getSiteByHandle($this->site) : null;
        if ($this->site !== null && $site === null) {
            $this->stderr("There’s no site “{$this->site}”.\n", Console::FG_RED);

            return ExitCode::USAGE;
        }
        $csv = is_file($file) ? file_get_contents($file) : false;
        if ($csv === false) {
            $this->stderr("Can’t read $file.\n", Console::FG_RED);

            return ExitCode::NOINPUT;
        }
        $result = Plugin::getInstance()->getRedirectFiles()->import($csv, $site, $this->replace);
        foreach ($result['problems'] as $problem) {
            $this->stderr("Line $problem[line] ($problem[source]): $problem[message]\n", Console::FG_YELLOW);
        }
        $this->stdout("$result[added] added, $result[replaced] replaced, $result[skipped] left as they were.\n");

        return $result['added'] + $result['replaced'] + $result['skipped'] > 0 ? ExitCode::OK : ExitCode::DATAERR;
    }

    /**
     * Exports all redirects, to a file or the screen.
     *
     * @param string|null $file The file's path
     */
    public function actionExport(?string $file = null): int
    {
        $rules = Plugin::getInstance()->getRedirects()->list(['sort' => 'source'], null)['rows'];
        $files = Plugin::getInstance()->getRedirectFiles();
        $content = match ($this->format) {
            'csv' => $files->csv($rules),
            'cloud' => $files->cloud($rules)['yaml'],
            default => null,
        };
        if ($content === null) {
            $this->stderr("The format is “csv” or “cloud”.\n", Console::FG_RED);

            return ExitCode::USAGE;
        }
        if ($file === null) {
            $this->stdout($content);
        } elseif (file_put_contents($file, $content) === false) {
            $this->stderr("Can’t write $file.\n", Console::FG_RED);

            return ExitCode::CANTCREAT;
        } else {
            $this->stdout(count($rules) . " redirects exported to $file.\n");
        }

        return ExitCode::OK;
    }
}
