<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use craft\models\Site;
use DateTimeImmutable;
use DateTimeZone;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\helpers\AiCrawlers;
use wedevstudios\quickseo\helpers\Requests;
use wedevstudios\quickseo\Plugin;
use yii\db\Expression;

/**
 * How often AI assistants send visitors and AI crawlers fetch pages: a number for each page, day, and assistant or
 * crawler. Nothing about the visitors is kept: no IP address, no browser, no query string.
 *
 * Pages that a static cache or a CDN answers don't get here, so the numbers are the least there were.
 */
class AiTraffic extends Component
{
    /** Visits from assistants. The other kinds are those of {@see AiCrawlers}. */
    public const VISIT = 'visit';

    /** How long the numbers are kept. */
    public const DAYS = 90;

    /** Pages with numbers of their own on one day. The rest of that day is counted together, without the page. */
    public const MAX_ROWS = 500;

    private const LOCK = 'quick-seo:ai-traffic';

    private bool $isNoted = false;

    /**
     * Notes who asked for the page this request shows, once the visitor has it.
     */
    public function noteRequest(int $status): void
    {
        $request = Requests::web();
        if ($this->isNoted || $status !== 200 || $request === null || !$request->getIsGet() || !Requests::isVisit() || !Plugin::getInstance()->getSettings()->aiTraffic) {
            return;
        }
        $this->isNoted = true;
        $source = $this->recognize($request->getUserAgent(), $request->getReferrer(), $request->getQueryParam('utm_source'));
        if ($source === null) {
            return;
        }
        $site = Craft::$app->getSites()->getCurrentSite();
        $path = Requests::address()['path'];
        Craft::$app->onAfterRequest(function() use ($site, $path, $source): void {
            $this->note($site, $path, ...$source);
        });
    }

    /**
     * The crawler that asks, or the assistant that a visitor comes from.
     *
     * @return array{string, string}|null The kind and the name
     */
    public function recognize(?string $userAgent, ?string $referrer, mixed $source = null): ?array
    {
        $crawler = AiCrawlers::crawler($userAgent);
        if ($crawler !== null) {
            return [AiCrawlers::all()[$crawler]['kind'], $crawler];
        }
        $assistant = NotFound::isBrowser($userAgent) ? AiCrawlers::assistant($referrer, is_string($source) ? $source : '') : null;

        return $assistant !== null ? [self::VISIT, $assistant] : null;
    }

    /**
     * Counts one visit or fetch.
     */
    public function note(Site $site, string $path, string $kind, string $name): void
    {
        $key = static fn(string $path): array => [
            'day' => self::day(),
            'siteId' => $site->id,
            'source' => $name,
            'pathHash' => Addresses::hash($path),
        ];
        $more = ['hits' => new Expression('[[hits]] + 1')];
        if (Db::update(Table::AI_TRAFFIC, $more, $key($path)) > 0) {
            return;
        }

        // Only one request at a time adds a page's row, so there are never more than there should be.
        $mutex = Craft::$app->getMutex();
        $hasLock = $mutex->acquire(self::LOCK);
        try {
            $pages = (new Query())->from(Table::AI_TRAFFIC)->where(['day' => self::day()])->andWhere(['not', ['path' => '']])->count();
            if (!$hasLock || $pages >= self::MAX_ROWS || mb_strlen($path) > 500) {
                $path = '';
            }
            Db::upsert(Table::AI_TRAFFIC, $key($path) + ['path' => $path, 'kind' => $kind, 'hits' => 1], ['hits' => new Expression(Table::AI_TRAFFIC . '.[[hits]] + 1')]);
        } finally {
            if ($hasLock) {
                $mutex->release(self::LOCK);
            }
        }
    }

    /**
     * The numbers of a site for some days up to today.
     *
     * @return array{visits: int, fetches: int, before: ?array{visits: int, fetches: int}, days: array<string, array{visits: int, fetches: int}>, sources: array<int, array{name: string, kind: string, hits: int}>}
     *   `before` has those of as many days before, when there are any numbers from then
     */
    public function report(int $siteId, int $days): array
    {
        $visits = "SUM(CASE WHEN [[kind]] = 'visit' THEN [[hits]] ELSE 0 END)";
        $fetches = "SUM(CASE WHEN [[kind]] <> 'visit' THEN [[hits]] ELSE 0 END)";
        $from = self::day($days - 1);
        $perDay = array_fill_keys(array_map(static fn(int $ago): string => self::day($ago), range($days - 1, 0)), ['visits' => 0, 'fetches' => 0]);
        foreach ((new Query())
            ->select(['day', 'visits' => $visits, 'fetches' => $fetches])
            ->from(Table::AI_TRAFFIC)
            ->where(['siteId' => $siteId])
            ->andWhere(['>=', 'day', $from])
            ->groupBy(['day'])
            ->all() as $row) {
            $day = substr((string)$row['day'], 0, 10);
            if (isset($perDay[$day])) {
                $perDay[$day] = ['visits' => (int)$row['visits'], 'fetches' => (int)$row['fetches']];
            }
        }
        $before = null;
        if ($days * 2 <= self::DAYS) {
            $row = (new Query())
                ->select(['visits' => $visits, 'fetches' => $fetches])
                ->from(Table::AI_TRAFFIC)
                ->where(['siteId' => $siteId])
                ->andWhere(['>=', 'day', self::day($days * 2 - 1)])
                ->andWhere(['<', 'day', $from])
                ->one() ?: [];
            $before = isset($row['visits']) ? ['visits' => (int)$row['visits'], 'fetches' => (int)$row['fetches']] : null;
        }
        $sources = (new Query())
            ->select(['source', 'kind', 'hits' => 'SUM([[hits]])'])
            ->from(Table::AI_TRAFFIC)
            ->where(['siteId' => $siteId])
            ->andWhere(['>=', 'day', $from])
            ->groupBy(['source', 'kind'])
            ->orderBy(['hits' => SORT_DESC, 'source' => SORT_ASC])
            ->all();

        return [
            'visits' => array_sum(array_column($perDay, 'visits')),
            'fetches' => array_sum(array_column($perDay, 'fetches')),
            'before' => $before,
            'days' => $perDay,
            'sources' => array_map(static fn(array $row): array => ['name' => (string)$row['source'], 'kind' => (string)$row['kind'], 'hits' => (int)$row['hits']], $sources),
        ];
    }

    /**
     * The pages that got most visits, and then most fetches.
     *
     * @return array<int, array{path: string, title: ?string, visits: int, fetches: int}> An empty path has what was
     * counted without the page
     */
    public function pages(int $siteId, int $days, int $limit = 50): array
    {
        $rows = (new Query())
            ->select([
                'path' => 'MIN([[path]])',
                'visits' => "SUM(CASE WHEN [[kind]] = 'visit' THEN [[hits]] ELSE 0 END)",
                'fetches' => "SUM(CASE WHEN [[kind]] <> 'visit' THEN [[hits]] ELSE 0 END)",
            ])
            ->from(Table::AI_TRAFFIC)
            ->where(['siteId' => $siteId])
            ->andWhere(['>=', 'day', self::day($days - 1)])
            ->groupBy(['pathHash'])
            ->orderBy(['visits' => SORT_DESC, 'fetches' => SORT_DESC, 'path' => SORT_ASC])
            ->limit($limit)
            ->all();
        $uris = array_map(static fn(array $row): string => trim((string)$row['path'], '/') ?: '__home__', $rows);
        $titles = $rows !== [] ? (new Query())->select(['uri', 'title'])->from(CraftTable::ELEMENTS_SITES)->where(['siteId' => $siteId, 'uri' => $uris])->andWhere(['not', ['title' => null]])->pairs() : [];

        return array_map(static fn(array $row, string $uri): array => [
            'path' => (string)$row['path'],
            'title' => $row['path'] !== '' ? $titles[$uri] ?? null : null,
            'visits' => (int)$row['visits'],
            'fetches' => (int)$row['fetches'],
        ], $rows, $uris);
    }

    /**
     * Forgets the days that are too long ago.
     *
     * @return int How many rows there were
     */
    public function purge(): int
    {
        return Db::delete(Table::AI_TRAFFIC, ['<', 'day', self::day(self::DAYS - 1)]);
    }

    /**
     * A day as the control panel's users know it, in the system's time zone.
     */
    private static function day(int $ago = 0): string
    {
        return (new DateTimeImmutable("today -$ago days", new DateTimeZone(Craft::$app->getTimeZone())))->format('Y-m-d');
    }
}
