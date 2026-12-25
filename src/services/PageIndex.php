<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\commerce\elements\Product;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use DateTime;
use Throwable;
use wedevstudios\quickseo\analysis\Report;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\elements\Asset;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;

/**
 * A row for every page of every site, with what search engines are told about it. Working that out takes the
 * page itself, so questions about all of them, such as “which share a title”, are answered from here.
 *
 * Rows are written in the background after a page or its defaults change. They're for overviews: what a page
 * outputs never comes from here.
 */
class PageIndex extends Component
{
    /** What the pages can be filtered by. */
    public const FILTERS = ['no-description', 'same-title', 'hidden', 'low-score'];
    public const SORTS = ['changed', 'title', 'score'];

    /** From this score on, a page is good. */
    public const GOOD_SCORE = 70;
    public const FAIR_SCORE = 40;

    private const STEP = 100;
    private const CHUNK = 20;

    /** @var array<class-string<ElementInterface>, array<int, true>> Pages that changed during this request */
    private array $changed = [];

    /** @var array<string, string> The alternative texts of images that are being saved, by image and site */
    private array $altTexts = [];

    /** @var array<string, array<string, mixed>|null> Rows by element and site, for element indexes */
    private array $rows = [];

    /**
     * Notes that an element changed. Its rows are written after the request, once for all its sites.
     */
    public function noteChange(ElementInterface $element): void
    {
        if ($element->id === null || !$element::hasUris() || ElementHelper::isDraftOrRevision($element)) {
            return;
        }
        $this->hide($element);
        if ($element->propagating) {
            return;
        }
        $this->add($element::class, (int)$element->id);
        // A nested entry without a page is part of its owner's text.
        if ($element instanceof NestedElementInterface && $element->uri === null && $element->getOwnerId() !== null) {
            $root = $element->getRootOwner();
            if ($root !== $element && $root->id !== null && $root::hasUris() && !ElementHelper::isDraftOrRevision($root)) {
                $this->add($root::class, (int)$root->id);
            }
        }
    }

    /**
     * Before and after an image is saved: when its alternative text changed, so did the scores of the pages that
     * show it.
     */
    public function noteAsset(ElementInterface $element, bool $isDone): void
    {
        if (!$element instanceof Asset || $element->id === null || $element->kind !== 'image') {
            return;
        }
        $key = "$element->id:$element->siteId";
        if (!$isDone) {
            $stored = Asset::find()->id($element->id)->siteId($element->siteId)->status(null)->one();
            $this->altTexts[$key] ??= $stored instanceof Asset ? (string)$stored->alt : '';

            return;
        }
        $before = $this->altTexts[$key] ?? null;
        unset($this->altTexts[$key]);
        if ($before === null || $before === (string)$element->alt) {
            return;
        }
        $ids = (new Query())->select(['sourceId'])->distinct()->from(CraftTable::RELATIONS)->where(['targetId' => $element->id])->limit(self::STEP)->column();
        foreach ($ids as $id) {
            $source = Craft::$app->getElements()->getElementById((int)$id, null, $element->siteId);
            if ($source !== null) {
                $this->noteChange($source);
            }
        }
    }

    /**
     * @param class-string<ElementInterface> $type
     */
    private function add(string $type, int $id): void
    {
        if ($this->changed === []) {
            Craft::$app->onAfterRequest(static fn() => Plugin::getInstance()->getPageIndex()->flush());
        }
        $this->changed[$type][$id] = true;
        if (count($this->changed[$type]) >= self::STEP) {
            $this->flush();
        }
    }

    /**
     * Before an element is deleted: takes its pages off the sitemaps, on every site.
     */
    public function handleDelete(ElementInterface $element): void
    {
        if ($element->id !== null && $element::hasUris() && !ElementHelper::isDraftOrRevision($element)) {
            $places = array_map(
                static fn(array $row): array => [(int)$row['siteId'], (string)$row['source']],
                (new Query())->select(['siteId', 'source'])->from(Table::PAGES)->where(['elementId' => $element->id, 'inSitemap' => true])->all(),
            );
            if ($places !== []) {
                Db::update(Table::PAGES, ['inSitemap' => false], ['elementId' => $element->id]);
                Plugin::getInstance()->getSitemaps()->invalidate($places);
            }
        }
    }

    /**
     * Takes a page that nobody may find any more, or not at its old address, off the sitemap at once, before the
     * queue gets to it.
     */
    private function hide(ElementInterface $element): void
    {
        if (!PublicPages::isLive($element)) {
            $this->hideBelow($element);
        }
        $where = ['elementId' => $element->id, 'siteId' => $element->siteId, 'inSitemap' => true];
        $row = (new Query())->select(['source', 'uri'])->from(Table::PAGES)->where($where)->one();
        if (!$row) {
            return;
        }
        $isListed = PublicPages::isPublic($element) && Pages::visibility($element)['inSitemap'];
        if (!$isListed) {
            Db::update(Table::PAGES, ['inSitemap' => false], $where);
        }
        if (!$isListed || $row['uri'] !== $element->uri) {
            Plugin::getInstance()->getSitemaps()->invalidate([[(int)$element->siteId, (string)$row['source']]]);
        }
    }

    /**
     * Takes the pages of entries in an element's fields off the sitemaps with it.
     */
    private function hideBelow(ElementInterface $element): void
    {
        foreach (array_chunk(self::idsBelow([(int)$element->id]), self::STEP) as $ids) {
            $where = ['elementId' => $ids, 'siteId' => $element->siteId, 'inSitemap' => true];
            $source = (new Query())->select(['source'])->from(Table::PAGES)->where($where)->scalar();
            if ($source) {
                Db::update(Table::PAGES, ['inSitemap' => false], $where);
                Plugin::getInstance()->getSitemaps()->invalidate([[(int)$element->siteId, (string)$source]]);
            }
        }
    }

    /**
     * The entries in the fields of elements, in the fields of those and so on.
     *
     * @param int[] $ids
     * @return int[]
     */
    private static function idsBelow(array $ids): array
    {
        $below = [];
        while ($ids !== []) {
            $next = [];
            foreach (array_chunk($ids, self::STEP) as $chunk) {
                array_push($next, ...(new Query())
                    ->select(['o.elementId'])
                    ->distinct()
                    ->from(['o' => CraftTable::ELEMENTS_OWNERS])
                    ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[o.elementId]]')
                    ->where(['o.ownerId' => $chunk, 'e.draftId' => null, 'e.revisionId' => null, 'e.dateDeleted' => null])
                    ->column());
            }
            $ids = array_values(array_diff(array_unique(array_map(intval(...), $next)), $below));
            array_push($below, ...$ids);
        }

        return $below;
    }

    /**
     * The pages below some elements whose rows no longer say when they're there, because that depends on the
     * elements they're part of.
     *
     * @param int[] $ids
     * @return array<class-string<ElementInterface>, int[]>
     */
    private function outdatedBelow(array $ids): array
    {
        $outdated = [];
        foreach (array_chunk(self::idsBelow($ids), self::STEP) as $chunk) {
            $types = (new Query())
                ->select(['e.id', 'e.type'])
                ->distinct()
                ->from(['e' => CraftTable::ELEMENTS])
                ->innerJoin(['s' => CraftTable::ELEMENTS_SITES], '[[s.elementId]] = [[e.id]]')
                ->where(['e.id' => $chunk])
                ->andWhere(['not', ['s.uri' => null]])
                ->pairs();
            if ($types === []) {
                continue;
            }
            $rows = [];
            foreach ((new Query())->select(['elementId', 'siteId', 'liveFrom', 'liveUntil', 'inSitemap', 'noindex', 'isCopy'])->from(Table::PAGES)->where(['elementId' => array_keys($types)])->all() as $row) {
                $rows["{$row['elementId']}:{$row['siteId']}"] = $row;
            }
            foreach (array_unique($types) as $type) {
                foreach (is_subclass_of($type, ElementInterface::class) ? $type::find()->id(array_keys($types, $type, true))->siteId('*')->status(null)->all() : [] as $element) {
                    $row = $rows["$element->id:$element->siteId"] ?? null;
                    $isRight = $this->isPage($element)
                        ? $row !== null && [$row['liveFrom'], $row['liveUntil']] === self::liveDates($element) && ($row['inSitemap'] || $row['noindex'] || $row['isCopy'])
                        : $row === null;
                    if (!$isRight) {
                        $outdated[$type][(int)$element->id] = (int)$element->id;
                    }
                }
            }
        }

        return array_map(array_values(...), $outdated);
    }

    /**
     * When a page is there: while it and everything it's part of are.
     *
     * @return array{?string, ?string}
     */
    private static function liveDates(ElementInterface $element): array
    {
        $from = $until = [];
        foreach (PublicPages::chain($element) as $part) {
            $from[] = Db::prepareDateForDb($part->postDate ?? null);
            $until[] = Db::prepareDateForDb($part->expiryDate ?? null);
        }
        $from = array_filter($from);
        $until = array_filter($until);

        return [$from !== [] ? max($from) : null, $until !== [] ? min($until) : null];
    }

    /**
     * Queues the pages that changed.
     */
    public function flush(): void
    {
        $changed = $this->changed;
        $this->changed = [];
        foreach ($changed as $type => $ids) {
            Compat::queue('indexPages', ['type' => $type, 'ids' => implode(',', array_keys($ids))], Craft::t('quick-seo', 'Checking the SEO of changed pages'));
        }
    }

    /**
     * Writes the rows of some elements of one type, on all their sites, and tells the sitemaps about changes.
     *
     * @param class-string<ElementInterface> $type
     * @param int[] $ids
     * @param bool $withBelow Whether to look at the pages of entries in their fields too
     * @return string[] The addresses where search engines would find something new, changed or gone
     */
    public function update(string $type, array $ids, bool $withBelow = true): array
    {
        if (!class_exists($type)) {
            return [];
        }
        $urls = $places = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $before = $opened = [];
            foreach ((new Query())->from(Table::PAGES)->where(['elementId' => $chunk])->all() as $row) {
                $before["{$row['elementId']}:{$row['siteId']}"] = self::stored($row);
            }
            foreach ($type::find()->id($chunk)->siteId('*')->status(null)->all() as $element) {
                if (!$this->isPage($element)) {
                    continue;
                }
                $key = "$element->id:$element->siteId";
                $old = $before[$key] ?? null;
                unset($before[$key]);
                $page = Plugin::getInstance()->getPages()->summary($element);
                $report = Plugin::getInstance()->getAnalysis()->forElement($element, $page);
                $new = $this->describe($element, $page, $report);
                if ($old === null || array_replace($new, array_intersect_key($old, $new)) !== $new) {
                    Db::upsert(Table::PAGES, ['elementId' => $element->id, 'siteId' => $element->siteId] + $new);
                    foreach (array_filter([$old, $new], static fn(?array $row): bool => $row !== null && $row['inSitemap']) as $row) {
                        $places["$element->siteId $row[source]"] = [(int)$element->siteId, $row['source']];
                    }
                    array_push($urls, ...self::changedUrls((int)$element->siteId, $old, $new));
                    if (($old['uri'] ?? null) !== $new['uri'] && PublicPages::isPublic($element)) {
                        $opened[(int)$element->siteId][] = $new['uri'];
                    }
                }
                Plugin::getInstance()->getLinks()->index($element, $report->links);
            }
            foreach ($opened as $siteId => $uris) {
                Plugin::getInstance()->getNotFound()->forgetPages($siteId, $uris);
            }
            // What's left has no page any more.
            foreach ($before as $key => $old) {
                [$id, $siteId] = array_map(intval(...), explode(':', $key));
                Db::delete(Table::PAGES, ['elementId' => $id, 'siteId' => $siteId]);
                Plugin::getInstance()->getLinks()->forget($id, $siteId);
                $places["$siteId $old[source]"] = [$siteId, $old['source']];
                array_push($urls, ...self::changedUrls($siteId, $old, null));
            }
        }
        $this->rows = [];
        Plugin::getInstance()->getSitemaps()->invalidate(array_values($places));
        foreach ($withBelow ? $this->outdatedBelow($ids) : [] as $belowType => $below) {
            array_push($urls, ...$this->update($belowType, $below, false));
        }

        return array_values(array_unique($urls));
    }

    /**
     * Writes all rows again in the background, or those of one source. A newer run replaces one that's still going.
     *
     * @param string|null $source Such as `section:` and a section's UID
     */
    public function rebuild(?string $source = null): void
    {
        $run = StringHelper::randomString(10);
        Craft::$app->getCache()->set($this->runKey($source), $run);
        $this->queueStep($source, 0, $run);
    }

    /**
     * One step of a rebuild, which queues the next one.
     */
    public function rebuildStep(?string $source, int $after, string $run): void
    {
        $latest = Craft::$app->getCache()->get($this->runKey($source));
        if (is_string($latest) && $latest !== $run) {
            return;
        }
        [$last, $count] = $this->updateAfter($source, $after);
        if ($count === self::STEP) {
            $this->queueStep($source, $last, $run);
        }
    }

    /**
     * Writes all rows again without the queue, for the console.
     *
     * @param callable(int): void $progress Told how many elements are done
     */
    public function rebuildNow(callable $progress): int
    {
        Craft::$app->getCache()->set($this->runKey(null), StringHelper::randomString(10));
        $done = $after = 0;
        do {
            [$after, $count] = $this->updateAfter(null, $after);
            $done += $count;
            $progress($done);
        } while ($count === self::STEP);

        return $done;
    }

    /**
     * Writes the first rows right away, for some seconds. The queue goes through all of them later.
     */
    public function headStart(float $seconds = 5): void
    {
        $until = microtime(true) + $seconds;
        $after = 0;
        try {
            do {
                [$after, $count] = $this->updateAfter(null, $after);
            } while ($count === self::STEP && microtime(true) < $until);
        } catch (Throwable $exception) {
            Craft::warning("The first pages couldn't be indexed: {$exception->getMessage()}", 'quick-seo');
        }
    }

    /**
     * Writes the rows of the next elements that have pages.
     *
     * @return array{int, int} The last one's ID, and how many there were
     */
    private function updateAfter(?string $source, int $after): array
    {
        $query = (new Query())
            ->select(['e.id', 'e.type'])
            ->distinct()
            ->from(['e' => CraftTable::ELEMENTS])
            ->innerJoin(['s' => CraftTable::ELEMENTS_SITES], '[[s.elementId]] = [[e.id]]')
            ->where(['e.draftId' => null, 'e.revisionId' => null, 'e.dateDeleted' => null])
            ->andWhere(['not', ['s.uri' => null]])
            ->andWhere(['>', 'e.id', $after])
            ->orderBy(['e.id' => SORT_ASC])
            ->limit(self::STEP);
        if ($source !== null) {
            $query->andWhere(['e.id' => (new Query())->select(['elementId'])->from(Table::PAGES)->where(['source' => $source])]);
        }
        $types = [];
        $last = 0;
        foreach ($query->all() as $row) {
            $types[$row['type']][] = $last = (int)$row['id'];
        }
        foreach ($types as $type => $ids) {
            $this->update($type, $ids, false);
        }

        return [$last, array_sum(array_map(count(...), $types))];
    }

    /**
     * How many pages a site has, and how many of them each filter finds.
     *
     * @param string[]|null $sources Only pages of these; null for all
     * @return array{all: int, no-description: int, same-title: int, hidden: int, low-score: int, scored: int}
     */
    public function counts(int $siteId, ?array $sources = null): array
    {
        $no = Compat::isPgsql() ? 'false' : '0';
        $count = static fn(string $condition): string => "COALESCE(SUM(CASE WHEN $condition THEN 1 ELSE 0 END), 0)";
        $row = $this->query($siteId, $sources)->select([
            'all' => 'COUNT(*)',
            // Only the pages that search results can show need one.
            'no-description' => $count("[[p.descriptionSource]] IN ('content', 'none') AND [[p.noindex]] = $no AND [[p.isCopy]] = $no"),
            'hidden' => $count('[[p.noindex]] = ' . (Compat::isPgsql() ? 'true' : '1')),
            'low-score' => $count('[[p.score]] < ' . self::FAIR_SCORE),
            'scored' => 'COUNT([[p.score]])',
        ])->one() ?: [];
        $counts = array_map(intval(...), $row);
        $counts['same-title'] = (int)$this->filter($this->query($siteId, $sources), 'same-title', $siteId)->count();

        return $counts;
    }

    /**
     * Pages of a site, for lists.
     *
     * @param array{filter?: ?string, search?: string, source?: ?string, sort?: string, sources?: string[]|null} $criteria
     * @return array{total: int, rows: array<int, array<string, mixed>>}
     */
    public function find(int $siteId, array $criteria, int $limit = 25, int $offset = 0): array
    {
        $query = $this->filter($this->query($siteId, $criteria['sources'] ?? null), $criteria['filter'] ?? null, $siteId);
        if (($criteria['source'] ?? null) !== null) {
            $query->andWhere(['p.source' => $criteria['source']]);
        }
        foreach (preg_split('/\s+/', trim($criteria['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $query->andWhere(['or', ...array_map(static fn(string $column): array => [Compat::isPgsql() ? 'ilike' : 'like', $column, $word], ['s.title', 's.uri', 'p.title'])]);
        }
        $total = (int)$query->count();
        $order = match ($criteria['sort'] ?? 'changed') {
            // Pages that share a title belong together.
            'title' => ['s.title' => SORT_ASC, 'p.elementId' => SORT_ASC],
            'score' => ['p.score' => SORT_ASC, 's.title' => SORT_ASC, 'p.elementId' => SORT_ASC],
            default => ['e.dateUpdated' => SORT_DESC, 'p.elementId' => SORT_DESC],
        };
        if (($criteria['filter'] ?? null) === 'same-title') {
            $order = ['p.titleHash' => SORT_ASC] + $order;
        }
        $rows = $query
            ->select(['p.elementId', 'p.siteId', 'p.elementType', 'p.source', 'p.title', 'p.titleSource', 'p.description', 'p.descriptionSource', 'p.noindex', 'p.isCopy', 'p.inSitemap', 'p.liveFrom', 'p.score', 'p.readability', 'name' => 's.title', 's.uri'])
            ->orderBy($order)
            ->limit($limit)
            ->offset($offset)
            ->all();

        return ['total' => $total, 'rows' => array_map(self::typed(...), $rows)];
    }

    /**
     * The row of an element, for the columns of element indexes. Reads those of the whole list at once.
     *
     * @return array<string, mixed>|null
     */
    public function rowFor(ElementInterface $element): ?array
    {
        $key = "$element->siteId:$element->id";
        if (!array_key_exists($key, $this->rows)) {
            $ids = [(int)$element->id => true];
            foreach ($element->elementQueryResult ?? [] as $other) {
                if ($other instanceof ElementInterface && $other->siteId === $element->siteId) {
                    $ids[(int)$other->id] = true;
                }
            }
            foreach (array_keys($ids) as $id) {
                $this->rows["$element->siteId:$id"] = null;
            }
            foreach ((new Query())->from(Table::PAGES)->where(['siteId' => $element->siteId, 'elementId' => array_keys($ids)])->all() as $row) {
                $this->rows["$element->siteId:{$row['elementId']}"] = self::typed($row);
            }
        }

        return $this->rows[$key];
    }

    /**
     * The sources whose pages a user may see in the control panel; null for all of them.
     *
     * @return string[]|null
     */
    public function sourcesFor(User $user): ?array
    {
        if ($user->admin) {
            return null;
        }
        $sources = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            if ($user->can("viewEntries:$section->uid")) {
                $sources[] = "section:$section->uid";
            }
        }
        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            if ($user->can("viewCategories:$group->uid")) {
                $sources[] = "categoryGroup:$group->uid";
            }
        }
        if (class_exists(\craft\commerce\Plugin::class) && Craft::$app->getPlugins()->isPluginEnabled('commerce')) {
            foreach (\craft\commerce\Plugin::getInstance()->getProductTypes()->getAllProductTypes() as $type) {
                // Commerce had one permission for seeing and editing products before it split them.
                if ($user->can("commerce-viewProductType:$type->uid") || $user->can("commerce-editProductType:$type->uid")) {
                    $sources[] = "productType:$type->uid";
                }
            }
        }

        return $sources;
    }

    /**
     * What pages can belong to, by the index's name for it.
     *
     * @param string[]|null $sources
     * @return array<string, string>
     */
    public function places(?array $sources = null): array
    {
        $labels = [];
        foreach (Plugin::getInstance()->getDefaults()->places() as $list) {
            foreach ($list['places'] as $place) {
                $source = "{$place['scope']}:{$place['uid']}";
                if (!in_array($place['scope'], ['site', 'entryType'], true) && ($sources === null || in_array($source, $sources, true))) {
                    $labels[$source] = $place['label'];
                }
            }
        }

        return $labels;
    }

    /**
     * Whether an element has a page of its own that isn't switched off, by itself or with what it's part of.
     */
    private function isPage(ElementInterface $element): bool
    {
        if ((string)$element->uri === '' || $element->getUrl() === null) {
            return false;
        }
        foreach (PublicPages::chain($element) as $part) {
            if ($part === null || $part->dateDeleted !== null || $part->getIsDraft() || $part->getIsRevision() || !$part->enabled || !$part->getEnabledForSite()) {
                return false;
            }
        }

        return true;
    }

    /**
     * What a row says about a page, as it is in the database.
     *
     * @param array<string, mixed> $page What {@see Pages::summary()} says
     * @return array<string, mixed>
     */
    private function describe(ElementInterface $element, array $page, Report $report): array
    {
        $keywords = SeoField::valueOf($element)->keywords;
        $video = Plugin::getInstance()->getSitemaps()->videoOf($element);
        // A page that waited for its day is new on that day, whenever it was written.
        $changed = max($element->dateUpdated, $element->postDate ?? $element->dateUpdated);
        [$liveFrom, $liveUntil] = self::liveDates($element);

        return [
            'elementType' => $element::class,
            'source' => self::sourceOf($element),
            'title' => $page['title'],
            'titleHash' => sha1(mb_strtolower($page['title'])),
            'titleSource' => $page['titleSource'],
            'description' => $page['description'],
            'descriptionSource' => $page['descriptionSource'],
            'noindex' => $page['noindex'],
            'isCopy' => $page['isCopy'],
            'inSitemap' => $page['inSitemap'],
            'uri' => (string)$element->uri,
            'lastmod' => (string)Db::prepareDateForDb($changed),
            'video' => $video !== null ? Json::encode($video) : null,
            'liveFrom' => $liveFrom,
            'liveUntil' => $liveUntil,
            'score' => $report->score(),
            'readability' => $report->ease,
            'issues' => implode(' ', $report->problems()),
            'keywords' => $keywords !== [] ? implode("\n", $keywords) : null,
        ];
    }

    /**
     * A row as `describe()` makes it, whatever the database driver returns.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function stored(array $row): array
    {
        foreach (['noindex', 'isCopy', 'inSitemap'] as $key) {
            $row[$key] = (bool)$row[$key];
        }
        foreach (['score', 'readability'] as $key) {
            $row[$key] = isset($row[$key]) ? (int)$row[$key] : null;
        }

        return $row;
    }

    /**
     * Where a change to a page matters to search engines: a page that's new, changed or gone, and the old address
     * of one that moved.
     *
     * @param array<string, mixed>|null $old
     * @param array<string, mixed>|null $new
     * @return string[]
     */
    private static function changedUrls(int $siteId, ?array $old, ?array $new): array
    {
        $now = (string)Db::prepareDateForDb(new DateTime());
        $isOpen = static fn(?array $row): bool => $row !== null && !$row['noindex'] && !$row['isCopy']
            && ($row['liveFrom'] === null || $row['liveFrom'] <= $now)
            && ($row['liveUntil'] === null || $row['liveUntil'] > $now);
        $was = $isOpen($old) ? $old : null;
        $is = $isOpen($new) ? $new : null;
        $uris = match (true) {
            $was === null && $is === null => [],
            $was === null => [$is['uri']],
            $is === null => [$was['uri']],
            $was['uri'] !== $is['uri'] => [$was['uri'], $is['uri']],
            $was['lastmod'] !== $is['lastmod'] => [$is['uri']],
            default => [],
        };

        return array_map(static fn(string $uri): string => Urls::page($uri, $siteId), array_values(array_filter($uris, static fn(string $uri): bool => $uri !== '')));
    }

    /**
     * What an element's page belongs to. An entry in a field belongs to the page that has the field.
     */
    private static function sourceOf(ElementInterface $element): string
    {
        $root = $element->getRootOwner();

        return match (true) {
            $root instanceof Entry && $root->getSection() !== null => 'section:' . $root->getSection()->uid,
            $root instanceof Category => 'categoryGroup:' . $root->getGroup()->uid,
            $root instanceof Product => 'productType:' . $root->getType()->uid,
            default => 'other:' . substr((string)strrchr('\\' . $root::class, '\\'), 1, 40),
        };
    }

    /**
     * Pages that are public now or will be.
     *
     * @param string[]|null $sources
     * @return Query<array-key, array<string, mixed>>
     */
    private function query(int $siteId, ?array $sources): Query
    {
        $query = (new Query())
            ->from(['p' => Table::PAGES])
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[p.elementId]]')
            ->innerJoin(['s' => CraftTable::ELEMENTS_SITES], '[[s.elementId]] = [[p.elementId]] AND [[s.siteId]] = [[p.siteId]]')
            ->where(['p.siteId' => $siteId, 'e.enabled' => true, 's.enabled' => true, 'e.dateDeleted' => null])
            ->andWhere(['or', ['p.liveUntil' => null], ['>', 'p.liveUntil', Db::prepareDateForDb(new DateTime())]]);
        if ($sources !== null) {
            $query->andWhere(['p.source' => $sources]);
        }

        return $query;
    }

    /**
     * @param Query<array-key, array<string, mixed>> $query
     * @return Query<array-key, array<string, mixed>>
     */
    private function filter(Query $query, ?string $filter, int $siteId): Query
    {
        return match ($filter) {
            'no-description' => $query->andWhere(['p.descriptionSource' => ['content', 'none'], 'p.noindex' => false, 'p.isCopy' => false]),
            'hidden' => $query->andWhere(['p.noindex' => true]),
            'low-score' => $query->andWhere(['<', 'p.score', self::FAIR_SCORE]),
            // Google only sees the pages it may show.
            'same-title' => $query->andWhere(['p.noindex' => false, 'p.isCopy' => false])->andWhere([
                'p.titleHash' => $this->query($siteId, null)
                    ->select(['p.titleHash'])
                    ->andWhere(['p.noindex' => false, 'p.isCopy' => false])
                    ->groupBy(['p.titleHash'])
                    ->having('COUNT(*) > 1'),
            ]),
            default => $query,
        };
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function typed(array $row): array
    {
        foreach (['elementId', 'siteId', 'score', 'readability'] as $key) {
            $row[$key] = isset($row[$key]) ? (int)$row[$key] : null;
        }
        foreach (['noindex', 'isCopy', 'inSitemap'] as $key) {
            $row[$key] = (bool)$row[$key];
        }

        return $row;
    }

    private function queueStep(?string $source, int $after, string $run): void
    {
        Compat::queue('rebuildIndex', ['source' => $source, 'after' => $after, 'run' => $run], Craft::t('quick-seo', 'Checking the SEO of all pages'));
    }

    private function runKey(?string $source): string
    {
        return 'quick-seo:index-run:' . ($source ?? 'all');
    }
}
