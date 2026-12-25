# Redirects and missing addresses

## Automatic redirects

When a page's address changes, its old address leads to the new one, and so do those of the pages below it. This also works
when an entry moves in a structure. If the page moves again, the older redirects follow, so there are no chains. You can switch
it off for a section under **Defaults**.

When a page is deleted, its address says that it's gone for good (410), so search engines forget it sooner. In **Settings →
Redirects** you can have visitors led to the page above it instead, or nothing done.

## Your own

**SEO → Redirects → New redirect.** The old address matches in one of these ways:

| Matches | From → To | What it's for |
|---|---|---|
| This address only | `/old-page` → `/new-page` | One page |
| Everything that starts with it | `/shop/*` → `/store/*` | A folder. The star at the end of the new address stands for the rest. Without it, everything leads to one page. |
| A pattern | `^/blog/(\d+)/(.+)$` → `/news/$2` | A regular expression for the address after the domain, with `$1` to `$9` for its groups |

Upper and lower case count as the same, and so do addresses with and without a slash at the end: `^/blog/$` and `^/blog$` are both
for `/blog` and `/blog/`. A pattern is only compared with the query string if it has `\?` in it.

What can't work is refused, with the reason: a pattern that isn't valid or takes too long, or redirects that go round in
circles. When redirects lead to other redirects, visitors still get to the last address in one step.

**Kinds.** 301 is for good and 302 for now. 308 and 307 are the same, and forms are sent on too. 410 says that a page is gone,
and 451 that you had to take it down.

**More options:**

- **Pass on the query string**, such as `?utm_source=…`. It's on unless you switch it off.
- **Even if there's a page.** Normally a redirect only counts for addresses without a page. Up to 200 redirects can replace
  one, because every page view has to look at those.
- **Priority**, for patterns and folders. The one with the highest number counts.

A redirect for exactly one address comes before folders and patterns, and one for a single site before one for all sites.
**Test an address** says which redirect counts for it, and where it leads.

## Missing addresses

**Redirects → Not found** lists what visitors asked for in vain: how often, when, and which website links there. If a page has
a similar address it's suggested, and **Redirect** fills in the form for you. An address that gets a page goes from the list.
Addresses that only scanners ask for, such as
`/wp-login.php`, are left out.

Quick SEO keeps the address, a count and the host of the website that links to it. No IP addresses, browsers or query strings.
An address that nobody asks for any more goes after 90 days, or as many as you set. There are at most 5,000 of them.

## CSV files

Export and import are under **Redirects → Import and export**. The columns are `From`, `To`, `Status`, `Match`, `Site`,
`Enabled`, `Keep query string`, `Even if page exists` and `Priority`. Only `From` and `To` are needed, other plugins' names for
them work too, and a file without a first row of names is read as from, to and status. Rows that can't be used are listed with
the reason, and the others are added. For big files there's `php craft quick-seo/redirects/import`.

**For Craft Cloud** gives you the same redirects for `craft-cloud.yaml`, so that its gateway answers before Craft has to.

## Front ends outside Craft

Ask GraphQL for [`quickSeoRedirect`](graphql.md) when your front end has no page for an address.
