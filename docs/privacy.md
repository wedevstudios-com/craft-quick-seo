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
| Google PageSpeed Insights | Addresses of a few public pages, through the connection service | When Search Console is connected |
| The connection service of WeDevStudios | See below | When Search Console is connected |
| Your AI provider | The name and text of the page, your notes on style | When somebody asks for a text |
| Assistants on Craft's MCP server | What they ask for and their user may see, [figures from Search Console](ai.md#tools-for-ai-assistants) too | When somebody signed in with one |
| Your webhook | The site's name and address, what's wrong, a few examples | When there's an alert |

### The connection service

It's at `connect.wedevstudios.com` and lets Quick SEO in at Google. WeDevStudios gets nothing else.

- **When you connect,** your browser opens a page there. The service gets the address of your control panel, your language and, from
  Google, the access. It locks the access with a key of its own and gives it to your site. It doesn't learn your name or email address.
- **About once an hour while Quick SEO asks Google something,** your site sends the locked access and the version of Quick SEO, and
  gets access for an hour. What Quick SEO then asks Google, and the figures, don't go through the service.
- **For PageSpeed,** the address of the page goes through the service, and so does Google's answer. The service first asks Google
  whether the connected account has that page in Search Console.

The service keeps neither the access nor any figures. Its log says for seven days what kind of request came and how it went, with
a fingerprint of the connection. For a day, it counts how many pages PageSpeed measured for a website, with a fingerprint
instead of its address. Like any website, its web host also logs which addresses were opened, and from where.

Neither half is of use alone: your site can't open the access, and the service doesn't have it. Your site stores its half encrypted
with its security key.

Keys and secrets of other services are in your environment, never in project config.

## Uninstalling

The data stays in the database unless **Delete all SEO data when the plugin is uninstalled** is on. The connection
with Google ends either way.
