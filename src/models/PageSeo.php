<?php

namespace wedevstudios\quickseo\models;

/**
 * Everything the plugin says about one page: what the head, GraphQL, the JSON endpoint, the audit and the MCP
 * tools show. It never changes once it's made, so every channel gives the same answer.
 */
final class PageSeo
{
    /**
     * @param int|null $elementId Null for pages that aren't an element's
     * @param string $url The page's own URL, or '' when it has none
     * @param string[] $robots Directives besides noindex and nofollow
     * @param string|null $canonical Null when the page should have none
     * @param array<int, array{hreflang: string, url: string}> $alternates The same page in other languages,
     * this one included
     * @param array<string, mixed> $social What social networks show
     * @param array<string, string> $verification Codes by service
     * @param array<int, array{id: ?int, title: string, url: string}> $breadcrumbs From the home page to this one
     * @param array<int, array<string, mixed>> $schema Structured data nodes
     * @param string|null $markdown Where the page can be had as Markdown
     */
    public function __construct(
        public readonly int $siteId,
        public readonly ?int $elementId = null,
        public readonly string $language = '',
        public readonly string $url = '',
        public readonly string $title = '',
        public readonly string $description = '',
        public readonly bool $noindex = false,
        public readonly bool $nofollow = false,
        public readonly array $robots = [],
        public readonly ?string $canonical = null,
        public readonly array $alternates = [],
        public readonly array $social = [],
        public readonly array $verification = [],
        public readonly array $breadcrumbs = [],
        public readonly array $schema = [],
        public readonly ?string $markdown = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function from(array $data): self
    {
        return new self(...$data);
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * The content of the robots tag; '' when there's nothing to say.
     */
    public function robotsContent(): string
    {
        $directives = [
            ...($this->noindex ? ['noindex'] : []),
            ...($this->nofollow ? ['nofollow'] : []),
            ...($this->noindex ? [] : $this->robots),
        ];

        return implode(', ', $directives);
    }
}
