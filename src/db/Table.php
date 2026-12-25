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

    /** Which Search Console property a site has, and how far its figures have been fetched. */
    public const GSC_SITES = '{{%quickseo_gsc_sites}}';

    /** The pages and queries that figures are about, so each address and query is stored once. */
    public const GSC_KEYS = '{{%quickseo_gsc_keys}}';

    /** Clicks, times shown and position for each day: of a site, its pages and its queries. */
    public const GSC_DAYS = '{{%quickseo_gsc_days}}';

    /** What Google's index says about pages. */
    public const GSC_PAGES = '{{%quickseo_gsc_pages}}';

    /** The addresses that pages link to, and what was there when they were last opened. */
    public const ADDRESSES = '{{%quickseo_linkchecks}}';

    /** Which page links to which address. */
    public const LINKS = '{{%quickseo_links}}';

    /** When each site was audited, how far a running audit is, and the score it ended with. */
    public const AUDITS = '{{%quickseo_audits}}';

    /** What audits found and what's still so, with what people chose to ignore. */
    public const ISSUES = '{{%quickseo_auditissues}}';

    /** What somebody was told about: when it began, and when it was over. */
    public const ALERTS = '{{%quickseo_alerts}}';

    /** Who changed what about SEO, and whether they did it themselves or through an assistant. */
    public const ACTIVITY = '{{%quickseo_activity}}';

    /** How much AI each user had written on each site, by day. */
    public const AI_USAGE = '{{%quickseo_aiusage}}';

    /** Texts written by AI that wait for somebody to read them. */
    public const SUGGESTIONS = '{{%quickseo_suggestions}}';

    /** Imports from other plugins and files: how far each is, and what came of it. */
    public const IMPORTS = '{{%quickseo_imports}}';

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
            self::IMPORTS,
            self::SUGGESTIONS,
            self::AI_USAGE,
            self::ACTIVITY,
            self::ALERTS,
            self::ISSUES,
            self::AUDITS,
            self::LINKS,
            self::ADDRESSES,
            self::GSC_PAGES,
            self::GSC_DAYS,
            self::GSC_KEYS,
            self::GSC_SITES,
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
