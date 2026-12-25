<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\base\ElementInterface;
use craft\helpers\UrlHelper;
use craft\models\Site;
use wedevstudios\quickseo\errors\GoogleException;
use wedevstudios\quickseo\helpers\Charts;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\ElementRows;
use wedevstudios\quickseo\helpers\Figures;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\IndexMonitor;
use wedevstudios\quickseo\services\SearchConsole;
use yii\base\Action;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * How a site does in Google Search, from Search Console's figures.
 */
class SearchConsoleController extends BaseCpController
{
    /** The periods to choose from, in days. */
    private const PERIODS = [7, 28, 90];
    private const MISSING = 100;

    /**
     * @param Action<static> $action
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Permissions::VIEW_SEARCH_CONSOLE);

        return true;
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $site = $this->requestedSite();
        $days = (int)$this->request->getParam('days');
        $days = in_array($days, self::PERIODS, true) ? $days : 28;
        $reports = $plugin->getSearchReports();
        $monitor = $plugin->getIndexMonitor();
        $state = $plugin->getSearchConsole()->stateOf((int)$site->id);
        $connection = $plugin->getGoogle()->connection();
        $only = $this->request->getParam('state');
        $only = is_string($only) && $only !== '' ? $only : null;
        $index = $state !== null ? $monitor->counts((int)$site->id) : null;
        $trend = $reports->trend((int)$site->id, $days);
        $ai = $reports->trend((int)$site->id, $days, SearchConsole::AI);
        $problem = match (true) {
            $connection === null, $state === null => null,
            !$plugin->getGoogle()->isConnected() => GoogleException::ENDED,
            default => $state['problem'],
        };

        return $this->asCpScreen()
            ->title(Craft::t('quick-seo', 'Search Console'))
            ->selectedSubnavItem('search-console')
            ->crumbs([['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo']])
            ->contentTemplate('quick-seo/_search-console/index', [
                'site' => $site,
                'sites' => $this->editableSites(),
                'days' => $days,
                'periods' => self::PERIODS,
                'state' => $state,
                'problem' => $problem !== null ? GoogleException::explain($problem) : null,
                'canConnect' => Permissions::can(Permissions::MANAGE_CONNECTIONS),
                'trend' => $trend,
                'tiles' => $trend !== null ? Figures::tiles($trend['now'], $trend['before']) : [],
                'rows' => $trend !== null ? Charts::compared($trend['days']) : [],
                'delay' => $trend !== null ? Figures::about($trend) : '',
                // Google gives no position for these.
                'aiTiles' => $ai !== null && $ai['now']['impressions'] > 0 ? array_diff_key(Figures::tiles($ai['now'], $ai['before']), ['position' => true]) : [],
                'pages' => $reports->withPages($site, $reports->top((int)$site->id, SearchConsole::PAGE, $days)),
                'queries' => array_map(Figures::inWords(...), $reports->top((int)$site->id, SearchConsole::QUERY, $days)),
                'losing' => $reports->withPages($site, $reports->losing((int)$site->id)),
                'index' => $index,
                'reasons' => array_map(static fn(string $key): array => IndexMonitor::explain($key), array_combine(array_keys($index['states'] ?? []), array_keys($index['states'] ?? []))),
                'isMonitoring' => $monitor->isOn(),
                'only' => $only,
                'missing' => $index !== null && $index['asked'] > 0 ? $this->missing($site, $only) : [],
                'most' => self::MISSING,
                'sitemap' => $this->sitemap($site, $state !== null && $problem === null),
                'canSubmit' => $plugin->getGoogle()->canWrite() && Permissions::can(Permissions::MANAGE_CONNECTIONS) && $plugin->getSettings()->sitemap,
            ]);
    }

    /**
     * What's known about one page, for the SEO field.
     */
    public function actionPage(): Response
    {
        $this->requireAcceptsJson();

        return $this->answer($this->element());
    }

    /**
     * Asks Google about one page now: its place in the index, and what people searched for.
     */
    public function actionInspect(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $element = $this->element();
        try {
            Plugin::getInstance()->getIndexMonitor()->inspect($element);
        } catch (GoogleException $e) {
            return $this->answer($element, GoogleException::explain($e->reason));
        }

        return $this->answer($element);
    }

    public function actionSubmitSitemap(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Permissions::MANAGE_CONNECTIONS);
        $site = $this->requestedSite();
        try {
            Plugin::getInstance()->getSearchConsole()->submitSitemap($site);
            Craft::$app->getCache()->delete(self::sitemapKey($site));
            $this->setSuccessFlash(Craft::t('quick-seo', 'Google has the address of the sitemap now.'));
        } catch (GoogleException $e) {
            $this->setFailFlash(GoogleException::explain($e->reason));
        }

        return $this->redirect(UrlHelper::cpUrl('quick-seo/search-console', ['site' => $site->handle]));
    }

    private function answer(ElementInterface $element, ?string $problem = null): Response
    {
        $plugin = Plugin::getInstance();
        $status = $plugin->getIndexMonitor()->of($element);
        $figures = $plugin->getSearchReports()->ofPage($element);

        return $this->asJson(['html' => Compat::view()->renderTemplate('quick-seo/_field/google', [
            'figures' => $figures,
            'tiles' => $figures !== null ? Figures::tiles($figures['now'], $figures['before']) : [],
            'period' => $figures !== null ? Figures::period($figures['period']['from'], $figures['period']['to']) : '',
            'queries' => $plugin->getSearchReports()->queriesOf($element),
            'status' => $status !== null ? $status + IndexMonitor::explain($status['state'], $status['coverage']) + ['isFine' => IndexMonitor::isFine($status['state'])] : null,
            'problem' => $problem,
        ])]);
    }

    /**
     * The page a request is about. Google only knows published ones, so a draft's figures are those of its page.
     */
    private function element(): ElementInterface
    {
        $siteId = (int)$this->request->getRequiredParam('siteId');
        if (!in_array($siteId, array_map(intval(...), Craft::$app->getSites()->getEditableSiteIds()), true)) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'User is not authorized to perform this action.'));
        }
        $element = Craft::$app->getElements()->getElementById((int)$this->request->getRequiredParam('elementId'), null, $siteId)?->getCanonical();
        if ($element === null || $element->uri === null) {
            throw new NotFoundHttpException(Craft::t('quick-seo', 'Page not found.'));
        }
        if (!Compat::canView($element)) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'User is not authorized to perform this action.'));
        }

        return $element;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function missing(Site $site, ?string $state): array
    {
        $rows = Plugin::getInstance()->getIndexMonitor()->missing((int)$site->id, $state, self::MISSING);
        $names = ElementRows::describe($rows, (int)$site->id);

        return array_map(static fn(array $row): array => ($names[$row['elementId']] ?? ['editUrl' => null]) + $row + IndexMonitor::explain($row['state'], $row['coverage']), $rows);
    }

    /**
     * What Google says about the sitemap, asked at most once an hour. `false` when it couldn't be asked.
     *
     * @return array<string, mixed>|false|null
     */
    private function sitemap(Site $site, bool $isAsking): array|false|null
    {
        if (!$isAsking) {
            return false;
        }
        $cached = Craft::$app->getCache()->get(self::sitemapKey($site));
        if (is_array($cached)) {
            return $cached['state'];
        }
        try {
            $state = Plugin::getInstance()->getSearchConsole()->sitemapState($site);
        } catch (GoogleException) {
            $state = false;
        }
        Craft::$app->getCache()->set(self::sitemapKey($site), ['state' => $state], $state === false ? 300 : 3600);

        return $state;
    }

    private static function sitemapKey(Site $site): string
    {
        return "quick-seo:gsc-sitemap:$site->id";
    }
}
