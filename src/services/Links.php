<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use craft\models\Site;
use DateTime;
use wedevstudios\quickseo\analysis\Language;
use wedevstudios\quickseo\analysis\Phrase;
use wedevstudios\quickseo\analysis\Structure;
use wedevstudios\quickseo\analysis\Words;
use wedevstudios\quickseo\audit\Probe;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\helpers\Text;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;
use yii\db\Expression;

/**
 * Which page links where. Links in the elements' fields are noted whenever a page changes; those that templates add,
 * such as menus and listings, when an audit sees the page.
 */
class Links extends Component
{
    /** What's known about an address: nothing yet, a page of the site, there, there after a redirect, gone, or unclear. */
    public const FRESH = 'new';
    public const PAGE = 'page';
    public const FINE = 'ok';
    public const MOVED = 'moved';
    public const BROKEN = 'broken';
    public const UNSURE = 'unsure';

    /** From this many pages on, a page has enough links. One that's on every page is noted for one more, itself. */
    private const SOURCES = 5;

    private const MAX_LINKS = 1000;
    private const MAX_URL = 2000;

    /** How many pages are compared for suggestions, and how many are made. */
    private const COMPARED = 3000;
    private const SUGGESTIONS = 5;
    private const FOUND = 25;

    /** @var array<string, array{site: Site, path: string, query: string}|null> */
    private array $places = [];

    /**
     * Notes what the content of a page links to.
     *
     * @param string[] $links As they're written: addresses, or Craft's references to elements
     */
    public function index(ElementInterface $element, array $links): void
    {
        $siteId = (int)$element->siteId;
        $ids = array_values($this->addresses($siteId, $links, Urls::page((string)$element->uri, $siteId)));
        $where = ['elementId' => $element->id, 'siteId' => $siteId, 'inContent' => true];
        $before = array_map(intval(...), (new Query())->select(['addressId'])->from(Table::LINKS)->where($where)->column());
        $gone = array_diff($before, $ids);
        if ($gone !== []) {
            Db::delete(Table::LINKS, $where + ['addressId' => $gone]);
        }
        $this->insert(array_map(static fn(int $id): array => [$siteId, (int)$element->id, null, $id, true, null], array_diff($ids, $before)));
    }

    /**
     * Forgets the links of a page that's gone.
     */
    public function forget(int $elementId, int $siteId): void
    {
        Db::delete(Table::LINKS, ['elementId' => $elementId, 'siteId' => $siteId]);
    }

    /**
     * Notes the links that an audit saw on a page.
     *
     * @param int|null $elementId The page's element
     * @param int|null $fromId Or its address, when it has none
     * @param string[] $links
     */
    public function see(int $auditId, int $siteId, ?int $elementId, ?int $fromId, array $links, string $url): void
    {
        $source = ['elementId' => $elementId, 'fromId' => $fromId, 'siteId' => $siteId];
        Db::delete(Table::LINKS, $source + ['inContent' => false]);
        $ids = array_values($this->addresses($siteId, array_slice($links, 0, self::MAX_LINKS), $url));
        if ($ids === []) {
            return;
        }
        // MySQL works from left to right, so the audit comes last.
        Craft::$app->getDb()->createCommand()->update(Table::ADDRESSES, [
            'pages' => new Expression('CASE WHEN [[auditId]] = :audit THEN [[pages]] + 1 ELSE 1 END', [':audit' => $auditId]),
            'auditId' => $auditId,
        ], ['id' => $ids])->execute();
        $inContent = $elementId !== null ? array_map(intval(...), (new Query())->select(['addressId'])->from(Table::LINKS)->where($source + ['inContent' => true])->column()) : [];
        $new = (new Query())->select(['id'])->from(Table::ADDRESSES)->where(['id' => array_diff($ids, $inContent)])->andWhere(['<=', 'pages', self::SOURCES + 1])->column();
        $this->insert(array_map(static fn(mixed $id): array => [$siteId, $elementId, $fromId, (int)$id, false, $auditId], $new));
    }

    /**
     * The rows of some addresses, which are added when they're new.
     *
     * @param string[] $links
     * @param string $base The address of the page they're on
     * @return array<string, int> IDs by the address's hash
     */
    public function addresses(int $forSiteId, array $links, string $base): array
    {
        $wanted = $this->identify($links, $base, $forSiteId);
        $known = [];
        foreach (array_chunk(array_keys($wanted), 200) as $hashes) {
            $known += $this->known($forSiteId, $hashes);
        }
        $missing = array_diff_key($wanted, $known);
        if ($missing === []) {
            return $known;
        }
        foreach ($missing as $hash => $address) {
            // Two jobs can meet the same address at once.
            Db::upsert(Table::ADDRESSES, ['forSiteId' => $forSiteId, 'hash' => $hash] + $address, ['url' => $address['url']]);
        }

        return $known + $this->known($forSiteId, array_keys($missing));
    }

    /**
     * What each link leads to. Several ways to write the address of a page are the same.
     *
     * @param string[] $links
     * @return array<string, array{url: string, host: string, siteId: ?int, elementId: ?int, state: string}> By hash
     */
    private function identify(array $links, string $base, int $siteId): array
    {
        $urls = $places = $references = [];
        foreach ($links as $link) {
            if (preg_match('/^\{[\w\\\\-]+:(\d+)(?:@(\w+))?/', $link, $match)) {
                $references[(int)($this->siteOf($match[2] ?? '')->id ?? $siteId)][] = (int)$match[1];
                continue;
            }
            $url = Probe::join($base, $link);
            if ($url === null || strlen($url) > self::MAX_URL) {
                continue;
            }
            $place = $this->locate($url);
            if ($place === null) {
                $urls[$url] = null;
                continue;
            }
            $uri = trim($place['path'], '/');
            $urls[$url] = [(int)$place['site']->id, $uri === '' ? Element::HOMEPAGE_URI : $uri];
            $places[$urls[$url][0]][] = $urls[$url][1];
        }

        $found = [];
        $add = static function(array $page) use (&$found): void {
            $url = Urls::page((string)$page['uri'], (int)$page['siteId']);
            $found[sha1("page:$page[elementId]:$page[siteId]")] = ['url' => $url, 'host' => self::host($url), 'siteId' => (int)$page['siteId'], 'elementId' => (int)$page['elementId'], 'state' => self::PAGE];
        };
        foreach ($references as $id => $elementIds) {
            foreach ($this->pages()->andWhere(['siteId' => $id, 'elementId' => array_unique($elementIds)])->all() as $page) {
                $add($page);
            }
        }
        $pages = [];
        foreach ($places as $id => $uris) {
            foreach (array_chunk(array_values(array_unique($uris)), 200) as $some) {
                foreach ($this->pages()->andWhere(['siteId' => $id, 'uri' => $some])->all() as $page) {
                    $pages["$id " . mb_strtolower((string)$page['uri'])] = $page;
                }
            }
        }
        foreach ($urls as $url => $place) {
            $page = $place !== null && !self::isPaged((string)$url) ? $pages["$place[0] " . mb_strtolower($place[1])] ?? null : null;
            if ($page !== null) {
                $add($page);
            } else {
                $found[sha1((string)$url)] = ['url' => (string)$url, 'host' => self::host((string)$url), 'siteId' => $place[0] ?? null, 'elementId' => null, 'state' => self::FRESH];
            }
        }

        return $found;
    }

    /**
     * How many pages link to a page, and which ones do in their text.
     *
     * @return array{pages: array<int, array<string, mixed>>, total: int, isInTemplates: bool} Rows of the page index
     */
    public function to(ElementInterface $element, int $limit = 20): array
    {
        $links = (new Query())
            ->from(['l' => Table::LINKS])
            ->innerJoin(['a' => Table::ADDRESSES], '[[a.id]] = [[l.addressId]]')
            ->where(['a.elementId' => $element->getCanonicalId(), 'a.siteId' => $element->siteId])
            ->andWhere(['or', ['l.elementId' => null], ['not', ['l.elementId' => $element->getCanonicalId()]]]);
        $rows = $this->pages('p')
            ->select(['p.elementId', 'p.siteId', 'p.elementType', 'p.uri', 'p.source'])
            ->andWhere(['exists', (clone $links)->andWhere(['l.inContent' => true])->andWhere('[[l.elementId]] = [[p.elementId]] AND [[l.siteId]] = [[p.siteId]]')])
            ->orderBy(['p.lastmod' => SORT_DESC, 'p.elementId' => SORT_ASC]);

        return [
            'total' => (int)$rows->count(),
            'pages' => $rows->limit($limit)->all(),
            'isInTemplates' => (clone $links)->andWhere(['l.inContent' => false])->exists(),
        ];
    }

    /**
     * Some of the pages that have a link, by the link's ID.
     *
     * @param int[] $ids
     * @param string[]|null $sources Only pages of these; null for all
     * @return array<int, array<int, array<string, mixed>>> Rows of the page index
     */
    public function pagesWith(array $ids, int $siteId, ?array $sources = null): array
    {
        $rows = $this->pages('p')
            ->select(['l.addressId', 'p.elementId', 'p.elementType'])
            ->distinct()
            ->innerJoin(['l' => Table::LINKS], '[[l.elementId]] = [[p.elementId]] AND [[l.siteId]] = [[p.siteId]]')
            ->andWhere(['l.addressId' => $ids, 'l.siteId' => $siteId])
            ->andFilterWhere(['p.source' => $sources])
            ->orderBy(['l.addressId' => SORT_ASC, 'p.elementId' => SORT_ASC])
            ->limit(5000)
            ->all();
        $pages = [];
        foreach ($rows as $row) {
            if (count($pages[(int)$row['addressId']] ?? []) < self::SOURCES) {
                $pages[(int)$row['addressId']][] = $row;
            }
        }

        return $sources === [] ? [] : $pages;
    }

    /**
     * The pages that the fewest others link to; null as long as no audit has seen all pages.
     *
     * @param string[]|null $sources
     * @return array<int, array<string, mixed>>|null Rows of the page index with the number of pages in `to`
     */
    public function fewest(int $siteId, ?array $sources = null, int $limit = 10): ?array
    {
        $audit = Plugin::getInstance()->getAudits()->last($siteId);
        if ($audit === null || !$audit['isComplete']) {
            return null;
        }
        if ($sources === []) {
            return [];
        }
        // Links in templates are only noted for some of their pages, which is enough to tell few from many.
        $number = new Expression('COUNT(DISTINCT [[l.elementId]]) + COUNT(DISTINCT [[l.fromId]])');
        $counts = (new Query())
            ->select(['a.elementId', 'to' => $number])
            ->from(['a' => Table::ADDRESSES])
            ->innerJoin(['l' => Table::LINKS], '[[l.addressId]] = [[a.id]]')
            ->where(['a.siteId' => $siteId])
            ->andWhere(['or', ['l.elementId' => null], '[[l.elementId]] <> [[a.elementId]]'])
            ->groupBy(['a.elementId']);

        return $this->pages('p')
            ->select(['p.elementId', 'p.elementType', 'p.uri', 'p.title', 'to' => new Expression('COALESCE([[c.to]], 0)')])
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[p.elementId]]')
            ->leftJoin(['c' => $counts], '[[c.elementId]] = [[p.elementId]]')
            ->andWhere(['p.siteId' => $siteId, 'p.noindex' => false, 'p.isCopy' => false])
            ->andWhere(['not', ['p.uri' => Element::HOMEPAGE_URI]])
            ->andWhere(['<', 'e.dateCreated', $audit['date']])
            ->andWhere(['or', ['c.to' => null], ['<', 'c.to', self::SOURCES]])
            ->andFilterWhere(['p.source' => $sources])
            ->orderBy([new Expression('COALESCE([[c.to]], 0)'), 'p.lastmod' => SORT_DESC, 'p.elementId' => SORT_ASC])
            ->limit($limit)
            ->all();
    }

    /**
     * Whether somebody said what a page is about.
     */
    public function hasKeywords(ElementInterface $element): bool
    {
        return $this->pages()->andWhere(['elementId' => $element->getCanonicalId(), 'siteId' => $element->siteId])->andWhere(['not', ['keywords' => null]])->andWhere(['not', ['keywords' => '']])->exists();
    }

    /**
     * The pages of a site that no other page links to, in its text or through a menu or listing. There's one answer to
     * this everywhere; null as long as no audit has seen all pages.
     *
     * @return Query<array-key, array<string, mixed>>|null
     */
    public function lonely(int $siteId): ?Query
    {
        $audit = Plugin::getInstance()->getAudits()->last($siteId);
        if ($audit === null || !$audit['isComplete']) {
            return null;
        }

        return $this->pages('p')
            ->select(['p.elementId', 'p.siteId', 'p.elementType', 'p.uri', 'p.source', 'p.title'])
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[p.elementId]]')
            ->andWhere(['p.siteId' => $siteId, 'p.noindex' => false, 'p.isCopy' => false])
            ->andWhere(['not', ['p.uri' => Element::HOMEPAGE_URI]])
            // What's newer may already be in a listing that no audit has seen since.
            ->andWhere(['<', 'e.dateCreated', $audit['date']])
            ->andWhere(['or', ['p.liveFrom' => null], ['<', 'p.liveFrom', $audit['date']]])
            ->andWhere(['not exists', (new Query())
                ->select([new Expression('1')])
                ->from(['a' => Table::ADDRESSES])
                ->innerJoin(['l' => Table::LINKS], '[[l.addressId]] = [[a.id]]')
                ->where('[[a.elementId]] = [[p.elementId]] AND [[a.siteId]] = [[p.siteId]]')
                ->andWhere(['or', ['l.elementId' => null], '[[l.elementId]] <> [[p.elementId]]']), ])
            ->orderBy(['p.lastmod' => SORT_DESC, 'p.elementId' => SORT_ASC]);
    }

    /**
     * Pages that could link to this one: those that mention its focus keywords, or else its name, without a link.
     *
     * @return array<int, array{row: array<string, mixed>, passage: string, phrase: string}>
     */
    public function mentions(ElementInterface $element, int $limit = self::SUGGESTIONS): array
    {
        $siteId = (int)$element->siteId;
        $id = (int)$element->getCanonicalId();
        $own = $this->pages()->andWhere(['elementId' => $id, 'siteId' => $siteId])->one();
        $phrases = array_filter(explode("\n", (string)($own['keywords'] ?? ''))) ?: [trim((string)$element->title)];
        $linking = array_map(intval(...), (new Query())
            ->select(['l.elementId'])
            ->from(['l' => Table::LINKS])
            ->innerJoin(['a' => Table::ADDRESSES], '[[a.id]] = [[l.addressId]]')
            ->where(['a.elementId' => $id, 'a.siteId' => $siteId, 'l.inContent' => true])
            ->andWhere(['not', ['l.elementId' => null]])
            ->column());
        $types = (new Query())->select(['elementType'])->distinct()->from(Table::PAGES)->where(['siteId' => $siteId])->column();
        $language = Language::of((string)$element->getSite()->language);
        $found = [];
        foreach ($phrases as $text) {
            $words = trim((string)preg_replace('/["*:|]+/u', ' ', $text));
            if (mb_strlen($words) < 3) {
                continue;
            }
            foreach ($types as $type) {
                if (!is_subclass_of($type, ElementInterface::class)) {
                    continue;
                }
                $candidates = $type::find()->siteId($siteId)->search("\"$words\"")->uri(':notempty:')->limit(self::FOUND)->all();
                $rows = array_column($this->pages()->andWhere(['siteId' => $siteId, 'elementId' => array_column($candidates, 'id'), 'noindex' => false])->all(), null, 'elementId');
                foreach ($candidates as $candidate) {
                    $row = $rows[$candidate->id] ?? null;
                    if ($row === null || (int)$candidate->id === $id || in_array((int)$candidate->id, $linking, true) || isset($found[$candidate->id])) {
                        continue;
                    }
                    $passage = self::passage(Plugin::getInstance()->getAnalysis()->read($candidate), new Phrase($text, $language->forms()), $language);
                    if ($passage !== null) {
                        $found[$candidate->id] = ['row' => $row, 'passage' => $passage, 'phrase' => $text];
                    }
                    if (count($found) >= $limit) {
                        return array_values($found);
                    }
                }
            }
        }

        return array_values($found);
    }

    /**
     * Pages that this one could link to: those whose focus keywords are in its text, and that it doesn't link to yet.
     *
     * @return array<int, array{row: array<string, mixed>, passage: string, phrase: string}>
     */
    public function targets(ElementInterface $element, int $limit = self::SUGGESTIONS): array
    {
        $siteId = (int)$element->siteId;
        $structure = Plugin::getInstance()->getAnalysis()->read($element);
        $language = Language::of((string)$element->getSite()->language);
        $tokens = Words::tokens($structure->text());
        if ($tokens === []) {
            return [];
        }
        $linked = array_column($this->identify(array_values($structure->internalLinks), Urls::page((string)$element->uri, $siteId), $siteId), 'elementId');
        $rows = $this->pages()
            ->andWhere(['siteId' => $siteId, 'noindex' => false, 'isCopy' => false])
            ->andWhere(['not', ['keywords' => null]])
            ->andWhere(['not', ['elementId' => [(int)$element->getCanonicalId(), ...array_filter($linked)]]])
            ->orderBy(['lastmod' => SORT_DESC, 'elementId' => SORT_ASC])
            ->limit(self::COMPARED);
        $found = [];
        foreach ($rows->all() as $row) {
            foreach (explode("\n", (string)$row['keywords']) as $text) {
                // Most phrases don't have a single word in common with the text, and other forms begin alike.
                $phrase = new Phrase($text, $language->forms());
                if (($language->forms() === [] && array_diff($phrase->tokens, $tokens) !== []) || $phrase->countIn($tokens) === 0) {
                    continue;
                }
                $passage = self::passage($structure, $phrase, $language);
                if ($passage !== null) {
                    $found[] = ['row' => $row, 'passage' => $passage, 'phrase' => $text];
                    break;
                }
            }
            if (count($found) >= $limit) {
                break;
            }
        }

        return $found;
    }

    /**
     * Forgets addresses that nothing links to any more.
     */
    public function tidy(int $siteId, int $auditId): void
    {
        Db::delete(Table::LINKS, ['and', ['siteId' => $siteId, 'inContent' => false], ['not', ['auditId' => $auditId]]]);
        Db::delete(Table::ADDRESSES, ['and',
            ['forSiteId' => $siteId],
            ['or', ['auditId' => null], ['not', ['auditId' => $auditId]]],
            ['not', ['id' => (new Query())->select(['addressId'])->from(Table::LINKS)->where(['siteId' => $siteId])]],
        ]);
        // Those that are only in a field, which no page shows.
        Db::update(Table::ADDRESSES, ['auditId' => null, 'pages' => 0], ['and', ['forSiteId' => $siteId], ['not', ['auditId' => $auditId]]], [], false);
    }

    /**
     * After a site was saved.
     */
    public function forgetSites(): void
    {
        $this->places = [];
    }

    /**
     * Whether an address is a later page of a listing.
     */
    public static function isPaged(string $url): bool
    {
        return (PublicPages::locate($url)['page'] ?? 1) > 1;
    }

    /**
     * The sentence that has a phrase.
     */
    private static function passage(Structure $structure, Phrase $phrase, Language $language): ?string
    {
        foreach ($structure->blocks as $block) {
            if ($block['kind'] === 'heading' || $phrase->countIn(Words::tokens($block['text'])) === 0) {
                continue;
            }
            foreach (Words::sentences($block['text'], $language) as $sentence) {
                if ($phrase->countIn(Words::tokens($sentence)) > 0) {
                    return Text::truncate($sentence, 220);
                }
            }
        }

        return null;
    }

    /**
     * Pages that visitors can open now.
     *
     * @return Query<array-key, array<string, mixed>>
     */
    private function pages(string $alias = 'p'): Query
    {
        $now = Db::prepareDateForDb(new DateTime());

        return (new Query())
            ->from([$alias => Table::PAGES])
            ->where(['or', ["$alias.liveFrom" => null], ['<=', "$alias.liveFrom", $now]])
            ->andWhere(['or', ["$alias.liveUntil" => null], ['>', "$alias.liveUntil", $now]]);
    }

    /**
     * @return array{site: Site, path: string, query: string}|null
     */
    private function locate(string $url): ?array
    {
        if (count($this->places) > 5000) {
            $this->places = [];
        }

        return array_key_exists($url, $this->places) ? $this->places[$url] : $this->places[$url] = Addresses::within($url);
    }

    private function siteOf(string $name): ?Site
    {
        $sites = Craft::$app->getSites();

        return match (true) {
            $name === '' => null,
            ctype_digit($name) => $sites->getSiteById((int)$name),
            default => $sites->getSiteByHandle($name),
        };
    }

    /**
     * @param string[] $hashes
     * @return array<string, int>
     */
    private function known(int $forSiteId, array $hashes): array
    {
        return array_map(intval(...), (new Query())->select(['hash', 'id'])->from(Table::ADDRESSES)->where(['forSiteId' => $forSiteId, 'hash' => $hashes])->pairs());
    }

    /**
     * @param array<int, array<int, mixed>> $rows
     */
    private function insert(array $rows): void
    {
        if ($rows !== []) {
            Db::batchInsert(Table::LINKS, ['siteId', 'elementId', 'fromId', 'addressId', 'inContent', 'auditId'], array_values($rows));
        }
    }

    private static function host(string $url): string
    {
        return mb_substr(strtolower((string)parse_url($url, PHP_URL_HOST)), 0, 255);
    }
}
