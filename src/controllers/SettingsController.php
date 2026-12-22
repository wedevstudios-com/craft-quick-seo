<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\Plugin;
use yii\base\Action;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * The plugin's settings screens. Settings live in project config, so they are read-only where admin
 * changes are off.
 */
class SettingsController extends BaseCpController
{
    /**
     * @param Action<static> $action
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Permissions::MANAGE_SETTINGS);

        return true;
    }

    /**
     * @param Settings|null $settings What was typed, when saving it failed
     */
    public function actionIndex(?Settings $settings = null): Response
    {
        $readOnly = !$this->allowsAdminChanges();
        $screen = $this->asCpScreen()
            ->title(Craft::t('quick-seo', 'Settings'))
            ->selectedSubnavItem('settings')
            ->crumbs([['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo']])
            ->contentTemplate('quick-seo/settings/index', [
                'settings' => $settings ?? Plugin::getInstance()->getSettings(),
                'readOnly' => $readOnly,
                'fromFile' => array_keys(Craft::$app->getConfig()->getConfigFromFile(Plugin::HANDLE)),
                'environment' => Compat::environment(),
                'isLive' => Indexing::isAllowed(),
            ]);
        if (!$readOnly) {
            $screen->action('quick-seo/settings/save')->redirectUrl('quick-seo/settings');
        }

        return $screen;
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        if (!$this->allowsAdminChanges()) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'Administrative changes are disallowed in this environment.'));
        }
        $plugin = Plugin::getInstance();
        $values = array_intersect_key((array)$this->request->getBodyParam('settings', []), $plugin->getSettings()->getAttributes());
        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, $values)) {
            return $this->asModelFailure($plugin->getSettings(), Craft::t('quick-seo', 'Couldn’t save the settings.'), 'settings');
        }

        return $this->asModelSuccess($plugin->getSettings(), Craft::t('quick-seo', 'Settings saved.'), 'settings');
    }
}
