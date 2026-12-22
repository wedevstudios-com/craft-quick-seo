<?php

namespace wedevstudios\quickseo\services;

use craft\base\Component;
use wedevstudios\quickseo\helpers\HeadHtml;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\Requests;
use wedevstudios\quickseo\models\PageSeo;
use wedevstudios\quickseo\Plugin;

/**
 * Turns what the plugin says about a page into tags. The page's head, GraphQL and the JSON endpoint all use
 * the same list, so they always agree.
 */
class Head extends Component
{
    private const VERIFICATION_NAMES = [
        'google' => 'google-site-verification',
        'bing' => 'msvalidate.01',
        'yandex' => 'yandex-verification',
        'pinterest' => 'p:domain_verify',
        'facebook' => 'facebook-domain-verification',
    ];

    /**
     * What to say about a page right now. A site that search engines shouldn't index, and a preview, say
     * noindex on every page, whatever is set. That depends on where the site runs, so it's never cached.
     */
    public function forOutput(PageSeo $page): PageSeo
    {
        return $this->isIndexable() ? $page : $page->with(['noindex' => true, 'nofollow' => true]);
    }

    /**
     * Whether search engines may index what this request shows.
     */
    public function isIndexable(): bool
    {
        return Indexing::isAllowed() && !Requests::isPreview();
    }

    /**
     * The tags for a page, in the order they're printed.
     *
     * @return array<int, array{tag: string, attributes: array<string, string>, content: string}>
     */
    public function tags(PageSeo $page): array
    {
        $tags = [];
        $add = static function(string $tag, array $attributes, string $content = '') use (&$tags): void {
            $tags[] = ['tag' => $tag, 'attributes' => $attributes, 'content' => $content];
        };
        $meta = static function(string $name, string $content, string $attribute = 'name') use ($add): void {
            if ($content !== '') {
                $add('meta', [$attribute => $name, 'content' => $content]);
            }
        };

        if ($page->title !== '') {
            $add('title', [], $page->title);
        }
        $meta('description', $page->description);
        $meta('robots', $page->robotsContent());
        if ($page->canonical !== null) {
            $add('link', ['rel' => 'canonical', 'href' => $page->canonical]);
        }
        foreach ($page->noindex ? [] : $page->alternates as $alternate) {
            $add('link', ['rel' => 'alternate', 'hreflang' => $alternate['hreflang'], 'href' => $alternate['url']]);
        }
        if ($page->markdown !== null) {
            $add('link', ['rel' => 'alternate', 'type' => 'text/markdown', 'href' => $page->markdown]);
        }

        $social = $page->social;
        if ($social !== []) {
            $image = $social['image'] ?? null;
            foreach ([
                'og:type' => $social['type'] ?? 'website',
                'og:url' => $page->canonical ?? '',
                'og:title' => $social['title'] ?? '',
                'og:description' => $social['description'] ?? '',
                'og:site_name' => $social['siteName'] ?? '',
                'og:locale' => $social['locale'] ?? '',
                'og:image' => $image['url'] ?? '',
                'og:image:width' => $image['width'] ?? '',
                'og:image:height' => $image['height'] ?? '',
                'og:image:alt' => $image['alt'] ?? '',
                'article:published_time' => $social['publishedTime'] ?? '',
                'article:modified_time' => $social['modifiedTime'] ?? '',
            ] as $property => $content) {
                $meta($property, (string)$content, 'property');
            }
            $meta('twitter:card', $social['card'] ?? '');
            $meta('twitter:site', ($social['xSite'] ?? '') !== '' ? "@{$social['xSite']}" : '');
            $meta('fediverse:creator', ($social['fediverseCreator'] ?? '') !== '' ? "@{$social['fediverseCreator']}" : '');
        }
        foreach ($page->verification as $service => $code) {
            $meta(self::VERIFICATION_NAMES[$service] ?? $service, $code);
        }
        if ($page->schema !== []) {
            $add('script', ['type' => 'application/ld+json'], Plugin::getInstance()->getSchemas()->json($page->schema));
        }

        return $tags;
    }

    /**
     * The tags as HTML, one on each line.
     */
    public function html(PageSeo $page): string
    {
        return $this->print($this->tags($page));
    }

    /**
     * @param array<int, array{tag: string, attributes: array<string, string>, content: string}> $tags
     */
    private function print(array $tags): string
    {
        $encode = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $lines = [];
        foreach ($tags as $tag) {
            $line = "<{$tag['tag']}";
            foreach ($tag['attributes'] as $name => $value) {
                $line .= " $name=\"{$encode($value)}\"";
            }
            $lines[] = $line . match ($tag['tag']) {
                'title' => ">{$encode($tag['content'])}</title>",
                // Already encoded so that it can't end the script.
                'script' => ">{$tag['content']}</script>",
                default => '>',
            };
        }

        return implode("\n", $lines);
    }

    /**
     * A page as plain data, for GraphQL and the JSON endpoint.
     *
     * @return array<string, mixed>
     */
    public function data(PageSeo $page): array
    {
        $page = $this->forOutput($page);
        $social = $page->social;

        return [
            'title' => $page->title,
            'description' => $page->description,
            'url' => $page->url ?: null,
            'canonical' => $page->canonical,
            'robots' => $page->robotsContent(),
            'noindex' => $page->noindex,
            'language' => $page->language,
            'alternates' => $page->noindex ? [] : $page->alternates,
            'social' => [
                'title' => $social['title'] ?? null,
                'description' => $social['description'] ?? null,
                'siteName' => $social['siteName'] ?? null,
                'image' => isset($social['image']) ? array_diff_key($social['image'], ['id' => true]) : null,
            ],
            'breadcrumbs' => $this->breadcrumbs($page),
            'jsonLd' => Plugin::getInstance()->getSchemas()->json($page->schema) ?: null,
            'tags' => array_map(static fn(array $tag): array => [
                'tag' => $tag['tag'],
                'attributes' => array_map(
                    static fn(string $name, string $value): array => ['name' => $name, 'value' => $value],
                    array_keys($tag['attributes']),
                    $tag['attributes'],
                ),
                'content' => $tag['content'] !== '' ? $tag['content'] : null,
            ], $this->tags($page)),
            'html' => $this->html($page),
        ];
    }

    /**
     * A page's breadcrumbs, for showing them.
     *
     * @return array<int, array{title: string, url: string}>
     */
    public function breadcrumbs(PageSeo $page): array
    {
        return array_map(static fn(array $crumb): array => ['title' => $crumb['title'], 'url' => $crumb['url']], $page->breadcrumbs);
    }

    /**
     * Puts the tags in a page a template rendered. Only a whole page with a head is touched.
     */
    public function inject(string $html, int $status = 200): string
    {
        $current = Plugin::getInstance()->getCurrentPage();
        if ($current->isPrinted()) {
            return $html;
        }
        $head = HeadHtml::in($html);
        if ($head === null) {
            return $html;
        }

        $title = $head->title();
        if ($status >= 400) {
            // An error page isn't the page whose address it's shown at.
            return $head->has('meta', 'name', 'robots') ? $html : $head->insert('<meta name="robots" content="noindex">', false);
        }
        if ($current->element() !== null) {
            $page = $current->output();
            if ($title !== null && $title !== '' && $title !== $page->title) {
                $current->noteOwnTitle($title);
            }

            return $head->insert($this->html($page), true);
        }

        // A page that isn't an element's: the template knows best, so what it says stays.
        if (str_contains(strtolower((string)$head->attributeOf('meta', 'name', 'robots', 'content')), 'noindex')) {
            return $html;
        }
        $page = $current->output($title);
        $own = array_filter($this->tags($page), static fn(array $tag): bool => match (true) {
            $tag['tag'] === 'title' => $title === null || $title === '' || $current->hasOverride('title'),
            isset($tag['attributes']['name']) => !$head->has('meta', 'name', $tag['attributes']['name']),
            isset($tag['attributes']['property']) => !$head->has('meta', 'property', $tag['attributes']['property']),
            ($tag['attributes']['rel'] ?? '') === 'canonical' => !$head->has('link', 'rel', 'canonical'),
            default => true,
        });
        $tags = array_values($own);

        return $head->insert(
            $this->print($tags),
            ($tags[0]['tag'] ?? '') === 'title',
        );
    }
}
