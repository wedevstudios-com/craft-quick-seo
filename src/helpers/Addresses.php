<?php

namespace wedevstudios\quickseo\helpers;

use Craft;
use craft\base\Element;
use craft\models\Site;
use Normalizer;

/**
 * Addresses within a site, as redirects and the log of missing pages compare them: letter case, slashes at the end
 * and parameters that only count visits make no difference.
 */
final class Addresses
{
    /** The longest address a redirect can have. */
    public const LENGTH = 1000;

    /** Parameters that ads, newsletters and social networks add to links. */
    private const TRACKING = '/^(utm_\w+|gclid|gbraid|wbraid|dclid|gad_\w+|gclsrc|fbclid|msclkid|twclid|ttclid|li_fat_id|igshid|igsh|mc_[ce]id|_ga|_gl|yclid|srsltid|pk_\w+|mtm_\w+|matomo_\w+|hsa_\w+|_hs\w+|vero_\w+|oly_\w+)$/i';

    /**
     * A path as it's stored and shown: decoded, with one slash at the start and none at the end.
     */
    public static function path(string $path): string
    {
        $path = (string)preg_replace('/[\x00-\x1f\x7f]+/', '', mb_scrub($path, 'UTF-8'));
        $path = Normalizer::normalize($path) ?: $path;

        return '/' . trim((string)preg_replace('#/{2,}#', '/', $path), '/ ');
    }

    /**
     * The path of a page, from the URI Craft stores.
     */
    public static function ofUri(string $uri): string
    {
        return $uri === Element::HOMEPAGE_URI ? '/' : self::path($uri);
    }

    /**
     * A query string without what only counts visits, in a fixed order.
     */
    public static function query(string $query): string
    {
        $pairs = [];
        foreach (explode('&', $query) as $pair) {
            [$name, $value] = array_map(urldecode(...), explode('=', $pair, 2) + [1 => '']);
            if ($name !== '' && !preg_match(self::TRACKING, $name)) {
                $pairs[] = rawurlencode($name) . ($value !== '' ? '=' . rawurlencode($value) : '');
            }
        }
        sort($pairs);

        return implode('&', $pairs);
    }

    /**
     * What an address is looked up by.
     */
    public static function hash(string $path, string $query = ''): string
    {
        $query = self::query($query);

        return sha1(mb_strtolower(self::path($path) . ($query !== '' ? "?$query" : '')));
    }

    /**
     * Splits an address that somebody typed. It can be a path, or a whole URL of one of this install's sites, which
     * then says the site too.
     *
     * @return array{site: ?Site, path: string, query: string}|null Null when it's on another website
     */
    public static function typed(string $text, ?Site $site = null): ?array
    {
        $text = explode('#', trim($text), 2)[0];
        if (!preg_match('#^https?://#i', $text) && self::startsWithHost($text)) {
            $text = "https://$text";
        }
        $isUrl = (bool)preg_match('#^(https?:)?//#i', $text);
        if (!$isUrl && $site === null) {
            [$path, $query] = explode('?', $text, 2) + [1 => ''];

            return ['site' => null, 'path' => self::path(rawurldecode($path)), 'query' => $query];
        }
        // A path can also belong to a site in a folder of the chosen one.
        $url = $isUrl ? $text : rtrim(Urls::absolute((string)$site->getBaseUrl(), $site->id), '/') . '/' . ltrim($text, '/');
        $found = self::within($url);

        return $found ?? ($isUrl ? null : ['site' => $site] + self::typed($text));
    }

    /**
     * The site a URL belongs to, and its address there.
     *
     * @return array{site: Site, path: string, query: string}|null
     */
    public static function within(string $url): ?array
    {
        $best = null;
        // PHP's own function breaks characters that aren't encoded.
        $parts = parse_url(Urls::encode($url)) ?: [];
        $host = strtolower($parts['host'] ?? '') . (isset($parts['port']) ? ":{$parts['port']}" : '');
        $path = $parts['path'] ?? '/';
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if (!$site->hasUrls || Hosts::name($site) !== $host) {
                continue;
            }
            $base = rtrim((string)parse_url(Urls::absolute((string)$site->getBaseUrl(), $site->id), PHP_URL_PATH), '/');
            if (str_starts_with(rtrim($path, '/') . '/', "$base/") && ($best === null || strlen($base) > strlen($best[1]))) {
                $best = [$site, $base];
            }
        }

        return $best !== null ? ['site' => $best[0], 'path' => self::path(rawurldecode(substr($path, strlen($best[1])))), 'query' => $parts['query'] ?? ''] : null;
    }

    private static function startsWithHost(string $text): bool
    {
        $host = strtolower(explode('/', $text, 2)[0]);
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if ($host !== '' && $site->hasUrls && Hosts::name($site) === $host) {
                return true;
            }
        }

        return false;
    }
}
