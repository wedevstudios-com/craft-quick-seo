<?php

namespace wedevstudios\quickseo\analysis;

/**
 * A focus keyword to look for. Other forms of its words count too: “bicycle chains” for “bicycle chain”.
 */
final class Phrase
{
    public const WHOLE = 'whole';
    public const WORDS = 'words';
    public const NONE = 'none';

    /** @var string[] */
    public readonly array $tokens;

    /** @var string|null The phrase itself in scripts without spaces, where words can't be told apart */
    private readonly ?string $run;

    /**
     * @param array<int, array{string, string}> $forms Endings that make another form of a word
     */
    public function __construct(string $text, private readonly array $forms)
    {
        $this->tokens = Words::tokens($text);
        $this->run = preg_match('/[' . Words::RUNS . ']/u', $text) ? implode('', $this->tokens) : null;
    }

    /**
     * How often the whole phrase is in a text.
     *
     * @param string[] $tokens The text's
     */
    public function countIn(array $tokens): int
    {
        if ($this->run !== null) {
            return $this->run === '' ? 0 : substr_count(implode('', $tokens), $this->run);
        }
        $length = count($this->tokens);
        $count = 0;
        for ($i = 0, $last = count($tokens) - $length; $length > 0 && $i <= $last; $i++) {
            $n = 0;
            while ($n < $length && $this->isSame($tokens[$i + $n], $this->tokens[$n])) {
                $n++;
            }
            if ($n === $length) {
                $count++;
                $i += $length - 1;
            }
        }

        return $count;
    }

    /**
     * Whether a text has the whole phrase, only its words, or neither.
     *
     * @param string[] $tokens The text's
     * @return self::WHOLE|self::WORDS|self::NONE
     */
    public function in(array $tokens): string
    {
        if ($this->countIn($tokens) > 0) {
            return self::WHOLE;
        }
        if ($this->tokens === [] || $this->run !== null) {
            return self::NONE;
        }
        foreach ($this->tokens as $word) {
            foreach ($tokens as $token) {
                if ($this->isSame($token, $word)) {
                    continue 2;
                }
            }

            return self::NONE;
        }

        return self::WORDS;
    }

    private function isSame(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        // Tokens have no case or accents, so bytes will do. Short words have too many lookalikes.
        if ($a[0] !== $b[0] || mb_strlen($a) < 4 || mb_strlen($b) < 4) {
            return false;
        }
        foreach ($this->forms as [$one, $other]) {
            foreach ([[$a, $b], [$b, $a]] as [$from, $to]) {
                if (($one === '' || str_ends_with($from, $one)) && substr($from, 0, strlen($from) - strlen($one)) . $other === $to) {
                    return true;
                }
            }
        }

        return false;
    }
}
