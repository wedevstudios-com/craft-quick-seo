# Moving from SEOmatic or Retour

Quick SEO reads the data these plugins have stored in the same database. It changes nothing in it, so you can go back for as long
as they're installed.

**Keep SEOmatic and Retour installed until the import is done on the live site too.** Uninstalling a plugin where you develop also
uninstalls it on the live site with the next deployment, and can delete what it has stored there. On Craft 5, the content of a
field whose plugin is gone is also lost when somebody saves the entry.

## In short

Where you develop the site:

1. Install Quick SEO next to them.
2. Open **SEO → Set up step by step**, and add the SEO field to the same sections that have SEOmatic's field. The next step leads
   to the import. Do that before the rest of the setup: what's set in Quick SEO already stays, and isn't imported.
3. Under **SEO → Settings → Import**, choose **Check**, for SEOmatic and for Retour: each has its own button. It shows what an
   import would do, and which data can't be taken over, with the reason. Nothing changes yet. If a section with SEOmatic's field
   has no SEO field yet, there's a button to add it.
4. Choose **Import now** for each of them. Then [write the texts again](#titles-and-files-made-by-twig-code) that are made by Twig
   code: the notes show the code and where it was. They come up in every later check too, since Quick SEO can't know that you've
   done it.
5. Search your templates for `seomatic`, and [replace what you find](#in-your-templates). A template that still uses it shows an
   error once SEOmatic is gone. If you use `humans.txt`, open `/humans.txt` and save it as a file in the web folder.
6. Switch off SEOmatic's tags under **SEOmatic → Plugin Settings → General → Automatic Render Enabled**. Leave it installed.
7. Finish the setup, and run **SEO → Audit**. It finds pages that still have tags twice.

On the live site:

8. Make a backup of the database, and deploy with the project config. Defaults, files and sitemap pages come with it.
9. **Import there right away**, under **SEO → Settings → Import** or with the commands below. Pages, identities and redirects are
   content, so they aren't in your project config. Until you import them, pages have their defaults instead of the titles and
   descriptions that editors typed into SEOmatic's fields.
10. Look at a few pages with **SEO → Audit → Page inspector**, and enter `https://your-site/sitemap.xml` in Google Search Console.
    SEOmatic's sitemap had another address.

When all is well, where you develop the site:

11. Make a backup of the database. Remove SEOmatic's field under **Settings → Entry Types** from each field layout, with its tab
    if that's empty now, and delete it under **Settings → Fields**. Uninstall SEOmatic and Retour under **Settings → Plugins**, and
    then remove them with `composer remove nystudio107/craft-seomatic nystudio107/craft-retour`. Deploy that. If Quick SEO still
    offers the import on the live site afterwards, only their old tables are left there. They do no harm.

Until step 11, entries have the fields of both plugins, often each in a tab called “SEO”. Tell your editors which one counts.

An import that runs twice changes nothing the second time. What's set in Quick SEO already stays, unless you choose **Replace
what's set here already**. For big sites there are `php craft quick-seo/import/seomatic` and `php craft quick-seo/import/retour`,
both with `--dry-run`.

## What comes over from SEOmatic

| From SEOmatic | To Quick SEO |
|---|---|
| Titles, descriptions, social texts and images, robots, canonical URLs and sitemap options in its fields | The SEO field of the same entries |
| Content SEO of sections, category groups and product types | Defaults. Values taken from a field become placeholders, such as `{field:summary}`. |
| Identity, social accounts and verification codes | Site identity |
| robots.txt, ads.txt, security.txt | The same files |
| Additional sitemap URLs | Pages in the sitemap |

SEOmatic adds the site's name to titles for search, but not to those for social media unless you chose that. The import keeps it
that way, so some pages get a social title that's their title without the site's name.

### Titles and files made by Twig code

They have to be written again by hand. SEOmatic runs code that's typed into its settings, and Quick SEO never does, so that nobody
who can edit a text can run code on your server. The check lists each of these with its code. Most are written again in a minute
with [placeholders](pages.md#defaults). Where a title depends on something, say it in the template:

```twig
{% if entry.section.handle == 'journal' and entry.postDate < date('-2 years') %}
    {% set seo = craft.quickSeo.page(entry) %}
    {% do craft.quickSeo.set({title: seo.title ~ ' (archive)', socialTitle: seo.social.title ~ ' (archive)'}) %}
{% endif %}
```

Several sections can share a template, so ask for the section if this is only for one of them.

### What doesn't come over

- `humans.txt`. Save yours as a file in the web folder.
- The addresses of SEOmatic's sitemaps, such as `/sitemaps-1-sitemap.xml`. Search engines find the new one through `robots.txt`.
- Tags that search engines and social networks don't need: `og:see_also`, `twitter:creator`, `referrer`, and the links to the home
  page and the author. Quick SEO prints the profiles of your organization as structured data, and the site's own name on X as
  `twitter:site`. X takes titles, descriptions and images from the `og:` tags, so they aren't there a second time.
- The `Referrer-Policy` header. If you need it, set it on your web server.
- Tracking scripts. They aren't SEO, and Quick SEO has none. Put them in your template, or use a plugin made for them.

Defaults, files and sitemap pages are part of project config. Where admin changes are off, the import leaves them out and says so.

### In your templates

**SEOmatic adds the site's name to a title you set in a template. Quick SEO takes it as it is**, for search and for social media.
So write it with the name, in the order and with the separator you use. To have it in search results only, as with SEOmatic:

```twig
{% do craft.quickSeo.set({
    title: "Results for “#{query}” | #{craft.quickSeo.identity().name}",
    socialTitle: "Results for “#{query}”",
}) %}
```

| SEOmatic | Quick SEO |
|---|---|
| `{% do seomatic.meta.seoTitle('…') %}` | `{% do craft.quickSeo.set({title: '…'}) %}` |
| `{% do seomatic.meta.seoDescription('…') %}` | `{% do craft.quickSeo.set({description: '…'}) %}` |
| `{% do seomatic.meta.canonicalUrl('…') %}` | `{% do craft.quickSeo.set({canonical: '…'}) %}` |
| `{% do seomatic.meta.robots('noindex') %}` | `{% do craft.quickSeo.set({noindex: true}) %}` |
| `seomatic.site.identity` | [`craft.quickSeo.identity()`](templates.md) |

## What comes over from Retour

Redirects with their kind, status, site, priority and whether they're on, and the missing addresses that have no page and no
redirect yet.
Two things work differently:

- **Patterns.** Retour replaces the part of the address that matches and keeps the rest. In Quick SEO the new address is all there
  is, with `$1`, `$2` … for what should be kept. The import rewrites patterns where that's needed, so `^/blog/` → `/news/` becomes
  `^/blog/(.*)$` → `/news/$1`. The few that it can't be sure about are in the notes. A pattern that asks for a slash at the end,
  such as `^/blog/(.*)$`, also counts for `/blog`.
- **Patterns for whole URLs**, with the domain, aren't taken over. Quick SEO's are for what comes after the domain; choose the site
  instead.

Redirects through Craft Cloud's gateway or your web server aren't in Retour's data and go on as before.

## Other plugins

Data from other plugins comes over as CSV: redirects under **SEO → Redirects → Import and export**, and titles and descriptions as
described here.

## CSV files

**SEO → Content → Import and export** gives you a file with a row for each page you can edit. Change it in a spreadsheet, and import
it again.

- Rows belong to pages by `id` and `site`. `url` and `name` are only there for you to read.
- The columns with values are `title`, `description`, `keywords`, `socialTitle`, `socialDescription`, `socialImage`, `noindex`,
  `nofollow`, `noimageindex`, `nosnippet`, `canonical`, `sitemap`, `schemaType`, `customSchema` and `breadcrumbTitle`.
- What's in the file replaces what's set, and an empty cell removes a value. Columns that the file doesn't have stay as they are.
- Yes and no are written as `yes` and `no`, several keywords with commas between them, and images by their ID.
- Up to 20,000 rows at once. A check shows what would change before anything does.
