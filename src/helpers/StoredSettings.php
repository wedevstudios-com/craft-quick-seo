<?php

namespace wedevstudios\quickseo\helpers;

use Craft;
use craft\helpers\ProjectConfig;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Activity;

/**
 * The plugin's settings as project config has them, which isn't what applies here when config/quick-seo.php says
 * something else for this environment.
 */
final class StoredSettings
{
    public static function get(): Settings
    {
        $settings = new Settings();
        $settings->setAttributes(self::values());

        return $settings;
    }

    /**
     * Saves some of the settings and leaves the others as they are.
     *
     * @param array<string, mixed> $values
     */
    public static function save(array $values): bool
    {
        $plugin = Plugin::getInstance();
        $names = $plugin->getSettings()->getAttributes();
        $values = array_intersect_key($values, $names);
        if ($values === []) {
            return true;
        }
        $before = self::get();
        // Craft keeps nothing but what it's given, so what other screens saved comes along.
        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, $values + array_intersect_key(self::values(), $names))) {
            return false;
        }
        $after = clone $before;
        $after->setAttributes($values);
        $plugin->getActivity()->logDifference(Activity::SETTINGS, Compat::withLanguage('en', static fn(): string => Craft::t('quick-seo', 'Settings')), $before->getAttributes(), $after->getAttributes());

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private static function values(): array
    {
        return ProjectConfig::unpackAssociativeArrays((array)Craft::$app->getProjectConfig()->get('plugins.' . Plugin::HANDLE . '.settings'));
    }
}
