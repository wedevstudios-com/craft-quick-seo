<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Checks a page again while someone works on it.
 */
class AnalysisController extends BaseCpController
{
    /**
     * What the SEO field shows about an element as it's saved now, which can be the user's draft.
     */
    public function actionPage(): Response
    {
        $this->requireAcceptsJson();
        $id = (int)$this->request->getRequiredParam('elementId');
        $siteId = (int)$this->request->getRequiredParam('siteId');
        $element = Craft::$app->getElements()->getElementById($id, null, $siteId);
        if ($element === null || SeoField::of($element) === null) {
            throw new NotFoundHttpException(Craft::t('quick-seo', 'Page not found.'));
        }
        if (!in_array($siteId, Craft::$app->getSites()->getEditableSiteIds(), false) || !Compat::canView($element)) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'User is not authorized to perform this action.'));
        }

        return $this->asJson([
            'config' => Plugin::getInstance()->getPreviews()->forElement($element),
            'analysis' => Plugin::getInstance()->getAnalysis()->forEditor($element),
        ]);
    }
}
