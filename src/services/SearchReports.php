<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\models\Site;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\errors\GoogleException;
use wedevstudios\quickseo\helpers\ElementRows;
use wedevstudios\quickseo\helpers\Figures;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;
use yii\db\Expression;

/**
 * What the stored figures of Search Console say. Periods end on the last day that Google has final figures for, so a
 * comparison never shows a drop that is only Google's delay.
 *
 * @phpstan-type Sum array{clicks: int, impressions: int, rate: float, position: float}
 */
class SearchReports extends Component
{
    /** A page loses clicks when it had at least this many, and at least this part of them is gone. */
    private const LOSING_FROM = 30;
    private const LOSING_PART = 0.3;
    private const LOSING_DAYS = 90;

    /**
     * The days a report is about and as many days before them; null without figures.
     *
     * @return array{from: string, to: string, beforeFrom: string, beforeTo: string}|null
     */
    public function period(int $siteId, int $days): ?array
    {
        $to = Plugin::getInstance()->getSearchConsole()->stateOf($siteId)['lastDay'] ?? null;
        if ($to === null) {
            return null;
        }
        $from = SearchConsole::shift($to, 1 - $days);

        return ['from' => $from, 'to' => $to, 'beforeFrom' => SearchConsole::shift($from, -$days), 'beforeTo' => SearchConsole::shift($from, -1)];
    }

    /**
     * A site's figures, day by day and together. `before` is null when Google has nothing from then.
     *
     * @param string $kind {@see SearchConsole::SITE} or {@see SearchConsole::AI}
     * @return array{period: array{from: string, to: string, beforeFrom: string, beforeTo: string}, now: Sum, before: ?Sum, days: array<string, array{clicks: int, before: ?int}>}|null
     */
    public function trend(int $siteId, int $days, string $kind = SearchConsole::SITE): ?array
    {
        $period = $this->period($siteId, $days);
        if ($period === null) {
            return null;
        }
        $rows = (new Query())
            ->select(['day', 'clicks', 'impressions', 'position'])
            ->from(Table::GSC_DAYS)
            ->where(['siteId' => $siteId, 'kind' => $kind, 'keyId' => 0])
            ->andWhere(['>=', 'day', $period['beforeFrom']])
            ->andWhere(['<=', 'day', $period['to']])
            ->all();
        $byDay = [];
        foreach ($rows as $row) {
            $byDay[substr((string)$row['day'], 0, 10)] = $row;
        }
        $now = array_filter($byDay, static fn(string $day): bool => $day >= $period['from'], ARRAY_FILTER_USE_KEY);
        $before = array_diff_key($byDay, $now);
        $list = [];
        for ($i = 0; $i < $days; $i++) {
            $day = SearchConsole::shift($period['from'], $i);
            $list[$day] = [
                'clicks' => (int)($now[$day]['clicks'] ?? 0),
                'before' => $before !== [] ? (int)($before[SearchConsole::shift($day, -$days)]['clicks'] ?? 0) : null,
            ];
        }

        return ['period' => $period, 'now' => self::sum($now), 'before' => $before !== [] ? self::sum($before) : null, 'days' => $list];
    }

    /**
     * The pages or queries with most clicks, and how many clicks they had before.
     *
     * @return array<int, array{value: string, clicks: int, impressions: int, rate: float, position: float, before: int}>
     */
    public function top(int $siteId, string $kind, int $days, int $limit = 25): array
    {
        $period = $this->period($siteId, $days);
        if ($period === null) {
            return [];
        }
        $rows = $this->perKey($siteId, $kind, $period)
            ->orderBy(['clicks' => SORT_DESC, 'impressions' => SORT_DESC, 'keyId' => SORT_ASC])
            ->andHaving(['>', new Expression($this->part('impressions', $period['from'], $period['to'])), 0])
            ->limit($limit)
            ->all();

        return $this->withValues($rows);
    }

    /**
     * The pages that get far fewer clicks than in the ninety days before, those that lost most first.
     *
     * @return array<int, array{value: string, clicks: int, impressions: int, rate: float, position: float, before: int, yearAgo: ?int}>
     */
    public function losing(int $siteId, int $limit = 50): array
    {
        $period = $this->period($siteId, self::LOSING_DAYS);
        // Without the whole time before, any page would seem to do well.
        if ($period === null || $this->startOf($siteId) > $period['beforeFrom']) {
            return [];
        }
        $now = $this->part('clicks', $period['from'], $period['to']);
        $before = $this->part('clicks', $period['beforeFrom'], $period['beforeTo']);
        $rows = $this->perKey($siteId, SearchConsole::PAGE, $period)
            ->andHaving(['>=', new Expression($before), self::LOSING_FROM])
            ->andHaving(new Expression("$now <= $before * " . (1 - self::LOSING_PART)))
            ->orderBy(new Expression("$before - $now DESC, [[keyId]]"))
            ->limit($limit)
            ->all();
        $list = $this->withValues($rows);
        $yearAgo = $this->yearAgo($siteId, array_column($rows, 'keyId'), $period);
        foreach ($list as $i => $row) {
            $list[$i]['yearAgo'] = $yearAgo !== null ? $yearAgo[$rows[$i]['keyId']] ?? 0 : null;
        }

        return $list;
    }

    /**
     * One page's figures, and those from before; null when the site has none.
     *
     * @return array{period: array{from: string, to: string, beforeFrom: string, beforeTo: string}, now: Sum, before: Sum}|null
     */
    public function ofPage(ElementInterface $element, int $days = 28): ?array
    {
        $period = $this->period((int)$element->siteId, $days);
        if ($period === null || $element->uri === null) {
            return null;
        }
        $keyId = (new Query())
            ->select(['id'])
            ->from(Table::GSC_KEYS)
            ->where(['siteId' => $element->siteId, 'kind' => SearchConsole::PAGE, 'hash' => sha1(SearchConsole::pageKey(Urls::page($element->uri, (int)$element->siteId)))])
            ->scalar();
        $rows = $keyId ? (new Query())
            ->select(['day', 'clicks', 'impressions', 'position'])
            ->from(Table::GSC_DAYS)
            ->where(['keyId' => (int)$keyId])
            ->andWhere(['>=', 'day', $period['beforeFrom']])
            ->andWhere(['<=', 'day', $period['to']])
            ->all() : [];
        $isNow = static fn(array $row): bool => substr((string)$row['day'], 0, 10) >= $period['from'];

        return ['period' => $period, 'now' => self::sum(array_filter($rows, $isNow)), 'before' => self::sum(array_filter($rows, static fn(array $row): bool => !$isNow($row)))];
    }

    /**
     * What people searched for when they found a page in the last four weeks. Google is asked once a day.
     *
     * @return array<int, array{query: string, clicks: int, impressions: int, position: float}>
     */
    public function queriesOf(ElementInterface $element): array
    {
        $searchConsole = Plugin::getInstance()->getSearchConsole();
        $lastDay = $searchConsole->stateOf((int)$element->siteId)['lastDay'] ?? null;
        if ($lastDay === null || !Plugin::getInstance()->getGoogle()->isConnected()) {
            return [];
        }
        $cache = Craft::$app->getCache();
        $key = 'quick-seo:gsc-queries:' . sha1("$element->siteId $element->uri $lastDay");
        $queries = $cache->get($key);
        if (!is_array($queries)) {
            try {
                $queries = $searchConsole->queriesOf($element, 28, 5);
                $seconds = 86400;
            } catch (GoogleException) {
                // Only an extra. The report says what's wrong.
                [$queries, $seconds] = [[], 600];
            }
            $cache->set($key, $queries, $seconds);
        }

        return $queries;
    }

    /**
     * Rows about pages in words, with the pages' names and where the user can edit them.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public function withPages(Site $site, array $rows): array
    {
        $pages = $this->pagesAt($site, array_column($rows, 'value'));
        $names = ElementRows::describe($pages, (int)$site->id);

        return array_map(static fn(array $row): array => Figures::inWords($row) + ($names[$pages[$row['value']]['elementId'] ?? 0] ?? ['title' => null, 'editUrl' => null]), $rows);
    }

    /**
     * The elements behind pages' addresses.
     *
     * @param string[] $urls
     * @return array<string, array{elementId: int, elementType: string}>
     */
    public function pagesAt(Site $site, array $urls): array
    {
        $home = SearchConsole::pageKey(Urls::page('__home__', (int)$site->id));
        $base = rtrim($home, '/') . '/';
        $uris = [];
        foreach ($urls as $url) {
            if ($url === $home || $url === $base) {
                $uris[$url] = '__home__';
            } elseif (str_starts_with($url, $base) && !str_contains($url, '?')) {
                $uris[$url] = trim(rawurldecode(substr($url, strlen($base))), '/');
            }
        }
        if ($uris === []) {
            return [];
        }
        $rows = array_column((new Query())
            ->select(['uri', 'elementId', 'elementType'])
            ->from(Table::PAGES)
            ->where(['siteId' => $site->id, 'uri' => array_values(array_unique($uris))])
            ->all(), null, 'uri');

        return array_map(
            static fn(string $uri): array => ['elementId' => (int)$rows[$uri]['elementId'], 'elementType' => (string)$rows[$uri]['elementType']],
            array_filter($uris, static fn(string $uri): bool => isset($rows[$uri])),
        );
    }

    /**
     * The first day whose pages and queries are stored.
     */
    private function startOf(int $siteId): string
    {
        return Plugin::getInstance()->getSearchConsole()->stateOf($siteId)['oldestDay'] ?? '9999-12-31';
    }

    /**
     * @param array{from: string, to: string, beforeFrom: string, beforeTo: string} $period
     * @return Query<array-key, array<string, mixed>>
     */
    private function perKey(int $siteId, string $kind, array $period): Query
    {
        $positions = sprintf('SUM(CASE WHEN [[day]] >= %s THEN [[position]] * [[impressions]] ELSE 0 END)', self::quote($period['from']));

        return (new Query())
            ->select([
                'keyId',
                'clicks' => new Expression($this->part('clicks', $period['from'], $period['to'])),
                'impressions' => new Expression($this->part('impressions', $period['from'], $period['to'])),
                'positions' => new Expression($positions),
                'before' => new Expression($this->part('clicks', $period['beforeFrom'], $period['beforeTo'])),
            ])
            ->from(Table::GSC_DAYS)
            ->where(['siteId' => $siteId, 'kind' => $kind])
            ->andWhere(['>=', 'day', $period['beforeFrom']])
            ->andWhere(['<=', 'day', $period['to']])
            ->groupBy(['keyId']);
    }

    private function part(string $column, string $from, string $to): string
    {
        return sprintf('SUM(CASE WHEN [[day]] >= %s AND [[day]] <= %s THEN [[%s]] ELSE 0 END)', self::quote($from), self::quote($to), $column);
    }

    /**
     * A day for use in SQL. It comes from our own calculations, never from a request.
     */
    private static function quote(string $day): string
    {
        return "'" . preg_replace('/[^0-9-]/', '', $day) . "'";
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{value: string, clicks: int, impressions: int, rate: float, position: float, before: int}>
     */
    private function withValues(array $rows): array
    {
        $values = $rows !== [] ? (new Query())->select(['id', 'value'])->from(Table::GSC_KEYS)->where(['id' => array_column($rows, 'keyId')])->pairs() : [];

        return array_map(static function(array $row) use ($values): array {
            $impressions = (int)$row['impressions'];

            return [
                'value' => (string)($values[$row['keyId']] ?? ''),
                'clicks' => (int)$row['clicks'],
                'impressions' => $impressions,
                'rate' => $impressions > 0 ? (int)$row['clicks'] / $impressions : 0.0,
                'position' => $impressions > 0 ? (float)$row['positions'] / $impressions : 0.0,
                'before' => (int)$row['before'],
            ];
        }, $rows);
    }

    /**
     * Clicks of pages in the same days a year ago; null when the figures don't go back that far.
     *
     * @param array<int, mixed> $keyIds
     * @param array{from: string, to: string} $period
     * @return array<int|string, int>|null
     */
    private function yearAgo(int $siteId, array $keyIds, array $period): ?array
    {
        [$from, $to] = [SearchConsole::shift($period['from'], -364), SearchConsole::shift($period['to'], -364)];
        if ($keyIds === [] || $this->startOf($siteId) > $from) {
            return null;
        }

        return array_map(intval(...), (new Query())
            ->select(['keyId', 'clicks' => 'SUM([[clicks]])'])
            ->from(Table::GSC_DAYS)
            ->where(['siteId' => $siteId, 'kind' => SearchConsole::PAGE, 'keyId' => $keyIds])
            ->andWhere(['>=', 'day', $from])
            ->andWhere(['<=', 'day', $to])
            ->groupBy(['keyId'])
            ->pairs());
    }

    /**
     * @param array<int|string, array<string, mixed>> $rows
     * @return Sum
     */
    private static function sum(array $rows): array
    {
        $clicks = $impressions = 0;
        $positions = 0.0;
        foreach ($rows as $row) {
            $clicks += (int)$row['clicks'];
            $impressions += (int)$row['impressions'];
            $positions += (float)$row['position'] * (int)$row['impressions'];
        }

        return [
            'clicks' => $clicks,
            'impressions' => $impressions,
            'rate' => $impressions > 0 ? $clicks / $impressions : 0.0,
            'position' => $impressions > 0 ? $positions / $impressions : 0.0,
        ];
    }
}
