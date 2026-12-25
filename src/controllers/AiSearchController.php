<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use wedevstudios\quickseo\helpers\AiCrawlers;
use wedevstudios\quickseo\helpers\Charts;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\RobotsTxt;
use wedevstudios\quickseo\Plugin;
use yii\base\Action;
use yii\web\Response;

/**
 * What AI assistants and crawlers do on a site.
 */
class AiSearchController extends BaseCpController
{
    /** The periods to choose from, in days. The numbers are kept for the longest. */
    private const PERIODS = [7, 28, 90];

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
        $plugin = Plugin::getInstance();
        $site = $this->requestedSite();
        $days = (int)$this->request->getParam('days');
        $days = in_array($days, self::PERIODS, true) ? $days : 28;
        $report = $plugin->getAiTraffic()->report((int)$site->id, $days);
        $crawlers = AiCrawlers::all();
        $files = $plugin->getRootFiles();
        $isServed = $plugin->getSettings()->robotsTxt && !$files->isOnDisk('robots.txt');
        $isLive = Indexing::isAllowed();
        // Anywhere else robots.txt keeps almost everyone out, whatever is set.
        $robots = $isServed && $isLive ? $files->robots($site) : '';
        $folder = rtrim((string)parse_url((string)$site->getBaseUrl(), PHP_URL_PATH), '/') . '/';

        return $this->asCpScreen()
            ->title(Craft::t('quick-seo', 'AI search'))
            ->selectedSubnavItem('ai-search')
            ->crumbs([['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo']])
            ->contentTemplate('quick-seo/_ai-search/index', [
                'site' => $site,
                'sites' => $this->editableSites(),
                'days' => $days,
                'periods' => self::PERIODS,
                'report' => $report,
                'charts' => [
                    'visits' => Charts::days(array_map(static fn(array $day): array => [$day['visits']], $report['days'])),
                    'fetches' => Charts::days(array_map(static fn(array $day): array => [$day['fetches']], $report['days'])),
                ],
                'sources' => array_map(static fn(array $source): array => $source + [
                    'operator' => $crawlers[$source['name']]['operator'] ?? '',
                    'isKeptOut' => isset($crawlers[$source['name']]) && !RobotsTxt::allows($robots, $source['name'], $folder),
                ], $report['sources']),
                'pages' => $plugin->getAiTraffic()->pages((int)$site->id, $days),
                'isServed' => $isServed,
                'isLive' => $isLive,
                'blocked' => $files->blockedAi($site),
                'isCounting' => $plugin->getSettings()->aiTraffic,
                'canSetUp' => Permissions::can(Permissions::MANAGE_SETTINGS),
            ]);
    }
}
