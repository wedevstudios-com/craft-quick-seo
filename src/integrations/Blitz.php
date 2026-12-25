<?php

namespace wedevstudios\quickseo\integrations;

use Craft;
use craft\events\CancelableEvent;
use putyourlightson\blitz\Blitz as BlitzPlugin;
use putyourlightson\blitz\models\SiteUriModel;
use putyourlightson\blitz\services\CacheRequestService;
use wedevstudios\quickseo\events\RedirectsEvent;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\models\PageSeo;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Caches;
use wedevstudios\quickseo\services\CurrentPage;
use wedevstudios\quickseo\services\Redirects;
use yii\base\Event;

/**
 * Keeps Blitz's static pages up to date. Blitz follows the elements and fields a page's template reads, but not
 * the plugin's settings, nor what the plugin has cached itself.
 */
final class Blitz
{
    private static bool $refreshing = false;

    public static function register(): void
    {
        if (!class_exists(BlitzPlugin::class)) {
            return;
        }
        Event::on(Caches::class, Caches::EVENT_AFTER_INVALIDATE_ALL, static function(): void {
            if (self::plugin() === null || self::$refreshing) {
                return;
            }
            // Once for each request, however many settings it saves.
            self::$refreshing = true;
            Craft::$app->onAfterRequest(static function(): void {
                self::$refreshing = false;
                self::plugin()?->refreshCache->refreshAll();
            });
        });
        // A redirect for an address that has a page is never asked for while the page's file is there.
        Event::on(Redirects::class, Redirects::EVENT_AFTER_CHANGE, static fn(RedirectsEvent $event) => self::clear($event->redirects));
        // Its cache has one answer for each address: the page as HTML.
        Event::on(CacheRequestService::class, CacheRequestService::EVENT_IS_CACHEABLE_REQUEST, static function(CancelableEvent $event): void {
            $event->isValid = $event->isValid && !Plugin::getInstance()->getMarkdownViews()->isWanted();
        });
        Event::on(CurrentPage::class, CurrentPage::EVENT_OUTPUT, static fn() => self::follow(Plugin::getInstance()->getCurrentPage()->seo()));
    }

    /**
     * Tells Blitz what the page's tags are made of.
     */
    private static function follow(PageSeo $page): void
    {
        $data = self::plugin()?->generateCache->generateData;
        $element = Plugin::getInstance()->getCurrentPage()->element();
        if ($data === null || $element === null) {
            return;
        }
        // Without a site it means every site: the page also lists its versions in other languages.
        $data->addElementId((int)$element->id);
        $layout = $element->getFieldLayout();
        foreach ($layout?->getCustomFields() ?? [] as $field) {
            $data->addElementIdsTrackField([(int)$element->id], $layout, $field->handle, $field instanceof SeoField ? null : $element->siteId);
        }
        if (($page->social['image']['id'] ?? 0) > 0) {
            $data->addElementId($page->social['image']['id']);
        }
        foreach ($page->breadcrumbs as $crumb) {
            if ($crumb['id'] !== null) {
                $data->addElementId($crumb['id'], $page->siteId);
            }
        }
    }

    /**
     * Drops the pages that redirects now stand in for, whatever Blitz's refresh mode is. For prefixes and patterns all
     * pages are refreshed anyway.
     *
     * @param Redirect[] $redirects
     */
    private static function clear(array $redirects): void
    {
        $pages = [];
        foreach ($redirects as $redirect) {
            if ($redirect->early && $redirect->matchType === Redirect::EXACT) {
                foreach ($redirect->siteId !== null ? [$redirect->siteId] : Craft::$app->getSites()->getAllSiteIds() as $siteId) {
                    $pages[] = new SiteUriModel(['siteId' => $siteId, 'uri' => ltrim($redirect->source, '/')]);
                }
            }
        }
        if ($pages !== []) {
            self::plugin()?->refreshCache->refreshSiteUris($pages, [], true);
        }
    }

    private static function plugin(): ?BlitzPlugin
    {
        $plugin = Craft::$app->getPlugins()->getPlugin('blitz');

        return $plugin instanceof BlitzPlugin ? $plugin : null;
    }
}
