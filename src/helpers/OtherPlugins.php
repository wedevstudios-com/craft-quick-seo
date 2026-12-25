<?php

namespace wedevstudios\quickseo\helpers;

use Craft;

/**
 * Other plugins that do some of what this one does.
 */
final class OtherPlugins
{
    /** Plugins by handle: their name, and whether they add tags to the head by themselves. */
    private const KNOWN = [
        'seomatic' => ['name' => 'SEOmatic', 'tags' => true],
        'retour' => ['name' => 'Retour', 'tags' => false],
        'seo' => ['name' => 'SEO', 'tags' => false],
        'seo-fields' => ['name' => 'SEO Fields', 'tags' => false],
        'seomate' => ['name' => 'SEOMate', 'tags' => false],
        'sprout-seo' => ['name' => 'Sprout SEO', 'tags' => true],
        'redirect' => ['name' => 'Redirect', 'tags' => false],
        'vredirect' => ['name' => 'Redirect', 'tags' => false],
    ];

    /**
     * Those that are installed and enabled.
     *
     * @return array<string, string> Names by handle
     */
    public static function found(): array
    {
        $found = [];
        foreach (self::KNOWN as $handle => $plugin) {
            if (Craft::$app->getPlugins()->isPluginEnabled($handle)) {
                $found[$handle] = $plugin['name'];
            }
        }

        return $found;
    }

    /**
     * Those that put tags into pages without being asked, unless that's switched off in their settings.
     *
     * @return array<string, string> Names by handle
     */
    public static function withTags(): array
    {
        return array_filter(self::found(), static fn(string $handle): bool => self::KNOWN[$handle]['tags'] && self::isSwitchedOn($handle), ARRAY_FILTER_USE_KEY);
    }

    private static function isSwitchedOn(string $handle): bool
    {
        $settings = $handle === 'seomatic' ? Craft::$app->getPlugins()->getPlugin($handle)?->getSettings() : null;

        return $settings === null || (bool)(get_object_vars($settings)['renderEnabled'] ?? true);
    }
}
