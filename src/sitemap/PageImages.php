<?php

namespace wedevstudios\quickseo\sitemap;

use Craft;
use craft\db\Query;
use craft\db\Table as CraftTable;
use wedevstudios\quickseo\elements\Asset;
use wedevstudios\quickseo\helpers\Urls;

/**
 * The images in the asset fields of many pages at once, those in nested entries included. What makes up a
 * thousand pages is read with a few queries, without loading the pages.
 */
final class PageImages
{
    /** Google takes 1,000 for a page; a page's own images come long before that. */
    private const PER_PAGE = 100;
    private const CHUNK = 500;
    private const DEPTH = 5;

    /**
     * @param int[] $ids Of the pages' elements
     * @return array<int, string[]> The images' URLs, by the ID of the page's element
     */
    public static function of(array $ids, int $siteId): array
    {
        $images = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $pages = self::owners($chunk, $siteId);
            $found = [];
            $relations = (new Query())
                ->select(['r.sourceId', 'r.targetId'])
                ->from(['r' => CraftTable::RELATIONS])
                ->innerJoin(['a' => CraftTable::ASSETS], '[[a.id]] = [[r.targetId]]')
                ->where(['r.sourceId' => array_keys($pages), 'a.kind' => 'image'])
                ->andWhere(['or', ['r.sourceSiteId' => null], ['r.sourceSiteId' => $siteId]])
                ->orderBy(['r.sourceId' => SORT_ASC, 'r.sortOrder' => SORT_ASC, 'r.id' => SORT_ASC])
                ->all();
            foreach ($relations as $relation) {
                $found[$pages[(int)$relation['sourceId']]][(int)$relation['targetId']] = true;
            }
            $urls = self::urls(array_keys(array_replace([], ...array_values($found))), $siteId);
            foreach ($found as $id => $assets) {
                $images[$id] = array_slice(array_values(array_unique(array_intersect_key($urls, $assets))), 0, self::PER_PAGE);
            }
        }

        return array_filter($images);
    }

    /**
     * The pages themselves and what's nested in them, each with the page it belongs to. An entry with a page of
     * its own shows its images there.
     *
     * @param int[] $ids
     * @return array<int, int>
     */
    private static function owners(array $ids, int $siteId): array
    {
        $pages = array_combine($ids, $ids);
        $owners = $ids;
        for ($depth = 0; $owners !== [] && $depth < self::DEPTH; $depth++) {
            $nested = (new Query())
                ->select(['o.elementId', 'o.ownerId'])
                ->from(['o' => CraftTable::ELEMENTS_OWNERS])
                ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[o.elementId]]')
                ->innerJoin(['s' => CraftTable::ELEMENTS_SITES], ['and', '[[s.elementId]] = [[o.elementId]]', ['s.siteId' => $siteId]])
                ->where(['o.ownerId' => $owners, 'e.enabled' => true, 'e.dateDeleted' => null, 's.enabled' => true, 's.uri' => null])
                ->orderBy(['o.sortOrder' => SORT_ASC])
                ->all();
            $owners = [];
            foreach ($nested as $row) {
                if (!isset($pages[(int)$row['elementId']])) {
                    $pages[(int)$row['elementId']] = $pages[(int)$row['ownerId']];
                    $owners[] = (int)$row['elementId'];
                }
            }
        }

        return $pages;
    }

    /**
     * @param int[] $ids Of assets
     * @return array<int, string>
     */
    private static function urls(array $ids, int $siteId): array
    {
        $urls = [];
        $prefer = Craft::$app->getSites()->getSiteById($siteId)->handle ?? null;
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach (Asset::find()->id($chunk)->siteId('*')->unique()->preferSites([$prefer])->all() as $asset) {
                // None for images that aren't public.
                $url = $asset->getUrl();
                if ($url !== null && $url !== '') {
                    $urls[(int)$asset->id] = Urls::absolute($url, $siteId);
                }
            }
        }

        return $urls;
    }
}
