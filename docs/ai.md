# Writing with AI, and tools for assistants

Both are for people who want them. Until an admin switches writing on, nothing is sent to an AI provider.

## Writing titles and descriptions

Editors with the permission get suggestions for a page's title, description and social texts: from a button in the SEO field, or
for many pages at once in **SEO → Content**. Somebody reads each text before it's used. Nothing gets on a page by itself.

**Set it up** under **Settings → AI writing and assistants**:

- **On Craft 6**, choose the provider, its key and the model in Craft's own AI settings.
- **On Craft 5**, choose a provider in Quick SEO's settings and put its key in your environment, such as in `.env`, under the name
  the settings show. Any service that understands the same requests as OpenAI's chat completions works too. Its key then has to be
  in a variable whose name starts with `QUICK_SEO_AI_`.

You need an account of your own with the provider, and pay it for what's written. A small, cheap model is good enough. There's a
limit for each user and day (50 requests) and for each site and month (1,000), which you can change.

**What the provider gets:** the page's name and up to 8,000 characters of its text, its title, description and focus keywords, the
site's name, and your notes about style. Nothing about users or visitors. Pages that are hidden from search or closed to visitors
are never sent. A page that isn't public yet is left out when texts are written for many pages, and only sent when somebody asks
for a text on that page itself.

## Tools for AI assistants

Craft has an MCP server that assistants can connect to. Quick SEO adds these tools to it:

| Tool | What it does |
|---|---|
| `quick_seo_page_audit` | Checks one page |
| `quick_seo_pages_list` | Lists pages with their titles, descriptions and scores |
| `quick_seo_issues_list` | Lists what the last audit found |
| `quick_seo_sitemap_status` | Says whether the sitemap is on and what's in it |
| `quick_seo_not_found_list` | Lists missing addresses |
| `quick_seo_redirects_search` | Searches redirects |
| `quick_seo_search_figures` | Gives figures from Search Console |
| `quick_seo_page_update` | Changes values of a page's SEO field |
| `quick_seo_redirect_create` | Creates a redirect |

An assistant acts for the user who signed in, with that user's permissions, sites and sections. What it can't use, it doesn't see.
The **activity log** says what an assistant changed and what was there before.

**Pause AI** in the same settings stops the tools, assistants' changes to SEO fields and the writing at once, on that environment
only. It works where admin changes are off.

## Activity log

**SEO → Activity** lists changes to pages, redirects, defaults, files and settings for 180 days: when, by whom, what was there
before, and whether it was done in the control panel, by an assistant, by AI, by an import or by a program.
