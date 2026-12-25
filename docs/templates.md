# Templates

Quick SEO adds its tags to every page by itself, right where the template has its `<title>`, or else near the
top of `<head>`. You don't have to change any template.

`craft.quickSeo` is there for when you want more.

## Choose where the tags go

```twig
<head>
    <meta charset="utf-8">
    {{ craft.quickSeo.head() }}
</head>
```

Leave out your own `<title>`, description and canonical tags. When this is in the template, nothing is added
automatically.

## Say something else on one page

Useful for pages that aren't an entry's, such as search results, and for lists with filters:

```twig
{% do craft.quickSeo.set({
    title: "Results for “#{query}”",
    noindex: true,
}) %}
```

It counts more than what's in the SEO field. When the tags are added automatically, it can be anywhere in the template. When
you print them with `craft.quickSeo.head()`, it has to come before that; at the top of a template that extends a layout is
fine.

On a page that isn't an element's, a title, description or robots tag your template prints itself stays as it is.

| Value | What it takes |
|---|---|
| `title`, `description` | Text. Also counts for social media unless you set those too. Used as it is, without the site's name. |
| `socialTitle`, `socialDescription` | Text for social media only. |
| `socialImage` | An asset, or an image's URL. |
| `canonical` | A URL or a path within the site. |
| `noindex`, `nofollow` | `true` or `false`. |
| `element` | The element this page is about, when the route isn't the element's own. |
| `breadcrumbs` | A list of elements, or of `{title: …, url: …}`, from the home page to this page. |
| `schema` | A list of structured data nodes to add, each like `{'@type': 'Recipe', name: …}`. |

`null` takes a value back. HTML is removed from texts, and everything is escaped when it's printed.

## Show breadcrumbs

The same as in the structured data, so the two can't differ:

```twig
<nav aria-label="Breadcrumb">
    <ol>
        {% for crumb in craft.quickSeo.breadcrumbs() %}
            <li>
                {% if loop.last %}
                    <span aria-current="page">{{ crumb.title }}</span>
                {% else %}
                    <a href="{{ crumb.url }}">{{ crumb.title }}</a>
                {% endif %}
            </li>
        {% endfor %}
    </ol>
</nav>
```

`craft.quickSeo.breadcrumbs(entry)` gives those of another element.

## Read what a page says

`craft.quickSeo.page()` has everything about this page, and `craft.quickSeo.page(entry)` about another one. For example,
for a list that shows the same text as search results do:

```twig
{% for article in craft.entries().section('news').all() %}
    {% set seo = craft.quickSeo.page(article) %}
    <h2><a href="{{ article.url }}">{{ article.title }}</a></h2>
    <p>{{ seo.description }}</p>
{% endfor %}
```

It has `title`, `description`, `url`, `canonical`, `language`, `noindex`, `nofollow`, `alternates` (each with `hreflang` and
`url`), `social` (`title`, `description`, `siteName`, `image`), `breadcrumbs` and `schema`.

## Show who the site belongs to

What's set under **Site identity**, so that a footer and the structured data always say the same:

```twig
{% set us = craft.quickSeo.identity() %}
<address>
    {{ us.name }}<br>
    {{ us.street }}, {{ us.postalCode }} {{ us.locality }}<br>
    <a href="tel:{{ us.telephone|replace({' ': ''}) }}">{{ us.telephone }}</a>
</address>
{% for hours in us.openingHours %}
    <p>{{ hours.days|join(', ') }}: {{ hours.opens }}–{{ hours.closes }}</p>
{% endfor %}
{% for url in us.profiles %}
    <a href="{{ url }}" rel="me">{{ url }}</a>
{% endfor %}
```

It has `type`, `name`, `alternateName`, `legalName`, `description`, `businessType`, `jobTitle`, `foundingDate`, `email`,
`telephone`, `street`, `locality`, `region`, `postalCode`, `country`, `latitude`, `longitude`, `openingHours`, `priceRange`,
`profiles`, and `logo` and `socialImage` as asset IDs. What isn't set is an empty text or null.

`craft.quickSeo.identity('german')` gives another site's by its handle, or null when there's no such site.

## The field's own value

`entry.seo` (or whatever your field is called) is what an editor typed, before defaults and placeholders. To show something
to visitors, use `craft.quickSeo.page(entry)`.
