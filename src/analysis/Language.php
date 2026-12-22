<?php

namespace wedevstudios\quickseo\analysis;

/**
 * What the analysis knows about the language of a text. Checks that need more than there is for a language are
 * left out.
 */
final class Language
{
    public const CODES = ['de', 'en', 'es', 'fr', 'nl'];

    /** @var array<string, self> */
    private static array $all = [];

    private ?string $transitions = null;

    /**
     * @param array<string, mixed> $data
     */
    private function __construct(public readonly string $code, private readonly array $data)
    {
    }

    /**
     * @param string $locale Such as `de-CH`
     */
    public static function of(string $locale): self
    {
        $code = strtolower(explode('-', str_replace('_', '-', $locale))[0]);

        return self::$all[$code] ??= new self($code, in_array($code, self::CODES, true) ? require dirname(__DIR__) . "/data/languages/$code.php" : []);
    }

    public function isKnown(): bool
    {
        return $this->data !== [];
    }

    /**
     * How many words a sentence can have before it's long.
     */
    public function longSentence(): int
    {
        return $this->data['longSentence'] ?? 20;
    }

    /**
     * @return array<int, array{string, string}>
     */
    public function forms(): array
    {
        return $this->data['forms'] ?? [];
    }

    /**
     * @return string[] Two of the words that connect sentences
     */
    public function transitionExamples(): array
    {
        return $this->data['transitionExamples'] ?? [];
    }

    /**
     * Whether a sentence goes on after a full stop: “Dr. Smith”, “z. B. Paris”, “4. Juni”.
     *
     * @param string $before The text before the full stop, or the end of it
     */
    public function continuesAfter(string $before): bool
    {
        $before = Words::plain(mb_scrub($before));
        if (($this->data['ordinals'] ?? false) && preg_match('/(?:^|\D)\d{1,2}$/', $before)) {
            return true;
        }
        foreach ($this->data['abbreviations'] ?? [] as $abbreviation) {
            if ($before === $abbreviation || (str_ends_with($before, $abbreviation) && preg_match('/[^\p{L}\p{M}.]$/u', substr($before, 0, -strlen($abbreviation))))) {
                return true;
            }
        }

        // The letter before the full stop stands for a name: “J. Smith”.
        return (bool)preg_match('/(?:^|[\s.(])\p{L}$/u', $before) && $this->isKnown();
    }

    /**
     * How easy a text is to read, from about 0 to 100. Null when there's no formula for the language.
     */
    public function readingEase(int $words, int $sentences, int $syllables): ?float
    {
        if (!isset($this->data['readingEase']) || $words === 0 || $sentences === 0) {
            return null;
        }
        [$base, $perSentence, $perWord] = $this->data['readingEase'];

        return $base - $perSentence * $words / $sentences - $perWord * $syllables / $words;
    }

    public function syllables(string $word): int
    {
        if ($this->code === 'en') {
            $word = (string)preg_replace('/[^a-z]/', '', strtolower($word));
            if (strlen($word) <= 3) {
                return 1;
            }
            $word = (string)preg_replace(['/(?:[^laeiouy]es|ed|[^laeiouy]e)$/', '/^y/'], '', $word);

            return max(1, (int)preg_match_all('/[aeiouy]{1,2}/', $word));
        }
        $word = mb_strtolower($word);
        $vowels = $this->data['vowels'] ?? 'aeiouy';
        $count = (int)preg_match_all("/[$vowels]+/u", $word);
        if (($this->data['silentE'] ?? false) && $count > 1 && preg_match("/[^$vowels]es?$/u", $word)) {
            $count--;
        }

        return max(1, $count);
    }

    /**
     * Whether a sentence is connected to the one before it. Null when the language's words aren't known.
     */
    public function hasTransition(string $sentence): ?bool
    {
        if (!isset($this->data['transitions'])) {
            return null;
        }
        // One pattern for all of them is many times faster than looking for each.
        $this->transitions ??= '/ (?:' . implode('|', array_map(static fn(string $words): string => preg_quote($words, '/'), $this->data['transitions'])) . ')[,;:]? /u';

        return (bool)preg_match($this->transitions, ' ' . Words::plain($sentence) . ' ');
    }

    /**
     * Whether a sentence says what's done and not who does it. Null when that can't be told in a language.
     *
     * @param string[] $words
     */
    public function isPassive(array $words): ?bool
    {
        if (!isset($this->data['passiveVerbs'])) {
            return null;
        }
        $words = array_map(mb_strtolower(...), $words);
        foreach ($words as $i => $word) {
            $next = $words[$i + 1] ?? '';
            if ($next !== '' && in_array($word, $this->data['passiveVerbs'], true)) {
                $isRegular = strlen($next) > 4 && str_ends_with($next, 'ed') && !in_array($next, $this->data['notParticiples'], true);
                if ($isRegular || in_array($next, $this->data['participles'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a heading asks something. Sites in every language have English headings too.
     */
    public function isQuestion(string $heading): bool
    {
        if (preg_match('/[?？؟¿]/u', $heading)) {
            return true;
        }
        $heading = implode(' ', Words::of(Words::plain($heading))) . ' ';
        foreach ($this->withEnglish('questions') as $word) {
            if (str_starts_with($heading, "$word ")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an alternative text starts with “image of” or the like, with or without a short word before it.
     */
    public function startsLikeImage(string $alt): bool
    {
        $alt = Words::plain($alt);
        $rest = (string)preg_replace("/^[^\\s']{1,4}['\\s]/u", '', $alt);
        foreach ($this->withEnglish('imagePhrases') as $phrase) {
            $start = str_ends_with($phrase, "'") ? $phrase : "$phrase ";
            if (str_starts_with($alt, $start) || str_starts_with($rest, $start)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return string[]
     */
    private function withEnglish(string $key): array
    {
        return [...($this->data[$key] ?? []), ...($this->code === 'en' ? [] : self::of('en')->data[$key])];
    }
}
