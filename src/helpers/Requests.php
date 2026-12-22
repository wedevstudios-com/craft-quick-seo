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
     * The element whose page this is.
     */
    public static function element(): ?ElementInterface
    {
        $urls = Craft::$app->getUrlManager();

        return self::isSite() && $urls instanceof \craft\web\UrlManager ? ($urls->getMatchedElement() ?: null) : null;
    }
}
