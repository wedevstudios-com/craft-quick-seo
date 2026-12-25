<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\models\Site;
use DateTime;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\Plugin;
use yii\db\Expression;

/**
 * Addresses that visitors asked for and that have no page. One row for each address of a site, with how often and
 * when it was asked for last. Nothing about the visitors is kept: no IP address, no browser, no query string.
 *
 * Anybody can ask for any address, so what's written is limited: a number of rows in total, and of new ones a minute.
 */
class NotFound extends Component
{
    /** Rows in total. When they're full, addresses that were asked for least make room. */
    public const MAX_ROWS = 5000;

    /** New rows a minute, however many addresses are asked for. */
    public const MAX_NEW = 60;

    public const SORTS = ['hits', 'recent'];

    private const LOCK = 'quick-seo:not-found';
    private const ROOM = 100;

    /** How many days are compared to tell what's usual. */
    private const DAYS = 15;

    /** Pages that a missing address is compared with, the last changed first. */
    private const COMPARED = 5000;
    private const ALIKE = 0.62;

    /** @var array{bots: string, paths: string, scripts: string, personal: string}|null */
    private static ?array $patterns = null;

    /**
     * Notes that an address of a site has no page.
     *
     * @return bool Whether it was written down
     */
    public function note(Site $site, string $path, ?string $referrer = null, ?string $userAgent = null): bool
    {
        if (!Plugin::getInstance()->getSettings()->logNotFound || !self::isWorthNoting($path, $userAgent, $referrer)) {
            return false;
        }
        $hash = Addresses::hash($path);
        $now = new DateTime();
        $row = (new Query())->select(['id', 'lastHit'])->from(Table::NOT_FOUND)->where(['pathHash' => $hash, 'siteId' => $site->id])->one();
        $today = gmdate('Y-m-d', $now->getTimestamp());
        $values = ['lastHit' => Db::prepareDateForDb($now), 'referrer' => self::origin($referrer), 'day' => $today];
        if ($row) {
            // Once a second is enough to see that it's asked for a lot.
            if ((string)$row['lastHit'] >= $values['lastHit']) {
                return false;
            }
            // The last known origin says more than a visit without one.
            Db::update(Table::NOT_FOUND, [
                'hits' => new Expression('[[hits]] + 1'),
                // MySQL works from left to right, so this comes before the day itself.
                'dayHits' => new Expression('CASE WHEN [[day]] = :today THEN [[dayHits]] + 1 ELSE 1 END', [':today' => $today]),
            ] + array_filter($values), ['id' => $row['id']]);

            return true;
        }

        // Only one request at a time adds a row. The others don't wait: a flood isn't worth it.
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire(self::LOCK)) {
            return false;
        }
        try {
            $count = (new Query())
                ->select(['total' => 'COUNT(*)', 'new' => new Expression('SUM(CASE WHEN [[dateCreated]] > :since THEN 1 ELSE 0 END)', [':since' => Db::prepareDateForDb((clone $now)->modify('-1 minute'))])])
                ->from(Table::NOT_FOUND)
                ->one();
            if ((int)($count['new'] ?? 0) >= self::MAX_NEW) {
                return false;
            }
            if ((int)($count['total'] ?? 0) >= self::MAX_ROWS) {
                $this->makeRoom();
            }
            Db::upsert(Table::NOT_FOUND, ['pathHash' => $hash, 'siteId' => $site->id, 'path' => $path] + $values, ['lastHit' => $values['lastHit']]);
        } finally {
            $mutex->release(self::LOCK);
        }

        return true;
    }

    /**
     * How often visitors asked for missing pages of a site on each of the last days. The log only knows the last day of
     * each address, so the numbers are written down while they're there.
     *
     * @return array<string, int> By day, the oldest first
     */
    public function days(int $siteId): array
    {
        $days = array_filter((array)(State::get("missing-days:$siteId") ?? []), is_int(...));
        $now = (new Query())->select(['day', 'SUM([[dayHits]])'])->from(Table::NOT_FOUND)->where(['siteId' => $siteId])->andWhere(['>=', 'day', gmdate('Y-m-d', time() - 86400)])->groupBy(['day'])->pairs();
        foreach ($now as $day => $hits) {
            $day = substr((string)$day, 0, 10);
            $days[$day] = max($days[$day] ?? 0, (int)$hits);
        }
        // A day on which nobody asked counts too.
        $days += [gmdate('Y-m-d') => 0];
        ksort($days);
        $days = array_slice($days, -self::DAYS, null, true);
        State::set("missing-days:$siteId", $days);

        return $days;
    }

    /**
     * The missing addresses of a site that were asked for the most today.
     *
     * @return string[]
     */
    public function mostToday(int $siteId, int $limit): array
    {
        return (new Query())->select(['path'])->from(Table::NOT_FOUND)->where(['siteId' => $siteId, 'day' => gmdate('Y-m-d'), 'isIgnored' => false])->orderBy(['dayHits' => SORT_DESC, 'id' => SORT_ASC])->limit($limit)->column();
    }

    /**
     * Whether an address is one that a person could have asked for.
     */
    public static function isWorthNoting(string $path, ?string $userAgent, ?string $referrer = null): bool
    {
        $patterns = self::patterns();

        return $path !== '/'
            && mb_strlen($path) <= 500
            && self::isBrowser($userAgent)
            && !preg_match("$patterns[paths]iu", $path)
            && !preg_match("$patterns[personal]iu", $path)
            && (self::origin($referrer) !== null || !preg_match("$patterns[scripts]i", $path));
    }

    /**
     * Takes over a missing address that another plugin has counted, unless it's here already.
     *
     * @param bool $isDryRun Whether to only tell what would happen
     * @return bool|null Whether it's new; null when only scanners ask for it
     */
    public function add(Site $site, string $path, int $hits, ?DateTime $lastHit, ?string $referrer, bool $isDryRun = false): ?bool
    {
        if (!self::isWorthNoting($path, 'Mozilla/', $referrer)) {
            return null;
        }
        $hash = Addresses::hash($path);
        if ((new Query())->from(Table::NOT_FOUND)->where(['pathHash' => $hash, 'siteId' => $site->id])->exists()) {
            return false;
        }
        if (!$isDryRun) {
            Db::upsert(Table::NOT_FOUND, [
                'pathHash' => $hash,
                'siteId' => $site->id,
                'path' => $path,
                'hits' => max(1, $hits),
                'lastHit' => Db::prepareDateForDb($lastHit ?? new DateTime()),
                'referrer' => self::origin($referrer),
                // A day in the past: these visits aren't a rise of today.
                'day' => ($lastHit ?? new DateTime('-1 day'))->format('Y-m-d'),
                'dayHits' => 0,
            ], false);
        }

        return true;
    }

    /**
     * How many more addresses there's room for.
     */
    public function room(): int
    {
        return max(0, self::MAX_ROWS - (int)(new Query())->from(Table::NOT_FOUND)->count());
    }

    /**
     * Whether a request says it's from a person's browser.
     */
    public static function isBrowser(?string $userAgent): bool
    {
        $userAgent = trim((string)$userAgent);

        return str_starts_with($userAgent, 'Mozilla/') && !preg_match(self::patterns()['bots'] . 'i', $userAgent);
    }

    /**
     * Rows for lists.
     *
     * @param array{siteIds?: int[]|null, siteId?: ?int, search?: string, isIgnored?: bool, sort?: string} $criteria
     * @return array{total: int, rows: array<int, array{id: int, siteId: int, path: string, hits: int, lastHit: DateTime, referrer: ?string}>}
     */
    public function list(array $criteria, int $limit = 50, int $offset = 0): array
    {
        $query = (new Query())->from(Table::NOT_FOUND)->where(['isIgnored' => $criteria['isIgnored'] ?? false]);
        $query->andFilterWhere(['siteId' => $criteria['siteId'] ?? null]);
        if (($criteria['siteIds'] ?? null) !== null) {
            $query->andWhere(['siteId' => $criteria['siteIds']]);
        }
        foreach (preg_split('/\s+/', trim($criteria['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $query->andWhere([Compat::isPgsql() ? 'ilike' : 'like', 'path', $word]);
        }
        $total = (int)$query->count();
        $rows = $query
            ->select(['id', 'siteId', 'path', 'hits', 'lastHit', 'referrer'])
            ->orderBy(($criteria['sort'] ?? 'hits') === 'recent' ? ['lastHit' => SORT_DESC, 'id' => SORT_DESC] : ['hits' => SORT_DESC, 'lastHit' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit)
            ->offset($offset)
            ->all();

        return ['total' => $total, 'rows' => array_map(static fn(array $row): array => [
            'id' => (int)$row['id'],
            'siteId' => (int)$row['siteId'],
            'path' => (string)$row['path'],
            'hits' => (int)$row['hits'],
            'lastHit' => new DateTime("$row[lastHit] UTC"),
            'referrer' => $row['referrer'],
        ], $rows)];
    }

    /**
     * How many addresses of some sites wait for an answer.
     *
     * @param int[]|null $siteIds
     * @param int $hits Only those asked for at least this often
     */
    public function count(?array $siteIds = null, int $hits = 1): int
    {
        return (int)(new Query())
            ->from(Table::NOT_FOUND)
            ->where(['isIgnored' => false])
            ->andWhere($siteIds !== null ? ['siteId' => $siteIds] : [])
            ->andWhere($hits > 1 ? ['>=', 'hits', $hits] : [])
            ->count();
    }

    /**
     * Takes addresses off the list, or puts them back.
     *
     * @param int[] $ids
     * @param int[] $siteIds Only of these sites
     */
    public function ignore(array $ids, bool $isIgnored, array $siteIds): void
    {
        Db::update(Table::NOT_FOUND, ['isIgnored' => $isIgnored], ['id' => $ids, 'siteId' => $siteIds]);
    }

    /**
     * Empties the list. What's ignored stays ignored.
     *
     * @param int[] $siteIds
     */
    public function clear(array $siteIds): void
    {
        Db::delete(Table::NOT_FOUND, ['isIgnored' => false, 'siteId' => $siteIds]);
    }

    /**
     * Forgets addresses that redirects answer now.
     *
     * @param Redirect[] $redirects
     */
    public function forgetCovered(array $redirects): void
    {
        $hashes = $patterns = $ids = [];
        foreach ($redirects as $redirect) {
            if ($redirect->matchType !== Redirect::EXACT) {
                $patterns[] = $redirect;
            } elseif (!str_contains($redirect->source, '?')) {
                // The log has no query strings, so it can't say whether a rule for one of them is the answer.
                $hashes[$redirect->siteId ?? 0][] = $redirect->sourceHash();
            }
        }
        foreach ($hashes as $siteId => $list) {
            foreach (array_chunk($list, 500) as $chunk) {
                Db::delete(Table::NOT_FOUND, ['pathHash' => $chunk] + ($siteId !== 0 ? ['siteId' => $siteId] : []));
            }
        }
        if ($patterns === []) {
            return;
        }
        foreach ((new Query())->select(['id', 'siteId', 'path'])->from(Table::NOT_FOUND)->limit(self::MAX_ROWS)->all() as $row) {
            foreach ($patterns as $redirect) {
                if (($redirect->siteId === null || $redirect->siteId === (int)$row['siteId']) && $redirect->covers((string)$row['path'])) {
                    $ids[] = (int)$row['id'];
                    break;
                }
            }
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            Db::delete(Table::NOT_FOUND, ['id' => $chunk]);
        }
    }

    /**
     * Forgets addresses that have a page now.
     *
     * @param string[] $uris
     */
    public function forgetPages(int $siteId, array $uris): void
    {
        if ($uris !== []) {
            Db::delete(Table::NOT_FOUND, ['siteId' => $siteId, 'pathHash' => array_map(static fn(string $uri): string => Addresses::hash(Addresses::ofUri($uri)), $uris)]);
        }
    }

    /**
     * Deletes rows nobody asked for in a while.
     *
     * @return int How many
     */
    public function purge(): int
    {
        $before = (new DateTime())->modify('-' . max(1, Plugin::getInstance()->getSettings()->notFoundDays) . ' days');

        return Db::delete(Table::NOT_FOUND, ['<', 'lastHit', Db::prepareDateForDb($before)]);
    }

    /**
     * The page of a site that's most like each address, where one is alike enough: the same last part in another
     * folder, a part that was misspelled, or mostly the same words.
     *
     * @param string[] $paths
     * @return array<string, array{path: string, title: string}>
     */
    public function suggest(Site $site, array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        $pages = [];
        foreach ((new Query())
            ->select(['uri', 'title'])
            ->from(Table::PAGES)
            ->where(['siteId' => $site->id, 'noindex' => false, 'isCopy' => false])
            ->andWhere(['not', ['uri' => '__home__']])
            ->orderBy(['lastmod' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(self::COMPARED)
            ->all() as $row) {
            $pages[] = ['uri' => (string)$row['uri'], 'title' => (string)$row['title']] + self::traits((string)$row['uri']);
        }
        $found = [];
        foreach ($paths as $path) {
            $traits = self::traits($path);
            $scored = [];
            foreach ($pages as $i => $page) {
                $score = self::likeness($traits, $page);
                if ($score >= self::ALIKE) {
                    $scored[$i] = $score;
                }
            }
            arsort($scored);
            // The index can be a moment behind, so the page itself has the last word.
            foreach (array_slice(array_keys($scored), 0, 3) as $i) {
                if (PublicPages::find($pages[$i]['uri'], $site) !== null) {
                    $found[$path] = ['path' => Addresses::path($pages[$i]['uri']), 'title' => $pages[$i]['title']];
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * What addresses are compared by.
     *
     * @return array{slug: string, words: array<string, true>, folder: string}
     */
    private static function traits(string $path): array
    {
        $path = mb_strtolower(trim($path, '/'));
        // Old addresses often end like files.
        $path = (string)preg_replace('/\.(html?|php|aspx?)$/', '', $path);
        $slug = substr((string)strrchr("/$path", '/'), 1);

        return [
            'slug' => $slug,
            'words' => array_fill_keys(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $slug) ?: [], static fn(string $word): bool => mb_strlen($word) > 2), true),
            'folder' => substr($path, 0, max(0, strlen($path) - strlen($slug) - 1)),
        ];
    }

    /**
     * How much two addresses are alike, from 0 to 1.
     *
     * @param array{slug: string, words: array<string, true>, folder: string} $a
     * @param array{slug: string, words: array<string, true>, folder: string} $b
     */
    private static function likeness(array $a, array $b): float
    {
        $sameFolder = $a['folder'] === $b['folder'] ? 0.05 : 0.0;
        if ($a['slug'] === $b['slug']) {
            return 0.95 + $sameFolder;
        }
        $length = max(strlen($a['slug']), strlen($b['slug']));
        $shared = count(array_intersect_key($a['words'], $b['words']));
        $words = $shared > 0 ? $shared / count($a['words'] + $b['words']) : 0.0;
        // Short names are alike by chance, and names of very different length never are.
        $letters = $length > 4 && $length <= 200 && abs(strlen($a['slug']) - strlen($b['slug'])) <= $length * 0.4
            ? 1 - levenshtein($a['slug'], $b['slug']) / $length
            : 0.0;

        return min(0.94, max($letters, $words) + $sameFolder);
    }

    /**
     * Where a visitor came from: another website's name, or the page of this install that has the link.
     */
    private static function origin(?string $referrer): ?string
    {
        $host = parse_url((string)$referrer, PHP_URL_HOST);
        if (!is_string($host) || !preg_match('/^[a-z0-9.\-]{1,200}$/i', $host)) {
            return null;
        }
        $page = Addresses::within((string)$referrer);
        if ($page !== null) {
            return preg_match(self::patterns()['personal'] . 'iu', $page['path']) ? null : mb_substr($page['path'], 0, 255);
        }

        return strtolower((string)preg_replace('/^www\./i', '', $host));
    }

    /**
     * @return array{bots: string, paths: string, scripts: string, personal: string}
     */
    private static function patterns(): array
    {
        return self::$patterns ??= require dirname(__DIR__) . '/data/not-found.php';
    }

    /**
     * Deletes the addresses that were asked for least and longest ago.
     */
    private function makeRoom(): void
    {
        $ids = (new Query())
            ->select(['id'])
            ->from(Table::NOT_FOUND)
            ->where(['isIgnored' => false])
            ->orderBy(['hits' => SORT_ASC, 'lastHit' => SORT_ASC])
            ->limit(self::ROOM)
            ->column();
        // Everything ignored: then the oldest of those.
        $ids = $ids ?: (new Query())->select(['id'])->from(Table::NOT_FOUND)->orderBy(['lastHit' => SORT_ASC])->limit(self::ROOM)->column();
        Db::delete(Table::NOT_FOUND, ['id' => $ids]);
    }
}
