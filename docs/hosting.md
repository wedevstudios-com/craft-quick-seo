# Caching and hosting

## Craft's own caches

A page's tags are part of the page. Inside `{% cache %}` they're right too, because Quick SEO adds them to the finished page. When
a default, the site's identity or a setting changes, Craft's template caches are cleared.

## Static caches, such as Blitz

Blitz stores finished pages, tags included, and notices by itself when an entry changes. Quick SEO tells it when defaults or
settings change, and when a redirect replaces a page. Some things to know:

- **Alternative text of an image** is in a page's tags. Blitz doesn't notice when only that changes. Save the page, or clear its
  cache.
- **Redirects** work for all addresses without a page, because those aren't in the cache.
- **Counts:** Craft isn't asked for a page from the cache, so visits from AI assistants to those pages aren't counted.
- **Pages as Markdown:** a cache that gives everyone the same version of an address mixes up the two. Leave them off then.

## Craft Cloud

Quick SEO writes no files, runs its longer work in steps that fit in Craft Cloud's queue, and clears the edge cache when tags
change. Two things help there:

- **Redirects at the gateway:** **Redirects → Import and export → For Craft Cloud** gives you the redirects for `craft-cloud.yaml`.
- **Scheduled work:** add `php craft quick-seo/scheduler/run` as a command that runs every five minutes.

## Headless

Tags, redirects, sitemaps and robots.txt come through [GraphQL](graphql.md). Set each site's base URL to the address of your front
end, because canonical URLs and sitemaps are made from it.

## Several servers

Everything that's shared is in the database and in Craft's cache. Use a cache that all servers share, as Craft itself recommends.
