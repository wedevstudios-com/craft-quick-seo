<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use wedevstudios\quickseo\helpers\Compat;

/**
 * The plugin's cached data. It hangs on Craft's element cache tags, so a cached page is forgotten when the
 * element, or anything read to describe it, is saved.
 */
class Caches extends Component
{
    /** After settings changed what every page says. For static caches that don't follow Craft's own caches. */
    public const EVENT_AFTER_INVALIDATE_ALL = 'afterInvalidateAll';

    /** Tag on everything the plugin caches. */
    public const TAG = 'quick-seo';

    /** Part of every key; raise it when the shape of cached data changes. */
    private const FORMAT = 2;

    /**
     * Returns cached data, or makes and caches it. The elements read while making it are noted, and changes to
     * them clear it. Cache arrays and plain values, not objects, so an update can't meet an old class.
     *
     * @template T
     * @param callable(): T $make
     * @param string[] $tags
     * @return T
     */
    public function remember(string $key, callable $make, array $tags = []): mixed
    {
        // The config version changes with every change to project config, so a page made by a request that began
        // before a change can't outlive it.
        $config = Craft::$app->getInfo()->configVersion;

        return Compat::remember('quick-seo:' . self::FORMAT . ":$config:$key", $make, [...$tags, self::TAG]);
    }

    /**
     * The same for data made from too many elements to depend on each one: only the tags and the time clear it.
     *
     * @param callable(): array{0: mixed, 1: int} $make The data, and for how many seconds it's good
     * @param string[] $tags
     */
    public function keep(string $key, callable $make, array $tags = []): mixed
    {
        $config = Craft::$app->getInfo()->configVersion;

        return Compat::keep('quick-seo:' . self::FORMAT . ":$config:$key", $make, [...$tags, self::TAG]);
    }

    /**
     * Forgets everything the plugin cached, and tells Craft that pages changed, which also clears template
     * caches and Craft Cloud's edge cache. Other static caches can listen to the event.
     */
    public function invalidateAll(): void
    {
        Compat::invalidateTags([self::TAG]);
        Craft::$app->getElements()->invalidateAllCaches();
        $this->trigger(self::EVENT_AFTER_INVALIDATE_ALL);
    }
}
