<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use wedevstudios\quickseo\helpers\Permissions;
use yii\web\Response;

/**
 * The plugin's settings screens. Settings live in project config, so they are read-only where admin
 * changes are off.
 */
class SettingsController extends BaseCpController
{
    public function actionIndex(): Response
    {
        $this->requirePermission(Permissions::MANAGE_SETTINGS);

        return $this->asCpScreen()
            ->title(Craft::t('quick-seo', 'SEO settings'))
            ->selectedSubnavItem('settings')
            ->contentTemplate('quick-seo/settings/index', [
                'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
            ]);
    }
}
