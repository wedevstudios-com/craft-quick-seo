<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\elements\Category;
use craft\elements\Entry;
use craft\events\ConfigEvent;
use craft\models\Section;
use InvalidArgumentException;
use wedevstudios\quickseo\models\DefaultValues;
use wedevstudios\quickseo\Plugin;

/**
 * The defaults: what a section's, entry type's, product type's or category group's pages get when nobody set
 * anything on the page itself. They are structure, so they live in project config.
 *
 * A value is looked for from the most specific place to the most general one:
 *
 * 1. the entry type (or product type, or category group), for the page's site and then for all sites
 * 2. the section, likewise
 * 3. the site, and then all sites
 * 4. the plugin's built-in values
 */
class Defaults extends Component
{
    public const PATH = Plugin::PROJECT_CONFIG_PATH . '.defaults';

    /** What defaults can belong to. `site` stands for everything on a site. */
    public const SCOPES = ['site', 'section', 'entryType', 'productType', 'categoryGroup'];

    /** Stands in for a site's UID where a default is for all sites. */
    public const ALL_SITES = 'all';

    /** Whether `save()` is changing the project config, and does the rest itself. */
    private bool $isSaving = false;

    /**
     * What is set in one place, without what it inherits.
     *
     * @return array<string, mixed>
     */
    public function get(string $scope, ?string $uid = null, ?string $siteUid = null): array
    {
        $values = Craft::$app->getProjectConfig()->get($this->path($scope, $uid, $siteUid));

        return is_array($values) ? $values : [];
    }

    /**
     * Replaces what is set in one place. Values that are empty or invalid are left out, and inherit.
     *
     * @param array<string, mixed> $values
     */
    public function save(string $scope, ?string $uid, ?string $siteUid, array $values): void
    {
        $values = DefaultValues::sanitize($values, $scope === 'site');
        $before = $this->get($scope, $uid, $siteUid);
        $path = $this->path($scope, $uid, $siteUid);
        $this->isSaving = true;
        try {
            if ($values === []) {
                Craft::$app->getProjectConfig()->remove($path, 'Update SEO defaults');
            } else {
                Craft::$app->getProjectConfig()->set($path, $values, 'Update SEO defaults');
            }
        } finally {
            $this->isSaving = false;
        }
        // Craft tells a handler about its path once per request, so the second change would go unnoticed.
        Plugin::getInstance()->getCaches()->invalidateAll();
        Plugin::getInstance()->getPageIndex()->rebuild(in_array($scope, ['site', 'entryType'], true) ? null : "$scope:$uid");
        $this->note($scope, $uid, $siteUid, $before, $values);
    }

    /**
     * Writes down what changed: files and rules for AI crawlers apart from what pages get.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function note(string $scope, ?string $uid, ?string $siteUid, array $before, array $after): void
    {
        $site = $siteUid !== null ? Craft::$app->getSites()->getSiteByUid($siteUid, true) : null;
        $siteName = $site !== null ? Craft::t('site', $site->getName()) : null;
        $label = null;
        foreach ($this->places() as $list) {
            foreach ($list['places'] as $place) {
                $label = $place['scope'] === $scope && $place['uid'] === $uid ? $place['label'] : $label;
            }
        }
        $others = array_flip(DefaultValues::OTHER_SCREENS);
        $activity = Plugin::getInstance()->getActivity();
        $activity->logDifference(Activity::DEFAULTS, implode(' – ', array_filter([$label, $siteName])), array_diff_key($before, $others), array_diff_key($after, $others), $site?->id);
        $activity->logDifference(Activity::FILES, $siteName ?? (string)$label, array_intersect_key($before, $others), array_intersect_key($after, $others), $site?->id);
    }

    public function forElement(ElementInterface $element): DefaultValues
    {
        return $this->resolve(self::scopesOf($element), $element->getSite()->uid);
    }

    public function forSite(int $siteId): DefaultValues
    {
        return $this->resolve([], Craft::$app->getSites()->getSiteById($siteId)->uid);
    }

    /**
     * What applies in one place, with what it inherits, for the settings screens.
     *
     * @param array<int, array{string, string}> $scopes The scopes and UIDs, the most specific first
     */
    public function resolve(array $scopes, string $siteUid): DefaultValues
    {
        $all = Craft::$app->getProjectConfig()->get(self::PATH);
        $all = is_array($all) ? $all : [];
        $levels = [];
        foreach ([...$scopes, ['site', '']] as [$scope, $uid]) {
            $values = $uid === '' ? ($all[$scope] ?? []) : ($all[$scope][$uid] ?? []);
            $levels[] = ['level' => "$scope:site", 'values' => $values[$siteUid] ?? []];
            $levels[] = ['level' => $scope, 'values' => $values[self::ALL_SITES] ?? []];
        }

        return new DefaultValues($levels);
    }

    /**
     * What applies in one place before anything is set there.
     */
    public function inherited(string $scope, ?string $uid, ?string $siteUid): DefaultValues
    {
        $places = [];
        if ($scope !== 'site') {
            $places[] = [$scope, $uid];
            if ($scope === 'entryType') {
                // An entry type can be in several sections, which can say different things.
                $sections = array_filter(Craft::$app->getEntries()->getAllSections(), static fn(Section $section): bool => in_array($uid, array_column($section->getEntryTypes(), 'uid'), true));
                if (count($sections) === 1) {
                    $places[] = ['section', reset($sections)->uid];
                }
            }
        }
        $places[] = ['site', null];

        $levels = [];
        foreach ($places as [$place, $placeUid]) {
            $isOwn = $place === $scope && $placeUid === $uid;
            if ($siteUid !== null && !$isOwn) {
                $levels[] = ['level' => "$place:site", 'values' => $this->get($place, $placeUid, $siteUid)];
            }
            if ($siteUid !== null || !$isOwn) {
                $levels[] = ['level' => $place, 'values' => $this->get($place, $placeUid)];
            }
        }

        return new DefaultValues($levels);
    }

    /**
     * Everything that has pages, for the list on the defaults screens. Entry types are only listed where a
     * section has more than one.
     *
     * @return array<int, array{heading: string, places: array<int, array{scope: string, uid: ?string, label: string, isChanged: bool}>}>
     */
    public function places(): array
    {
        $place = fn(string $scope, ?string $uid, string $label): array => [
            'scope' => $scope,
            'uid' => $uid,
            'label' => $label,
            'isChanged' => $this->isChanged($scope, $uid),
        ];
        $sections = $types = $groups = $products = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            if (array_filter($section->getSiteSettings(), static fn(object $settings): bool => (bool)$settings->hasUrls) === []) {
                continue;
            }
            $sections[] = $place('section', $section->uid, Craft::t('site', $section->name));
            if (count($section->getEntryTypes()) > 1) {
                foreach ($section->getEntryTypes() as $type) {
                    $types[$type->uid] ??= $place('entryType', $type->uid, Craft::t('site', $type->name));
                }
            }
        }
        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            $groups[] = $place('categoryGroup', $group->uid, Craft::t('site', $group->name));
        }
        if (class_exists('craft\\commerce\\Plugin') && Craft::$app->getPlugins()->isPluginEnabled('commerce')) {
            foreach (\craft\commerce\Plugin::getInstance()->getProductTypes()->getAllProductTypes() as $type) {
                $products[] = $place('productType', $type->uid, Craft::t('site', $type->name));
            }
        }

        return array_values(array_filter([
            ['heading' => '', 'places' => [$place('site', null, Craft::t('quick-seo', 'Whole site'))]],
            ['heading' => Craft::t('quick-seo', 'Sections'), 'places' => $sections],
            ['heading' => Craft::t('quick-seo', 'Entry types'), 'places' => array_values($types)],
            ['heading' => Craft::t('quick-seo', 'Categories'), 'places' => $groups],
            ['heading' => Craft::t('quick-seo', 'Products'), 'places' => $products],
        ], static fn(array $list): bool => $list['places'] !== []));
    }

    /**
     * Whether anything at all is set.
     */
    public function areChanged(): bool
    {
        $all = Craft::$app->getProjectConfig()->get(self::PATH);

        return is_array($all) && array_filter($all) !== [];
    }

    /**
     * Whether something is set in a place, for any site.
     */
    private function isChanged(string $scope, ?string $uid): bool
    {
        $values = Craft::$app->getProjectConfig()->get(implode('.', array_filter([self::PATH, $scope, $uid])));

        return is_array($values) && array_filter($values) !== [];
    }

    /**
     * The scopes an element belongs to, the most specific first.
     *
     * @return array<int, array{string, string}>
     */
    public static function scopesOf(ElementInterface $element): array
    {
        if ($element instanceof Entry) {
            $scopes = [['entryType', $element->getType()->uid]];
            if ($element->getSection() !== null) {
                $scopes[] = ['section', $element->getSection()->uid];
            }

            return $scopes;
        }
        if ($element instanceof Category) {
            return [['categoryGroup', $element->getGroup()->uid]];
        }
        if (is_a($element, 'craft\commerce\elements\Product')) {
            return [['productType', $element->getType()->uid]];
        }

        return [];
    }

    /**
     * The project config changed, such as when a deployment applied it: pages cached with the old defaults are
     * out of date.
     */
    public function handleChange(ConfigEvent $event): void
    {
        if ($this->isSaving) {
            return;
        }
        Plugin::getInstance()->getPageIndex()->rebuild();
        Plugin::getInstance()->getCaches()->invalidateAll();
    }

    /**
     * Takes away the defaults of a section, entry type, product type, category group or site that was deleted.
     */
    public function forget(string $scope, string $uid): void
    {
        $projectConfig = Craft::$app->getProjectConfig();
        $all = $projectConfig->get(self::PATH);
        if (!is_array($all) || $projectConfig->getIsApplyingExternalChanges()) {
            return;
        }
        if (isset($all[$scope][$uid])) {
            $projectConfig->remove(self::PATH . ".$scope.$uid", 'Remove SEO defaults');
        }
        foreach ($scope === 'site' ? array_diff(self::SCOPES, ['site']) : [] as $other) {
            foreach ($all[$other] ?? [] as $otherUid => $values) {
                if (isset($values[$uid])) {
                    $projectConfig->remove(self::PATH . ".$other.$otherUid.$uid", 'Remove SEO defaults');
                }
            }
        }
    }

    private function path(string $scope, ?string $uid, ?string $siteUid): string
    {
        if (!in_array($scope, self::SCOPES, true) || ($scope === 'site') !== ($uid === null)) {
            throw new InvalidArgumentException("Invalid scope for SEO defaults: $scope");
        }
        foreach ([$uid, $siteUid] as $part) {
            if ($part !== null && !preg_match('/^[a-zA-Z0-9-]+$/', $part)) {
                throw new InvalidArgumentException('Invalid UID for SEO defaults.');
            }
        }

        return implode('.', array_filter([self::PATH, $scope, $uid, $siteUid ?? self::ALL_SITES]));
    }
}
