<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use wedevstudios\quickseo\helpers\OtherPlugins;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\import\Seomatic;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Imports;
use yii\base\Action;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Takes over what other plugins have stored. Everything is checked first, and somebody sees what would happen.
 */
class ImportController extends BaseSettingsController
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
        $this->requirePermission(Permissions::IMPORT_DATA);

        return true;
    }

    public function actionIndex(): Response
    {
        $imports = Plugin::getInstance()->getImports();
        $enabled = OtherPlugins::found();
        $sources = [];
        foreach ($imports->plugins() as $kind => $importer) {
            $sources[$kind] = [
                'name' => $importer::label(),
                'parts' => $importer::parts(),
                'isEnabled' => isset($enabled[$kind]),
                'state' => $this->state($imports->latest($kind)),
                'withoutField' => $kind === Imports::SEOMATIC ? Seomatic::placesWithoutField() : [],
            ];
        }

        return $this->screen('import', ['sources' => $sources, 'withTags' => OtherPlugins::withTags()]);
    }

    public function actionCheck(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        return $this->check($this->kind(), (bool)$this->request->getBodyParam('replace'));
    }

    /**
     * Adds the SEO field where editors have SEOmatic's, so what they typed has a place to go.
     */
    public function actionAddField(): Response
    {
        $this->requirePostRequest();
        if (!$this->allowsAdminChanges()) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'Settings can’t be changed on this environment.'));
        }
        Plugin::getInstance()->getFieldSetup()->add(array_keys(Seomatic::placesWithoutField()));

        return $this->asSuccess(Craft::t('quick-seo', 'The SEO field was added.'), redirect: 'quick-seo/settings/import');
    }

    protected function kind(): string
    {
        $kind = $this->request->getParam('kind');
        if (!is_string($kind) || !isset(Plugin::getInstance()->getImports()->plugins()[$kind])) {
            throw new BadRequestHttpException(Craft::t('quick-seo', 'There’s nothing to import from there.'));
        }

        return $kind;
    }

    protected function owner(): ?int
    {
        return null;
    }
}
