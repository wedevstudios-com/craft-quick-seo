<?php

namespace wedevstudios\quickseo\sitemap;

use wedevstudios\quickseo\helpers\Urls;

/**
 * Writes sitemaps as XML. A browser shows them as a readable list with a style sheet; no XSLT, which browsers
 * are giving up.
 *
 * @phpstan-type Page array{
 *     loc: string,
 *     lastmod: ?string,
 *     alternates?: array<int, array{hreflang: string, url: string}>,
 *     images?: string[],
 *     video?: array<string, string|int|null>|null,
 *     news?: array{name: string, language: string, date: string, title: string}|null
 * }
 */
final class Xml
{
    private const NAMESPACES = [
        'alternates' => ['xhtml', 'http://www.w3.org/1999/xhtml'],
        'images' => ['image', 'http://www.google.com/schemas/sitemap-image/1.1'],
        'video' => ['video', 'http://www.google.com/schemas/sitemap-video/1.1'],
        'news' => ['news', 'http://www.google.com/schemas/sitemap-news/0.9'],
    ];

    /**
     * @param iterable<array{url: string, lastmod: ?string}> $files
     */
    public static function index(iterable $files, string $styles): string
    {
        $xml = self::start($styles) . "<sitemapindex xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach ($files as $file) {
            $xml .= '<sitemap>' . self::tag('loc', Urls::encode($file['url'])) . self::tag('lastmod', self::date($file['lastmod'])) . "</sitemap>\n";
        }

        return "$xml</sitemapindex>\n";
    }

    /**
     * @param iterable<Page> $pages
     */
    public static function pages(iterable $pages, string $styles): string
    {
        $body = '';
        $used = [];
        foreach ($pages as $page) {
            $body .= '<url>' . self::tag('loc', Urls::encode($page['loc'])) . self::tag('lastmod', self::date($page['lastmod']));
            foreach (array_keys(self::NAMESPACES) as $part) {
                if (!empty($page[$part])) {
                    $used[$part] = true;
                    $body .= match ($part) {
                        'alternates' => self::alternates($page[$part]),
                        'images' => self::images($page[$part]),
                        'video' => self::video($page[$part]),
                        'news' => self::news($page[$part]),
                    };
                }
            }
            $body .= "</url>\n";
        }
        $namespaces = '';
        foreach (array_intersect_key(self::NAMESPACES, $used) as [$prefix, $uri]) {
            $namespaces .= " xmlns:$prefix=\"$uri\"";
        }

        return self::start($styles) . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\"$namespaces>\n$body</urlset>\n";
    }

    private static function start(string $styles): string
    {
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<?xml-stylesheet type=\"text/css\" href=\"" . self::escape($styles) . "\"?>\n";
    }

    /**
     * @param array<int, array{hreflang: string, url: string}> $alternates
     */
    private static function alternates(array $alternates): string
    {
        $xml = '';
        foreach ($alternates as $alternate) {
            $xml .= '<xhtml:link rel="alternate" hreflang="' . self::escape($alternate['hreflang']) . '" href="' . self::escape(Urls::encode($alternate['url'])) . '"/>';
        }

        return $xml;
    }

    /**
     * @param string[] $images
     */
    private static function images(array $images): string
    {
        return implode('', array_map(static fn(string $url): string => '<image:image>' . self::tag('image:loc', Urls::encode($url)) . '</image:image>', $images));
    }

    /**
     * @param array<string, string|int|null> $video
     */
    private static function video(array $video): string
    {
        $url = static fn(string $name): string => isset($video[$name]) ? Urls::encode((string)$video[$name]) : '';

        // The order is the schema's.
        return '<video:video>'
            . self::tag('video:thumbnail_loc', $url('thumbnail'))
            . self::tag('video:title', (string)$video['title'])
            . self::tag('video:description', (string)$video['description'])
            . self::tag('video:content_loc', $url('content'))
            . self::tag('video:player_loc', $url('player'))
            . self::tag('video:duration', isset($video['duration']) ? (string)$video['duration'] : '')
            . self::tag('video:expiration_date', (string)($video['expires'] ?? ''))
            . self::tag('video:publication_date', (string)($video['published'] ?? ''))
            . '</video:video>';
    }

    /**
     * @param array{name: string, language: string, date: string, title: string} $news
     */
    private static function news(array $news): string
    {
        return '<news:news><news:publication>' . self::tag('news:name', $news['name']) . self::tag('news:language', $news['language']) . '</news:publication>'
            . self::tag('news:publication_date', self::date($news['date'])) . self::tag('news:title', $news['title']) . '</news:news>';
    }

    /**
     * An element with text; nothing when there is no text.
     */
    private static function tag(string $name, string $text): string
    {
        return $text === '' ? '' : "<$name>" . self::escape($text) . "</$name>";
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * A date from the database, which are in UTC, as sitemaps have it.
     */
    private static function date(?string $date): string
    {
        return $date === null ? '' : str_replace(' ', 'T', substr($date, 0, 19)) . '+00:00';
    }
}
