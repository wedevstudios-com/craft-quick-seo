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
            self::INDEX_NOW,
            self::STATE,
            self::PAGES,
            self::SITES,
        ];
    }
}
