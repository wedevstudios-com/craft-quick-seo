<?php

namespace wedevstudios\quickseo\helpers;

use yii\helpers\Markdown;

/**
 * Text helpers: cleaning what comes in, and turning content into plain text.
 */
final class Text
{
    /**
     * Valid UTF-8 without control characters, at most `$length` characters long. Line breaks become spaces
     * unless the text may have several lines.
     */
    public static function clean(string $text, int $length, bool $multiline = false): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string)preg_replace('/[^\P{C}\n\t\x{200C}\x{200D}]/u', '', $text);
        if (!$multiline) {
            $text = (string)preg_replace('/\s+/u', ' ', $text);
        }

        return trim(mb_substr(trim($text), 0, $length));
    }

    /**
     * Plain text on one line, from HTML or text.
     */
    public static function plain(string $html): string
    {
        $html = mb_scrub($html, 'UTF-8');
        if (str_contains($html, '<')) {
            $html = (string)preg_replace('#<(script|style|template|noscript|svg)\b[^>]*>.*?</\1\s*>#is', ' ', $html);
            $html = (string)preg_replace('#<(?:/?(?:p|div|h[1-6]|li|ul|ol|dl|dt|dd|table|tr|td|th|blockquote|figure|figcaption|section|article|pre)|br|hr)\b[^>]*>#i', ' ', $html);
            $html = strip_tags($html);
        }
        $text = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string)preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', ' ', $text));
    }

    /**
     * The HTML of a plain text that's written in Markdown, as many sites print such fields; null for any other text.
     */
    public static function fromMarkdown(string $text): ?string
    {
        $isMarkdown = preg_match('/!?\[[^\]\n]*\]\([^)\s]+(?:\s+"[^"\n]*")?\)|^#{1,6}\s+\S|(?<!\*)\*\*[^*\s][^*\n]*\*\*/mu', mb_scrub($text, 'UTF-8')) === 1;

        return $isMarkdown ? Markdown::process(mb_scrub($text, 'UTF-8'), 'gfm') : null;
    }

    /**
     * Shortens text to at most `$length` characters, between words. A sentence that ends in the last third is
     * a better place to stop than the last word that fits.
     */
    public static function truncate(string $text, int $length): string
    {
        if (mb_strlen($text) <= $length) {
            return $text;
        }
        $cut = mb_substr($text, 0, $length);
        if (preg_match('/^.{' . (int)floor($length * 0.66) . ',}[.!?。！？](?=\s|$)/us', $cut, $match)) {
            return $match[0];
        }
        $cut = mb_substr($text, 0, $length - 1);
        // Scripts without spaces between words (Chinese, Japanese, Thai) are cut where the space ends.
        if (preg_match('/^(.+)[\s]\S*$/us', $cut, $match) && mb_strlen($match[1]) > $length / 2) {
            $cut = $match[1];
        }

        return rtrim($cut, " \t\n,;:–—-(") . '…';
    }
}
