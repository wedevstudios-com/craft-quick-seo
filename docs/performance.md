# Performance

An SEO plugin is part of every page view, so Quick SEO's costs are measured, and its tests fail when a limit is passed.

## On every page

Visitors download nothing extra: no scripts, no styles, no cookies. The tags of a typical page are 2.7 KB of HTML, or 0.9 KB as
they're sent.

| | Craft 5 | Craft 6 | Database queries | Limit in the tests |
|---|---|---|---|---|
| Tags of a page, from the cache | 0.1 ms | 0.2 ms | 0 | 0 queries |
| The same with 50 sites | 0.1 ms | 0.3 ms | 0 | 0 queries |
| First visit after a change | 5 ms | 6–9 ms | 6 | 12 queries |
| The same with 50 sites | 5 ms | 8–11 ms | 6 | No more than with 3 sites |

A page's tags stay in Craft's cache until something they depend on changes: the page, its image, its parents, the defaults or the
site's identity.

## Redirects

They're only looked up when there's no page, so other visits don't pay for them. The exception are redirects that apply **even if
there's a page**: up to 200 of them, kept in the cache.

| With 10,000 redirects | Craft 5 | Craft 6 | Database queries |
|---|---|---|---|
| An address with a redirect | 0.5–1.1 ms | 0.8–1.3 ms | 1 |
| An address without one | 0.5–1.2 ms | 0.9–1.4 ms | 1 |

## Large sites

Sitemaps for 100,000 addresses on three sites, with an image for each page: 51 files, 60 MB of XML.

| | Craft 5 | Craft 6 |
|---|---|---|
| Making all files | 9–12 s | 13–20 s |
| The slowest file | 0.4–0.5 s | 0.7–1.4 s |
| All files from the cache | 0.02 s | 0.05 s |
| Memory at most | 92 MB | 94 MB |

Files are made in the queue, one step each, so no step comes near the limits of a hosting company. Craft Cloud's is 15 minutes.

## In the control panel

Checking a text of 5,000 words takes 12–20 ms on the server. While somebody types, the browser does it without asking the server.

## How it was measured

On a laptop with an Apple M3 Max, PHP 8.5, PostgreSQL 18 and MariaDB 12.3; where the databases differ, both values are given. Times
are the middle of 60 runs. Your server will have other numbers, but the number of queries stays the same.

Both scripts come with the plugin's source code. They use the install that the tests make:

```
QS_TEST_DB=pgsql php tests/benchmark-pages craft5
QS_TEST_DB=pgsql php tests/benchmark-sitemaps craft5 100000
```
