# AI search

**SEO → AI search** shows how often AI assistants sent somebody to your site, and which pages AI crawlers fetched. What they
may do is under **SEO → Settings → AI search**.

## Crawlers

There are three kinds, and one switch for each:

- **Training:** crawlers that collect pages to train models. Switched off, robots.txt keeps out those that are known, and tells
  all others that you don't want it. Your place in search results stays the same.
- **AI search engines** can only name and link the pages they may read.
- **Assistants that open a page because somebody asks about it.** Some companies say that these don't follow robots.txt, because
  a browser doesn't either.

robots.txt asks. The companies that are listed say that they follow it; others may not. Your own rules in robots.txt count more
than these switches.

Google's AI Overviews and AI Mode use Google's normal crawler. To keep a site out of those, use “Search generative AI” in the
settings of Search Console.

## llms.txt and Markdown

Both are off at first, because nothing shows that they change your place in search results or in AI answers.

- **llms.txt** is a short list of your pages for tools that look for one. The same pages as in the sitemap are in it. Google
  ignores it, and no AI company says that its crawler reads it.
- **Pages as Markdown:** programs that ask for a page with `Accept: text/markdown` get its text without the design. It's made
  from the page as a visitor sees it, so nothing gets out that isn't on the page. Leave it off when a cache or CDN
  [gives everyone the same version](hosting.md).

## Visits

Quick SEO counts visits that come from ChatGPT, Perplexity, Copilot, Gemini and others, and pages that known AI crawlers fetch: a
number for each page and day, kept for 90 days. No IP addresses and no browsers are stored. Pages that a cache answers never get
to Craft, so there are at least as many as shown.

If Search Console is connected, it also shows how often your pages were linked in Google's AI features.
