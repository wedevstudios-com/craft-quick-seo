<?php

namespace wedevstudios\quickseo\analysis;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * What a page's text is made of, in the order it's in the entry.
 */
final class Structure
{
    /** Text in full sentences. */
    public const PROSE = 'prose';

    /** Text in lists, tables and short fields, which needn't be sentences. */
    public const PIECE = 'piece';

    /** Longer texts are analysed up to here, so that one huge entry can't hold up the others. */
    public const MAX_WORDS = 30000;

    private const PROSE_TAGS = ['p', 'div', 'blockquote', 'section', 'article', 'dd', 'details', 'figure', 'main', 'aside'];
    private const PIECE_TAGS = ['li', 'td', 'th', 'figcaption', 'caption', 'dt', 'pre', 'summary'];
    private const SKIPPED_TAGS = ['script', 'style', 'template', 'noscript', 'svg', 'iframe', 'object', 'video', 'audio', 'form', 'craft-entry'];

    /** @var array<int, array{kind: self::PROSE|self::PIECE, text: string, words: int}|array{kind: 'heading', text: string, words: int, level: int}> */
    public array $blocks = [];

    /** @var array<int, array{id: ?int, name: string, place: string, alt: ?string, inText: bool}> Without an alternative text, `alt` is null */
    public array $images = [];

    /** @var array<string, string> The addresses of other pages of the site, or references to them, as they were written */
    public array $internalLinks = [];

    /** @var array<string, string> The addresses on other sites */
    public array $externalLinks = [];

    public int $lists = 0;
    public int $tables = 0;
    public int $words = 0;

    /** Whether the entry has a field for longer text, for links and lists in it, and for images. */
    public bool $hasTextField = false;
    public bool $hasMarkupField = false;
    public bool $hasImageField = false;

    /**
     * @param string[] $hosts The hosts of the installation's sites
     */
    public function __construct(private readonly array $hosts = [])
    {
    }

    public function isFull(): bool
    {
        return $this->words >= self::MAX_WORDS;
    }

    /**
     * @param int $level 0 for text that stands above other text, but whose level nobody knows
     */
    public function addHeading(string $text, int $level): void
    {
        $text = self::tidy($text);
        if ($text !== '' && !$this->isFull()) {
            $words = Words::count($text);
            $this->blocks[] = ['kind' => 'heading', 'text' => $text, 'words' => $words, 'level' => $level];
            $this->words += $words;
        }
    }

    /**
     * Text without markup: an empty line starts a paragraph.
     */
    public function addPlain(string $text): void
    {
        foreach (preg_split('/\R\s*\R/u', mb_scrub($text)) ?: [] as $part) {
            $this->addText($part, self::PROSE);
        }
    }

    public function addLink(string $url): void
    {
        $url = trim($url);
        if (preg_match('/^\{([\w-]+(?:\\\\[\w\\\\-]+)?):/', $url, $match)) {
            // A reference to an element, which Craft turns into its address. Files aren't pages.
            if (!str_ends_with(strtolower($match[1]), 'asset')) {
                $this->internalLinks[strtolower(explode('||', trim($url, '{}'))[0])] = $url;
            }

            return;
        }
        $url = explode('#', $url)[0];
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host !== '' && preg_match('#^(https?:)?//#i', $url)) {
            if (in_array($host, $this->hosts, true)) {
                $this->internalLinks[$url] = $url;
            } else {
                $this->externalLinks[$url] = $url;
            }
        } elseif ($host === '' && $url !== '' && !preg_match('/^[a-z][a-z0-9+.-]*:/i', $url)) {
            $this->internalLinks[$url] = $url;
        }
    }

    /**
     * @param bool $inText Whether the image is in rich text, which has the alternative text then
     */
    public function addImage(?int $id, string $name, string $place, ?string $alt, bool $inText = false): void
    {
        $this->images[] = ['id' => $id, 'name' => $name, 'place' => $place, 'alt' => $alt !== null ? self::tidy($alt) : null, 'inText' => $inText];
    }

    /**
     * Rich text, as it's stored.
     *
     * @param string $place The name of the field, for images
     */
    public function addHtml(string $html, string $place): void
    {
        if (trim($html) === '' || $this->isFull()) {
            return;
        }
        $document = new DOMDocument();
        // The declaration tells the parser which encoding it is.
        $document->loadHTML('<?xml encoding="UTF-8"><body>' . mb_scrub($html) . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET | LIBXML_COMPACT);
        $body = $document->getElementsByTagName('body')->item(0);
        if ($body !== null) {
            $text = '';
            $this->walk($body, $place, $text, self::PROSE, 0);
            $this->addText($text, self::PROSE);
        }
    }

    /**
     * The first paragraph.
     */
    public function intro(): string
    {
        foreach ($this->blocks as $block) {
            if ($block['kind'] === self::PROSE) {
                return $block['text'];
            }
        }

        return '';
    }

    /**
     * @return array<int, array{text: string, level: int}>
     */
    public function headings(): array
    {
        return array_values(array_filter($this->blocks, static fn(array $block): bool => $block['kind'] === 'heading'));
    }

    /**
     * Everything that isn't a heading, with an empty line between the blocks.
     */
    public function text(bool $onlyProse = false): string
    {
        $blocks = array_filter($this->blocks, static fn(array $block): bool => $block['kind'] === self::PROSE || (!$onlyProse && $block['kind'] === self::PIECE));

        return implode("\n\n", array_column($blocks, 'text'));
    }

    /**
     * Reads a node's children. What's inline is collected in `$text` until its block ends.
     *
     * @param self::PROSE|self::PIECE $kind
     */
    private function walk(DOMNode $parent, string $place, string &$text, string $kind, int $depth): void
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMText) {
                $text .= $node->data;
                continue;
            }
            $tag = strtolower($node->nodeName);
            if (!$node instanceof DOMElement || in_array($tag, self::SKIPPED_TAGS, true) || $depth > 60) {
                continue;
            }
            if ($tag === 'br' || $tag === 'hr') {
                $text .= ' ';
                continue;
            }
            if ($tag === 'img') {
                $this->addInlineImage($node, $place);
                continue;
            }
            if ($tag === 'a' && $node->getAttribute('href') !== '') {
                $this->addLink($node->getAttribute('href'));
            }
            $this->lists += $tag === 'ul' || $tag === 'ol' ? 1 : 0;
            $this->tables += $tag === 'table' ? 1 : 0;

            $isHeading = (bool)preg_match('/^h[1-6]$/', $tag);
            $isPiece = in_array($tag, self::PIECE_TAGS, true);
            if (!$isHeading && !$isPiece && !in_array($tag, self::PROSE_TAGS, true) && !in_array($tag, ['ul', 'ol', 'dl', 'table', 'thead', 'tbody', 'tfoot', 'tr'], true)) {
                $this->walk($node, $place, $text, $kind, $depth + 1);
                continue;
            }
            $this->addText($text, $kind);
            $text = $inner = '';
            // A paragraph in a table's cell is still a piece.
            $innerKind = $isPiece || $kind === self::PIECE ? self::PIECE : self::PROSE;
            $this->walk($node, $place, $inner, $innerKind, $depth + 1);
            if ($isHeading) {
                $this->addHeading($inner, (int)$tag[1]);
            } else {
                $this->addText($inner, $innerKind);
            }
        }
    }

    private function addInlineImage(DOMElement $image, string $place): void
    {
        $source = $image->getAttribute('src');
        $id = preg_match('/\{asset:(\d+)|#asset:(\d+)/', $source, $match) ? (int)($match[2] ?? $match[1]) : null;
        $name = basename((string)parse_url((string)preg_replace('/^\{.*\|\|(.*)\}$/', '$1', $source), PHP_URL_PATH));
        $this->addImage($id, rawurldecode($name), $place, $image->hasAttribute('alt') ? $image->getAttribute('alt') : null, true);
    }

    /**
     * @param self::PROSE|self::PIECE $kind
     */
    private function addText(string $text, string $kind): void
    {
        $text = self::tidy($text);
        if ($text === '' || $this->isFull()) {
            return;
        }
        $words = Words::count($text);
        // A few words without an end are a label or a name, not a sentence. A list can have whole sentences.
        $isSentence = (bool)preg_match('/[.!?…。！？।:][\'"”’»)\]]*$/u', $text);
        $kind = match (true) {
            $kind === self::PROSE && $words < 8 && !$isSentence => self::PIECE,
            $kind === self::PIECE && $words >= 8 && $isSentence => self::PROSE,
            default => $kind,
        };
        $this->blocks[] = ['kind' => $kind, 'text' => $text, 'words' => $words];
        $this->words += $words;
    }

    private static function tidy(string $text): string
    {
        return trim((string)preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', ' ', $text));
    }
}
