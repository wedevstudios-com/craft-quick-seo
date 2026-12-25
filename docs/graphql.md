# GraphQL and headless front ends

Turn on **Query for SEO** in the GraphQL schema first (**GraphQL → Schemas**). A schema only gets the pages of sites,
sections, category groups and product types it can read anyway.

Set the base URL of each site to your front end's address. Canonical URLs, sitemaps and redirects are made from it.

## A page's tags

By address:

```graphql
{
  quickSeo(uri: "about", site: "default") {
    title
    html
  }
}
```

Or with the element, for entries, categories and Commerce products:

```graphql
{
  entries(section: "news") {
    title
    quickSeo { title description canonical robots jsonLd }
  }
}
```

`html` has all tags ready for the page's head. If your framework wants them one by one, ask for
`tags { tag content attributes { name value } }` instead. The other fields are `url`, `noindex`, `language`,
`alternates { hreflang url }`, `breadcrumbs { title url }` and
`social { title description siteName image { url width height alt } }`.

For page 2 of a list, add `page: 2`. The home page is `uri: ""`.

## Redirects

Ask for one when your front end has no page for an address, before it answers “not found”:

```graphql
{ quickSeoRedirect(uri: "old-page?ref=1") { statusCode url } }
```

It's null when there's no redirect. For 410 and 451, `url` is null: the page is gone on purpose.

## robots.txt, sitemaps and other files

Your front end's host has to answer for these itself. Pass them on as they are:

```graphql
{ quickSeoFile(name: "sitemap.xml") { contentType content } }
```

`name` can be `robots.txt`, `sitemap.xml`, `sitemap.css`, any file the sitemap lists, `llms.txt`, `ads.txt` or
`security.txt`. It's null when there's none or it's turned off; answer with status 404 then. A route for all of them in a
JavaScript framework looks like this:

```js
export async function GET({ params }) {
  const file = await query('query($name: String!) { quickSeoFile(name: $name) { contentType content } }', { name: params.file });
  return file
    ? new Response(file.content, { headers: { 'Content-Type': file.contentType } })
    : new Response('Not found', { status: 404 });
}
```

## Who the site belongs to

```graphql
{
  quickSeoIdentity {
    name telephone street postalCode locality
    openingHours { days opens closes }
    logo { url alt width height }
    profiles
  }
}
```

## The SEO field

The field itself is in the schema like any other. It has what an editor typed, before defaults and placeholders, and can be
changed with a mutation. The whole value is replaced, so send everything you want to keep.

## Without GraphQL

With **Let other front ends read the tags as JSON** turned on in the settings, a page's tags are at
`/actions/quick-seo/head/show?uri=about&site=default`. Everybody can read them there, but only for public pages.
