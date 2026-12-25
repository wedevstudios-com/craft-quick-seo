<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\elements\User;
use craft\models\Site;
use wedevstudios\quickseo\helpers\Actor;
use wedevstudios\quickseo\helpers\ElementRows;
use wedevstudios\quickseo\helpers\Names;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Activity;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Who changed what, and whether an AI assistant did it for them.
 */
class ActivityController extends BaseCpController
{
    private const PER_PAGE = 50;

    public function actionIndex(): Response
    {
        $this->requirePermission(Permissions::VIEW_ACTIVITY);
        $user = Craft::$app->getUser()->getIdentity() ?? throw new ForbiddenHttpException();
        $sites = $this->editableSites();
        $criteria = [
            'kind' => $this->choice('kind', Activity::kinds()),
            'source' => $this->choice('source', Actor::labels()),
            'site' => array_values(array_filter($sites, fn(Site $site): bool => $site->handle === $this->request->getParam('for')))[0] ?? null,
        ];
        $page = max(1, (int)$this->request->getParam('page', 1));
        $found = Plugin::getInstance()->getActivity()->list([
            'siteIds' => array_map(static fn(Site $site): int => (int)$site->id, $sites),
            'siteId' => $criteria['site']?->id,
            'kind' => $criteria['kind'],
            'source' => $criteria['source'],
            'sources' => Plugin::getInstance()->getPageIndex()->sourcesFor($user),
        ], self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        return $this->asCpScreen()
            ->title(Craft::t('quick-seo', 'Activity'))
            ->selectedSubnavItem('activity')
            ->crumbs([['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo']])
            ->contentTemplate('quick-seo/_activity/index', [
                'criteria' => $criteria,
                'kinds' => Activity::kinds(),
                'sources' => Actor::labels(),
                'sites' => $sites,
                'rows' => $this->rows($found['rows'], $sites),
                'total' => $found['total'],
                'page' => $page,
                'pages' => max(1, (int)ceil($found['total'] / self::PER_PAGE)),
                'perPage' => self::PER_PAGE,
                'days' => Activity::DAYS,
            ]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param Site[] $sites
     * @return array<int, array<string, mixed>>
     */
    private function rows(array $rows, array $sites): array
    {
        $userIds = array_unique(array_filter(array_column($rows, 'userId')));
        $users = $userIds !== [] ? User::find()->id($userIds)->status(null)->indexBy('id')->all() : [];
        $names = array_column(array_map(static fn(Site $site): array => [(int)$site->id, Craft::t('site', $site->getName())], $sites), 1, 0);
        $urls = [];
        foreach (array_keys($names) as $siteId) {
            $pages = array_filter($rows, static fn(array $row): bool => $row['siteId'] === $siteId && $row['elementId'] !== null && $row['elementType'] !== null);
            $urls[$siteId] = $pages !== [] ? array_map(static fn(array $page): ?string => $page['editUrl'], ElementRows::describe($pages, $siteId)) : [];
        }

        return array_map(static fn(array $row): array => [
            'date' => $row['date'],
            'user' => isset($users[$row['userId']]) ? $users[$row['userId']]->getName() : null,
            'source' => $row['source'],
            'sourceLabel' => Actor::labels()[$row['source']] ?? $row['source'],
            'agent' => $row['agent'],
            'kind' => Activity::kinds()[$row['kind']] ?? $row['kind'],
            'action' => Activity::actionLabel($row['action']),
            'subject' => $row['subject'],
            'url' => $urls[$row['siteId'] ?? 0][$row['elementId'] ?? 0] ?? null,
            'site' => $row['siteId'] !== null ? $names[$row['siteId']] ?? null : null,
            'changes' => array_map(static fn(string $key, ?array $change): array => [
                'label' => Names::of($key),
                'wasEmpty' => $change !== null && ($change[0] === null || $change[0] === ''),
                'before' => $change !== null ? Activity::text($key, $change[0]) : null,
                'after' => $change !== null ? Activity::text($key, $change[1]) : null,
            ], array_keys($row['changes']), $row['changes']),
        ], $rows);
    }

    /**
     * @param array<string, string> $choices
     */
    private function choice(string $name, array $choices): ?string
    {
        $value = $this->request->getParam($name);

        return is_string($value) && isset($choices[$value]) ? $value : null;
    }
}
