<?php

namespace wedevstudios\quickseo\analysis;

/**
 * How wide a text is in search results, which are set in Arial. The control panel's scripts use the same table
 * (web/assets/cp/dist/letter-widths.js), so a text is as wide in every browser as it is here.
 */
final class Widths
{
    public const TITLE_SIZE = 20;
    public const DESCRIPTION_SIZE = 14;

    /** @var array<string, int>|null */
    private static ?array $letters = null;

    /**
     * @param int $size The size of the letters, in pixels
     */
    public static function of(string $text, int $size): int
    {
        $width = 0;
        foreach (mb_str_split($text) as $letter) {
            $width += self::letter($letter);
        }

        return intdiv($width * $size + 500, 1000);
    }

    /**
     * In thousandths of the size of the letters.
     */
    private static function letter(string $letter): int
    {
        if (self::$letters === null) {
            self::$letters = [];
            foreach (json_decode((string)file_get_contents(dirname(__DIR__) . '/data/letter-widths.json'), true) as $width => $letters) {
                foreach (mb_str_split($letters) as $other) {
                    self::$letters[$other] = (int)$width;
                }
            }
        }

        return self::$letters[$letter] ?? match (true) {
            // Marks sit on the letter before them.
            (bool)preg_match('/[\p{M}\x{200B}-\x{200F}\x{FE0F}]/u', $letter) => 0,
            // Chinese, Japanese and Korean letters, and emoji, are as wide as they are high.
            (bool)preg_match('/[\x{1100}-\x{115F}\x{2E80}-\x{A4CF}\x{AC00}-\x{D7A3}\x{F900}-\x{FAFF}\x{FE30}-\x{FE4F}\x{FF00}-\x{FF60}\x{1F000}-\x{1FAFF}]/u', $letter) => 1000,
            default => 556,
        };
    }
}
