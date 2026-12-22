<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\models\Site;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\models\SeoValue;
use wedevstudios\quickseo\Plugin;

/**
 * The same page on the project's other sites, for hreflang. One query reads them all, however many sites
 * there are.
 */
class Alternates extends Component
{
    /**
     * The versions of a page search engines may show, this one included, with `x-default` for everyone else.
     * Empty when there is only one. Every version gets the same list, so they always point back at each other.
     *
     * @return array<int, array{hreflang: string, url: string}>
     */
    public function forElement(ElementInterface $element): array
    {
        $sites = $this->sitesWith($element->getSite());
        if (count($sites) < 2 || $element->id === null || !$element::isLocalized()) {
            return [];
        }

        $uris = [];
        foreach ($this->rows($element, array_keys($sites)) as $siteId => $row) {
            if ($this->isShown($element, $sites[$siteId], $row)) {
                $uris[$siteId] = $row['uri'];
            }
        }

        return $this->list($uris, $sites);
    }

    /**
     * The same for many pages of one site at once, from the page index, for sitemaps.
     *
     * @param int[] $elementIds
     * @return array<int, array<int, array{hreflang: string, url: string}>> By element ID, those with other versions only
     */
    public function forPages(Site $site, array $elementIds): array
    {
        $sites = array_filter($this->sitesWith($site), static fn(Site $other): bool => $other->getEnabled());
        if (count($sites) < 2 || $elementIds === []) {
            return [];
        }
        $rows = (new Query())
            ->select(['s.elementId', 's.siteId', 's.uri'])
            ->from(['s' => CraftTable::ELEMENTS_SITES])
            ->innerJoin(['p' => Table::PAGES], '[[p.elementId]] = [[s.elementId]] AND [[p.siteId]] = [[s.siteId]]')
            ->where(['s.elementId' => $elementIds, 's.siteId' => array_keys($sites), 's.enabled' => true, 'p.noindex' => false, 'p.isCopy' => false])
            ->andWhere(['not', ['s.uri' => null]])
            ->all();
        $uris = [];
        foreach ($rows as $row) {
            $uris[(int)$row['elementId']][(int)$row['siteId']] = (string)$row['uri'];
        }
        $languages = array_map($this->hreflang(...), $sites);

        return array_filter(array_map(fn(array $own): array => $this->list(array_replace(array_intersect_key($languages, $own), $own), $sites, $languages), $uris));
    }

    /**
     * @param array<int, string> $uris The versions search engines may show, by site, in the sites' order
     * @param array<int, Site> $sites
     * @param array<int, string> $languages The sites' languages, when they are known already
     * @return array<int, array{hreflang: string, url: string}>
     */
    private function list(array $uris, array $sites, array $languages = []): array
    {
        $alternates = [];
        $default = null;
        foreach ($uris as $siteId => $uri) {
            $language = $languages[$siteId] ?? $this->hreflang($sites[$siteId]);
            // Two sites in the same language and region can't both be the version for it: the first one is.
            if (isset($alternates[$language])) {
                continue;
            }
            $alternates[$language] = ['hreflang' => $language, 'url' => Urls::page($uri, $siteId)];
            if ($default === null || $sites[$siteId]->primary) {
                $default = $alternates[$language]['url'];
            }
        }
        if (count($alternates) < 2) {
            return [];
        }

        return [...array_values($alternates), ['hreflang' => 'x-default', 'url' => $default]];
    }

    /**
     * The sites whose pages are versions of each other, in their order: those of the same site group, unless
     * the settings say the groups belong together.
     *
     * @return array<int, Site>
     */
    public function sitesWith(Site $site): array
    {
        $sites = [];
        foreach (Craft::$app->getSites()->getAllSites() as $other) {
            if ($other->hasUrls && ($other->groupId === $site->groupId || Plugin::getInstance()->getSettings()->alternatesAcrossGroups)) {
                $sites[$other->id] = $other;
            }
        }

        return $sites;
    }

    /**
     * A site's language as hreflang takes it: a language, a script and a region, nothing more.
     */
    public function hreflang(Site $site): string
    {
        $code = Plugin::getInstance()->getDefaults()->forSite($site->id)->text('hreflang') ?: (string)$site->language;
        $parts = explode('-', str_replace('_', '-', $code));
        $clean = [strtolower($parts[0])];
        foreach (array_slice($parts, 1) as $part) {
            if (strlen($part) === 4 && ctype_alpha($part)) {
                $clean[] = ucfirst(strtolower($part));
            } elseif (strlen($part) === 2 && ctype_alpha($part)) {
                $clean[] = strtoupper($part);
            }
        }

        return implode('-', $clean);
    }

    /**
     * @param int[] $siteIds
     * @return array<int, array{uri: string, noindex: ?bool, canonical: ?string}> By site ID, in the sites' order
     */
    private function rows(ElementInterface $element, array $siteIds): array
    {
        $query = (new Query())
            ->select(['siteId', 'uri'])
            ->from(CraftTable::ELEMENTS_SITES)
            ->where(['elementId' => $element->id, 'siteId' => $siteIds, 'enabled' => true])
            ->andWhere(['not', ['uri' => null]]);
        // What editors set on the other versions, read from the JSON so their whole content isn't loaded.
        $uid = SeoField::of($element)?->layoutElement?->uid;
        if ($uid !== null) {
            $query->addSelect([
                'noindex' => Compat::jsonValue('content', [$uid, 'noindex']),
                'canonical' => Compat::jsonValue('content', [$uid, 'canonical']),
            ]);
        }
        $found = [];
        foreach ($query->all() as $row) {
            $found[(int)$row['siteId']] = [
                'uri' => (string)$row['uri'],
                'noindex' => SeoValue::flag($row['noindex'] ?? null),
                'canonical' => $row['canonical'] ?? null,
            ];
        }

        return array_replace(array_intersect_key(array_fill_keys($siteIds, []), $found), $found);
    }

    /**
     * Whether search engines may show a version: not when it's noindex or a copy of another page.
     *
     * @param array{uri: string, noindex: ?bool, canonical: ?string} $row
     */
    private function isShown(ElementInterface $element, Site $site, array $row): bool
    {
        if (!$site->getEnabled()) {
            return false;
        }
        $defaults = Plugin::getInstance()->getDefaults();
        if ($row['noindex'] ?? $defaults->resolve(Defaults::scopesOf($element), $site->uid)->flag('noindex')) {
            return false;
        }

        return !$row['canonical'] || Urls::same(Urls::absolute($row['canonical'], $site->id), Urls::page($row['uri'], $site->id));
    }
}
