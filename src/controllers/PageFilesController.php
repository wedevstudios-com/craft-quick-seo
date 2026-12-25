<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\web\UploadedFile;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Imports;
use wedevstudios\quickseo\services\PageFiles;
use yii\base\Action;
use yii\web\Response;

/**
 * What's set for pages as a file, to change in a spreadsheet and to import again. People get the pages they may edit,
 * and an import changes what they could change by hand.
 */
class PageFilesController extends BaseCpController
{
    use RunsImports;

    /**
     * @param Action<static> $action
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Permissions::BULK_EDIT);

        return true;
    }

    public function actionIndex(): Response
    {
        $site = $this->requestedSite();
        $writer = Plugin::getInstance()->getWriter();
        $sources = Plugin::getInstance()->getPageIndex()->sourcesFor($this->user());

        return $this->asCpScreen()
            ->title(Craft::t('quick-seo', 'Import and export'))
            ->selectedSubnavItem('content')
            ->crumbs([
                ['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo'],
                ['label' => Craft::t('quick-seo', 'Content'), 'url' => 'quick-seo/content'],
            ])
            ->contentTemplate('quick-seo/_content/files', [
                'site' => $site,
                'sites' => $this->editableSites(),
                'counts' => Permissions::can(Permissions::USE_AI) ? $writer->counts($site->id, $sources) : null,
                'state' => $this->state(Plugin::getInstance()->getImports()->latest($this->kind(), $this->owner())),
                'maxRows' => PageFiles::MAX_ROWS,
                'columns' => [...PageFiles::ABOUT, ...PageFiles::VALUES],
            ]);
    }

    public function actionExport(): Response
    {
        $site = $this->requestedSite();
        $sources = Plugin::getInstance()->getPageIndex()->sourcesFor($this->user());
        $csv = Plugin::getInstance()->getPageFiles()->csv($site, ['sources' => $sources]);

        return $this->response->sendContentAsFile($csv, "seo-fields-$site->handle-" . date('Y-m-d') . '.csv', ['mimeType' => 'text/csv']);
    }

    public function actionCheck(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $file = UploadedFile::getInstanceByName('file');
        if ($file === null || $file->error !== UPLOAD_ERR_OK || $file->size > PageFiles::MAX_BYTES) {
            return $this->asFailure($file === null
                ? Craft::t('quick-seo', 'Choose a file first.')
                : Craft::t('quick-seo', 'The file couldn’t be uploaded. It can have up to {size} MB.', ['size' => PageFiles::MAX_BYTES / 1024 / 1024]));
        }

        return $this->check($this->kind(), true, Plugin::getInstance()->getPageFiles()->read((string)file_get_contents($file->tempName), $this->requestedSite()));
    }

    protected function kind(): string
    {
        return Imports::PAGES;
    }

    protected function owner(): ?int
    {
        return (int)$this->user()->id;
    }
}
