# Sitemaps, robots.txt and IndexNow

## Sitemaps

`/sitemap.xml` lists the sitemaps of all sites on a host: one for each section, category group and product type, and more when
one has too many pages. You don't have to set anything up.

- **In it:** every page that's live and that search engines may show, with its versions in other languages, its images and the
  date of its last change.
- **Never in it:** drafts, disabled, pending and expired entries, pages with `noindex`, and pages that name another one as the
  original.
- To leave out a section, an entry type or a product type, look at its **Defaults**. For one page, use the SEO field.
- **Pages that only your templates make**, such as an archive, can be added under **Settings → Sitemaps**, or
  [with an event](events.md).
- **Google News:** switch on **News articles, for Google News** in the defaults of a section. Its articles of the last two days
  are then in a file of their own.

A change shows at once. Files that didn't change are kept, so a sitemap with 100,000 pages is quick too.

## robots.txt and other files

Under **Settings → robots.txt and other files** you can write your own rules for `robots.txt`, and the texts of `ads.txt` and
`security.txt`. The line with the sitemap, the rules for [AI crawlers](ai-search.md) and the date until which `security.txt` is
valid are added by themselves. On a copy of the site that [isn't live](install.md#environments), `robots.txt` is another one without the
sitemap. It keeps crawlers out, except for those of Google and Bing: they have to open a page to see that it's `noindex`. Quick SEO warns about lines that crawlers wouldn't understand.

These files are for a whole host. Sites that share one, such as `example.com` and `example.com/de/`, share the files.

**A file in the web folder counts more.** A new Craft 6 site comes with a `web/robots.txt` (or `public/robots.txt`). Your web
server serves that one, and Craft is never asked. The settings tell you if there's one; delete it to use Quick SEO's.

robots.txt says what crawlers should leave alone. It doesn't hide a page from search results. For that, set **Show this page in
search results** to no.

## IndexNow

IndexNow tells Bing, Yandex, Naver, Seznam and others at once when a page is new, has changed or is gone. Google doesn't take
part. Switch it on under **Settings → IndexNow**. Quick SEO makes the key and serves it.

Only the live site sends something: the addresses of the pages that changed, your host name and the key, to api.indexnow.org.
Changes are collected, so an import of a thousand entries is one message. The settings list what was sent and what came back.
