<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\helpers\Db;
use craft\models\Site;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\errors\GoogleException;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;

/**
 * Google Search Console's figures for the sites: how often pages were shown and clicked in Google Search. They are
 * fetched once a day and kept for sixteen months, as long as Google has them.
 */
class SearchConsole extends Component
{
    public const SITE = 'site';
    public const PAGE = 'page';
    public const QUERY = 'query';

    /** The part of a site's figures that comes from Google's AI features. */
    public const AI = 'ai';

    private const API = 'https://www.googleapis.com/webmasters/v3/';
    private const KEEP_MONTHS = 16;

    /** Google has figures about its AI features from this day. */
    private const AI_FROM = '2026-05-18';

    /** For each day, the pages and queries with most clicks. */
    private const PAGES_A_DAY = 1000;
    private const QUERIES_A_DAY = 500;

    /** Hours after which new figures are fetched. */
    private const EVERY = 20;

    /** Seconds and days a job works before the next one goes on. */
    private const STEP_SECONDS = 40;
    private const STEP_DAYS = 40;

    private const TRIES = 3;
    private const LOCK = 'quick-seo:gsc:';

    /**
     * The properties the connected account can read.
     *
     * @return string[]
     * @throws GoogleException
     */
    public function properties(): array
    {
        return $this->listed()['verified'];
    }

    /**
     * What Google lists for the connected account: the properties it can read, and those that wait for somebody to
     * prove that the site is theirs. Google gives no figures for these.
     *
     * @return array{verified: string[], unverified: string[]}
     * @throws GoogleException
     */
    public function listed(): array
    {
        $entries = Plugin::getInstance()->getGoogle()->request('GET', self::API . 'sites')['siteEntry'] ?? [];
        $properties = ['verified' => [], 'unverified' => []];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            $url = is_array($entry) ? (string)($entry['siteUrl'] ?? '') : '';
            if (preg_match('#^(https?://|sc-domain:)#', $url)) {
                $properties[($entry['permissionLevel'] ?? '') === 'siteUnverifiedUser' ? 'unverified' : 'verified'][] = $url;
            }
        }
        sort($properties['verified']);

        return $properties;
    }

    /**
     * The property that fits a site best: the nearest folder first, a whole domain last.
     *
     * @param string[] $properties
     */
    public function bestFor(Site $site, array $properties): ?string
    {
        $fitting = array_values(array_filter($properties, static fn(string $property): bool => self::covers($property, $site)));
        usort($fitting, static fn(string $a, string $b): int => [str_starts_with($a, 'sc-domain:'), -strlen($a)] <=> [str_starts_with($b, 'sc-domain:'), -strlen($b)]);

        return $fitting[0] ?? null;
    }

    /**
     * Whether a site's pages are in a property.
     */
    public static function covers(string $property, Site $site): bool
    {
        $base = self::base($site);
        if (str_starts_with($property, 'sc-domain:')) {
            $domain = strtolower(substr($property, 10));
            $host = strtolower((string)parse_url($base, PHP_URL_HOST));

            return $domain !== '' && ($host === $domain || str_ends_with($host, ".$domain"));
        }

        return str_starts_with($base, $property);
    }

    /**
     * Which property a site has and how far its figures are.
     *
     * @return array{property: string, lastDay: ?string, newestDay: ?string, oldestDay: ?string, problem: ?string, dateSynced: ?string}|null
     */
    public function stateOf(int $siteId): ?array
    {
        $row = (new Query())
            ->select(['property', 'lastDay', 'newestDay', 'oldestDay', 'problem', 'dateSynced'])
            ->from(Table::GSC_SITES)
            ->where(['siteId' => $siteId])
            ->one();
        if (!$row) {
            return null;
        }
        foreach (['lastDay', 'newestDay', 'oldestDay'] as $day) {
            $row[$day] = $row[$day] !== null ? substr((string)$row[$day], 0, 10) : null;
        }

        return $row;
    }

    /**
     * Whether there are figures of a site to show.
     */
    public function hasFigures(int $siteId): bool
    {
        return ($this->stateOf($siteId)['lastDay'] ?? null) !== null;
    }

    /**
     * Sets the property of a site, or none. The figures of another property are deleted.
     */
    public function setProperty(Site $site, ?string $property): void
    {
        if (($this->stateOf($site->id)['property'] ?? null) === $property) {
            return;
        }
        $this->forget($site->id);
        if ($property !== null) {
            Db::insert(Table::GSC_SITES, ['siteId' => $site->id, 'property' => $property]);
            $this->queueSync($site->id);
        }
    }

    /**
     * Deletes everything from Search Console that's stored about a site, or about all of them.
     */
    public function forget(?int $siteId = null): void
    {
        $where = $siteId !== null ? ['siteId' => $siteId] : [];
        foreach ([Table::GSC_PAGES, Table::GSC_DAYS, Table::GSC_KEYS, Table::GSC_SITES] as $table) {
            Db::delete($table, $where);
        }
    }

    /**
     * Queues fetching new figures for the sites that had none lately.
     */
    public function syncDue(): int
    {
        $google = Plugin::getInstance()->getGoogle();
        if (!$google->isConnected()) {
            return 0;
        }
        $sites = (new Query())
            ->select(['siteId'])
            ->from(Table::GSC_SITES)
            ->where(['or', ['dateSynced' => null], ['<', 'dateSynced', Db::prepareDateForDb(new DateTime('-' . self::EVERY . ' hours'))]])
            ->column();
        foreach ($sites as $siteId) {
            $this->queueSync((int)$siteId, $google->delay());
        }

        return count($sites);
    }

    public function queueSync(int $siteId, int $delay = 0): void
    {
        // So the next run of the scheduler doesn't queue the same again.
        Db::update(Table::GSC_SITES, ['dateSynced' => Db::prepareDateForDb(new DateTime())], ['siteId' => $siteId]);
        $this->queueStep($siteId, true, 1, $delay);
    }

    /**
     * Fetches a part of a site's figures and queues the next part: first the days' totals, then the pages and queries
     * of new days, then those of earlier days, back to sixteen months ago.
     *
     * @return bool Whether there's more to fetch
     */
    public function syncStep(int $siteId, bool $isStart, int $try = 1, bool $queuesMore = true): bool
    {
        $site = Craft::$app->getSites()->getSiteById($siteId);
        $state = $this->stateOf($siteId);
        if ($site === null || $state === null || !Plugin::getInstance()->getGoogle()->isConnected()) {
            return false;
        }
        if (!self::covers($state['property'], $site)) {
            // Such as on a copy of the site under another address.
            $this->update($siteId, ['problem' => GoogleException::FORBIDDEN]);

            return false;
        }
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire(self::LOCK . $siteId)) {
            return false;
        }
        try {
            if ($isStart) {
                $state['lastDay'] = $this->fetchTotals($site, $state);
            }
            $hasMore = $this->fetchDays($site, $state);
            $this->update($siteId, ['problem' => null]);
        } catch (GoogleException $e) {
            $this->update($siteId, ['problem' => $e->reason]);
            if (($e->isShort() || $e->reason === GoogleException::QUOTA) && $queuesMore && $try < self::TRIES) {
                $this->queueStep($siteId, $isStart, $try + 1, $e->reason === GoogleException::QUOTA ? 900 : 300);
            }
            if (!$queuesMore) {
                throw $e;
            }

            return false;
        } finally {
            $mutex->release(self::LOCK . $siteId);
        }
        if ($hasMore && $queuesMore) {
            $this->queueStep($siteId, false);
        }

        return $hasMore;
    }

    /**
     * Deletes figures that are too old, and the pages and queries nothing is left of.
     */
    public function purge(): int
    {
        $number = Db::delete(Table::GSC_DAYS, ['<', 'day', $this->firstDay()]);
        if ($number > 0) {
            Db::delete(Table::GSC_KEYS, ['not in', 'id', (new Query())->select(['keyId'])->distinct()->from(Table::GSC_DAYS)]);
        }

        return $number;
    }

    /**
     * What Google says about a site's sitemap; null when nobody gave it to Google.
     *
     * @return array{isPending: bool, errors: int, warnings: int, lastRead: ?string}|null
     * @throws GoogleException
     */
    public function sitemapState(Site $site): ?array
    {
        $property = $this->stateOf($site->id)['property'] ?? null;
        if ($property === null) {
            return null;
        }
        $url = Plugin::getInstance()->getSitemaps()->indexUrl($site);
        foreach ((array)(Plugin::getInstance()->getGoogle()->request('GET', $this->address($property, 'sitemaps'))['sitemap'] ?? []) as $sitemap) {
            if (is_array($sitemap) && Urls::same((string)($sitemap['path'] ?? ''), $url)) {
                return [
                    'isPending' => (bool)($sitemap['isPending'] ?? false),
                    'errors' => (int)($sitemap['errors'] ?? 0),
                    'warnings' => (int)($sitemap['warnings'] ?? 0),
                    'lastRead' => isset($sitemap['lastDownloaded']) ? (string)$sitemap['lastDownloaded'] : null,
                ];
            }
        }

        return null;
    }

    /**
     * What people searched for when they found a page, with the most clicked first. Google is asked each time, so
     * keep the answer.
     *
     * @return array<int, array{query: string, clicks: int, impressions: int, position: float}>
     * @throws GoogleException
     */
    public function queriesOf(ElementInterface $element, int $days, int $limit = 10): array
    {
        $state = $this->stateOf((int)$element->siteId);
        if ($state === null || $state['lastDay'] === null || $element->uri === null) {
            return [];
        }
        $rows = $this->query($state['property'], [
            'startDate' => self::shift($state['lastDay'], 1 - $days),
            'endDate' => $state['lastDay'],
            'dimensions' => ['query'],
            'rowLimit' => $limit,
            'dimensionFilterGroups' => [['filters' => [['dimension' => 'page', 'operator' => 'equals', 'expression' => Urls::encode(Urls::page($element->uri, (int)$element->siteId))]]]],
        ]);

        return array_map(static fn(array $row): array => ['query' => (string)($row['keys'][0] ?? ''), 'clicks' => $row['clicks'], 'impressions' => $row['impressions'], 'position' => $row['position']], $rows);
    }

    /**
     * How a page is stored among the keys.
     */
    public static function pageKey(string $url): string
    {
        $url = Urls::encode(explode('#', $url, 2)[0]);

        return (string)preg_replace_callback('#^https?://[^/?]+#i', static fn(array $match): string => strtolower($match[0]), $url);
    }

    /**
     * The totals of the last days, or of all sixteen months the first time.
     *
     * @param array{property: string, lastDay: ?string} $state
     * @return string The last day with final figures
     */
    private function fetchTotals(Site $site, array $state): string
    {
        $today = $this->today();
        $from = $state['lastDay'] !== null ? max($this->firstDay(), self::shift($state['lastDay'], -10)) : $this->firstDay();
        $filter = $this->filter($state['property'], $site);
        $days = $this->byDay($this->query($state['property'], ['startDate' => $from, 'endDate' => $today, 'dimensions' => ['date'], 'rowLimit' => 1000] + $filter));

        // Days without any figures aren't in the answer. Google needs two or three days, so what's older than
        // five is really empty.
        $last = max($days !== [] ? max(array_keys($days)) : '', self::shift($today, -5));
        $this->store($site->id, self::SITE, $from, $last, $days);

        if ($last >= self::AI_FROM) {
            try {
                $aiFrom = max($from, self::AI_FROM);
                $this->store($site->id, self::AI, $aiFrom, $last, $this->byDay($this->query($state['property'], ['startDate' => $aiFrom, 'endDate' => $last, 'dimensions' => ['date'], 'rowLimit' => 1000, 'type' => 'web', 'scope' => 'generativeAi'] + $filter)));
            } catch (GoogleException $e) {
                // An extra: the rest goes on without it.
                if ($e->reason !== GoogleException::OTHER) {
                    throw $e;
                }
            }
        }
        $this->update($site->id, ['lastDay' => $last]);

        return $last;
    }

    /**
     * The pages and queries of as many days as fit in a step.
     *
     * @param array{property: string, lastDay: ?string, newestDay: ?string, oldestDay: ?string} $state
     * @return bool Whether days are left
     */
    private function fetchDays(Site $site, array $state): bool
    {
        [$last, $newest, $oldest] = [$state['lastDay'], $state['newestDay'], $state['oldestDay']];
        if ($last === null) {
            return false;
        }
        // Before the first day with any figures there's nothing to ask for.
        $first = max($this->firstDay(), substr((string)((new Query())->from(Table::GSC_DAYS)->where(['siteId' => $site->id, 'kind' => self::SITE])->min('[[day]]') ?: $last), 0, 10));
        $filter = $this->filter($state['property'], $site);
        $start = microtime(true);
        for ($done = 0; $done < self::STEP_DAYS && microtime(true) - $start < self::STEP_SECONDS; $done++) {
            $day = match (true) {
                $newest === null, $oldest === null => $last,
                $newest < $last => self::shift($newest, 1),
                default => self::shift($oldest, -1),
            };
            if ($day < $first) {
                return false;
            }
            foreach ([self::PAGE => self::PAGES_A_DAY, self::QUERY => self::QUERIES_A_DAY] as $kind => $limit) {
                $this->storeKeys($site->id, $kind, $day, $this->query($state['property'], ['startDate' => $day, 'endDate' => $day, 'dimensions' => [$kind], 'rowLimit' => $limit] + $filter));
            }
            $newest = $newest === null ? $day : max($newest, $day);
            $oldest = $oldest === null ? $day : min($oldest, $day);
            $this->update($site->id, ['newestDay' => $newest, 'oldestDay' => $oldest]);
        }

        return $newest < $last || $oldest > $first;
    }

    /**
     * @param array<string, mixed> $query
     * @return array<int, array{keys: string[], clicks: int, impressions: int, position: float}>
     */
    private function query(string $property, array $query): array
    {
        $rows = Plugin::getInstance()->getGoogle()->request('POST', $this->address($property, 'searchAnalytics/query'), $query)['rows'] ?? [];

        return array_map(static fn(array $row): array => [
            'keys' => array_map(strval(...), (array)($row['keys'] ?? [])),
            'clicks' => (int)round((float)($row['clicks'] ?? 0)),
            'impressions' => (int)round((float)($row['impressions'] ?? 0)),
            'position' => (float)($row['position'] ?? 0),
        ], array_filter(is_array($rows) ? $rows : [], is_array(...)));
    }

    /**
     * Keeps to a site's own pages when its property has more: other sites in folders, or a whole domain. Google
     * counts a little less with a filter, so there's none when it isn't needed.
     *
     * @return array{dimensionFilterGroups?: array<int, mixed>}
     */
    private function filter(string $property, Site $site): array
    {
        $base = self::base($site);
        $others = [];
        foreach (Craft::$app->getSites()->getAllSites() as $other) {
            $otherBase = $other->id !== $site->id && $other->hasUrls ? self::base($other) : '';
            if ($otherBase !== $base && str_starts_with($otherBase, $base)) {
                $others[] = preg_quote($otherBase);
            }
        }
        $filters = [];
        if ($property !== $base) {
            $filters[] = ['dimension' => 'page', 'operator' => 'includingRegex', 'expression' => '^' . preg_quote($base)];
        }
        if ($others !== []) {
            $filters[] = ['dimension' => 'page', 'operator' => 'excludingRegex', 'expression' => '^(' . implode('|', $others) . ')'];
        }

        return $filters !== [] ? ['dimensionFilterGroups' => [['filters' => $filters]]] : [];
    }

    /**
     * @param array<int, array{keys: string[], clicks: int, impressions: int, position: float}> $rows
     * @return array<string, array{keys: string[], clicks: int, impressions: int, position: float}>
     */
    private function byDay(array $rows): array
    {
        return array_filter(array_column(array_map(static fn(array $row): array => ['day' => $row['keys'][0] ?? '', 'row' => $row], $rows), 'row', 'day'), static fn(string|int $day): bool => (bool)preg_match('/^\d{4}-\d\d-\d\d$/', (string)$day), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Replaces the totals of some days.
     *
     * @param array<string, array{clicks: int, impressions: int, position: float}> $days
     */
    private function store(int $siteId, string $kind, string $from, string $to, array $days): void
    {
        $rows = [];
        foreach ($days as $day => $row) {
            if ($day >= $from && $day <= $to) {
                $rows[] = [$siteId, $day, $kind, 0, $row['clicks'], $row['impressions'], $row['position']];
            }
        }
        $this->replace(['and', ['siteId' => $siteId, 'kind' => $kind], ['>=', 'day', $from], ['<=', 'day', $to]], $rows);
    }

    /**
     * Replaces the pages or queries of a day.
     *
     * @param array<int, array{keys: string[], clicks: int, impressions: int, position: float}> $found
     */
    private function storeKeys(int $siteId, string $kind, string $day, array $found): void
    {
        $sums = [];
        foreach ($found as $row) {
            // Google lists links to parts of a page (`#…`) one by one. They are the same page.
            $value = mb_substr($kind === self::PAGE ? self::pageKey($row['keys'][0] ?? '') : ($row['keys'][0] ?? ''), 0, 2000);
            if ($value === '') {
                continue;
            }
            $sum = $sums[sha1($value)] ?? ['value' => $value, 'clicks' => 0, 'impressions' => 0, 'positions' => 0.0];
            $sum['clicks'] += $row['clicks'];
            $sum['impressions'] += $row['impressions'];
            $sum['positions'] += $row['position'] * $row['impressions'];
            $sums[sha1($value)] = $sum;
        }
        $ids = $this->keyIds($siteId, $kind, array_map(static fn(array $sum): string => $sum['value'], $sums));
        $rows = [];
        foreach ($sums as $hash => $sum) {
            $rows[] = [$siteId, $day, $kind, $ids[$hash], $sum['clicks'], $sum['impressions'], $sum['impressions'] > 0 ? $sum['positions'] / $sum['impressions'] : 0];
        }
        $this->replace(['siteId' => $siteId, 'kind' => $kind, 'day' => $day], $rows);
    }

    /**
     * @param array<string, string> $values By their hash
     * @return array<string, int>
     */
    private function keyIds(int $siteId, string $kind, array $values): array
    {
        $find = static fn(array $hashes): array => $hashes !== []
            ? (new Query())->select(['hash', 'id'])->from(Table::GSC_KEYS)->where(['siteId' => $siteId, 'kind' => $kind, 'hash' => $hashes])->pairs()
            : [];
        $ids = $find(array_keys($values));
        $new = array_diff_key($values, $ids);
        if ($new !== []) {
            Craft::$app->getDb()->createCommand()->batchInsert(
                Table::GSC_KEYS,
                ['siteId', 'kind', 'hash', 'value'],
                array_map(static fn(string $hash, string $value): array => [$siteId, $kind, $hash, $value], array_keys($new), $new),
            )->execute();
            $ids += $find(array_keys($new));
        }

        return array_map(intval(...), $ids);
    }

    /**
     * @param array<int|string, mixed> $where
     * @param array<int, array<int, mixed>> $rows
     */
    private function replace(array $where, array $rows): void
    {
        $db = Craft::$app->getDb();
        $db->transaction(static function() use ($db, $where, $rows): void {
            $db->createCommand()->delete(Table::GSC_DAYS, $where)->execute();
            foreach (array_chunk($rows, 500) as $chunk) {
                $db->createCommand()->batchInsert(Table::GSC_DAYS, ['siteId', 'day', 'kind', 'keyId', 'clicks', 'impressions', 'position'], $chunk)->execute();
            }
        });
    }

    /**
     * @param array<string, mixed> $values
     */
    private function update(int $siteId, array $values): void
    {
        Db::update(Table::GSC_SITES, $values, ['siteId' => $siteId]);
    }

    private function queueStep(int $siteId, bool $isStart, int $try = 1, int $delay = 0): void
    {
        Compat::queue('searchConsole', ['siteId' => $siteId, 'isStart' => $isStart, 'try' => $try], Craft::t('quick-seo', 'Fetching figures from Search Console'), $delay);
    }

    private function address(string $property, string $path): string
    {
        return self::API . 'sites/' . rawurlencode($property) . "/$path";
    }

    private static function base(Site $site): string
    {
        return rtrim(Urls::encode(Urls::absolute((string)$site->getBaseUrl(), (int)$site->id)), '/') . '/';
    }

    /**
     * Today where Google counts the days.
     */
    private function today(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('America/Los_Angeles')))->format('Y-m-d');
    }

    private function firstDay(): string
    {
        return (new DateTimeImmutable($this->today()))->modify('-' . self::KEEP_MONTHS . ' months')->format('Y-m-d');
    }

    public static function shift(string $day, int $days): string
    {
        return (new DateTimeImmutable($day))->modify("$days days")->format('Y-m-d');
    }
}
