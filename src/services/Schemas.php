<?php

namespace wedevstudios\quickseo\services;

use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use wedevstudios\quickseo\elements\Asset;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\models\PageSeo;
use wedevstudios\quickseo\models\SiteIdentity;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\schema\Catalogue;
use wedevstudios\quickseo\schema\CustomSchema;
use wedevstudios\quickseo\schema\MainItem;
use wedevstudios\quickseo\schema\Policies;
use wedevstudios\quickseo\schema\Subject;
use wedevstudios\quickseo\schema\Values;

/**
 * A page's structured data: one graph with the website, who it belongs to, the page, its breadcrumbs and what
 * it's about. Items point to each other by IDs that stay the same.
 */
class Schemas extends Component
{
    private const ARTICLES = ['Article', 'NewsArticle', 'BlogPosting'];

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forElement(Subject $subject): array
    {
        $page = $subject->page;
        $ids = $this->ids($page);
        $type = $subject->context['page'] === 1 ? $subject->type() : null;
        $main = null;
        if ($type !== null) {
            $item = MainItem::for($subject, $type, $ids);
            $main = $item->node($item->values());
        }
        $dates = $subject->type() === 'ProfilePage' ? ['dateCreated', 'dateModified'] : ['datePublished', 'dateModified'];
        $extra = array_filter([
            $dates[0] => ($subject->element->postDate ?? $subject->element->dateCreated)?->format(DATE_ATOM),
            $dates[1] => $subject->element->dateUpdated?->format(DATE_ATOM),
            'primaryImageOfPage' => !isset($main['image']) && $subject->image !== null ? Values::image($subject->image, $page->siteId) : null,
            'mainEntity' => $main !== null ? ['@id' => $ids['#main']] : null,
        ]);

        $nodes = [...$this->siteNodes($page, $type === 'Product'), $this->webPage($page, $ids, Catalogue::type((string)$type)['page'] ?? 'WebPage', $extra)];
        $breadcrumbs = $this->breadcrumbNode($page, $ids);
        if ($breadcrumbs !== null) {
            $nodes[] = $breadcrumbs;
        }
        if ($main !== null) {
            $identity = Plugin::getInstance()->getIdentities()->get($page->siteId);
            $nodes = [...$nodes, $main, ...(new Policies($identity, $ids))->shippingIn($main)];
        }
        if ($subject->value->customSchema !== null) {
            $placeholders = Plugin::getInstance()->getPlaceholders();
            $text = static fn(string $text): string => str_contains($text, '{') ? $placeholders->render($text, $subject->context) : $text;
            $nodes = [...$nodes, ...CustomSchema::nodes($subject->value->customSchema, $this->taken($ids, $nodes), $page->url, $text)];
        }

        return $nodes;
    }

    /**
     * For a page that isn't an element's.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forSite(PageSeo $page): array
    {
        $ids = $this->ids($page);

        return array_values(array_filter([...$this->siteNodes($page), $this->webPage($page, $ids), $this->breadcrumbNode($page, $ids)]));
    }

    /**
     * Brings the graph in line with what a template changed.
     *
     * @param array<mixed>|null $extra Items to add
     * @return array<int, array<string, mixed>>
     */
    public function adapt(PageSeo $page, ?array $extra): array
    {
        if ($page->schema === []) {
            return [];
        }
        $ids = $this->ids($page);
        $nodes = [];
        foreach ($page->schema as $node) {
            $id = $node['@id'] ?? null;
            if ($id === $ids['#webpage']) {
                $node = $this->webPage($page, $ids, (string)$node['@type'], $node);
            }
            if ($id !== $ids['#breadcrumb']) {
                $nodes[] = $node;
            }
        }
        $breadcrumbs = $this->breadcrumbNode($page, $ids);
        if ($breadcrumbs !== null) {
            $nodes[] = $breadcrumbs;
        }

        return [...$nodes, ...($extra !== null ? CustomSchema::nodes($extra, $this->taken($ids, $nodes), $page->url, static fn(string $text): string => $text) : [])];
    }

    /**
     * What Google would miss in the structured data of an element's page.
     *
     * @return array<int, array{level: string, property: string, message: string}>
     */
    public function problems(ElementInterface $element): array
    {
        $subject = Plugin::getInstance()->getPages()->subject($element);
        $type = $subject->type();
        if ($type === null) {
            return [];
        }
        $item = MainItem::for($subject, $type, $this->ids($subject->page));

        return $item->problems($item->values());
    }

    /**
     * What a social network needs to know when the page is an article.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @return array<string, string>
     */
    public function articleDates(array $nodes): array
    {
        foreach ($nodes as $node) {
            if (in_array($node['@type'] ?? null, self::ARTICLES, true) && str_ends_with((string)($node['@id'] ?? ''), '#main')) {
                return array_filter(['type' => 'article', 'publishedTime' => $node['datePublished'] ?? null, 'modifiedTime' => $node['dateModified'] ?? null]);
            }
        }

        return [];
    }

    /**
     * The graph as JSON that can stand in a script tag.
     *
     * @param array<int, array<string, mixed>> $nodes
     */
    public function json(array $nodes): string
    {
        return $nodes === [] ? '' : (string)json_encode(
            ['@context' => 'https://schema.org', '@graph' => $nodes],
            JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    /**
     * @return array<string, string>
     */
    private function ids(PageSeo $page): array
    {
        $home = Urls::page(Element::HOMEPAGE_URI, $page->siteId);

        return [
            '#website' => "$home#website",
            '#identity' => "$home#identity",
            '#returns' => "$home#returns",
            '#shipping' => "$home#shipping",
            '#webpage' => "$page->url#webpage",
            '#breadcrumb' => "$page->url#breadcrumb",
            '#main' => "$page->url#main",
        ];
    }

    /**
     * Every ID that's in use, so custom structured data can point to them but not take them.
     *
     * @param array<string, string> $ids
     * @param array<int, array<string, mixed>> $nodes
     * @return array<string, string>
     */
    private function taken(array $ids, array $nodes): array
    {
        foreach ($nodes as $node) {
            $id = (string)($node['@id'] ?? '');
            $ids[(string)strrchr($id, '#')] ??= $id;
        }

        return $ids;
    }

    /**
     * @param array<string, string> $ids
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function webPage(PageSeo $page, array $ids, string $type = 'WebPage', array $extra = []): array
    {
        $isHome = Urls::same($page->url, Urls::page(Element::HOMEPAGE_URI, $page->siteId));

        return array_filter([
            '@type' => $type,
            '@id' => $ids['#webpage'],
            'url' => $page->url,
            'name' => $page->title,
            'description' => $page->description,
            'inLanguage' => $page->language,
            'isPartOf' => ['@id' => $ids['#website']],
            'about' => $isHome ? ['@id' => $ids['#identity']] : null,
            'breadcrumb' => count($page->breadcrumbs) > 1 ? ['@id' => $ids['#breadcrumb']] : null,
        ] + $extra);
    }

    /**
     * @param array<string, string> $ids
     * @return array<string, mixed>|null
     */
    private function breadcrumbNode(PageSeo $page, array $ids): ?array
    {
        if (count($page->breadcrumbs) < 2) {
            return null;
        }

        return [
            '@type' => 'BreadcrumbList',
            '@id' => $ids['#breadcrumb'],
            'itemListElement' => array_map(static fn(array $crumb, int $index): array => array_filter([
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $crumb['title'],
                'item' => $crumb['url'],
            ]), $page->breadcrumbs, array_keys($page->breadcrumbs)),
        ];
    }

    /**
     * The website and who it belongs to: the same on every page of a site. How products can be returned is only
     * said where it matters, on the home page and next to an offer.
     *
     * @return array<int, array<string, mixed>>
     */
    private function siteNodes(PageSeo $page, bool $isProduct = false): array
    {
        $siteId = $page->siteId;
        $ids = $this->ids($page);
        $data = Plugin::getInstance()->getCaches()->remember("site-schema:$siteId", function() use ($page, $ids, $siteId): array {
            $identity = Plugin::getInstance()->getIdentities()->get($siteId);

            return [
                'website' => array_filter([
                    '@type' => 'WebSite',
                    '@id' => $ids['#website'],
                    'url' => Urls::page(Element::HOMEPAGE_URI, $siteId),
                    'name' => Plugin::getInstance()->getPlaceholders()->siteName($siteId),
                    'alternateName' => $identity->alternateName,
                    'inLanguage' => $page->language,
                    'publisher' => ['@id' => $ids['#identity']],
                ]),
                'identity' => $this->identity($identity, $siteId, $ids),
                'returns' => (new Policies($identity, $ids))->returns($siteId),
            ];
        });
        $nodes = [$data['website'], $data['identity']];
        if ($data['returns'] !== null && ($isProduct || Urls::same($page->url, Urls::page(Element::HOMEPAGE_URI, $siteId)))) {
            if ($data['identity']['@type'] !== 'Person') {
                $nodes[1]['hasMerchantReturnPolicy'] = ['@id' => $ids['#returns']];
            }
            $nodes[] = $data['returns'];
        }

        return $nodes;
    }

    /**
     * @param array<string, string> $ids
     * @return array<string, mixed>
     */
    private function identity(SiteIdentity $identity, int $siteId, array $ids): array
    {
        $isPerson = $identity->type === 'person';
        $isLocal = $identity->type === 'localBusiness';
        $logo = $identity->logo !== null ? Plugin::getInstance()->getPages()->asset($identity->logo, $siteId) : null;
        $logo = $logo instanceof Asset ? Values::image($logo, $siteId) : null;
        $address = array_filter([
            'streetAddress' => $identity->street,
            'addressLocality' => $identity->locality,
            'addressRegion' => $identity->region,
            'postalCode' => $identity->postalCode,
            'addressCountry' => $identity->country,
        ]);
        $hours = array_map(static fn(array $row): array => [
            '@type' => 'OpeningHoursSpecification',
            'dayOfWeek' => array_map(static fn(string $day): string => "https://schema.org/$day", $row['days']),
            'opens' => $row['opens'],
            'closes' => $row['closes'],
        ], $identity->openingHours);

        return array_filter([
            '@type' => match (true) {
                $isPerson => 'Person',
                $isLocal => isset(Catalogue::businesses()[$identity->businessType]) ? $identity->businessType : 'LocalBusiness',
                default => 'Organization',
            },
            '@id' => $ids['#identity'],
            'name' => Plugin::getInstance()->getPlaceholders()->siteName($siteId),
            'alternateName' => $identity->alternateName,
            'legalName' => $isPerson ? '' : $identity->legalName,
            'jobTitle' => $isPerson ? $identity->jobTitle : '',
            'description' => $identity->description,
            'url' => Urls::page(Element::HOMEPAGE_URI, $siteId),
            'logo' => $isPerson ? null : $logo,
            'image' => $isPerson || $isLocal ? $logo : null,
            'email' => $identity->email,
            'telephone' => $identity->telephone,
            'address' => $address !== [] ? ['@type' => 'PostalAddress'] + $address : null,
            'geo' => $isLocal && $identity->latitude !== null && $identity->longitude !== null
                ? ['@type' => 'GeoCoordinates', 'latitude' => $identity->latitude, 'longitude' => $identity->longitude]
                : null,
            'openingHoursSpecification' => $isLocal ? $hours : [],
            'priceRange' => $isLocal ? $identity->priceRange : '',
            'foundingDate' => $isPerson ? '' : $identity->foundingDate,
            'sameAs' => array_values(array_unique([...$identity->profiles, ...($identity->xHandle !== '' ? ["https://x.com/$identity->xHandle"] : [])])),
        ]);
    }
}
