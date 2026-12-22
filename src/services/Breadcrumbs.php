<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\DateTimeHelper;
use craft\helpers\Json;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;

/**
 * The way from the home page to a page: the pages above it in its structure, or those whose addresses its own
 * address starts with.
 *
 * One query finds them all. It reads only their titles and addresses, and pages hang on those rather than on
 * the elements, so saving the home page doesn't clear the cache of every page.
 */
class Breadcrumbs extends Component
{
    private const MAX_OWNERS = 5;

    /**
     * From the home page to the element itself. Empty for the home page.
     *
     * @return array<int, array{id: ?int, title: string, url: string}>
     */
    public function forElement(ElementInterface $element): array
    {
        $uri = (string)$element->uri;
        if ($uri === '' || $uri === Element::HOMEPAGE_URI) {
            return [];
        }
        $siteId = (int)$element->siteId;

        // An entry in a field is below the page it belongs to.
        $owners = [];
        $top = $element;
        while ($top instanceof NestedElementInterface && count($owners) < self::MAX_OWNERS) {
            $owner = $top->getOwner();
            if ($owner === null || (string)$owner->uri === '' || $owner->uri === Element::HOMEPAGE_URI) {
                break;
            }
            array_unshift($owners, (int)$owner->id);
            $top = $owner;
        }

        $rows = $this->rows($siteId, $this->urisAbove((string)$top->uri), $owners, $top);
        unset($rows[$element->id]);
        $ancestors = array_filter($rows, static fn(array $row): bool => $row['left'] !== null);
        uasort($ancestors, static fn(array $a, array $b): int => $a['left'] <=> $b['left']);
        $first = (string)(reset($ancestors)['uri'] ?? $top->uri);

        $crumbs = [];
        $home = null;
        foreach ($rows as $id => $row) {
            if ($row['uri'] === Element::HOMEPAGE_URI) {
                $home = $row;
            } elseif (!isset($ancestors[$id]) && !in_array($id, $owners, true) && str_starts_with($first, "{$row['uri']}/")) {
                $crumbs[strlen($row['uri'])] = $row;
            }
        }
        ksort($crumbs);
        $crumbs = [...array_values($crumbs), ...array_values($ancestors)];
        foreach ($owners as $id) {
            if (isset($rows[$id])) {
                $crumbs[] = $rows[$id];
            }
        }

        $value = SeoField::valueOf($element);

        return [
            $this->home($siteId, $home),
            ...array_map(static fn(array $row): array => ['id' => $row['id'], 'title' => $row['title'], 'url' => Urls::page($row['uri'], $siteId)], $crumbs),
            ['id' => $element->id, 'title' => $value->breadcrumbTitle ?? (string)$element->title, 'url' => Urls::absolute((string)$element->getUrl(), $siteId)],
        ];
    }

    /**
     * From the home page to a page that isn't an element's.
     *
     * @return array<int, array{id: ?int, title: string, url: string}>
     */
    public function forSite(int $siteId, string $url, string $title): array
    {
        $home = Plugin::getInstance()->getCaches()->remember("home-crumb:$siteId", function() use ($siteId): array {
            $rows = $this->rows($siteId, [Element::HOMEPAGE_URI]);

            return $this->home($siteId, reset($rows) ?: null);
        });

        return $title === '' || $url === '' || Urls::same($url, $home['url']) ? [] : [$home, ['id' => null, 'title' => $title, 'url' => $url]];
    }

    /**
     * An element was saved, moved to another address, deleted or restored. When that changes how it's shown
     * above other pages, those pages are out of date.
     */
    public function handleChange(ElementInterface $element): void
    {
        if ($element->id === null || $element->siteId === null || (string)$element->uri === '' || $element->getIsDraft() || $element->getIsRevision()) {
            return;
        }
        $cache = Craft::$app->getCache();
        $key = self::key((int)$element->siteId, $element->id);
        $known = $cache->get($key);
        if (is_array($known)) {
            $row = $this->rows((int)$element->siteId, [], [$element->id], collect: false)[$element->id] ?? null;
            if ($row !== null && [$row['title'], $row['uri']] === $known) {
                return;
            }
        }
        $cache->delete($key);
        Compat::invalidateTags([
            self::tag((int)$element->siteId, "id:$element->id"),
            self::tag((int)$element->siteId, "uri:$element->uri"),
        ]);
    }

    /**
     * An element was moved in its structure: the pages below it have other pages above them now.
     */
    public function handleMove(int $structureId): void
    {
        Compat::invalidateTags(["quick-seo:structure:$structureId"]);
    }

    /**
     * @param array{id: int, title: string, uri: string, left: ?int}|null $row
     * @return array{id: ?int, title: string, url: string}
     */
    private function home(int $siteId, ?array $row): array
    {
        return [
            'id' => $row['id'] ?? null,
            'title' => $row['breadcrumb'] ?? Compat::withLanguage(
                Craft::$app->getSites()->getSiteById($siteId)?->language,
                static fn(): string => Craft::t('quick-seo', 'Home'),
            ),
            'url' => Urls::page(Element::HOMEPAGE_URI, $siteId),
        ];
    }

    /**
     * The addresses an address starts with, and the home page's: `news` and `news/2026` for `news/2026/launch`.
     *
     * @return string[]
     */
    private function urisAbove(string $uri): array
    {
        $uris = [Element::HOMEPAGE_URI];
        $segments = array_slice(explode('/', $uri), 0, 10);
        for ($i = 1; $i < count($segments); $i++) {
            $uris[] = implode('/', array_slice($segments, 0, $i));
        }

        return $uris;
    }

    /**
     * The public pages at some addresses, with some IDs, or above an element in its structure.
     *
     * @param string[] $uris
     * @param int[] $ids
     * @return array<int, array{id: int, title: string, breadcrumb: ?string, uri: string, left: ?int}> By element ID
     */
    private function rows(int $siteId, array $uris, array $ids = [], ?ElementInterface $below = null, bool $collect = true): array
    {
        $query = (new Query())
            ->select(['e.id', 'e.fieldLayoutId', 'es.title', 'es.uri', 'es.content', 'en.postDate', 'en.expiryDate'])
            ->from(['e' => CraftTable::ELEMENTS])
            ->innerJoin(['es' => CraftTable::ELEMENTS_SITES], '[[es.elementId]] = [[e.id]]')
            ->leftJoin(['en' => CraftTable::ENTRIES], '[[en.id]] = [[e.id]]')
            ->where([
                'es.siteId' => $siteId,
                'es.enabled' => true,
                'e.enabled' => true,
                'e.archived' => false,
                'e.dateDeleted' => null,
                'e.draftId' => null,
                'e.revisionId' => null,
            ])
            ->andWhere(['not', ['es.uri' => null]]);
        $wanted = ['or', ['es.uri' => $uris], ['e.id' => $ids]];
        $structureId = $below?->structureId;
        if ($structureId !== null && ($below->level ?? 0) > 1 && $below->root !== null) {
            $query
                ->addSelect(['se.lft'])
                ->leftJoin(['se' => CraftTable::STRUCTUREELEMENTS], [
                    'and',
                    '[[se.elementId]] = [[e.id]]',
                    ['se.structureId' => $structureId, 'se.root' => $below->root],
                    ['<', 'se.lft', $below->lft],
                    ['>', 'se.rgt', $below->rgt],
                ]);
            $wanted[] = ['not', ['se.lft' => null]];
        }

        $rows = [];
        $now = DateTimeHelper::now();
        foreach ($query->andWhere($wanted)->all() as $row) {
            $dates = array_map(static fn(string $name): mixed => $row[$name] !== null ? DateTimeHelper::toDateTime($row[$name]) : null, ['postDate', 'expiryDate']);
            foreach (array_filter($dates) as $date) {
                if ($collect && $date > $now) {
                    // This page changes then, without anyone saving anything.
                    Compat::dependOn([], $date);
                }
            }
            if (($dates[0] && $dates[0] > $now) || ($dates[1] && $dates[1] <= $now)) {
                continue;
            }
            $breadcrumb = $this->breadcrumbTitle($row);
            $rows[(int)$row['id']] = [
                'id' => (int)$row['id'],
                'title' => $breadcrumb ?? (string)$row['title'],
                'breadcrumb' => $breadcrumb,
                'uri' => (string)$row['uri'],
                'left' => isset($row['lft']) ? (int)$row['lft'] : null,
            ];
        }
        if ($collect) {
            $this->note($siteId, $uris, $ids, $rows, $structureId);
        }

        return $rows;
    }

    /**
     * Makes the page that's being described depend on what's above it.
     *
     * @param string[] $uris
     * @param int[] $ids
     * @param array<int, array{id: int, title: string, breadcrumb: ?string, uri: string, left: ?int}> $rows
     */
    private function note(int $siteId, array $uris, array $ids, array $rows, ?int $structureId): void
    {
        $tags = array_map(static fn(string $uri): string => self::tag($siteId, "uri:$uri"), $uris);
        foreach (array_unique([...$ids, ...array_keys($rows)]) as $id) {
            $tags[] = self::tag($siteId, "id:$id");
        }
        foreach ($rows as $id => $row) {
            Craft::$app->getCache()->set(self::key($siteId, $id), [$row['title'], $row['uri']], 0);
        }
        if ($structureId !== null) {
            $tags[] = "quick-seo:structure:$structureId";
        }
        Compat::dependOn($tags);
    }

    /**
     * The shorter title an editor gave a page for breadcrumbs.
     *
     * @param array<string, mixed> $row
     */
    private function breadcrumbTitle(array $row): ?string
    {
        $layout = $row['fieldLayoutId'] !== null ? Craft::$app->getFields()->getLayoutById((int)$row['fieldLayoutId']) : null;
        foreach ($layout?->getCustomFields() ?? [] as $field) {
            if ($field instanceof SeoField) {
                $content = is_string($row['content']) ? Json::decodeIfJson($row['content']) : $row['content'];
                $title = $content[$field->layoutElement->uid]['breadcrumbTitle'] ?? null;

                return is_string($title) && $title !== '' ? $title : null;
            }
        }

        return null;
    }

    private static function tag(int $siteId, string $what): string
    {
        return "quick-seo:crumb:$siteId:$what";
    }

    private static function key(int $siteId, int $elementId): string
    {
        return "quick-seo:crumb:$siteId:$elementId";
    }
}
