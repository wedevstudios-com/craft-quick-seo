<?php

namespace wedevstudios\quickseo\helpers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\models\Site;

/**
 * Pages anyone can see. Everything that shows pages outside Craft's own front end asks here, so drafts,
 * disabled, pending and expired pages never get out.
 */
final class PublicPages
{
    /**
     * The element whose public page is at a URI of a site; null when there is none.
     */
    public static function find(string $uri, Site $site): ?ElementInterface
    {
        if (!$site->getEnabled() || !$site->hasUrls) {
            return null;
        }
        $uri = trim($uri, '/');
        $element = Craft::$app->getElements()->getElementByUri($uri === '' ? Element::HOMEPAGE_URI : $uri, $site->id, true);

        return $element !== null && self::isPublic($element) ? $element : null;
    }

    /**
     * Whether visitors can open an element's page now.
     */
    public static function isPublic(ElementInterface $element): bool
    {
        // The route is null when the element isn't live, or its section has no template for this site.
        return $element->uri !== null
            && !$element->getIsDraft()
            && !$element->getIsRevision()
            && $element->getEnabledForSite()
            && $element->getRoute() !== null;
    }

    /**
     * The site and URI a URL on one of this install's sites is for.
     *
     * @return array{site: Site, uri: string, page: int}|null
     */
    public static function locate(string $url): ?array
    {
        $best = null;
        $path = self::comparable($url);
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if (!$site->hasUrls || !$site->getEnabled()) {
                continue;
            }
            $base = self::comparable(Urls::absolute((string)$site->getBaseUrl(), $site->id));
            if (($path === $base || str_starts_with("$path/", "$base/")) && ($best === null || strlen($base) > strlen($best[1]))) {
                $best = [$site, $base];
            }
        }
        if ($best === null) {
            return null;
        }
        $uri = rawurldecode(trim(substr($path, strlen($best[1])), '/'));
        $page = 1;
        $trigger = Craft::$app->getConfig()->getGeneral()->getPageTrigger();
        if (str_starts_with($trigger, '?')) {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $page = max(1, (int)($query[trim($trigger, '?=')] ?? 1));
        } elseif (preg_match('#^(?:(.*)/)?' . preg_quote($trigger, '#') . '(\d+)$#', $uri, $match)) {
            [$uri, $page] = [$match[1], max(1, (int)$match[2])];
        }

        return ['site' => $best[0], 'uri' => $uri, 'page' => $page];
    }

    /**
     * A URL's host, port and path, for comparing.
     */
    private static function comparable(string $url): string
    {
        $parts = parse_url(trim($url)) ?: [];

        return strtolower($parts['host'] ?? '') . (isset($parts['port']) ? ":{$parts['port']}" : '') . rtrim($parts['path'] ?? '', '/');
    }
}
