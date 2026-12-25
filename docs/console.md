# Console commands

Run them with `php craft …`, on Craft 5 and on Craft 6. `php craft help quick-seo/redirects/import` shows a command's options.

## Scheduled work

Once every five minutes is a good interval for cron:

```
*/5 * * * * cd /path/to/site && php craft quick-seo/scheduler/run
```

Without cron, Quick SEO does the same work while somebody uses the control panel. That's enough for a small site, but alerts
come late then.

| Command | What it does |
|---|---|
| `quick-seo/scheduler/run` | Everything that's due. Safe to run as often as you like. |
| `quick-seo/scheduler/run alerts,audits` | Only these steps. |
| `quick-seo/scheduler/steps` | Lists the steps. |

Long work, such as an audit, only gets started by these commands and then runs in Craft's queue. To do it right away:

| Command | What it does |
|---|---|
| `quick-seo/audit/run` | Opens all pages and lists what's wrong with them. |
| `quick-seo/search-console/sync` | Fetches new figures from Search Console. |
| `quick-seo/search-console/inspect` | Asks Google which pages are in its index, as many as it allows a day. |
| `quick-seo/sitemaps/build` | Makes every sitemap that isn't up to date, so that the first visitor doesn't wait. |
| `quick-seo/pages/index` | Looks at every page again. For after an import that didn't go through Craft. |

## Files and importers

| Command | What it does |
|---|---|
| `quick-seo/pages/export [file]` | Writes what's set in the SEO fields to a CSV file. |
| `quick-seo/pages/import <file>` | Reads such a file. `--dry-run` only shows what would change. |
| `quick-seo/redirects/export [file]` | Writes all redirects. |
| `quick-seo/redirects/import <file>` | Reads redirects. `--replace` also changes rules that are there already. |
| `quick-seo/import/seomatic` | Takes over SEOmatic's data. `--dry-run` only shows what would change. |
| `quick-seo/import/retour` | Takes over Retour's data, with the same options. |

## Privacy

| Command | What it does |
|---|---|
| `quick-seo/privacy/export <who>` | Shows everything stored about a user, or about an address that gets alerts, as JSON. |
| `quick-seo/privacy/forget <who>` | Takes the person out of it. What they did stays, without who did it. |

`<who>` is a user's email address or username. `forget` asks first, unless you add `--interactive=0`.

A command ends with a status other than 0 when something failed, so a script can stop there.
