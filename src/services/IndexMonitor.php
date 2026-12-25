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
use Throwable;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\errors\GoogleException;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;

/**
 * Asks Google's index about the pages: a part of them every day, within what Google allows, and single ones when
 * somebody wants to know. That only reads what Google has stored. It doesn't make Google visit a page, and there's no
 * way to ask for that.
 */
class IndexMonitor extends Component
{
    public const INDEXED = 'indexed';

    private const API = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

    /** Google allows 2,000 a day for each property. Some are left for people who ask themselves. */
    private const A_DAY = 1800;
    private const BY_HAND = 180;

    /** Days until a page is asked about again: soon when it wasn't in the index, later when it was. */
    private const AGAIN = 21;
    private const AGAIN_SOON = 7;

    private const STEP = 100;
    private const STEP_SECONDS = 60;
    private const LOCK = 'quick-seo:inspect:';
    private const USED = 'google-inspections';

    /** Pages in these states are where they should be: nothing to do about them. */
    private const FINE = [self::INDEXED, 'alternate'];

    public function isOn(): bool
    {
        return Plugin::getInstance()->getSettings()->indexMonitor && Plugin::getInstance()->getGoogle()->isConnected() && Indexing::isAllowed();
    }

    /**
     * Queues asking about pages, when some are due and there's something left of today's number.
     */
    public function queueDue(): int
    {
        if (!$this->isOn()) {
            return 0;
        }
        $queued = 0;
        foreach ($this->sites() as $property => $sites) {
            // One chain of jobs a day for each property.
            if ($this->left($property) > 0 && $this->dueIn($sites, 1) !== [] && Craft::$app->getCache()->add(self::LOCK . sha1($property), true, 20 * 3600)) {
                $this->queueStep($property, 1, Plugin::getInstance()->getGoogle()->delay());
                $queued++;
            }
        }

        return $queued;
    }

    /**
     * Asks about some pages of a property, and queues the next.
     *
     * @return bool Whether there are more to ask about today
     */
    public function step(string $property, int $try = 1, bool $queuesMore = true): bool
    {
        $sites = $this->sites()[$property] ?? [];
        if ($sites === [] || !Plugin::getInstance()->getGoogle()->isConnected()) {
            return false;
        }
        $start = microtime(true);
        $due = $this->dueIn($sites, min(self::STEP, $this->left($property)));
        try {
            foreach ($due as $row) {
                $this->ask($property, (int)$row['siteId'], (int)$row['elementId'], Urls::page((string)$row['uri'], (int)$row['siteId']));
                if (microtime(true) - $start > self::STEP_SECONDS) {
                    break;
                }
            }
        } catch (GoogleException $e) {
            if ($queuesMore && $try < 3 && $e->isShort()) {
                $this->queueStep($property, $try + 1, 600);
            } elseif (!$queuesMore) {
                throw $e;
            }

            return false;
        }
        $hasMore = $due !== [] && $this->left($property) > 0 && $this->dueIn($sites, 1) !== [];
        if ($hasMore && $queuesMore) {
            $this->queueStep($property);
        }

        return $hasMore;
    }

    /**
     * Asks about one page now.
     *
     * @return array{state: string, coverage: string, canonical: ?string, link: ?string, lastCrawl: ?DateTime, date: DateTime}
     * @throws GoogleException
     */
    public function inspect(ElementInterface $element): array
    {
        $property = Plugin::getInstance()->getSearchConsole()->stateOf((int)$element->siteId)['property'] ?? null;
        if ($property === null || $element->uri === null) {
            throw new GoogleException(GoogleException::FORBIDDEN);
        }
        if ($this->left($property, self::BY_HAND) < 1) {
            throw new GoogleException(GoogleException::QUOTA);
        }
        $this->ask($property, (int)$element->siteId, (int)$element->getCanonicalId(), Urls::page($element->uri, (int)$element->siteId));

        return $this->of($element) ?? throw new GoogleException(GoogleException::OTHER);
    }

    /**
     * What Google said last about a page.
     *
     * @return array{state: string, coverage: string, canonical: ?string, link: ?string, lastCrawl: ?DateTime, date: DateTime}|null
     */
    public function of(ElementInterface $element): ?array
    {
        $row = (new Query())->from(Table::GSC_PAGES)->where(['siteId' => $element->siteId, 'elementId' => $element->getCanonicalId()])->one();

        return $row ? self::read($row) : null;
    }

    /**
     * How many pages Google was asked about, and how many of them are in each state.
     *
     * @return array{asked: int, pages: int, indexed: int, states: array<string, int>} `states` leaves out what's fine
     */
    public function counts(int $siteId): array
    {
        $states = array_map(intval(...), $this->pages($siteId)
            ->select(['i.state', 'COUNT(*)'])
            ->innerJoin(['i' => Table::GSC_PAGES], '[[i.elementId]] = [[p.elementId]] AND [[i.siteId]] = [[p.siteId]]')
            ->groupBy(['i.state'])
            ->pairs());
        arsort($states);

        return [
            'asked' => array_sum($states),
            'pages' => (int)$this->pages($siteId)->count(),
            'indexed' => $states[self::INDEXED] ?? 0,
            'states' => array_diff_key($states, array_flip(self::FINE)),
        ];
    }

    /**
     * The pages that aren't in the index and should be.
     *
     * @return array<int, array{elementId: int, elementType: string, title: string, url: string, state: string, coverage: string, canonical: ?string, link: ?string, lastCrawl: ?DateTime, date: DateTime}>
     */
    public function missing(int $siteId, ?string $state = null, int $limit = 50, int $offset = 0): array
    {
        $rows = $this->pages($siteId)
            ->select(['i.*', 'p.elementType', 'p.title', 'p.uri'])
            ->innerJoin(['i' => Table::GSC_PAGES], '[[i.elementId]] = [[p.elementId]] AND [[i.siteId]] = [[p.siteId]]')
            ->andWhere($state !== null ? ['i.state' => $state] : ['not', ['i.state' => self::FINE]])
            ->orderBy(['p.lastmod' => SORT_DESC, 'p.elementId' => SORT_ASC])
            ->limit($limit)
            ->offset($offset)
            ->all();

        return array_map(static fn(array $row): array => [
            'elementId' => (int)$row['elementId'],
            'elementType' => (string)$row['elementType'],
            'title' => (string)$row['title'],
            'url' => Urls::page((string)$row['uri'], $siteId),
        ] + self::read($row), $rows);
    }

    /**
     * A state in a few words, and what to do about it.
     *
     * @return array{label: string, text: string}
     */
    public static function explain(string $state, string $coverage = ''): array
    {
        [$label, $text] = match ($state) {
            self::INDEXED => [Craft::t('quick-seo', 'In Google’s index'), Craft::t('quick-seo', 'Google can show this page.')],
            'unknown' => [Craft::t('quick-seo', 'Not known to Google'), Craft::t('quick-seo', 'Google never came across this address. Link to it from other pages, and check that it’s in the sitemap.')],
            'discovered' => [Craft::t('quick-seo', 'Known, but not visited yet'), Craft::t('quick-seo', 'Google knows the address and hasn’t opened it. New pages often take a while. Links from other pages help.')],
            'crawled' => [Craft::t('quick-seo', 'Visited, but left out'), Craft::t('quick-seo', 'Google read the page and chose not to include it. Often it says too little, or much the same as another page.')],
            'duplicate' => [Craft::t('quick-seo', 'Seen as a copy'), Craft::t('quick-seo', 'Google takes this page for a copy of another one and shows that instead. Make them differ, or point to the main one with a canonical URL.')],
            'alternate' => [Craft::t('quick-seo', 'Points to another page'), Craft::t('quick-seo', 'The page’s canonical URL is another page, which Google shows instead. That’s how it should be.')],
            'redirect' => [Craft::t('quick-seo', 'Leads elsewhere'), Craft::t('quick-seo', 'Google was sent on to another address when it opened the page. Check the redirects for it.')],
            'noindex' => [Craft::t('quick-seo', 'Hidden from search'), Craft::t('quick-seo', 'The page told Google to leave it out when Google was last there. If that has changed, wait for the next visit.')],
            'robots' => [Craft::t('quick-seo', 'Closed off by robots.txt'), Craft::t('quick-seo', 'A rule in robots.txt keeps Google from opening the page.')],
            'missing' => [Craft::t('quick-seo', 'Not found (404)'), Craft::t('quick-seo', 'There was no page at this address when Google was last there. If there is one now, wait for the next visit.')],
            'empty' => [Craft::t('quick-seo', 'Looks empty'), Craft::t('quick-seo', 'The page opens, but to Google it looks like one that says “not found”. Give it more to say.')],
            'server' => [Craft::t('quick-seo', 'Server error'), Craft::t('quick-seo', 'Your site gave an error when Google opened the page. Look for it in Craft’s log.')],
            'denied' => [Craft::t('quick-seo', 'No access'), Craft::t('quick-seo', 'Google wasn’t let in. A password, a firewall or a bot check can be the reason.')],
            default => [$coverage !== '' ? $coverage : Craft::t('quick-seo', 'Not in the index'), Craft::t('quick-seo', 'This is what Google calls it. Open the page in Search Console for more.')],
        };

        return ['label' => $label, 'text' => $text];
    }

    /**
     * Whether there's nothing to do about a page in this state.
     */
    public static function isFine(string $state): bool
    {
        return in_array($state, self::FINE, true);
    }

    /**
     * The state that an answer from Google means.
     *
     * @param array<string, mixed> $status `indexStatusResult`
     */
    public static function stateOf(array $status): string
    {
        $is = static fn(string $key): string => (string)($status[$key] ?? '');
        $coverage = mb_strtolower($is('coverageState'));

        return match (true) {
            $is('verdict') === 'PASS' => self::INDEXED,
            $is('robotsTxtState') === 'DISALLOWED', $is('pageFetchState') === 'BLOCKED_ROBOTS_TXT' => 'robots',
            in_array($is('indexingState'), ['BLOCKED_BY_META_TAG', 'BLOCKED_BY_HTTP_HEADER'], true) => 'noindex',
            $is('pageFetchState') === 'NOT_FOUND' => 'missing',
            $is('pageFetchState') === 'SOFT_404' => 'empty',
            in_array($is('pageFetchState'), ['SERVER_ERROR', 'INTERNAL_CRAWL_ERROR'], true) => 'server',
            in_array($is('pageFetchState'), ['ACCESS_DENIED', 'ACCESS_FORBIDDEN', 'BLOCKED_4XX'], true) => 'denied',
            $is('pageFetchState') === 'REDIRECT_ERROR' => 'redirect',
            default => (require dirname(__DIR__) . '/data/index-states.php')[$coverage] ?? 'other',
        };
    }

    private function ask(string $property, int $siteId, int $elementId, string $url): void
    {
        $this->noteUse($property);
        $answer = Plugin::getInstance()->getGoogle()->request('POST', self::API, [
            'inspectionUrl' => Urls::encode($url),
            'siteUrl' => $property,
            // The reasons are compared with a list, so they have to be in one language.
            'languageCode' => 'en-US',
        ]);
        $result = is_array($answer['inspectionResult'] ?? null) ? $answer['inspectionResult'] : [];
        $status = is_array($result['indexStatusResult'] ?? null) ? $result['indexStatusResult'] : [];
        if ($status === []) {
            throw new GoogleException(GoogleException::OTHER, 'An inspection without a result');
        }
        $link = (string)($result['inspectionResultLink'] ?? '');
        Db::upsert(Table::GSC_PAGES, [
            'siteId' => $siteId,
            'elementId' => $elementId,
            'state' => self::stateOf($status),
            'coverage' => mb_substr((string)($status['coverageState'] ?? ''), 0, 250),
            'googleCanonical' => isset($status['googleCanonical']) ? mb_substr((string)$status['googleCanonical'], 0, 2000) : null,
            'link' => preg_match('#^https://search\.google\.com/#', $link) ? $link : null,
            'lastCrawl' => Db::prepareDateForDb(self::date($status['lastCrawlTime'] ?? null)),
            'dateInspected' => Db::prepareDateForDb(new DateTime()),
        ]);
    }

    /**
     * The pages to ask about next: new ones, then those that are longest ago.
     *
     * @param Site[] $sites
     * @return array<int, array<string, mixed>>
     */
    private function dueIn(array $sites, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }
        $ago = static fn(int $days): string => (string)Db::prepareDateForDb(new DateTime("-$days days"));

        return $this->pages(array_map(static fn(Site $site): int => (int)$site->id, $sites))
            ->select(['p.siteId', 'p.elementId', 'p.uri'])
            ->leftJoin(['i' => Table::GSC_PAGES], '[[i.elementId]] = [[p.elementId]] AND [[i.siteId]] = [[p.siteId]]')
            ->andWhere(['or',
                ['i.id' => null],
                ['<', 'i.dateInspected', $ago(self::AGAIN)],
                ['and', ['not', ['i.state' => self::FINE]], ['<', 'i.dateInspected', $ago(self::AGAIN_SOON)]],
            ])
            ->orderBy(['i.dateInspected' => SORT_ASC, 'p.lastmod' => SORT_DESC, 'p.elementId' => SORT_ASC])
            ->limit($limit)
            ->all();
    }

    /**
     * The pages that should be in the index.
     *
     * @param int|int[] $siteId
     * @return Query<array-key, array<string, mixed>>
     */
    private function pages(int|array $siteId): Query
    {
        $now = Db::prepareDateForDb(new DateTime());

        return (new Query())
            ->from(['p' => Table::PAGES])
            ->where(['p.siteId' => $siteId, 'p.noindex' => false, 'p.isCopy' => false])
            ->andWhere(['or', ['p.liveFrom' => null], ['<=', 'p.liveFrom', $now]])
            ->andWhere(['or', ['p.liveUntil' => null], ['>', 'p.liveUntil', $now]]);
    }

    /**
     * The sites of each property that fits them.
     *
     * @return array<string, Site[]>
     */
    private function sites(): array
    {
        $sites = [];
        foreach ((new Query())->select(['siteId', 'property'])->from(Table::GSC_SITES)->pairs() as $siteId => $property) {
            $site = Craft::$app->getSites()->getSiteById((int)$siteId);
            if ($site !== null && SearchConsole::covers((string)$property, $site)) {
                $sites[(string)$property][] = $site;
            }
        }

        return $sites;
    }

    /**
     * How many pages Google is asked about in a day by itself.
     */
    public function aDay(): int
    {
        return min(self::A_DAY, Plugin::getInstance()->getGoogle()->inspections());
    }

    /**
     * How many pages can still be asked about today.
     */
    private function left(string $property, int $more = 0): int
    {
        return max(0, $this->aDay() + $more - ($this->used()[sha1($property)] ?? 0));
    }

    /**
     * @return array<string, int>
     */
    private function used(): array
    {
        $used = State::get(self::USED);

        return is_array($used) && ($used['day'] ?? null) === self::today() ? (array)$used['numbers'] : [];
    }

    private function noteUse(string $property): void
    {
        $used = $this->used();
        $used[sha1($property)] = ($used[sha1($property)] ?? 0) + 1;
        State::set(self::USED, ['day' => self::today(), 'numbers' => $used]);
    }

    /**
     * The day Google's limits are for.
     */
    private static function today(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('America/Los_Angeles')))->format('Y-m-d');
    }

    private function queueStep(string $property, int $try = 1, int $delay = 0): void
    {
        Compat::queue('inspectPages', ['property' => $property, 'try' => $try], Craft::t('quick-seo', 'Asking Google which pages it knows'), $delay);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{state: string, coverage: string, canonical: ?string, link: ?string, lastCrawl: ?DateTime, date: DateTime}
     */
    private static function read(array $row): array
    {
        return [
            'state' => (string)$row['state'],
            'coverage' => (string)$row['coverage'],
            'canonical' => $row['googleCanonical'] !== null ? (string)$row['googleCanonical'] : null,
            'link' => $row['link'] !== null ? (string)$row['link'] : null,
            'lastCrawl' => self::date($row['lastCrawl']),
            'date' => self::date($row['dateInspected']) ?? new DateTime(),
        ];
    }

    private static function date(mixed $value): ?DateTime
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            // Google has more digits after the second than PHP takes.
            return new DateTime((string)preg_replace('/\.\d+/', '', $value), new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }
}
