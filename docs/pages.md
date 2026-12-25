# Titles, descriptions and structured data

## Where a value comes from

For each page, Quick SEO takes the first of these that has something:

1. What a template says with [`craft.quickSeo.set()`](templates.md)
2. The page's **SEO field**
3. The **defaults** for its entry type, then its section (or category group, or product type), then the site. A default for one
   site counts more than one for all sites.
4. **The page's own content**: its title, and for the description a summary field or the start of its text

So an empty field is never a missing tag. **SEO → Audit → Page inspector** shows any page's tags, and says where each came from.
When a page's title or description isn't what its field and the defaults say, it names the template.

## The SEO field

Editors see their page as it looks in Google while they type, with a bar that shows how much of a title or description fits.
The width counts, not the number of letters, as Google does it.

- **Search:** title, description and focus keywords. Once [Search Console](search-console.md) is connected, also clicks and
  searches for this page.
- **Social:** a title, a description and an image for social media, if they should differ.
- **Checks:** the score and what to improve, links that are broken, pages that link here, and pages that could.
- **Advanced**, with the permission: whether search engines may show the page, its canonical URL, its name in breadcrumbs, the
  kind of structured data, custom JSON-LD and the sitemap.

In **Settings → Fields** you choose which tabs a field shows.

### The score

It weighs what's known to help people find and read a page: a title that fits, a description, headings, enough text, links,
alternative text, and how easily it reads. It counts the words in all text fields of the page, also in a summary, and expects
about 300. Focus keywords add checks about where they're used. Readability knows English,
German, French, Spanish and Dutch; in other languages the checks that need it are left out. No score is sent to anybody, and
Google doesn't use one.

## Defaults

**SEO → Defaults** has what pages get when nobody wrote anything for them: for the whole site, a section, an entry type, a
category group or a product type. Each screen shows a real page as an example.

Titles and descriptions can have placeholders:

| Placeholder | What it stands for |
|---|---|
| `{title}` | The page's title |
| `{text}` | The start of the page's text |
| `{separator}` | The character between the parts of a title. It goes when there's nothing next to it. |
| `{site.name}`, `{site.description}` | From the site's identity |
| `{section.name}`, `{type.name}` | The section, product type or category group, and the entry type |
| `{parent.title}` | The page above it |
| `{author.name}` | The author's full name |
| `{date}`, `{date.updated}`, `{year}` | The post date, the date of the last change, this year |
| `{page}` | “Page 2” on the second page of a list, and so on |
| `{field:handle}` | The text of one of the page's fields |

`{field:summary|text}` takes the first of them that isn't empty. Placeholders are filled in by Quick SEO from this list. They're
not Twig, so nothing that's typed here can run code.

## Structured data

Every page has a description of itself for machines (JSON-LD): the page, the site, the organization behind it, the breadcrumb,
and what the page is about, such as an article, an event, a product or a video.

For an entry type you choose the kind under **Defaults**, and which fields its properties come from. Quick SEO suggests fields
that fit. What Google requires and isn't there is listed on the page itself and in audits. A page can have another kind in its
SEO field.

Kinds that Google no longer shows, such as FAQs and how-tos, are still valid. Quick SEO tells you that they don't change your
search results.

**Craft Commerce** products have their price, currency, stock and variants. The price is the one a guest sees, in the store's
currency.

## Many pages at once

**SEO → Content** lists all pages of a site. Filter for those without a description, with a title another page has too, hidden
from search or with a low score, and change them in the table. **Import and export** has the same as a CSV file, for a
spreadsheet: see [CSV files](import.md#csv-files).

You can also add columns for the title, the description and the score to Craft's own lists of entries.

## Several languages

Versions of a page on other sites are linked with `hreflang`, in the page and in the sitemap. By default these are the sites of
one group. If each of your languages has a group of its own, switch on **Sites in different groups are versions of each other**.
A site's language code can be changed under **Defaults**, such as `en-GB` or `x-default`.
