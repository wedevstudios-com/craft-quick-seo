<?php

namespace wedevstudios\quickseo\compat\craft6;

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\DependencyAwareCache\Dependency\TagDependency;
use CraftCms\DependencyAwareCache\Facades\DependencyCache;
use DateTime;

/**
 * Cached data that hangs on Craft 6's element cache tags. Craft 6 holds invalidations back until the open
 * database transaction commits; until then, cached data with one of those tags is out of date and isn't used.
 */
final class Cache
{
    /**
     * @param callable(): mixed $make
     * @param string[] $tags
     */
    public static function remember(string $key, callable $make, array $tags): mixed
    {
        $collector = app(CacheDependencyCollector::class);
        $invalidator = app(CacheInvalidator::class);
        $cached = DependencyCache::get($key);
        if (is_array($cached) && array_key_exists('data', $cached) && !$invalidator->hasPending($cached['tags'])) {
            // The page being rendered depends on the same elements.
            $collector->apply($cached['tags'], $cached['expires']);

            return $cached['data'];
        }

        $dependencies = $collector->start();
        try {
            $data = $make();
        } finally {
            $collector->stop($dependencies);
        }
        $tags = [...$dependencies->getTags(), ...$tags];
        $duration = $dependencies->getDuration();
        if ($duration !== 0 && !$invalidator->hasPending($tags)) {
            DependencyCache::put(
                $key,
                ['data' => $data, 'tags' => $tags, 'expires' => $dependencies->expiryTimestamp],
                $duration,
                new TagDependency($tags),
            );
        }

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
        $invalidator = app(CacheInvalidator::class);
        $cached = DependencyCache::get($key);
        if (is_array($cached) && array_key_exists('data', $cached) && !$invalidator->hasPending($tags)) {
            return $cached['data'];
        }
        $dependency = new TagDependency($tags);
        $dependency->evaluate(DependencyCache::store());
        [$data, $seconds] = $make();
        // When something changed meanwhile, the data may be from before the change.
        if (!$invalidator->hasPending($tags) && !$dependency->isChanged(DependencyCache::store())) {
            DependencyCache::put($key, ['data' => $data], max(1, $seconds), $dependency);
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
        app(CacheDependencyCollector::class)->apply($tags, $expires?->getTimestamp());
    }

    /**
     * @param string[] $tags
     */
    public static function invalidate(array $tags): void
    {
        app(CacheInvalidator::class)->invalidateTags(array_values($tags));
    }
}
