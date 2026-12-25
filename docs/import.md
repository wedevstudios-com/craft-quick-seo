# Moving from SEOmatic or Retour

Quick SEO reads the data these plugins have stored in the same database. Their data stays as it is, so you can go back.

**Keep them installed until the import is done.** On Craft 5, content of a field whose plugin is gone is lost when somebody saves
the entry.

## In short

1. Install Quick SEO next to them, where you develop the site.
2. Open **SEO → Set up step by step**. Add the SEO field to the same sections that have SEOmatic's field.
3. Go to **SEO → Settings → Import** and choose **Check**. It shows what an import would do, and what it can't take over with the
   reason. Nothing changes yet.
4. Choose **Import now**.
5. Switch off SEOmatic's own tags, or uninstall it, and take its tags out of your templates if there are any. Then run **SEO →
   Audit**, which finds pages that still have tags twice.
6. Deploy project config, and then import once more on the live site: pages, identities and redirects are content, so they're
   there and not in your project config.
7. Uninstall the old plugins, and remove SEOmatic's field.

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

**What has to be done by hand:** titles and files made by Twig code. SEOmatic runs code that's typed into its settings, and Quick
SEO never does, so that nobody who can edit a text can run code on your server. The check lists each of these. Most are written
again in a minute with [placeholders](pages.md#defaults).

Tracking scripts aren't SEO, and Quick SEO has none. Put them in your template, or keep the plugin you have for them.

Defaults, files and sitemap pages are part of project config. Where admin changes are off, the import leaves them out and says so.

### In your templates

| SEOmatic | Quick SEO |
|---|---|
| `{% do seomatic.meta.seoTitle('…') %}` | `{% do craft.quickSeo.set({title: '…'}) %}` |
| `{% do seomatic.meta.seoDescription('…') %}` | `{% do craft.quickSeo.set({description: '…'}) %}` |
| `{% do seomatic.meta.canonicalUrl('…') %}` | `{% do craft.quickSeo.set({canonical: '…'}) %}` |
| `{% do seomatic.meta.robots('noindex') %}` | `{% do craft.quickSeo.set({noindex: true}) %}` |
| `seomatic.site.identity` | [`craft.quickSeo.identity()`](templates.md) |

## What comes over from Retour

Redirects with their kind, status, site, priority and whether they're on, and the missing addresses that nobody has taken care of.
Two things work differently:

- **Patterns.** Retour replaces the part of the address that matches and keeps the rest. In Quick SEO the new address is all there
  is, with `$1`, `$2` … for what should be kept. The import rewrites patterns where that's needed.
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
