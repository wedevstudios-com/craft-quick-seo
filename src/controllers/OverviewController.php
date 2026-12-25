<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\models\Site;
use wedevstudios\quickseo\helpers\Charts;
use wedevstudios\quickseo\helpers\Figures;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\SearchConsole;
use yii\base\Action;
use yii\web\Response;

/**
 * The plugin's landing page in the control panel: how a site is doing and what to do next.
 */
class OverviewController extends BaseCpController
{
    /** The user preference that hides the setup list once somebody is done with it. */
    private const HIDE_SETUP = 'quickSeoHideSetup';

    /** What the figures from Google are about. */
    private const DAYS = 28;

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
            ->contentTemplate('quick-seo/_overview/index', [
                'site' => $site,
                'sites' => $this->editableSites(),
                'verdict' => $overview->verdict($site),
                'steps' => $overview->steps($site),
                'setup' => Craft::$app->getUsers()->getUserPreference((int)Craft::$app->getUser()->getId(), self::HIDE_SETUP) ? null : $setup,
                'done' => count(array_filter(array_column($setup, 'isDone'))),
                'check' => $overview->headCheck($site->id),
                'search' => Permissions::can(Permissions::VIEW_SEARCH_CONSOLE) ? $this->search($site) : null,
                'canSetUp' => Permissions::can(Permissions::MANAGE_SETTINGS),
            ]);
    }

    /**
     * How the site does in Google Search, when that's known.
     *
     * @return array<string, mixed>|null
     */
    private function search(Site $site): ?array
    {
        $reports = Plugin::getInstance()->getSearchReports();
        $trend = $reports->trend((int)$site->id, self::DAYS);

        return $trend === null ? null : [
            'days' => self::DAYS,
            'tiles' => Figures::tiles($trend['now'], $trend['before']),
            'rows' => Charts::compared($trend['days']),
            'isCompared' => $trend['before'] !== null,
            'delay' => Figures::about($trend),
            'pages' => $reports->withPages($site, $reports->top((int)$site->id, SearchConsole::PAGE, self::DAYS, 5)),
        ];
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
