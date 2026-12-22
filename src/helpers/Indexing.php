<?php

namespace wedevstudios\quickseo\helpers;

use Craft;
use wedevstudios\quickseo\Plugin;

/**
 * Whether search engines may index this copy of the site. Only the live one should be: a staging site in
 * search results competes with it.
 */
final class Indexing
{
    private const LIVE_NAMES = ['production', 'prod', 'live', 'main', 'master', 'www'];
    private const OTHER_NAMES = ['dev', 'develop', 'development', 'local', 'test', 'testing', 'stage', 'staging', 'preview', 'qa', 'uat', 'sandbox', 'ci', 'ddev'];

    public static function isAllowed(): bool
    {
        if (Craft::$app->getConfig()->getGeneral()->disallowRobots) {
            return false;
        }

        return self::isLiveEnvironment(
            Compat::environment(),
            Plugin::getInstance()->getSettings()->productionEnvironments,
            Compat::isDevMode(),
        );
    }

    /**
     * @param string[] $production The environments the settings name; empty to tell by the name
     */
    public static function isLiveEnvironment(string $name, array $production, bool $devMode): bool
    {
        $name = strtolower(trim($name));
        if ($production !== []) {
            return in_array($name, array_map('strtolower', $production), true);
        }
        if (in_array($name, self::LIVE_NAMES, true)) {
            return true;
        }
        if (array_intersect(preg_split('/[^a-z]+/', $name) ?: [], self::OTHER_NAMES)) {
            return false;
        }

        // A name that says nothing, or none: a site in dev mode isn't live.
        return !$devMode;
    }
}
