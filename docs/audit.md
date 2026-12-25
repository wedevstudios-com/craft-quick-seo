# Site audits and alerts

## Audits

An audit opens every page of a site as a visitor would, a few at a time, and lists what's broken or missing, the most important
first. It also checks links to other websites, robots.txt, the sitemap and your redirects.

Start one with **SEO → Audit → Check now**. One also runs every week by itself, or as often as you choose in the settings, if the
[scheduled work](install.md#scheduled-work) runs. An audit runs in the queue, so you can leave the page. **Check now** on the overview is smaller: it
opens the home page, the sitemap and robots.txt.

**Important:** pages that show an error, links and redirects to pages that don't exist, pages that something else hides from
search, tags that are missing or there twice, and structured data that lacks what Google requires.

**Worth fixing:** missing descriptions, titles that several pages share, images without alternative text, pages with fewer than
100 words or no main heading (the home page and pages that list others may have less), pages nothing links to, and links that take a detour through a redirect.

- Each finding has a link to where you can fix it. When it's fixed, it goes with the next audit, or as soon as you save the page
  where Quick SEO can tell.
- **Ignore** hides a finding that's meant to be so. It stays hidden in later audits.
- **Health** is a number out of 100: a page with nothing to fix counts fully, one with something worth fixing half, and one with
  something important not at all. Trouble with the whole site, such as a missing sitemap, takes some more off.
- Pages that ask for a password, and pages hidden from search, aren't reported as broken.

Your server asks each address on another website whether it's still there: one at a time for each website, and only every few
days when it was fine. Addresses in private networks are never opened. You can switch these checks off.

## Page inspector

It opens one page and shows the tags it really sends next to what Quick SEO says, and where each value comes from. Use it when
a page looks different in search results from what you expect.

## PageSpeed

As soon as [Search Console is connected](search-console.md), Quick SEO also measures pages with Google's PageSpeed Insights: the home
page and a page of each large section, once a month after an audit or when somebody asks. The addresses of those pages go to Google
through the [connection service](privacy.md#the-connection-service). There's nothing else to set up.

## Alerts

Under **Settings → Alerts**, enter email addresses, a webhook for Slack, Discord or anything else that takes JSON, or both. About
once an hour the live site looks whether

- the home page or the sitemap can't be opened, or the home page is hidden from search,
- far more visitors than usual get to missing pages,
- clicks from Google have dropped, if Search Console is connected,
- there are new broken links.

You get one message when something goes wrong and one when it's over. A server that's just being restarted isn't news: it takes
two looks. For alerts to come in time, [set up cron](install.md#scheduled-work).

A webhook's address is a secret, so it goes in an environment variable. It gets the site's name and address, what's wrong and a
few examples.
