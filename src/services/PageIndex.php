<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\commerce\elements\Product;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;
use DateTime;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Compat;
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

    /** @var array<string, array<string, mixed>|null> Rows by element and site, for element indexes */
    private array $rows = [];

    /**
     * Notes that an element changed. Its rows are written after the request, once for all its sites.
     */
    public function noteChange(ElementInterface $element): void
    {
        if ($element->id === null || $element->propagating || !$element::hasUris() || ElementHelper::isDraftOrRevision($element)) {
            return;
        }
        if ($this->changed === []) {
            Craft::$app->onAfterRequest(static fn() => Plugin::getInstance()->getPageIndex()->flush());
        }
        $this->changed[$element::class][(int)$element->id] = true;
        if (count($this->changed[$element::class]) >= self::STEP) {
            $this->flush();
        }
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
     * Writes the rows of some elements of one type, on all their sites.
     *
     * @param class-string<ElementInterface> $type
     * @param int[] $ids
     */
    public function update(string $type, array $ids): void
    {
        if (!class_exists($type)) {
            return;
        }
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $current = [];
            foreach ($type::find()->id($chunk)->siteId('*')->status(null)->all() as $element) {
                if ($this->isPage($element)) {
                    $this->write($element);
                    $current[$element->id][] = $element->siteId;
                }
            }
            foreach ($chunk as $id) {
                Db::delete(Table::PAGES, isset($current[$id])
                    ? ['and', ['elementId' => $id], ['not', ['siteId' => $current[$id]]]]
                    : ['elementId' => $id]);
            }
        }
        $this->rows = [];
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
            $this->update($type, $ids);
        }
        if ($last > 0 && array_sum(array_map(count(...), $types)) === self::STEP) {
            $this->queueStep($source, $last, $run);
        }
    }

    /**
     * How many pages a site has, and how many of them each filter finds.
     *
     * @param string[]|null $sources Only pages of these; null for all
     * @return array{all: int, no-description: int, same-title: int, hidden: int, low-score: int, scored: int}
     */
    public function counts(int $siteId, ?array $sources = null): array
    {
        $count = static fn(string $condition): string => "COALESCE(SUM(CASE WHEN $condition THEN 1 ELSE 0 END), 0)";
        $row = $this->query($siteId, $sources)->select([
            'all' => 'COUNT(*)',
            'no-description' => $count("[[p.descriptionSource]] IN ('content', 'none')"),
            'hidden' => $count('[[p.noindex]] = ' . (Compat::isPgsql() ? 'true' : '1')),
            'low-score' => $count('[[p.score]] < ' . self::GOOD_SCORE),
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
                if ($user->can("commerce-editProductType:$type->uid")) {
                    $sources[] = "productType:$type->uid";
                }
            }
        }

        return $sources;
    }

    /**
     * Whether an element has a page of its own that isn't switched off.
     */
    private function isPage(ElementInterface $element): bool
    {
        return (string)$element->uri !== ''
            && !ElementHelper::isDraftOrRevision($element)
            && $element->enabled
            && $element->getEnabledForSite()
            && $element->getUrl() !== null;
    }

    private function write(ElementInterface $element): void
    {
        $page = Plugin::getInstance()->getPages()->summary($element);
        Db::upsert(Table::PAGES, [
            'elementId' => $element->id,
            'siteId' => $element->siteId,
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
            'liveFrom' => Db::prepareDateForDb($element->postDate ?? null),
            'liveUntil' => Db::prepareDateForDb($element->expiryDate ?? null),
        ]);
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
            'no-description' => $query->andWhere(['p.descriptionSource' => ['content', 'none']]),
            'hidden' => $query->andWhere(['p.noindex' => true]),
            'low-score' => $query->andWhere(['<', 'p.score', self::GOOD_SCORE]),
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
