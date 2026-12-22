<?php

namespace wedevstudios\quickseo\audit;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use wedevstudios\quickseo\analysis\Words;

/**
 * What visitors find on a page: its text, headings, links and images, as its template made them.
 */
final class RenderedPage
{
    /** What isn't the page's own text, unless the page says where that is. */
    private const AROUND = ['nav', 'header', 'footer', 'aside'];
    private const UNREAD = ['script', 'style', 'template', 'noscript', 'svg', 'iframe', 'object', 'form', 'dialog', 'head'];
    private const MAX_IMAGES = 200;

    /** Words of the page's own text. */
    public int $words = 0;

    /** @var array<int, array{level: int, text: string}> */
    public array $headings = [];

    /** @var array<string, string> The addresses it links to, as they're written */
    public array $links = [];

    /** @var array<string, string> Images without an alternative text, not even an empty one */
    public array $silentImages = [];

    /** What the links are relative to, when the page says so. */
    public ?string $base = null;

    public static function read(string $html): self
    {
        $page = new self();
        if (trim($html) === '') {
            return $page;
        }
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . mb_scrub($html), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET | LIBXML_COMPACT);
        $base = $document->getElementsByTagName('base')->item(0);
        $page->base = $base instanceof DOMElement && $base->getAttribute('href') !== '' ? $base->getAttribute('href') : null;
        $body = $document->getElementsByTagName('body')->item(0);
        if ($body === null) {
            return $page;
        }
        $page->collect($body);
        $main = self::main($document);
        $text = '';
        $page->text($main ?? $body, $main === null, $text, 0);
        $page->words = Words::count($text);

        return $page;
    }

    /**
     * The levels where a heading skips one, such as an h4 right after an h2.
     *
     * @return array{from: int, to: int, text: string}|null The first
     */
    public function skippedHeading(): ?array
    {
        $before = null;
        foreach ($this->headings as ['level' => $level, 'text' => $text]) {
            if ($before !== null && $level > $before + 1) {
                return ['from' => $before, 'to' => $level, 'text' => $text];
            }
            $before = $level;
        }

        return null;
    }

    private function collect(DOMElement $body): void
    {
        foreach ($body->getElementsByTagName('*') as $element) {
            $tag = strtolower($element->tagName);
            if (($tag === 'a' || $tag === 'area') && trim($element->getAttribute('href')) !== '') {
                $href = trim($element->getAttribute('href'));
                $this->links[explode('#', $href)[0]] = $href;
            } elseif ($tag === 'img' && !$element->hasAttribute('alt') && count($this->silentImages) < self::MAX_IMAGES && !self::isDecoration($element)) {
                $source = $element->getAttribute('src') ?: $element->getAttribute('data-src') ?: $element->getAttribute('srcset');
                $name = str_starts_with($source, 'data:') ? 'data:' : basename((string)parse_url(explode(' ', trim($source))[0], PHP_URL_PATH));
                $this->silentImages[$source] = rawurldecode($name);
            } elseif (preg_match('/^h([1-6])$/', $tag, $match) && !self::isHidden($element)) {
                $this->headings[] = ['level' => (int)$match[1], 'text' => mb_substr(trim((string)preg_replace('/\s+/u', ' ', $element->textContent)), 0, 200)];
            }
        }
    }

    private function text(DOMNode $parent, bool $isWhole, string &$text, int $depth): void
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMText) {
                $text .= $node->data;
                continue;
            }
            $tag = strtolower($node->nodeName);
            if (!$node instanceof DOMElement || $depth > 200 || in_array($tag, self::UNREAD, true) || ($isWhole && in_array($tag, self::AROUND, true)) || $tag === 'nav' || self::isHidden($node)) {
                continue;
            }
            $this->text($node, $isWhole, $text, $depth + 1);
            // Words in two elements next to each other aren't one.
            $text .= ' ';
        }
    }

    /**
     * The part of the page that says it has the text.
     */
    private static function main(DOMDocument $document): ?DOMElement
    {
        $main = $document->getElementsByTagName('main')->item(0);
        if ($main instanceof DOMElement) {
            return $main;
        }
        foreach ($document->getElementsByTagName('*') as $element) {
            if (strtolower($element->getAttribute('role')) === 'main') {
                return $element;
            }
        }

        return null;
    }

    private static function isHidden(DOMElement $element): bool
    {
        return $element->hasAttribute('hidden') || strtolower($element->getAttribute('aria-hidden')) === 'true';
    }

    /**
     * Whether nobody would describe an image: screen readers are told to skip it, or it's there to count visits.
     */
    private static function isDecoration(DOMElement $image): bool
    {
        return self::isHidden($image)
            || in_array(strtolower($image->getAttribute('role')), ['presentation', 'none'], true)
            || ($image->getAttribute('width') === '1' && $image->getAttribute('height') === '1');
    }
}
