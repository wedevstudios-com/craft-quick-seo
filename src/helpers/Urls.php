<?php

namespace wedevstudios\quickseo\helpers;

use Craft;
use craft\base\Element;
use craft\helpers\UrlHelper;

/**
 * Absolute URLs. Search engines and social networks need them, and a site's base URL can be a path.
 */
final class Urls
{
    /**
     * The URL of a page of a site, from the URI Craft stores.
     */
    public static function page(string $uri, int $siteId): string
    {
        return self::absolute(UrlHelper::siteUrl($uri === Element::HOMEPAGE_URI ? '' : $uri, null, null, $siteId), $siteId);
    }

    public static function absolute(string $url, int $siteId): string
    {
        if ($url === '' || preg_match('#^https?://#i', $url)) {
            // Craft 6 leaves the slash off a home page at the root of its host.
            return preg_match('#^https?://[^/?\#]+$#i', $url) ? "$url/" : $url;
        }
        $base = (string)Craft::$app->getSites()->getSiteById($siteId)?->getBaseUrl();
        $parts = parse_url($base);
        $request = Craft::$app->getRequest();
        $scheme = $parts['scheme'] ?? (!$request->getIsConsoleRequest() && $request->getIsSecureConnection() ? 'https' : 'http');
        if (str_starts_with($url, '//')) {
            return "$scheme:$url";
        }
        if (isset($parts['host'])) {
            $host = "$scheme://{$parts['host']}" . (isset($parts['port']) ? ":{$parts['port']}" : '');
        } else {
            $host = $request->getIsConsoleRequest() ? '' : rtrim((string)$request->getHostInfo(), '/');
        }

        return $host . '/' . ltrim($url, '/');
    }

    /**
     * A URL with only the characters a URL may have, for files and services that don't tidy it up themselves.
     */
    public static function encode(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (is_string($host) && preg_match('/[^\x21-\x7e]/', $host)) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            $url = $ascii !== false ? substr_replace($url, $ascii, (int)strpos($url, $host), strlen($host)) : $url;
        }

        return (string)preg_replace_callback('/[^\x21-\x7e]|["<>\\\\^`{|}]/', static fn(array $match): string => rawurlencode($match[0]), $url);
    }

    /**
     * Whether two URLs are the same page: letter case of the host, a default port, a trailing slash and the
     * fragment make no difference.
     */
    public static function same(string $a, string $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }

    private static function normalize(string $url): string
    {
        $parts = parse_url(trim($url));
        if ($parts === false) {
            return $url;
        }
        $port = $parts['port'] ?? null;
        $scheme = strtolower($parts['scheme'] ?? '');
        if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
            $port = null;
        }

        return "$scheme://" . strtolower($parts['host'] ?? '') . ($port ? ":$port" : '')
            . rawurldecode(rtrim($parts['path'] ?? '', '/')) . (isset($parts['query']) ? "?{$parts['query']}" : '');
    }
}
