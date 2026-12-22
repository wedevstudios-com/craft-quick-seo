<?php

namespace wedevstudios\quickseo\helpers;

use DOMDocument;
use DOMElement;

/**
 * Finds and changes things in the head of a rendered page. The page's HTML is left alone except for what is
 * put in, so nothing a template printed is reformatted.
 */
final class HeadHtml
{
    /** Pages are searched for their head this far. */
    private const MAX_OFFSET = 200000;

    private const COMMENT = '<!--.*?-->(*SKIP)(*FAIL)';
    private const RAW = '<(?:script|style|svg|noscript|template)\b.*?<\/(?:script|style|svg|noscript|template)>(*SKIP)(*FAIL)';

    /**
     * @param int $start Where the head's content begins
     * @param int $end Where it ends
     */
    private function __construct(
        private readonly string $html,
        private readonly int $start,
        private readonly int $end,
    ) {
    }

    /**
     * Null when the HTML has no head, such as a fragment for a script.
     */
    public static function in(string $html): ?self
    {
        $beginning = substr($html, 0, self::MAX_OFFSET);
        if (!preg_match('/' . self::COMMENT . '|<head(?:\s[^>]*)?>/is', $beginning, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $start = $match[0][1] + strlen($match[0][0]);
        $end = preg_match('/' . self::COMMENT . '|' . self::RAW . '|<\/head>|<body[\s>]/is', $beginning, $match, PREG_OFFSET_CAPTURE, $start)
            ? $match[0][1]
            : strlen($beginning);

        return new self($html, $start, $end);
    }

    /**
     * The text of the page's title; null when it has none.
     */
    public function title(): ?string
    {
        $title = $this->find('<title[^>]*>(?<text>.*?)<\/title>');

        return $title !== null ? trim(html_entity_decode($title['text'], ENT_QUOTES | ENT_HTML5, 'UTF-8')) : null;
    }

    /**
     * Whether the page has a tag of its own, such as `['link', 'rel', 'canonical']`.
     */
    public function has(string $tag, string $attribute, string $value): bool
    {
        return $this->attributeOf($tag, $attribute, $value, null) !== null;
    }

    /**
     * An attribute of the first such tag. Without a name, whether there is one: '' or null.
     */
    public function attributeOf(string $tag, string $attribute, string $value, ?string $wanted): ?string
    {
        foreach (self::parse(substr($this->html, $this->start, $this->end - $this->start)) as $found) {
            if ($found['tag'] === $tag && strcasecmp($found['attributes'][$attribute] ?? '', $value) === 0) {
                return $wanted !== null ? ($found['attributes'][$wanted] ?? null) : '';
            }
        }

        return null;
    }

    /**
     * Puts tags in the head: in place of the page's title, or right after it, or after the character set.
     */
    public function insert(string $tags, bool $replaceTitle): string
    {
        $title = $this->find('<title[^>]*>.*?<\/title>');
        if ($title !== null) {
            [$offset, $length] = $replaceTitle ? [$title['offset'], $title['length']] : [$title['offset'] + $title['length'], 0];
            $tags = $replaceTitle ? $tags : "\n$tags";
        } else {
            $charset = $this->find('<meta\s[^>]*charset[^>]*>');
            [$offset, $length] = [$charset !== null ? $charset['offset'] + $charset['length'] : $this->start, 0];
            $tags = "\n$tags";
        }

        return substr_replace($this->html, $tags, $offset, $length);
    }

    /**
     * The tags in the head, in order.
     *
     * @return array<int, array{tag: string, attributes: array<string, string>, content: string}>
     */
    public function tags(): array
    {
        return self::parse(substr($this->html, $this->start, $this->end - $this->start));
    }

    /**
     * The JSON-LD scripts of a page, its body included. Null for one that isn't valid JSON.
     *
     * @return array<int, array<mixed>|null>
     */
    public static function structuredData(string $html): array
    {
        preg_match_all('#<script\b[^>]*\btype\s*=\s*["\']?application/ld\+json["\']?[^>]*>(.*?)</script\s*>#is', $html, $matches);

        return array_map(static function(string $json): ?array {
            $data = json_decode(trim($json), true);

            return is_array($data) ? $data : null;
        }, $matches[1]);
    }

    /**
     * @return array{offset: int, length: int, text: string}|null
     */
    private function find(string $pattern): ?array
    {
        $head = substr($this->html, $this->start, $this->end - $this->start);
        if (!preg_match('/' . self::COMMENT . '|' . self::RAW . "|$pattern/is", $head, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        return [
            'offset' => $this->start + $match[0][1],
            'length' => strlen($match[0][0]),
            'text' => $match['text'][0] ?? '',
        ];
    }

    /**
     * @return array<int, array{tag: string, attributes: array<string, string>, content: string}>
     */
    private static function parse(string $head): array
    {
        if (trim($head) === '') {
            return [];
        }
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<!doctype html><html><head><meta charset="utf-8">' . $head . '</head></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $tags = [];
        foreach ($document->getElementsByTagName('*') as $element) {
            /** @var DOMElement $element */
            if (!in_array($element->tagName, ['title', 'meta', 'link', 'script'], true)) {
                continue;
            }
            $attributes = [];
            foreach ($element->attributes as $attribute) {
                $attributes[strtolower($attribute->nodeName)] = (string)$attribute->nodeValue;
            }
            $tags[] = ['tag' => $element->tagName, 'attributes' => $attributes, 'content' => trim($element->textContent)];
        }

        // The first is the character set added above, so the parser reads the text as UTF-8.
        return array_slice($tags, 1);
    }
}
