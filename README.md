<p align="center"><img src="src/icon.svg" width="100" height="100" alt=""></p>

# Quick SEO for Craft CMS

Titles and tags, structured data, sitemaps, redirects, content analysis, Search Console, site audits and controls for AI search, in
the Craft control panel. It works as soon as it's installed: every page gets its tags without a change to your templates.

## Features

**On every page**

- Titles, descriptions, canonical URLs, robots rules, social cards and `hreflang` links, from defaults for each section and what editors
  write in the SEO field.
- Previews of the search result and the shared link that follow what's typed, with the width Google allows.
- Structured data for articles, products, events, recipes, jobs, courses, local businesses and more, made from the fields you have, with
  a warning when something Google requires is missing.
- Fixed placeholders instead of code in settings: nothing an editor types is ever run on your server.

**Content analysis**

- Checks of the page's text, headings, links and images, with up to five focus keywords, in any language. Readability in English, German,
  French, Spanish and Dutch.
- A score for each page, and a table of all pages to compare and change titles and descriptions in one go.

**Finding your site**

- Sitemaps with images, languages and Google News, for sites with 100,000 pages. robots.txt, ads.txt and security.txt for each site.
- IndexNow tells Bing and others about changes right away.
- Search Console: clicks, searches and Google's index in the control panel. Connect with one button; the figures come straight from
  Google.

**Redirects**

- Made by themselves when a page moves or is deleted, or by hand: exact addresses, prefixes and patterns.
- A list of addresses that visitors don't find, with the closest page for each.

**Audits and alerts**

- An audit opens every page and lists what's broken, the most important first, with a link to where you fix it.
- Checks links to other websites, measures PageSpeed, and shows what a page really sends to search engines.
- An email or a webhook when the home page drops out of search, the sitemap fails or visitors run into missing pages.

**AI search**

- Decide which AI crawlers may read your site: for training, for search, or to answer somebody's question.
- llms.txt, pages as Markdown, and a count of the visitors that AI assistants send you.
- Titles and descriptions written by AI with your own provider, which somebody reads before they're used. Off until you switch it on.
- Tools for AI assistants through Craft's MCP server, with the same permissions as in the control panel.

**For developers and agencies**

- Everything in GraphQL and as JSON for headless sites. Events, console commands and settings for each environment.
- Imports SEOmatic's and Retour's data, with a check first that shows what will change.
- Works with Craft Commerce and Blitz, and is made for Craft Cloud too. A cached page needs no database query, also with 50 sites.
- Fourteen permissions, an activity log, and nothing stored about visitors.
- In English, German, French, Spanish and Dutch, with right-to-left layouts.

## Requirements

- Craft CMS 5.12 or later, or Craft CMS 6 with Craft's Yii 2 adapter (`craftcms/yii2-adapter`)
- PHP 8.2 or later, with `dom`, `intl` and `mbstring` (Craft 6 requires PHP 8.5)
- PostgreSQL, MySQL or MariaDB

## Installation

From the control panel: **Settings → Plugins → Plugin Store**, search for *Quick SEO*, and install it. Or, in your project's folder:

```bash
composer require wedevstudios/craft-quick-seo
php craft plugin/install quick-seo
```

On Craft 6:

```bash
composer config allow-plugins.yiisoft/yii2-composer true
composer require craftcms/yii2-adapter wedevstudios/craft-quick-seo -W
php artisan craft:plugin:install quick-seo
```

Then open **SEO** in the control panel. **Set up step by step** goes from a new install to a site that passes its own audit, and
[Moving from SEOmatic or Retour](docs/import.md) brings along what you have.

## Documentation

All of it is in [docs](docs/README.md).

## Support

Report bugs and ask questions in the [issue tracker](https://github.com/wedevstudios-com/craft-quick-seo/issues).

## Licence

Quick SEO is commercial software, released under the [Craft License](LICENSE.md). It's free to try on development sites; production sites
need a licence from the Craft Plugin Store.
