<?php

namespace wedevstudios\quickseo\audit;

use Craft;

/**
 * What an audit looks for, the most important first.
 */
final class Kinds
{
    public const BAD = 'bad';
    public const WARN = 'warn';

    /** What findings are counted in. */
    private const PAGES = 'pages';
    private const LINKS = 'links';
    private const IMAGES = 'images';
    private const REDIRECTS = 'redirects';
    private const SITE = 'site';

    /** Those that are found on a page when it's opened: how much they matter, and what's counted. */
    private const ON_PAGES = [
        'silent' => [self::BAD, self::PAGES],
        'error' => [self::BAD, self::PAGES],
        'elsewhere' => [self::BAD, self::PAGES],
        'hidden' => [self::BAD, self::PAGES],
        'blocked' => [self::BAD, self::PAGES],
        'no-title' => [self::BAD, self::PAGES],
        'no-tags' => [self::BAD, self::PAGES],
        'double-tags' => [self::BAD, self::PAGES],
        'other-canonical' => [self::BAD, self::PAGES],
        'lost-canonical' => [self::BAD, self::PAGES],
        'schema' => [self::BAD, self::PAGES],
        'languages' => [self::WARN, self::PAGES],
        'no-alt' => [self::WARN, self::IMAGES],
        'thin' => [self::WARN, self::PAGES],
        'no-heading' => [self::WARN, self::PAGES],
        'heading-order' => [self::WARN, self::PAGES],
    ];

    /** Those that take all pages to find. */
    private const ON_SITE = [
        'robots' => [self::BAD, self::SITE],
        'sitemap' => [self::BAD, self::SITE],
        'broken-link' => [self::BAD, self::LINKS],
        'broken-redirect' => [self::BAD, self::REDIRECTS],
        'no-description' => [self::WARN, self::PAGES],
        'same-title' => [self::WARN, self::PAGES],
        'same-description' => [self::WARN, self::PAGES],
        'lonely' => [self::WARN, self::PAGES],
        'detour' => [self::WARN, self::LINKS],
        'redirect-chain' => [self::WARN, self::REDIRECTS],
    ];

    /**
     * @return string[]
     */
    public static function onPages(): array
    {
        return array_keys(self::ON_PAGES);
    }

    /**
     * @return string[]
     */
    public static function onSite(): array
    {
        return array_keys(self::ON_SITE);
    }

    /**
     * @return string[] In the order they're shown
     */
    public static function all(?string $level = null): array
    {
        $kinds = self::ON_SITE + self::ON_PAGES;
        $order = ['robots', 'sitemap', 'silent', 'error', 'broken-link', 'broken-redirect'];
        $kinds = array_replace(array_intersect_key(array_flip($order), $kinds), $kinds);

        return array_keys(array_filter($kinds, static fn(array $kind): bool => $level === null || $kind[0] === $level));
    }

    public static function isKnown(string $kind): bool
    {
        return isset(self::ON_PAGES[$kind]) || isset(self::ON_SITE[$kind]);
    }

    public static function level(string $kind): string
    {
        return (self::ON_PAGES + self::ON_SITE)[$kind][0];
    }

    /**
     * How many there are, in words.
     */
    public static function count(string $kind, int $number, int $pages): string
    {
        return match ((self::ON_PAGES + self::ON_SITE)[$kind][1]) {
            self::LINKS => $pages > 0
                ? Craft::t('quick-seo', '{number, plural, one{# link} other{# links}} on {pages, plural, one{# page} other{# pages}}', ['number' => $number, 'pages' => $pages])
                : Craft::t('quick-seo', '{number, plural, one{# link} other{# links}}', ['number' => $number]),
            self::IMAGES => Craft::t('quick-seo', '{number, plural, one{# image} other{# images}} on {pages, plural, one{# page} other{# pages}}', ['number' => $number, 'pages' => $pages]),
            self::REDIRECTS => Craft::t('quick-seo', '{number, plural, one{# redirect} other{# redirects}}', ['number' => $number]),
            self::PAGES => Craft::t('quick-seo', '{number, plural, one{# page} other{# pages}}', ['number' => $pages]),
            default => '',
        };
    }

    /**
     * What a kind is called, and why it matters.
     *
     * @return array{title: string, text: string}
     */
    public static function describe(string $kind): array
    {
        [$title, $text] = match ($kind) {
            'robots' => [Craft::t('quick-seo', 'Your robots.txt needs a look'), Craft::t('quick-seo', 'Search engines read it before anything else.')],
            'sitemap' => [Craft::t('quick-seo', 'Search engines can’t open the sitemap'), Craft::t('quick-seo', 'They find new pages later without it.')],
            'silent' => [Craft::t('quick-seo', 'Pages don’t answer'), Craft::t('quick-seo', 'The server gave no answer, or took more than 15 seconds.')],
            'error' => [Craft::t('quick-seo', 'Pages show an error'), Craft::t('quick-seo', 'Visitors and search engines get an error instead of the page.')],
            'broken-link' => [Craft::t('quick-seo', 'Links lead to pages that don’t exist'), Craft::t('quick-seo', 'A dead end for visitors and search engines.')],
            'broken-redirect' => [Craft::t('quick-seo', 'Redirects lead to pages that don’t exist'), Craft::t('quick-seo', 'Visitors of the old address still find nothing.')],
            'elsewhere' => [Craft::t('quick-seo', 'Pages send visitors elsewhere'), Craft::t('quick-seo', 'They redirect, so search engines never see them, though they’re in the sitemap.')],
            'hidden' => [Craft::t('quick-seo', 'Pages are hidden from search by something else'), Craft::t('quick-seo', 'They say “noindex”, but not because of Quick SEO. Look in your templates and the web server’s settings.')],
            'blocked' => [Craft::t('quick-seo', 'robots.txt closes off pages'), Craft::t('quick-seo', 'They’re open to search, but Google may not read them.')],
            'no-title' => [Craft::t('quick-seo', 'Pages have no title'), Craft::t('quick-seo', 'Search results need one.')],
            'no-tags' => [Craft::t('quick-seo', 'Quick SEO’s tags are missing'), Craft::t('quick-seo', 'What you enter doesn’t reach these pages. Turn on “Add the tags to every page by itself”, or print them in your template.')],
            'double-tags' => [Craft::t('quick-seo', 'Pages have tags twice'), Craft::t('quick-seo', 'Search engines may take the wrong one. Remove those in your template, or switch off the other plugin that adds them.')],
            'other-canonical' => [Craft::t('quick-seo', 'Pages show another canonical URL'), Craft::t('quick-seo', 'A template sets its own, so search engines may list the wrong address.')],
            'lost-canonical' => [Craft::t('quick-seo', 'Pages say they’re copies of one that can’t be found'), Craft::t('quick-seo', 'Their canonical URL leads to a page that’s missing, hidden from search or a copy itself.')],
            'schema' => [Craft::t('quick-seo', 'Structured data is incomplete'), Craft::t('quick-seo', 'Google can’t show these pages in a special way.')],
            'languages' => [Craft::t('quick-seo', 'Links to other languages don’t match'), Craft::t('quick-seo', 'A template adds its own, so search engines may show the wrong language.')],
            'no-description' => [Craft::t('quick-seo', 'Pages have no description'), Craft::t('quick-seo', 'Google picks a passage from the page instead.')],
            'same-title' => [Craft::t('quick-seo', 'Pages share a title'), Craft::t('quick-seo', 'People can’t tell them apart in search results.')],
            'same-description' => [Craft::t('quick-seo', 'Pages share a description'), Craft::t('quick-seo', 'It can’t say what’s special about each.')],
            'no-alt' => [Craft::t('quick-seo', 'Images have no alternative text'), Craft::t('quick-seo', 'Screen readers and image search skip them.')],
            'lonely' => [Craft::t('quick-seo', 'No page links here'), Craft::t('quick-seo', 'Visitors can only find these through search or the sitemap.')],
            'detour' => [Craft::t('quick-seo', 'Links take a detour'), Craft::t('quick-seo', 'They lead to an old address that redirects. Link to the new one.')],
            'redirect-chain' => [Craft::t('quick-seo', 'Redirects lead to other redirects'), Craft::t('quick-seo', 'Each extra step slows the visitor down.')],
            'thin' => [Craft::t('quick-seo', 'Pages have very little text'), Craft::t('quick-seo', 'Under {number, number} words.', ['number' => PageChecks::FEW_WORDS])],
            'no-heading' => [Craft::t('quick-seo', 'Pages have no main heading'), Craft::t('quick-seo', 'An <h1> tells people and search engines what the page is about.')],
            'heading-order' => [Craft::t('quick-seo', 'Headings skip a level'), Craft::t('quick-seo', 'People who use a screen reader find their way by the levels.')],
            default => [$kind, ''],
        };

        return ['title' => $title, 'text' => $text];
    }
}
