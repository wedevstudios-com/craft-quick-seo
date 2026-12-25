# Events

Quick SEO has a small number of events for modules and plugins. They're triggered by the services that do the work, so
a change made here counts everywhere: in the page's head, in GraphQL, in the JSON endpoint, in the control panel's
previews and for AI assistants.

Listen to them in your module's `init()` method. The examples are the same on Craft 5 and Craft 6.

| Event | When |
|---|---|
| [`Pages::EVENT_DEFINE_PAGE`](#change-what-a-page-says) | It's been worked out what an element's page says. |
| [`Sitemaps::EVENT_REGISTER_PAGES`](#add-pages-to-the-sitemap) | A site's sitemap is made. |
| [`RootFiles::EVENT_DEFINE_FILE`](#change-robotstxt-and-other-files) | robots.txt, llms.txt, a sitemap or another file is about to be sent. |
| [`Redirects::EVENT_DEFINE_REDIRECT`](#decide-where-an-address-leads) | It's been looked up where an address without a page leads. |
| [`Redirects::EVENT_AFTER_CHANGE`](#hear-about-changed-redirects) | Redirects were added, changed or deleted. |
| [`Audits::EVENT_AFTER_AUDIT`](#hear-about-audits-and-alerts) | An audit is done. |
| [`Alerts::EVENT_AFTER_ALERT`](#hear-about-audits-and-alerts) | Something went wrong with a site, or is over. |
| [`Caches::EVENT_AFTER_INVALIDATE_ALL`](#clear-a-cache-of-your-own) | Settings changed what every page says. |
| [`CurrentPage::EVENT_OUTPUT`](#clear-a-cache-of-your-own) | A page's tags are about to be printed. |

The services are in the namespace `wedevstudios\quickseo\services`, the event classes in `wedevstudios\quickseo\events`.

## Change what a page says

`$event->element` is the element, `$event->page` a `PageSeo` object with everything Quick SEO says about it. The object
never changes; put another one in its place with `with()`:

```php
use wedevstudios\quickseo\events\DefinePageEvent;
use wedevstudios\quickseo\services\Pages;
use yii\base\Event;

Event::on(Pages::class, Pages::EVENT_DEFINE_PAGE, function(DefinePageEvent $event) {
    if ($event->element->section?->handle === 'jobs' && $event->element->closed) {
        $event->page = $event->page->with([
            'title' => "{$event->page->title} (filled)",
            'noindex' => true,
        ]);
    }
});
```

You can change `title`, `description`, `noindex`, `nofollow`, `robots`, `canonical`, `alternates`, `social`, `breadcrumbs`
and `schema`. The structured data takes over a new title, description and breadcrumbs by itself. Texts for social media are
values of their own, in `social`: change them too if they should differ from what's in the SEO field.

- What you return is cached together with the page, until the element or something it's made of changes. If yours depends
  on anything else, such as the time or an API, use `craft.quickSeo.set()` in the template instead.
- Never use anything about the visitor here. The next one gets the same answer.
- Sitemaps and the lists in the control panel go by the SEO field and the defaults, not by this event. To keep a page out
  of the sitemap, set “noindex” in its field or in the defaults.

## Add pages to the sitemap

For pages that aren't elements, such as those of a module's own route. Paths are within the site, and `lastmod` can be
left out:

```php
use wedevstudios\quickseo\events\RegisterSitemapPagesEvent;
use wedevstudios\quickseo\services\Sitemaps;

Event::on(Sitemaps::class, Sitemaps::EVENT_REGISTER_PAGES, function(RegisterSitemapPagesEvent $event) {
    if ($event->site->handle === 'default') {
        $event->pages[] = ['path' => 'tools/calculator', 'lastmod' => new DateTime('2026-05-04')];
    }
});
```

Sitemaps are cached for up to a day. Call `Plugin::getInstance()->getCaches()->invalidateAll()` when your list changes and
can't wait. For a handful of fixed addresses you need no code: add them in **Settings → Sitemaps**.

## Change robots.txt and other files

`$event->file` is the name of the file, `$event->text` what's in it:

```php
use wedevstudios\quickseo\events\DefineFileEvent;
use wedevstudios\quickseo\services\RootFiles;

Event::on(RootFiles::class, RootFiles::EVENT_DEFINE_FILE, function(DefineFileEvent $event) {
    if ($event->file === 'robots.txt') {
        $event->text .= "\nUser-agent: ExampleBot\nDisallow: /\n";
    }
});
```

It's triggered for every request, so keep it quick. It covers `robots.txt`, `llms.txt`, `ads.txt`, `security.txt`,
`sitemap.xml`, `sitemap.css` and each file the sitemap lists. A file that's turned off in the settings has no event.

## Decide where an address leads

Triggered when somebody asks for an address that has no page, whether there's a redirect for it or not.
`$event->statusCode` and `$event->url` say where it leads now, or are null:

```php
use wedevstudios\quickseo\events\DefineRedirectEvent;
use wedevstudios\quickseo\services\Redirects;

Event::on(Redirects::class, Redirects::EVENT_DEFINE_REDIRECT, function(DefineRedirectEvent $event) {
    if ($event->statusCode === null && preg_match('~^/product/(\d+)$~', $event->path, $match)) {
        $event->statusCode = 301;
        $event->url = "/shop/item-$match[1]";
    }
});
```

- `statusCode` can be 301, 302, 307 or 308 with a `url`, or 410 or 451 without one. Null means “not found”, and so does
  anything else.
- `url` is a full URL or a path within the site. **Never build a full URL from what the visitor sent**: anybody could then
  use your site to send people elsewhere.

## Hear about changed redirects

For whatever keeps a copy of the rules, such as a CDN. `$event->redirects` has them as they were and as they are:

```php
use wedevstudios\quickseo\events\RedirectsEvent;
use wedevstudios\quickseo\services\Redirects;

Event::on(Redirects::class, Redirects::EVENT_AFTER_CHANGE, function(RedirectsEvent $event) {
    foreach ($event->redirects as $redirect) {
        MyCdn::purge($redirect->source);
    }
});
```

After a file was imported, the list has only the rules that count even if there's a page, because an import can have many
thousands.

## Hear about audits and alerts

```php
use wedevstudios\quickseo\events\AlertEvent;
use wedevstudios\quickseo\events\AuditEvent;
use wedevstudios\quickseo\services\Alerts;
use wedevstudios\quickseo\services\Audits;

Event::on(Audits::class, Audits::EVENT_AFTER_AUDIT, function(AuditEvent $event) {
    Craft::info("{$event->site->handle}: {$event->score} out of 100", 'my-module');
});

Event::on(Alerts::class, Alerts::EVENT_AFTER_ALERT, function(AlertEvent $event) {
    MyPager::send($event->title, $event->text, $event->url);
});
```

An alert has a `kind`: `home`, `sitemap`, `missing`, `traffic` or `links`. `isOver` is true when the trouble has passed.
With a listener of your own you need no email address or webhook in the settings. Alerts that are turned off there have no
event.

## Clear a cache of your own

Quick SEO clears Craft's caches itself, and works with Blitz without any setup. For another cache that keeps whole pages:

- `Caches::EVENT_AFTER_INVALIDATE_ALL` is triggered when defaults, a site's identity or the settings change. Clear all pages
  then.
- `CurrentPage::EVENT_OUTPUT` is triggered while a page is made, right before its tags are printed. Ask
  `Plugin::getInstance()->getCurrentPage()->seo()` there what the page is made of.
