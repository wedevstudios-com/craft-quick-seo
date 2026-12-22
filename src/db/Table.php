<?php

namespace wedevstudios\quickseo\db;

/**
 * The plugin's table names.
 */
final class Table
{
    /** Each site's identity and default social image: content, editable where admin changes are off. */
    public const SITES = '{{%quickseo_sites}}';

    /** What search engines are told about every page, for overviews and lists. */
    public const PAGES = '{{%quickseo_pages}}';

    /** Where visitors to an address without a page go, or that it's gone for good. */
    public const REDIRECTS = '{{%quickseo_redirects}}';

    /** Addresses that visitors asked for and that have no page. Nothing about the visitors. */
    public const NOT_FOUND = '{{%quickseo_notfound}}';

    /** How often AI assistants sent visitors and AI crawlers fetched pages, by day. Nothing about the visitors. */
    public const AI_TRAFFIC = '{{%quickseo_aitraffic}}';

    /** What background work has to remember, such as when it last ran. */
    public const STATE = '{{%quickseo_state}}';

    /** What was sent to IndexNow, and what came back. */
    public const INDEX_NOW = '{{%quickseo_indexnow}}';

    /** A note of the applied migrations, written when the plugin is uninstalled and its data stays. */
    public const KEPT = '{{%quickseo_kept}}';

    /**
     * Every table that holds the plugin's data, in the order they can be dropped.
     *
     * @return string[]
     */
    public static function data(): array
    {
        return [
            self::AI_TRAFFIC,
            self::NOT_FOUND,
            self::REDIRECTS,
            self::INDEX_NOW,
            self::STATE,
            self::PAGES,
            self::SITES,
        ];
    }
}
