<?php

namespace wedevstudios\quickseo\compat\craft5;

use Craft;
use DateTime;
use yii\caching\TagDependency;

/**
 * Cached data that hangs on Craft 5's element cache tags.
 */
final class Cache
{
    /**
     * @param callable(): mixed $make
     * @param string[] $tags
     */
    public static function remember(string $key, callable $make, array $tags): mixed
    {
        $cache = Craft::$app->getCache();
        $elements = Craft::$app->getElements();
        $cached = $cache->get($key);
        if (is_array($cached) && array_key_exists('data', $cached)) {
            // The page being rendered depends on the same elements.
            if ($elements->getIsCollectingCacheInfo()) {
                $elements->collectCacheTags($cached['tags']);
            }

            return $cached['data'];
        }

        $elements->startCollectingCacheInfo();
        try {
            $data = $make();
        } finally {
            [$dependency, $duration] = $elements->stopCollectingCacheInfo();
        }
        $elementTags = $dependency !== null ? array_values($dependency->tags) : [];
        $cache->set(
            $key,
            ['data' => $data, 'tags' => $elementTags],
            $duration,
            new TagDependency(['tags' => [...$elementTags, ...$tags]]),
        );

        return $data;
    }

    /**
     * Returns cached data, or makes and caches it, without noting the elements it's made from.
     *
     * @param callable(): array{0: mixed, 1: int} $make The data, and for how many seconds it's good
     * @param string[] $tags
     */
    public static function keep(string $key, callable $make, array $tags): mixed
    {
        $cache = Craft::$app->getCache();
        $cached = $cache->get($key);
        if (is_array($cached) && array_key_exists('data', $cached)) {
            return $cached['data'];
        }
        $dependency = new TagDependency(['tags' => $tags]);
        $dependency->evaluateDependency($cache);
        [$data, $seconds] = $make();
        // When something changed meanwhile, the data may be from before the change.
        if (!$dependency->isChanged($cache)) {
            $cache->set($key, ['data' => $data], max(1, $seconds), $dependency);
        }

        return $data;
    }

    /**
     * Makes what's being cached depend on tags, and expire at a time.
     *
     * @param string[] $tags
     */
    public static function depend(array $tags, ?DateTime $expires): void
    {
        $elements = Craft::$app->getElements();
        if ($elements->getIsCollectingCacheInfo()) {
            $elements->collectCacheTags($tags);
            if ($expires !== null) {
                $elements->setCacheExpiryDate($expires);
            }
        }
    }

    /**
     * @param string[] $tags
     */
    public static function invalidate(array $tags): void
    {
        TagDependency::invalidate(Craft::$app->getCache(), $tags);
    }
}
