<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\elements\Category;
use craft\elements\Entry;
use craft\events\ConfigEvent;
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
        $path = $this->path($scope, $uid, $siteUid);
        if ($values === []) {
            Craft::$app->getProjectConfig()->remove($path, 'Update SEO defaults');
        } else {
            Craft::$app->getProjectConfig()->set($path, $values, 'Update SEO defaults');
        }
        // Craft tells a handler about its path once per request, so the second change would go unnoticed.
        Plugin::getInstance()->getCaches()->invalidateAll();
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
