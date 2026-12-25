<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\models\Site;
use craft\web\View;
use DateInterval;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\elements\Asset;
use wedevstudios\quickseo\events\RegisterSitemapPagesEvent;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Hosts;
use wedevstudios\quickseo\helpers\Text;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\models\SeoValue;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\schema\Subject;
use wedevstudios\quickseo\sitemap\PageImages;
use wedevstudios\quickseo\sitemap\Xml;

/**
 * The sitemaps: one index for every host, and files with the pages of each section, category group and product
 * type of each of its sites.
 *
 * Which pages go into which file comes from the page index, so a site with a hundred thousand of them needs one
 * query. The rows of a file are then checked against what is stored for each page now, so a page that was just
 * hidden is never listed, even when the queue hasn't caught up.
 *
 * @phpstan-type File array{name: string, url: string, siteId: int, kind: string, label: string, sources: string[], from: int, to: int, count: int, lastmod: ?string}
 */
class Sitemaps extends Component
{
    /** For pages that no element stands for. */
    public const EVENT_REGISTER_PAGES = 'registerPages';

    /** Search engines take 50,000, but smaller files are quicker to make and to fetch again. */
    public const PER_FILE = 2000;

    /** File names, without `.xml`. Handles have no hyphens, so the parts can't be mixed up. */
    public const NAME = 'sitemap-\w+-(?:(?:pages|entries-\w+|categories-\w+|products-\w+|others-\w+)-\d+|news)';

    /** Google News only takes articles of the last two days, a thousand at most. */
    private const NEWS_DAYS = 2;
    private const NEWS_LIMIT = 1000;

    /** For what no event tells about, such as a folder of images that got another name. */
    private const LIFETIME = 86400;
    private const IMAGES_TAG = 'quick-seo:sitemap:images';

    /** How long one job may make files, in seconds, before it leaves the rest to the next. */
    private const JOB_TIME = 60;

    /** @var array<int, array<string, mixed>|null> Where images that are being saved were */
    private array $addresses = [];

    /**
     * The sitemaps of a host, for the site it was asked on.
     *
     * @return array<int, File>
     */
    public function files(Site $site): array
    {
        $sources = $this->sources();

        // Names are in the language of whoever looks, so they can't be in the cache.
        return array_map(static fn(array $file): array => ['label' => match ($file['kind']) {
            'pages' => Craft::t('quick-seo', 'Single pages'),
            'news' => Craft::t('quick-seo', 'News of the last two days'),
            default => $sources[$file['sources'][0]][2] ?? explode(':', $file['sources'][0], 2)[1],
        }] + $file, array_merge(...array_map($this->siteFiles(...), Hosts::sites($site))));
    }

    /**
     * Where the index of a site's host is.
     */
    public function indexUrl(Site $site): string
    {
        return Hosts::root($site) . 'sitemap.xml';
    }

    public function index(Site $site): string
    {
        return Xml::index(array_merge(...array_map($this->siteFiles(...), Hosts::sites($site))), $this->stylesUrl($site));
    }

    /**
     * One file; null when there is none by that name on the site's host.
     */
    public function file(Site $site, string $name): ?string
    {
        foreach (Hosts::sites($site) as $other) {
            if (str_starts_with($name, "sitemap-$other->handle-")) {
                foreach ($this->siteFiles($other) as $file) {
                    if ($file['name'] === $name) {
                        return $this->xml($file);
                    }
                }
                // Whoever fetches the news now and then finds an empty list, not an error.
                if ($name === "sitemap-$other->handle-news" && $this->newsTypes($other) !== []) {
                    return Xml::pages([], $this->stylesUrl($other));
                }
            }
        }

        return null;
    }

    /**
     * The pages of a site that changed last, by what they belong to: those anyone can see and search engines may list.
     *
     * @param int $each How many of each section, category group and product type
     * @param int $limit How many in all
     * @return array<string, array<int, array{title: string, url: string, description: string}>> By name; pages of their
     * own have none
     */
    public function newest(Site $site, int $each, int $limit): array
    {
        $numbered = $this->open((new Query())->from(['p' => Table::PAGES]), (int)$site->id)
            ->select(['p.elementId', 'number' => 'ROW_NUMBER() OVER (PARTITION BY [[p.source]] ORDER BY [[p.lastmod]] DESC, [[p.elementId]] DESC)']);
        $ids = (new Query())->select(['n.elementId'])->from(['n' => $numbered])->where(['<=', 'n.number', $each])->orderBy(['n.number' => SORT_ASC, 'n.elementId' => SORT_ASC])->limit($limit)->column();
        $rows = $this->listed($site, $this->rows((int)$site->id)
            ->addSelect(['p.description', 'p.descriptionSource'])
            ->andWhere(['p.elementId' => $ids])
            ->orderBy(['p.lastmod' => SORT_DESC, 'p.elementId' => SORT_DESC])
            ->all());
        $sources = $this->sources();
        $groups = ['' => []] + array_fill_keys(array_column(array_filter($sources, static fn(array $source): bool => $source[0] !== 'pages'), 2), []);
        foreach ($rows as $row) {
            [$kind, , $label] = $sources[(string)$row['source']] ?? ['others', '', Craft::t('quick-seo', 'Other pages')];
            $page = [
                'title' => (string)$row['title'],
                'url' => Urls::page((string)$row['uri'], (int)$site->id),
                'description' => $row['descriptionSource'] !== 'none' ? (string)$row['description'] : '',
            ];
            if ($row['uri'] === Element::HOMEPAGE_URI) {
                array_unshift($groups[''], $page);
            } else {
                $groups[$kind === 'pages' ? '' : $label][] = $page;
            }
        }

        return array_filter($groups);
    }

    /**
     * Remembers something made from a site's pages until one of them changes.
     *
     * @param callable(): string $make
     */
    public function keep(Site $site, string $key, callable $make): string
    {
        return Plugin::getInstance()->getCaches()->keep(
            "$key:$site->id:" . md5(Hosts::root($site)),
            fn(): array => [$make(), $this->lifetime($site)],
            [self::tag("site:$site->id")],
        );
    }

    /**
     * Makes what's being cached with a host's files in it as short-lived as they are.
     */
    public function dependOn(Site $site): void
    {
        foreach (Hosts::sites($site) as $other) {
            Compat::dependOn([Caches::TAG, self::IMAGES_TAG, self::tag("site:$other->id")], new DateTime("+{$this->lifetime($other)} seconds"));
        }
    }

    /**
     * Forgets the files that show some places, on every site: pages also name their versions in other languages.
     *
     * @param array<int, array{int, string}> $places Site IDs and sources
     */
    public function invalidate(array $places): void
    {
        if ($places === []) {
            return;
        }
        $tags = [];
        foreach ($places as [$siteId, $source]) {
            $tags["site:$siteId"] = self::tag("site:$siteId");
            $tags[$source] = self::tag($source);
        }
        Compat::invalidateTags(array_values($tags));
        foreach (array_unique(array_column($places, 0)) as $siteId) {
            $this->queueBuild($siteId);
        }
    }

    /**
     * Notes that an image is being saved or was changed. When it got another address or was deleted, the files
     * with images are forgotten.
     */
    public function noteAsset(ElementInterface $element, bool $isDone): void
    {
        if (!$element instanceof Asset || $element->id === null || $element->kind !== 'image') {
            return;
        }
        $address = (new Query())->select(['folderId', 'filename', 'dateModified'])->from(CraftTable::ASSETS)->where(['id' => $element->id])->one() ?: null;
        if (!$isDone) {
            $this->addresses[$element->id] ??= $address;
        } elseif ($element->trashed || (isset($this->addresses[$element->id]) && $this->addresses[$element->id] !== $address)) {
            Compat::invalidateTags([self::IMAGES_TAG]);
            unset($this->addresses[$element->id]);
        }
    }

    /**
     * Makes the files of a large site in the background, so search engines don't wait for them. Several changes
     * in a row are waited for.
     */
    public function queueBuild(int $siteId): void
    {
        $cache = Craft::$app->getCache();
        if (!Plugin::getInstance()->getSettings()->sitemap || !$cache->get("quick-seo:sitemap-large:$siteId")) {
            return;
        }
        if ($cache->add("quick-seo:sitemap-queued:$siteId", true, 600)) {
            Compat::queue('buildSitemaps', ['siteId' => $siteId, 'from' => 0], Craft::t('quick-seo', 'Making sitemaps'), 60);
        }
    }

    /**
     * Makes the files of a site that aren't there yet, for a while, and queues the rest.
     */
    public function buildStep(int $siteId, int $from): void
    {
        $site = Craft::$app->getSites()->getSiteById($siteId);
        Craft::$app->getCache()->delete("quick-seo:sitemap-queued:$siteId");
        // In the console, an address made from the request says nothing.
        if ($site === null || !Hosts::isKnown($site)) {
            return;
        }
        $end = microtime(true) + self::JOB_TIME;
        $files = $this->siteFiles($site);
        for ($i = $from; $i < count($files); $i++) {
            $this->xml($files[$i]);
            if (microtime(true) > $end && $i + 1 < count($files)) {
                Compat::queue('buildSitemaps', ['siteId' => $siteId, 'from' => $i + 1], Craft::t('quick-seo', 'Making sitemaps'));

                return;
            }
        }
    }

    /**
     * What a sitemap says about the video on a page about one; null for other pages, and when something a sitemap
     * needs is missing.
     *
     * @return array<string, string|int|null>|null
     */
    public function videoOf(ElementInterface $element): ?array
    {
        $type = SeoField::valueOf($element)->schemaType ?? Plugin::getInstance()->getDefaults()->forElement($element)->text('schemaType');
        if (Subject::typeFor($element, $type) !== 'VideoObject') {
            return null;
        }
        $page = Plugin::getInstance()->getPages()->forElement($element);
        $node = array_values(array_filter($page->schema, static fn(array $node): bool => ($node['@type'] ?? null) === 'VideoObject'))[0] ?? [];
        $thumbnail = ((array)($node['thumbnailUrl'] ?? []))[0] ?? null;
        if ($thumbnail === null || !isset($node['name']) || !isset($node['contentUrl']) && !isset($node['embedUrl'])) {
            return null;
        }

        return [
            'thumbnail' => (string)$thumbnail,
            'title' => mb_substr((string)$node['name'], 0, 100),
            'description' => mb_substr((string)($node['description'] ?? $page->description ?: $node['name']), 0, 2048),
            'content' => $node['contentUrl'] ?? null,
            'player' => $node['embedUrl'] ?? null,
            'duration' => self::seconds((string)($node['duration'] ?? '')),
            'expires' => $node['expires'] ?? null,
            'published' => $node['uploadDate'] ?? null,
        ];
    }

    /**
     * The files of one site: pages of their own and listing pages first.
     *
     * @return array<int, File>
     */
    private function siteFiles(Site $site): array
    {
        return Plugin::getInstance()->getCaches()->keep(
            "sitemap-files:$site->id:" . md5(Hosts::root($site)),
            fn(): array => [$this->plan($site), $this->lifetime($site)],
            [self::tag("site:$site->id")],
        );
    }

    /**
     * @return array<int, File>
     */
    private function plan(Site $site): array
    {
        $root = Hosts::root($site);
        $files = ['pages' => [], 'entries' => [], 'categories' => [], 'products' => [], 'others' => [], 'news' => []];
        $add = static function(string $kind, string $handle, array $sources, array $range) use (&$files, $site, $root): void {
            $name = "sitemap-$site->handle-$kind" . ($handle !== '' ? "-$handle" : '') . ($kind !== 'news' ? "-$range[number]" : '');
            unset($range['number']);
            $files[$kind][] = ['name' => $name, 'url' => "$root$name.xml", 'siteId' => (int)$site->id, 'kind' => $kind, 'label' => $handle, 'sources' => $sources] + $range;
        };

        $sources = $this->sources();
        $ranges = $this->ranges((int)$site->id);
        $singles = [];
        foreach ($sources as $source => [$kind, $handle]) {
            if ($kind === 'pages') {
                $singles[] = $source;
                continue;
            }
            foreach ($ranges[$source] ?? [] as $range) {
                $add($kind, $handle, [$source], $range);
            }
        }
        // Element types of other plugins.
        foreach (array_diff_key($ranges, $sources) as $source => $list) {
            [$kind, $handle] = explode(':', (string)$source, 2);
            foreach ($kind === 'other' ? $list : [] as $range) {
                $add('others', (string)preg_replace('/\W/', '', $handle), [(string)$source], $range);
            }
        }

        $own = array_merge([], ...array_values(array_intersect_key($ranges, array_flip($singles))));
        $count = array_sum(array_column($own, 'count')) + count($this->otherPages($site));
        for ($number = 1; ($number - 1) * self::PER_FILE < $count; $number++) {
            $add('pages', '', $singles, [
                'number' => $number,
                'from' => ($number - 1) * self::PER_FILE,
                'to' => $number * self::PER_FILE,
                'count' => min(self::PER_FILE, $count - ($number - 1) * self::PER_FILE),
                'lastmod' => $own !== [] ? max(array_column($own, 'lastmod')) : null,
            ]);
        }

        $news = $this->news($site);
        if ($news !== []) {
            $add('news', '', array_values(array_unique(array_column($news, 'source'))), [
                'from' => 0,
                'to' => 0,
                'count' => count($news),
                'lastmod' => max(array_column($news, 'lastmod')),
            ]);
        }

        $all = array_merge(...array_values($files));
        // Remembered longer than the files, to know whether to make them again in the background.
        $isLarge = array_filter($all, static fn(array $file): bool => str_ends_with($file['name'], '-2')) !== [];
        Craft::$app->getCache()->set("quick-seo:sitemap-large:$site->id", $isLarge ? 1 : 0, 0);

        return $all;
    }

    /**
     * How the pages of each source are divided into files.
     *
     * @return array<string, array<int, array{number: int, from: int, to: int, count: int, lastmod: string}>>
     */
    private function ranges(int $siteId): array
    {
        $numbered = $this->open((new Query())->from(['p' => Table::PAGES]), $siteId)
            ->select(['p.source', 'p.elementId', 'p.lastmod', 'number' => 'ROW_NUMBER() OVER (PARTITION BY [[p.source]] ORDER BY [[p.elementId]])']);
        $file = 'FLOOR(([[n.number]] - 1) / ' . self::PER_FILE . ')';
        $rows = (new Query())
            ->select(['n.source', 'file' => $file, 'from' => 'MIN([[n.elementId]])', 'to' => 'MAX([[n.elementId]])', 'count' => 'COUNT(*)', 'lastmod' => 'MAX([[n.lastmod]])'])
            ->from(['n' => $numbered])
            ->groupBy(['n.source', $file])
            ->all();
        $ranges = [];
        foreach ($rows as $row) {
            $ranges[(string)$row['source']][(int)$row['file']] = [
                'number' => (int)$row['file'] + 1,
                'from' => (int)$row['from'],
                'to' => (int)$row['to'],
                'count' => (int)$row['count'],
                'lastmod' => (string)$row['lastmod'],
            ];
        }
        foreach ($ranges as &$list) {
            ksort($list);
        }

        return $ranges;
    }

    /**
     * Until a page that waits for its day goes live, or one that's up expires, or an article is no longer news.
     */
    private function lifetime(Site $site): int
    {
        $now = (string)Db::prepareDateForDb(new DateTime());
        $next = (new Query())
            ->select([
                'from' => 'MIN(CASE WHEN [[liveFrom]] > :now1 THEN [[liveFrom]] END)',
                'until' => 'MIN(CASE WHEN [[liveUntil]] > :now2 THEN [[liveUntil]] END)',
            ])
            ->from(Table::PAGES)
            ->where(['siteId' => $site->id, 'inSitemap' => true])
            ->addParams([':now1' => $now, ':now2' => $now])
            ->one() ?: [];
        $news = array_column($this->news($site), 'liveFrom');
        $dates = array_filter([...array_values($next), $news !== [] ? (new DateTimeImmutable(min($news)))->modify('+' . self::NEWS_DAYS . ' days')->format('Y-m-d H:i:s') : null]);

        return $dates === [] ? self::LIFETIME : max(1, min(self::LIFETIME, strtotime(min($dates) . ' UTC') - strtotime("$now UTC") + 1));
    }

    /**
     * @param File $file
     */
    private function xml(array $file): string
    {
        $site = Craft::$app->getSites()->getSiteById($file['siteId']);
        $hasImages = Plugin::getInstance()->getSettings()->sitemapImages && $file['kind'] !== 'news';
        // Compressed, as a file with several languages can be some megabytes; and as text, for every kind of cache.
        $kept = Plugin::getInstance()->getCaches()->keep(
            "sitemap:$file[name]:" . md5($file['url'] . ($hasImages ? ':images' : '')),
            fn(): array => [
                base64_encode((string)gzcompress(Xml::pages($file['kind'] === 'news' ? $this->newsPages($site) : $this->pages($site, $file, $hasImages), $this->stylesUrl($site)), 6)),
                $this->lifetime($site),
            ],
            [self::tag("site:$site->id"), ...array_map(self::tag(...), $file['sources']), ...($hasImages ? [self::IMAGES_TAG] : [])],
        );

        return (string)gzuncompress((string)base64_decode($kept, true));
    }

    /**
     * What a file says about each of its pages.
     *
     * @param File $file
     * @return array<int, array<string, mixed>>
     */
    private function pages(Site $site, array $file, bool $hasImages): array
    {
        $isOwn = $file['kind'] === 'pages';
        $query = $this->rows((int)$site->id)->andWhere(['p.source' => $file['sources']]);
        $rows = $this->listed($site, ($isOwn ? $query->orderBy(['p.uri' => SORT_ASC]) : $query
            ->andWhere(['between', 'p.elementId', $file['from'], $file['to']])
            ->orderBy(['p.elementId' => SORT_ASC]))->all());
        $others = $isOwn ? $this->otherPages($site) : [];
        // The home page first: it's the one that matters most.
        $isHome = static fn(array $row): bool => ($row['uri'] ?? '') === Element::HOMEPAGE_URI;
        $rows = [...array_filter($rows, $isHome), ...array_filter($rows, static fn(array $row): bool => !$isHome($row))];
        if ($isOwn) {
            $home = Urls::page('', (int)$site->id);
            $rows = [...array_filter($others, static fn(array $page): bool => $page['loc'] === $home), ...$rows, ...array_filter($others, static fn(array $page): bool => $page['loc'] !== $home)];
            $rows = array_slice($rows, $file['from'], self::PER_FILE);
        }

        $ids = array_map(intval(...), array_column($rows, 'elementId'));
        $alternates = Plugin::getInstance()->getAlternates()->forPages($site, $ids);
        $images = $hasImages ? PageImages::of($ids, (int)$site->id) : [];

        return array_map(static fn(array $row): array => isset($row['loc']) ? $row : [
            'loc' => Urls::page((string)$row['uri'], (int)$site->id),
            'lastmod' => (string)$row['lastmod'],
            'alternates' => $alternates[(int)$row['elementId']] ?? [],
            'images' => $images[(int)$row['elementId']] ?? [],
            'video' => $row['video'] ? Json::decode((string)$row['video']) : null,
        ], $rows);
    }

    /**
     * Pages with what is stored for them now, those anyone can see only.
     *
     * @return Query<array-key, array<string, mixed>>
     */
    private function rows(int $siteId): Query
    {
        return $this->open((new Query())->from(['p' => Table::PAGES]), $siteId)
            ->select(['p.elementId', 'p.source', 'p.lastmod', 'p.video', 'p.liveFrom', 's.uri', 's.title', 'e.fieldLayoutId', 'n.typeId', 'n.sectionId'])
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[p.elementId]]')
            ->innerJoin(['s' => CraftTable::ELEMENTS_SITES], '[[s.elementId]] = [[p.elementId]] AND [[s.siteId]] = [[p.siteId]]')
            ->leftJoin(['n' => CraftTable::ENTRIES], '[[n.id]] = [[p.elementId]]')
            ->andWhere(['e.enabled' => true, 'e.archived' => false, 'e.dateDeleted' => null, 'e.draftId' => null, 'e.revisionId' => null, 's.enabled' => true])
            ->andWhere(['not', ['s.uri' => null]])
            ->andWhere(['or', ['n.id' => null], ['and',
                ['or', ['n.postDate' => null], ['<=', 'n.postDate', Db::prepareDateForDb(new DateTime())]],
                ['or', ['n.expiryDate' => null], ['>', 'n.expiryDate', Db::prepareDateForDb(new DateTime())]],
            ]]);
    }

    /**
     * Limits a query of the page index to a site's pages that are up and may be listed.
     *
     * @param Query<array-key, array<string, mixed>> $query
     * @return Query<array-key, array<string, mixed>>
     */
    private function open(Query $query, int $siteId): Query
    {
        $now = Db::prepareDateForDb(new DateTime());

        return $query
            ->where(['p.siteId' => $siteId, 'p.inSitemap' => true])
            ->andWhere(['or', ['p.liveFrom' => null], ['<=', 'p.liveFrom', $now]])
            ->andWhere(['or', ['p.liveUntil' => null], ['>', 'p.liveUntil', $now]]);
    }

    /**
     * Leaves out the rows whose page, or its defaults, say so by now.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function listed(Site $site, array $rows): array
    {
        $defaults = Plugin::getInstance()->getDefaults();
        $layouts = [];
        foreach ($rows as $row) {
            $layouts[(int)$row['fieldLayoutId']][] = (int)$row['elementId'];
        }
        $own = [];
        foreach ($layouts as $layoutId => $ids) {
            $uid = $layoutId > 0 ? SeoField::layoutElementUid($layoutId) : null;
            if ($uid === null) {
                continue;
            }
            $values = array_map(static fn(string $key): object => Compat::jsonValue('content', [$uid, $key]), ['noindex' => 'noindex', 'sitemap' => 'sitemap', 'canonical' => 'canonical']);
            $query = (new Query())
                ->select(['elementId'] + $values)
                ->from(CraftTable::ELEMENTS_SITES)
                ->where(['siteId' => $site->id, 'elementId' => $ids]);
            foreach ($query->all() as $row) {
                if ($row['noindex'] !== null || $row['sitemap'] !== null || $row['canonical'] !== null) {
                    $own[(int)$row['elementId']] = $row;
                }
            }
        }

        $byType = [];

        return array_values(array_filter($rows, function(array $row) use ($site, $defaults, $own, &$byType): bool {
            $value = $own[(int)$row['elementId']] ?? null;
            if (!empty($value['canonical']) && !Urls::same(Urls::absolute((string)$value['canonical'], (int)$site->id), Urls::page((string)$row['uri'], (int)$site->id))) {
                return false;
            }
            $key = "$row[source] $row[typeId] $row[sectionId]";
            $byType[$key] ??= $defaults->resolve($this->scopes($row), $site->uid);

            return !(SeoValue::flag($value['noindex'] ?? null) ?? $byType[$key]->flag('noindex'))
                && (SeoValue::flag($value['sitemap'] ?? null) ?? $byType[$key]->flag('sitemap'));
        }));
    }

    /**
     * What the defaults of a row's page hang on, the most specific first.
     *
     * @param array<string, mixed> $row
     * @return array<int, array{string, string}>
     */
    private function scopes(array $row): array
    {
        if ($row['typeId'] !== null) {
            $scopes = [['entryType', (string)Craft::$app->getEntries()->getEntryTypeById((int)$row['typeId'])?->uid]];
            if ($row['sectionId'] !== null) {
                $scopes[] = ['section', (string)Craft::$app->getEntries()->getSectionById((int)$row['sectionId'])?->uid];
            }

            return $scopes;
        }
        [$scope, $uid] = explode(':', (string)$row['source'], 2);

        return in_array($scope, ['categoryGroup', 'productType'], true) ? [[$scope, $uid]] : [];
    }

    /**
     * Pages without an element: those the settings and modules add, and a home page that's only a template.
     *
     * @return array<int, array{loc: string, lastmod: ?string}>
     */
    private function otherPages(Site $site): array
    {
        $urls = [];
        $hasHome = (new Query())->from(CraftTable::ELEMENTS_SITES)->where(['siteId' => $site->id, 'uri' => Element::HOMEPAGE_URI])->exists();
        if (!$hasHome && Compat::view()->doesTemplateExist('index', View::TEMPLATE_MODE_SITE)) {
            $urls[Urls::page('', (int)$site->id)] = null;
        }
        foreach (Plugin::getInstance()->getSettings()->sitemapPages as $page) {
            if (in_array($page['site'], ['', $site->uid], true)) {
                $urls[Urls::page(trim($page['path'], '/'), (int)$site->id)] = null;
            }
        }
        if ($this->hasEventHandlers(self::EVENT_REGISTER_PAGES)) {
            $event = new RegisterSitemapPagesEvent(['site' => $site]);
            $this->trigger(self::EVENT_REGISTER_PAGES, $event);
            foreach ($event->pages as $page) {
                $date = $page['lastmod'] ?? null;
                $urls[Urls::page(trim($page['path'], '/'), (int)$site->id)] = $date !== null ? DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null;
            }
        }

        return array_map(static fn(string $url, ?string $date): array => ['loc' => $url, 'lastmod' => $date], array_keys($urls), $urls);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function newsPages(Site $site): array
    {
        $identity = Plugin::getInstance()->getIdentities()->get((int)$site->id);
        $language = strtolower(Plugin::getInstance()->getAlternates()->hreflang($site));
        $language = in_array($language, ['zh-cn', 'zh-tw'], true) ? $language : explode('-', $language)[0];

        return array_map(static fn(array $row): array => [
            'loc' => Urls::page((string)$row['uri'], (int)$site->id),
            'lastmod' => (string)$row['lastmod'],
            'news' => [
                'name' => $identity->name !== '' ? $identity->name : Craft::t('site', $site->getName()),
                'language' => $language,
                'date' => (string)$row['liveFrom'],
                'title' => Text::plain((string)$row['title']),
            ],
        ], $this->news($site));
    }

    /**
     * The articles for Google News, the newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    private function news(Site $site): array
    {
        $types = $this->newsTypes($site);
        if ($types === []) {
            return [];
        }

        return $this->listed($site, $this->rows((int)$site->id)
            ->andWhere(['or', ...array_map(static fn(array $type): array => ['n.sectionId' => $type[0], 'n.typeId' => $type[1]], $types)])
            ->andWhere(['>', 'p.liveFrom', Db::prepareDateForDb(new DateTime('-' . self::NEWS_DAYS . ' days'))])
            ->orderBy(['p.liveFrom' => SORT_DESC, 'p.elementId' => SORT_DESC])
            ->limit(self::NEWS_LIMIT)
            ->all());
    }

    /**
     * The sections and entry types whose defaults say they're news.
     *
     * @return array<int, array{int, int}>
     */
    private function newsTypes(Site $site): array
    {
        $types = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            foreach (Compat::isSingle($section) ? [] : $section->getEntryTypes() as $type) {
                if (Plugin::getInstance()->getDefaults()->resolve([['entryType', $type->uid], ['section', $section->uid]], $site->uid)->flag('news')) {
                    $types[] = [(int)$section->id, (int)$type->id];
                }
            }
        }

        return $types;
    }

    /**
     * What can have pages, in the order of the index: the kind of file, the handle in its name, and a label.
     *
     * @return array<string, array{string, string, string}>
     */
    private function sources(): array
    {
        $sources = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $sources["section:$section->uid"] = [Compat::isSingle($section) ? 'pages' : 'entries', (string)$section->handle, Craft::t('site', (string)$section->name)];
        }
        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            $sources["categoryGroup:$group->uid"] = ['categories', (string)$group->handle, Craft::t('site', (string)$group->name)];
        }
        if (class_exists(\craft\commerce\Plugin::class) && Craft::$app->getPlugins()->isPluginEnabled('commerce')) {
            foreach (\craft\commerce\Plugin::getInstance()->getProductTypes()->getAllProductTypes() as $type) {
                $sources["productType:$type->uid"] = ['products', (string)$type->handle, Craft::t('site', (string)$type->name)];
            }
        }

        return $sources;
    }

    private function stylesUrl(Site $site): string
    {
        return Hosts::root($site) . 'sitemap.css';
    }

    private static function tag(string $place): string
    {
        return "quick-seo:sitemap:$place";
    }

    /**
     * An ISO 8601 length such as `PT1M30S` in seconds. A sitemap takes up to eight hours.
     */
    private static function seconds(string $duration): ?int
    {
        try {
            $start = new DateTimeImmutable('2000-01-01 00:00:00 UTC');
            $seconds = $duration !== '' ? $start->add(new DateInterval($duration))->getTimestamp() - $start->getTimestamp() : 0;
        } catch (Throwable) {
            return null;
        }

        return $seconds > 0 && $seconds <= 28800 ? $seconds : null;
    }
}
