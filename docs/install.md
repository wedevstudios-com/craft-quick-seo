# Installing and setting up

## Requirements

- Craft CMS 5.12 or later, or Craft CMS 6 with Craft's Yii 2 adapter (`craftcms/yii2-adapter`)
- PHP 8.2 or later, with `dom`, `intl` and `mbstring` (Craft 6 requires PHP 8.5)
- PostgreSQL, MySQL or MariaDB

## Install

From the control panel: **Settings → Plugins → Plugin Store**, search for *Quick SEO*, and install it. Or, in your
project's folder:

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

The first line lets Composer run a part of Craft's Yii 2 adapter, and `-W` lets it choose versions of shared packages that go
together. A site that has the adapter already needs neither.

That's all it needs to work. Every public page now has a title, a description, a canonical URL, social tags and structured
data, made from your content, and there's a sitemap at `/sitemap.xml` and a `/robots.txt`.

A new Craft 6 site comes with a `robots.txt` in its web folder, which visitors get instead of Quick SEO's. Delete that file.

**Is there SEOmatic, Retour or another SEO plugin on the site?** Read [Moving from SEOmatic or Retour](import.md) first. Two plugins
that both add tags give search engines everything twice.

## Set up

Open **SEO** and choose **Set up step by step**. It takes a few minutes, and each step can be skipped and come back to:

1. **SEO field:** adds the field to the sections, category groups and product types you choose. Editors use it to write a
   page's title and description. Without the field, a page has what's in the defaults.
2. **Other SEO plugins:** take over what they've stored. This step is only there when the site has one.
3. **Whose site is this?** The name, logo and profiles that search engines show for your organization.
4. **Titles:** how they end, such as “About us – Northwind”.
5. **Check:** Quick SEO opens a page as a visitor would, and looks for its tags, the sitemap and robots.txt.

The overview then lists what's left, the most important first.

### If the check finds no tags

Quick SEO adds its tags where a template has its `<title>`, or else near the top of `<head>`. A page without a `<head>` gets
none. If you'd rather place them yourself, [print them in your template](templates.md#choose-where-the-tags-go).

If the check says that a page has a tag twice, your template prints one as well. Quick SEO replaces a `<title>`, a description
and other tags it knows on elements' pages, but not everything a template may do. Remove what the check names.

## Environments

Search engines should only find the live site. Quick SEO goes by the environment's name (`CRAFT_ENVIRONMENT`): everything
called `dev`, `staging`, `test` and the like tells search engines to stay out with `noindex`, and sends nothing to IndexNow.
**SEO → Settings** shows what this environment counts as. If your live site has an unusual name, enter it there.

## Scheduled work

Some things happen at a time and not when somebody saves a page. Have your server run this every five minutes:

```
*/5 * * * * cd /path/to/site && php craft quick-seo/scheduler/run
```

On Craft 6 it's registered with Laravel's scheduler, so `php artisan schedule:run` in cron is enough. Without cron, Quick SEO
does the work about once an hour while somebody uses the control panel.

Longer work runs in Craft's queue. If yours only runs while somebody has the control panel open, set up
[a queue worker](https://craftcms.com/docs/5.x/system/queue.html).

## Deploying

Settings and defaults are in project config, so you change them where you develop, and deploy them. Where admin changes are
off, these screens only show what's set. These are content, and can be changed on the live site by anyone with the permission:
the SEO fields, site identity, redirects, the connection to Search Console, and what an audit found.

## Uninstalling

Uninstalling removes the plugin but leaves its tables, so redirects and site identities are there again if you come back. To
delete everything, switch on **Delete all SEO data when the plugin is uninstalled** in the general settings first. Remove the
SEO field under **Settings → Fields** as well.
