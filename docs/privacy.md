# Privacy

## Visitors

Quick SEO stores nothing about visitors: no IP addresses, no browsers, no cookies and no sessions. It adds no scripts to your
pages. What it counts are addresses:

| What | How long |
|---|---|
| Missing addresses: how often, and the host of the website that links there | 90 days after the last visit, or as you set |
| Visits from AI assistants and fetches by AI crawlers, by page and day | 90 days |
| How often a redirect was used, and when last | As long as the redirect |

A query string is never stored. If your addresses themselves have personal data in them, such as `/unsubscribe/jo@example.com`,
switch off the list of missing addresses.

## People who work on the site

| What | How long |
|---|---|
| Activity log: who changed what, and what was there before. Email addresses, phone numbers, streets and names of keys are left out. | 180 days |
| How much AI wrote for each user, by day | 2 years |
| Who asked for a suggestion that nobody has used yet | 60 days |
| Who ran an import | The last few imports of each kind |
| Who connected Google, and who paused assistants | Until it's changed |
| Addresses that get alerts | Until they're removed from the settings |
| Alerts that are over. They're about pages, not people. | A year |

When a user is deleted for good, their name goes from all of these. What was done stays, without who did it.

**If somebody asks what's stored about them:**

```
php craft quick-seo/privacy/export jo@example.com
```

gives you all of it as JSON. To take them out of it without deleting the user:

```
php craft quick-seo/privacy/forget jo@example.com
```

## What's sent to others

Nothing, until you switch one of these on. Links to other websites are the one exception, and can be switched off.

| Service | What it gets | When |
|---|---|---|
| Websites you link to | A visit from your server, with its IP address | During audits, unless **Check links to other websites** is off |
| IndexNow | Addresses of public pages that changed, your host name, a key | When it's on |
| Google Search Console | Addresses of your public pages, the days to report on | When it's connected |
| Google PageSpeed Insights | Addresses of a few public pages, your key | When there's a key |
| Your AI provider | The name and text of the page, your notes on style | When somebody asks for a text |
| Your webhook | The site's name and address, what's wrong, a few examples | When there's an alert |

WeDevStudios gets nothing.

Keys and secrets are in your environment, never in project config. The access to Google is stored encrypted with your site's
security key.

## Uninstalling

The data stays in the database unless **Delete all SEO data when the plugin is uninstalled** is on. The access to Google is given
back either way.
