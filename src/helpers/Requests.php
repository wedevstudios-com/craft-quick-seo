<?php

namespace wedevstudios\quickseo\helpers;

use Craft;
use craft\base\ElementInterface;
use craft\web\Request;

/**
 * What the current web request is for. In the console there is none.
 */
final class Requests
{
    public static function web(): ?Request
    {
        $request = Craft::$app->getRequest();

        return $request instanceof Request ? $request : null;
    }

    /**
     * Whether a page of the site is being shown.
     */
    public static function isSite(): bool
    {
        return self::web()?->getIsSiteRequest() ?? false;
    }

    /**
     * Whether the page is shown to someone who was let in to see it before the public can.
     */
    public static function isPreview(): bool
    {
        $request = self::web();

        return $request !== null && ($request->getIsPreview() || $request->getHadToken());
    }

    /**
     * The page of a paginated list.
     */
    public static function pageNumber(): int
    {
        return max(1, self::web()?->getPageNum() ?? 1);
    }

    /**
     * The address that was asked for, within its site: the path with a slash at the start, and the query string.
     *
     * @return array{path: string, query: string}
     */
    public static function address(): array
    {
        $request = self::web();
        $path = $request?->getPathInfo() ?? '';
        $trigger = Craft::$app->getConfig()->getGeneral()->getPageTrigger();
        if ($request !== null && $request->getPageNum() > 1 && !str_starts_with($trigger, '?')) {
            $path .= "/$trigger" . $request->getPageNum();
        }

        return ['path' => Addresses::path($path), 'query' => $request?->getQueryStringWithoutPath() ?? ''];
    }

    /**
     * Whether somebody opens a page of the site the normal way, so that an answer other than the page is fine.
     */
    public static function isVisit(): bool
    {
        $request = self::web();

        return self::isSite()
            && ($request->getIsGet() || $request->getIsHead())
            && !$request->getIsActionRequest()
            && !self::isPreview();
    }

    /**
     * The element whose page this is.
     */
    public static function element(): ?ElementInterface
    {
        $urls = Craft::$app->getUrlManager();

        return self::isSite() && $urls instanceof \craft\web\UrlManager ? ($urls->getMatchedElement() ?: null) : null;
    }
}
