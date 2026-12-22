<?php

namespace wedevstudios\quickseo\analysis;

use Normalizer;

/**
 * Splits text into sentences and words, and finds phrases in it. `fold()`, `tokens()` and `Phrase` do the same as
 * web/assets/cp/dist/analysis.js; tests/fixtures/analysis.json holds both to the same cases.
 */
final class Words
{
    // Letters with their marks, digits, and the joiners that shape some scripts within a word.
    private const LETTER = '\p{L}\p{M}\p{N}\x{200C}\x{200D}';

    /** Scripts that have no spaces between words. */
    public const RUNS = '\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}';

    /**
     * @return string[]
     */
    public static function of(string $text): array
    {
        preg_match_all('/[' . self::LETTER . ']+(?:[\'’-][' . self::LETTER . ']+)*/u', $text, $matches);

        return $matches[0];
    }

    /**
     * How many words a text has. Scripts without spaces have about one word in two characters.
     */
    public static function count(string $text): int
    {
        $count = count(self::of($text));
        if (preg_match_all('/[' . self::RUNS . ']+/u', $text, $matches)) {
            foreach ($matches[0] as $run) {
                $count += max(0, (int)ceil(mb_strlen($run) / 2) - 1);
            }
        }

        return $count;
    }

    /**
     * Lower case, one kind of apostrophe, single spaces.
     */
    public static function plain(string $text): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', str_replace(['’', '‘', '`'], "'", mb_strtolower($text))));
    }

    /**
     * Without accents too: search engines find “café” for “cafe”.
     */
    public static function fold(string $text): string
    {
        $text = (string)preg_replace('/[\x{300}-\x{36F}]/u', '', (string)Normalizer::normalize(mb_strtolower($text), Normalizer::FORM_D));

        return strtr((string)Normalizer::normalize($text, Normalizer::FORM_C), ['ß' => 'ss', 'œ' => 'oe', 'æ' => 'ae', 'ø' => 'o', 'ł' => 'l']);
    }

    /**
     * The words to compare, folded and without punctuation: “pour-over” is two.
     *
     * @return string[]
     */
    public static function tokens(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}]+/u', self::fold($text), $matches);

        return $matches[0];
    }

    /**
     * @param string $text Paragraphs and headings with an empty line between them
     * @return string[]
     */
    public static function sentences(string $text, Language $language): array
    {
        $sentences = [];
        foreach (preg_split('/\n\s*\n/u', $text) ?: [] as $block) {
            $block = trim((string)preg_replace('/\s+/u', ' ', $block));
            $parts = preg_replace_callback(
                '/([.!?])["”“»’\')\]]*\s+(?=[\p{Lu}\p{Lo}\p{N}"“„«\'(¿¡])|([。！？।॥])\s*/u',
                static function(array $match) use ($block, $language): string {
                    [$found, $at] = $match[0];
                    $isEnd = $match[1][0] !== '.' || !$language->continuesAfter(substr($block, max(0, $at - 24), min(24, $at)));

                    return $isEnd ? rtrim($found) . "\0" : $found;
                },
                $block,
                flags: PREG_OFFSET_CAPTURE,
            );
            foreach (explode("\0", (string)$parts) as $sentence) {
                if (preg_match('/[' . self::LETTER . ']/u', $sentence)) {
                    $sentences[] = trim($sentence);
                }
            }
        }

        return $sentences;
    }
}
