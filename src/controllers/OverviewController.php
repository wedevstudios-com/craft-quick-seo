<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use wedevstudios\quickseo\helpers\Permissions;
use yii\web\Response;

/**
 * The plugin's landing page in the control panel.
 */
class OverviewController extends BaseCpController
{
    public function actionIndex(): Response
    {
        $this->requirePermission(Permissions::VIEW_OVERVIEW);

        return $this->asCpScreen()
            ->title(Craft::t('quick-seo', 'SEO'))
            ->selectedSubnavItem('overview')
            ->contentTemplate('quick-seo/overview/index');
    }
}
