<?php

namespace wedevstudios\quickseo\helpers;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;

/**
 * Writes a page's content as Markdown: its main part, without navigation, forms, scripts and what's hidden.
 */
final class Markdown
{
    private const SKIPPED = ['script', 'style', 'template', 'noscript', 'svg', 'math', 'canvas', 'iframe', 'object', 'embed', 'video', 'audio', 'nav', 'form', 'button', 'input', 'select', 'textarea', 'dialog', 'menu'];
    private const SKIPPED_ROLES = ['navigation', 'search', 'dialog', 'alertdialog', 'menu', 'menubar', 'toolbar'];
    private const BLOCKS = ['address', 'article', 'aside', 'blockquote', 'body', 'center', 'dd', 'details', 'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hgroup', 'hr', 'li', 'main', 'ol', 'p', 'pre', 'section', 'summary', 'table', 'ul'];

    /** What a page nests at most; more than this is a mistake, or meant to do harm. */
    private const MAX_DEPTH = 100;

    private function __construct(private readonly Uri $url)
    {
    }

    /**
     * The main part of a page.
     *
     * @param string $url The page's own, for links that are relative to it
     */
    public static function fromPage(string $html, string $url): string
    {
        $document = new DOMDocument();
        // The declaration tells the parser which encoding it is.
        $document->loadHTML('<?xml encoding="UTF-8">' . mb_scrub($html), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET | LIBXML_COMPACT);
        $xpath = new DOMXPath($document);
        $body = $document->getElementsByTagName('body')->item(0);
        $main = $xpath->query('//main | //*[@role="main"]')->item(0);
        if ($main === null && $body !== null) {
            // What stands around the content on every page.
            foreach (iterator_to_array($xpath->query('//body//*[self::header or self::footer or self::aside][not(ancestor::article)]')) as $element) {
                $element->parentNode?->removeChild($element);
            }
        }
        $root = $main ?? $body;
        if ($root === null) {
            return '';
        }
        try {
            $converter = new self(new Uri($url));
        } catch (MalformedUriException) {
            return '';
        }

        return trim(implode("\n\n", $converter->blocks($root, 0)));
    }

    /**
     * Text in which nothing means anything in Markdown.
     */
    public static function escape(string $text): string
    {
        $text = (string)preg_replace('/\s+/u', ' ', $text);
        $text = (string)preg_replace('/[\\\\`*\[\]<]|(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/u', '\\\\$0', $text);

        // An “&” is only a problem where it reads like an entity.
        return (string)preg_replace('/&(?=#?\w+;)/', '\\&', $text);
    }

    public static function link(string $text, string $url): string
    {
        return '[' . trim(self::escape($text)) . '](' . self::address($url) . ')';
    }

    private static function address(string $url): string
    {
        return strtr(Urls::encode($url), ['(' => '%28', ')' => '%29', ' ' => '%20', '<' => '%3C', '>' => '%3E']);
    }

    /**
     * The blocks in an element. Text between them is a paragraph.
     *
     * @return string[]
     */
    private function blocks(DOMNode $parent, int $depth): array
    {
        $blocks = [];
        $line = '';
        $end = static function() use (&$blocks, &$line): void {
            $text = self::paragraph($line);
            if ($text !== '') {
                $blocks[] = $text;
            }
            $line = '';
        };
        foreach ($depth < self::MAX_DEPTH ? $parent->childNodes : [] as $node) {
            if ($node instanceof DOMElement && !$this->isSkipped($node) && $this->isBlock($node, $depth)) {
                $end();
                array_push($blocks, ...$this->block($node, $depth + 1));
            } else {
                $line .= $this->inline($node, $depth + 1);
            }
        }
        $end();

        return $blocks;
    }

    /**
     * @return string[]
     */
    private function block(DOMElement $element, int $depth): array
    {
        $tag = strtolower($element->tagName);
        $text = match ($tag) {
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => self::prefixed(str_repeat('#', (int)$tag[1]) . ' ', $this->line($element, $depth)),
            'dt', 'summary' => self::wrapped('**', $this->line($element, $depth)),
            'hr' => '---',
            'pre' => self::code($element->textContent),
            'ul', 'ol' => $this->list($element, $depth),
            'table' => $this->table($element, $depth),
            'blockquote' => (string)preg_replace('/^/m', '> ', implode("\n\n", $this->blocks($element, $depth))),
            default => null,
        };
        if ($text === null) {
            return $this->blocks($element, $depth);
        }

        return in_array(trim($text), ['', '>'], true) ? [] : [rtrim($text)];
    }

    /**
     * What's in a line of text.
     */
    private function inline(DOMNode $node, int $depth): string
    {
        if ($node instanceof DOMText) {
            return self::escape($node->data);
        }
        if (!$node instanceof DOMElement || $depth > self::MAX_DEPTH || $this->isSkipped($node)) {
            return '';
        }
        $tag = strtolower($node->tagName);
        if ($tag === 'br') {
            return "\n";
        }
        if ($tag === 'img') {
            $alt = trim(self::escape($node->getAttribute('alt')));
            $url = $this->resolve($node->getAttribute('src'));

            // Without a text, it's there for looks.
            return $alt !== '' && $url !== null ? "![$alt](" . self::address($url) . ')' : '';
        }
        if ($tag === 'code' || $tag === 'kbd' || $tag === 'samp') {
            $text = trim((string)preg_replace('/\s+/u', ' ', $node->textContent));
            $fence = str_contains($text, '`') ? '``' : '`';

            return $text !== '' ? $fence . ($fence === '``' ? " $text " : $text) . $fence : '';
        }
        $text = '';
        foreach ($node->childNodes as $child) {
            // Blocks in a link are one line of it.
            $isBlock = $child instanceof DOMElement && in_array(strtolower($child->tagName), self::BLOCKS, true);
            $text .= $isBlock ? ' ' . $this->inline($child, $depth + 1) . ' ' : $this->inline($child, $depth + 1);
        }
        $url = $tag === 'a' ? $this->resolve($node->getAttribute('href')) : null;

        return match (true) {
            $url !== null && trim($text) !== '' => self::spaced($text, '[' . trim((string)preg_replace('/\s+/u', ' ', $text)) . '](' . self::address($url) . ')'),
            $tag === 'strong' || $tag === 'b' => self::wrapped('**', $text),
            $tag === 'em' || $tag === 'i' => self::wrapped('_', $text),
            $tag === 'del' || $tag === 's' => self::wrapped('~~', $text),
            default => $text,
        };
    }

    /**
     * An element's content in one line, for headings and cells.
     */
    private function line(DOMElement $element, int $depth): string
    {
        $text = '';
        foreach ($element->childNodes as $child) {
            $text .= $this->inline($child, $depth + 1);
        }

        return trim((string)preg_replace('/\s+/u', ' ', $text));
    }

    private function list(DOMElement $list, int $depth): string
    {
        $isOrdered = strtolower($list->tagName) === 'ol';
        $number = max(0, (int)($list->getAttribute('start') ?: 1));
        $items = [];
        $isLoose = false;
        foreach ($list->childNodes as $item) {
            if (!$item instanceof DOMElement || $this->isSkipped($item)) {
                continue;
            }
            $blocks = $this->blocks($item, $depth + 1);
            if ($blocks === []) {
                continue;
            }
            $marker = $isOrdered ? $number++ . '. ' : '- ';
            // A list in an item belongs right below its text.
            $text = array_shift($blocks);
            foreach ($blocks as $block) {
                $isList = (bool)preg_match('/^(- |\d+\. )/', $block);
                $isLoose = $isLoose || !$isList;
                $text .= ($isList ? "\n" : "\n\n") . $block;
            }
            $items[] = $marker . str_replace("\n", "\n" . str_repeat(' ', strlen($marker)), $text);
        }

        return (string)preg_replace('/^ +$/m', '', implode($isLoose ? "\n\n" : "\n", $items));
    }

    private function table(DOMElement $table, int $depth): string
    {
        $rows = [];
        $caption = '';
        foreach ((new DOMXPath($table->ownerDocument))->query('./caption | ./tr | ./thead/tr | ./tbody/tr | ./tfoot/tr', $table) as $row) {
            if (!$row instanceof DOMElement || $this->isSkipped($row)) {
                continue;
            }
            if (strtolower($row->tagName) === 'caption') {
                $caption = $this->line($row, $depth);
                continue;
            }
            $cells = [];
            foreach ($row->childNodes as $cell) {
                if ($cell instanceof DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    $cells[] = str_replace('|', '\\|', $this->line($cell, $depth + 1));
                    // What spans several columns is in the first of them.
                    array_push($cells, ...array_fill(0, max(0, min(50, (int)$cell->getAttribute('colspan')) - 1), ''));
                }
            }
            $rows[] = $cells;
        }
        $columns = $rows !== [] ? max(array_map(count(...), $rows)) : 0;
        if ($columns === 0) {
            return $caption;
        }
        $lines = array_map(static fn(array $cells): string => '| ' . implode(' | ', array_pad($cells, $columns, '')) . ' |', $rows);
        array_splice($lines, 1, 0, ['|' . str_repeat(' --- |', $columns)]);

        return ($caption !== '' ? "$caption\n\n" : '') . implode("\n", $lines);
    }

    private function isSkipped(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), self::SKIPPED, true)
            || in_array(strtolower($element->getAttribute('role')), self::SKIPPED_ROLES, true)
            || strtolower($element->getAttribute('aria-hidden')) === 'true'
            || ($element->hasAttribute('hidden') && strtolower($element->getAttribute('hidden')) !== 'until-found');
    }

    /**
     * Whether an element is a block or, unless it's a link, has one in it.
     */
    private function isBlock(DOMElement $element, int $depth): bool
    {
        $tag = strtolower($element->tagName);
        if (in_array($tag, self::BLOCKS, true)) {
            return true;
        }
        if ($tag === 'a' || $depth >= self::MAX_DEPTH) {
            return false;
        }
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && $this->isBlock($child, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The whole address of a link; null for those that aren't for opening a page, a file or a mail program.
     */
    private function resolve(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || str_starts_with($url, '#')) {
            return null;
        }
        try {
            $resolved = UriResolver::resolve($this->url, new Uri(Urls::encode($url)));
        } catch (MalformedUriException) {
            return null;
        }

        return in_array($resolved->getScheme(), ['http', 'https', 'mailto', 'tel'], true) ? (string)$resolved : null;
    }

    /**
     * A paragraph's lines, in which nothing starts a list or a heading by accident.
     */
    private static function paragraph(string $text): string
    {
        $lines = array_map(static fn(string $line): string => trim((string)preg_replace('/[^\S\n]+/u', ' ', $line)), explode("\n", $text));
        $lines = array_map(static fn(string $line): string => (string)preg_replace('/^(?:([#>+-])(?=[#\s-]|$)|(\d{1,9})([.)])(?=\s|$))/', '$2\\\\$1$3', $line), $lines);

        return implode("  \n", array_filter($lines, static fn(string $line): bool => $line !== ''));
    }

    private static function code(string $text): string
    {
        $text = trim($text, "\r\n");
        preg_match_all('/`{3,}/', $text, $match);
        $fence = str_repeat('`', max(3, ...array_map(static fn(string $run): int => strlen($run) + 1, $match[0] ?: ['``'])));

        return trim($text) !== '' ? "$fence\n$text\n$fence" : '';
    }

    private static function prefixed(string $prefix, string $text): string
    {
        return $text !== '' ? $prefix . $text : '';
    }

    /**
     * Marks go right around the words, not around the spaces beside them.
     */
    private static function wrapped(string $mark, string $text): string
    {
        return trim($text) !== '' ? self::spaced($text, $mark . trim($text) . $mark) : $text;
    }

    private static function spaced(string $text, string $inner): string
    {
        return (preg_match('/^\s/u', $text) ? ' ' : '') . $inner . (preg_match('/\s$/u', $text) ? ' ' : '');
    }
}
