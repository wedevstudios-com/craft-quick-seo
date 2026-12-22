<?php

namespace wedevstudios\quickseo\audit;

use wedevstudios\quickseo\helpers\HeadHtml;
use wedevstudios\quickseo\helpers\RobotsTxt;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\models\PageSeo;

/**
 * What's wrong with one page, from what it sent when it was opened and what Quick SEO says about it.
 */
final class PageChecks
{
    /** Below this a page says too little. */
    public const FEW_WORDS = 100;

    /** @var Finding[] */
    private array $findings = [];

    /**
     * @param PageSeo $page What Quick SEO says about it
     * @param Answer $answer What the page sent
     * @param RenderedPage $content What's on it
     * @param string|null $robotsTxt Null when there's none, or when this copy keeps everybody out anyway
     * @param bool $isOpen Whether search engines may index this copy of the site at all
     * @param bool $isListing Whether it's the home page or a list of other pages, which need no text of their own
     * @param string[] $schemaProblems The properties that Google needs and the page's structured data misses
     */
    private function __construct(
        private readonly PageSeo $page,
        private readonly Answer $answer,
        private readonly RenderedPage $content,
        private readonly ?string $robotsTxt,
        private readonly bool $isOpen,
        private readonly bool $isListing,
        private readonly array $schemaProblems,
    ) {
    }

    /**
     * @param string[] $schemaProblems
     * @return Finding[]
     */
    public static function run(PageSeo $page, Answer $answer, RenderedPage $content, ?string $robotsTxt, bool $isOpen, bool $isListing, array $schemaProblems): array
    {
        $checks = new self($page, $answer, $content, $robotsTxt, $isOpen, $isListing, $schemaProblems);
        if ($checks->checkAnswer()) {
            $checks->checkHead();
            $checks->checkContent();
        }

        return $checks->findings;
    }

    /**
     * Whether the page can be looked at.
     */
    private function checkAnswer(): bool
    {
        $status = $this->answer->status;
        if ($status === null) {
            $this->add('silent', data: ['problem' => $this->answer->problem]);
        } elseif ($status >= 300 && $status < 400) {
            $this->add('elsewhere', data: ['status' => $status, 'to' => $this->answer->steps[0]['url'] ?? null]);
        } elseif ($status >= 400) {
            $this->add('error', data: ['status' => $status]);
        }

        return $status !== null && $status < 300;
    }

    private function checkHead(): void
    {
        $head = HeadHtml::in((string)$this->answer->html);
        $tags = $head?->tags() ?? [];
        $values = static function(string $tag, string $attribute = '', string $value = '', string $wanted = '') use ($tags): array {
            $matching = array_filter($tags, static fn(array $found): bool => $found['tag'] === $tag && ($attribute === '' || strcasecmp($found['attributes'][$attribute] ?? '', $value) === 0));

            return array_values(array_map(static fn(array $found): string => trim($wanted === '' ? $found['content'] : ($found['attributes'][$wanted] ?? '')), $matching));
        };
        $titles = $values('title');
        $descriptions = $values('meta', 'name', 'description', 'content');
        $canonicals = $values('link', 'rel', 'canonical', 'href');

        if (implode('', $titles) === '') {
            $this->add('no-title');
        }
        $twice = array_keys(array_filter(['title' => count($titles) > 1, 'description' => count($descriptions) > 1, 'canonical' => count(array_unique($canonicals)) > 1]));
        if ($twice !== []) {
            $this->add('double-tags', data: ['tags' => $twice]);
        }
        if ($this->page->canonical !== null) {
            if ($canonicals === []) {
                $this->add('no-tags');
            } elseif (count($canonicals) === 1 && !Urls::same($canonicals[0], $this->page->canonical)) {
                $this->add('other-canonical', data: ['shown' => $canonicals[0], 'expected' => $this->page->canonical]);
            }
        }

        $robots = strtolower(implode(',', [...$values('meta', 'name', 'robots', 'content'), ...$values('meta', 'name', 'googlebot', 'content'), $this->answer->headers['X-Robots-Tag'] ?? '']));
        if ($this->isOpen && preg_match('/\b(noindex|none)\b/', $robots)) {
            $this->add('hidden', data: ['by' => preg_match('/\b(noindex|none)\b/i', $this->answer->headers['X-Robots-Tag'] ?? '') ? 'header' : 'tag']);
        }
        $path = (string)parse_url($this->page->url, PHP_URL_PATH) ?: '/';
        if ($this->robotsTxt !== null && !RobotsTxt::allows($this->robotsTxt, 'Googlebot', $path)) {
            $this->add('blocked');
        }

        $this->checkLanguages($tags);
        $this->checkStructuredData();
    }

    /**
     * @param array<int, array{tag: string, attributes: array<string, string>, content: string}> $tags
     */
    private function checkLanguages(array $tags): void
    {
        $shown = [];
        foreach ($tags as $tag) {
            $language = strtolower($tag['attributes']['hreflang'] ?? '');
            if ($tag['tag'] === 'link' && $language !== '' && strcasecmp($tag['attributes']['rel'] ?? '', 'alternate') === 0) {
                $shown[$language][] = $tag['attributes']['href'] ?? '';
            }
        }
        $expected = [];
        foreach ($this->page->alternates as $alternate) {
            $expected[strtolower($alternate['hreflang'])] = $alternate['url'];
        }
        $wrong = [];
        foreach ($shown as $language => $urls) {
            foreach ($urls as $url) {
                if (!isset($expected[$language]) ? $expected !== [] : !Urls::same($url, $expected[$language])) {
                    $wrong[$language] = $url;
                }
            }
        }
        if ($wrong !== []) {
            $this->add('languages', data: ['wrong' => array_slice($wrong, 0, 10)]);
        }
    }

    private function checkStructuredData(): void
    {
        if (in_array(null, HeadHtml::structuredData((string)$this->answer->html), true)) {
            $this->add('schema', 'json', ['problem' => 'json']);
        }
        foreach ($this->schemaProblems as $property) {
            $this->add('schema', $property, ['property' => $property]);
        }
    }

    private function checkContent(): void
    {
        $content = $this->content;
        if ($content->silentImages !== []) {
            $this->add('no-alt', data: ['images' => array_slice(array_values($content->silentImages), 0, 20)], number: count($content->silentImages));
        }
        // The home page and lists are there to lead people on, and a copy says what another page says.
        if ($this->isListing || ($this->page->canonical !== null && !Urls::same($this->page->canonical, $this->page->url))) {
            return;
        }
        if ($content->words < self::FEW_WORDS) {
            $this->add('thin', data: ['words' => $content->words]);
        }
        if (!in_array(1, array_column($content->headings, 'level'), true)) {
            $this->add('no-heading');
        }
        $skipped = $content->skippedHeading();
        if ($skipped !== null) {
            $this->add('heading-order', data: $skipped);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function add(string $kind, string $key = '', array $data = [], int $number = 1): void
    {
        $this->findings[] = new Finding($kind, $key, $data, $number);
    }
}
