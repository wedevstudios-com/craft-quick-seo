# Permissions

Under **Settings → Users**, Quick SEO has these permissions. An indented one needs the one above it.

| Permission | What it allows |
|---|---|
| View the SEO overview, scores and site audits | The overview, the list of pages, audits, the inspector and the counts of AI visits |
| – Run site audits and ignore findings | Starting an audit, a speed test, and hiding a finding |
| – View Search Console data | Clicks, searches and what Google's index says |
| – View the activity log | Who changed what |
| Change advanced SEO settings on content | Robots, canonical URL, structured data type and sitemap options in the SEO field |
| – Add custom JSON-LD to content | The code field for structured data |
| Use the bulk SEO editor | Changing many pages in one table |
| Generate titles, descriptions and social text with AI | The AI buttons, and suggestions for many pages if they may use the bulk editor |
| Edit site identity and default social images | **SEO → Site identity** |
| View redirects and the 404 log | **SEO → Redirects** |
| – Create, edit, import and delete redirects | Changing them |
| Manage SEO settings | Defaults, sitemaps, robots.txt, AI search, alerts and setup |
| – Connect and disconnect Search Console | The connection, and submitting the sitemap |
| – Import what other SEO plugins have stored | SEOmatic and Retour |

Some things need no permission of their own:

- **The SEO field's title, description and focus keywords** are open to everybody who may edit the entry.
- **Everybody only sees their sites and pages.** Lists, exports, audits and suggestions leave out sites a user can't edit and
  sections they can't view.
- **Assistants** that work through Craft's MCP server have the permissions of the user they act for.

## Typical roles

- **Editor:** view the overview, use the bulk editor.
- **SEO manager:** all of them except “Manage SEO settings” and what's under it.
- **Agency:** an admin where the site is developed. On the live site, “Connect and disconnect Search Console” is all that's
  needed beyond the SEO manager's.
