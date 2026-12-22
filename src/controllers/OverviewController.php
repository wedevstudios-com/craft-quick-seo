<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\helpers\UrlHelper;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\Plugin;
use yii\base\Action;
use yii\web\Response;

/**
 * The plugin's landing page in the control panel: how a site is doing and what to do next.
 */
class OverviewController extends BaseCpController
{
    /** The user preference that hides the setup list once somebody is done with it. */
    private const HIDE_SETUP = 'quickSeoHideSetup';

    /**
     * @param Action<static> $action
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Permissions::VIEW_OVERVIEW);

        return true;
    }

    public function actionIndex(): Response
    {
        $site = $this->requestedSite();
        $overview = Plugin::getInstance()->getOverview();
        $setup = $overview->setup($site);

        return $this->asCpScreen()
            ->title(Craft::t('quick-seo', 'Overview'))
            ->selectedSubnavItem('overview')
            ->crumbs([['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo']])
            ->contentTemplate('quick-seo/overview/index', [
                'site' => $site,
                'sites' => $this->editableSites(),
                'verdict' => $overview->verdict($site),
                'steps' => $overview->steps($site),
                'setup' => Craft::$app->getUsers()->getUserPreference((int)Craft::$app->getUser()->getId(), self::HIDE_SETUP) ? null : $setup,
                'done' => count(array_filter(array_column($setup, 'isDone'))),
                'check' => $overview->headCheck($site->id),
                'canSetUp' => Permissions::can(Permissions::MANAGE_SETTINGS),
            ]);
    }

    /**
     * Opens a page as a visitor would, to see whether the tags are there.
     */
    public function actionCheck(): Response
    {
        $this->requirePostRequest();
        $site = $this->requestedSite();
        $check = Plugin::getInstance()->getOverview()->checkHead($site);
        Plugin::getInstance()->getPageIndex()->rebuild();
        if (($check['error'] ?? $check['robots'] ?? $check['sitemap']) !== null) {
            $this->setFailFlash(Craft::t('quick-seo', 'The check found a problem.'));
        } else {
            $this->setSuccessFlash(Craft::t('quick-seo', 'Checked: the tags are in the page, and robots.txt and the sitemap can be read.'));
        }

        return $this->redirect(UrlHelper::cpUrl($this->request->getBodyParam('from') === 'setup' ? 'quick-seo/setup/check' : 'quick-seo', ['site' => $site->handle]));
    }

    public function actionHideSetup(): Response
    {
        $this->requirePostRequest();
        $user = Craft::$app->getUser()->getIdentity();
        if ($user !== null) {
            Craft::$app->getUsers()->saveUserPreferences($user, [self::HIDE_SETUP => true]);
        }

        return $this->redirect(UrlHelper::cpUrl('quick-seo', ['site' => $this->requestedSite()->handle]));
    }
}
