<?php

namespace wedevstudios\quickseo\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Imports;
use yii\console\ExitCode;

/**
 * Takes over what other plugins have stored on this site. Their own data stays as it is.
 */
class ImportController extends Controller
{
    use ShowsImports;

    /**
     * @var bool Whether to only show what would happen.
     */
    public bool $dryRun = false;

    /**
     * @var bool Whether to replace what's set in Quick SEO already.
     */
    public bool $replace = false;

    public function options($actionID): array
    {
        return [...parent::options($actionID), 'dryRun', 'replace'];
    }

    /**
     * Imports SEOmatic's defaults, site identity, files, sitemap addresses and the values of its field.
     */
    public function actionSeomatic(): int
    {
        return $this->take(Imports::SEOMATIC);
    }

    /**
     * Imports Retour's redirects and the missing addresses it has counted.
     */
    public function actionRetour(): int
    {
        return $this->take(Imports::RETOUR);
    }

    private function take(string $kind): int
    {
        $imports = Plugin::getInstance()->getImports();
        if (!isset($imports->plugins()[$kind])) {
            $this->stderr("There’s no data of {$imports->importer($kind)::label()} on this site.\n", Console::FG_RED);

            return ExitCode::UNAVAILABLE;
        }

        return $this->import($kind, $this->dryRun, $this->replace);
    }
}
