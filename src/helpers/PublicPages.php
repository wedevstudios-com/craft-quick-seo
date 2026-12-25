<?php

namespace wedevstudios\quickseo\helpers;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\models\Site;

/**
 * Pages anyone can see. Everything that shows pages outside Craft's own front end asks here, so drafts,
 * disabled, pending and expired pages never get out.
 */
final class PublicPages
{
    /** The states in which visitors don't get to see an element, whatever type it is. */
    private const HIDDEN = ['disabled', 'archived', 'draft', 'pending', 'expired'];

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
        // The route is null when the element's section has no template for this site.
        return $element->uri !== null && self::isLive($element) && $element->getRoute() !== null;
    }

    /**
     * Whether an element, and every element it's part of, is switched on and within its dates. Craft doesn't ask
     * that of entries in fields: it opens a chapter of a page that's switched off, and one that's part of a draft
     * isn't a draft itself.
     */
    public static function isLive(ElementInterface $element): bool
    {
        foreach (self::chain($element) as $part) {
            if ($part === null || $part->dateDeleted !== null || $part->getIsDraft() || $part->getIsRevision() || in_array($part->getStatus(), self::HIDDEN, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * An element, its owner, that one's owner and so on; null in the end when there should be another one.
     *
     * @return iterable<ElementInterface|null>
     */
    public static function chain(ElementInterface $element): iterable
    {
        while (true) {
            yield $element;
            if (!$element instanceof NestedElementInterface || $element->getOwnerId() === null) {
                return;
            }
            $element = $element->getOwner();
            if ($element === null) {
                yield null;

                return;
            }
        }
    }

    /**
     * The site and URI a URL on one of this install's sites is for.
     *
     * @return array{site: Site, uri: string, page: int}|null
     */
    public static function locate(string $url): ?array
    {
        // Browsers and servers don't agree on what these mean, so an address with them could lead somewhere else.
        $isPlain = preg_match('/[\\\\\x00-\x20\x7F]/', trim($url)) === 0 && parse_url(trim($url), PHP_URL_USER) === null;
        if (!$isPlain) {
            return null;
        }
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
