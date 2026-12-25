<?php

namespace wedevstudios\quickseo\import;

/**
 * Retour replaces the part of an address that a pattern matches and keeps what's before and after it. Here the target is
 * the whole new address. So a pattern that doesn't match all of an address gets groups for the rest.
 */
final class RetourPattern
{
    /** What there are placeholders for in a target. */
    private const GROUPS = 9;

    /** Escaped characters, character classes and the starts of groups, as whole pieces. */
    private const PIECES = '~\\\\.|\[\^?\]?(?:\\\\.|\[:\w+:\]|[^\]\\\\])*\]|\(\?(?:P?<(?![=!])|\')|\(\?|\(\*|.~su';

    /** It matches from the first character on, if it matches at all. */
    private const FROM_START = '~^(?:\^|\\\\A|\(?\.[*+])~';

    /** It matches up to the last character, if it matches at all. */
    private const TO_END = '~(?<!\\\\)(?:\\\\\\\\)*(?:\$|\\\\[zZ]|\.[*+]|\(\.[*+]\))$~';

    /**
     * @return array{source: string, target: string, isSure: bool} Whether it leads to the same addresses as with Retour
     */
    public static function convert(string $source, string $target): array
    {
        $source = (string)preg_replace('/^\(\?i\)/', '', $source);
        // The other ways to write a group in PHP.
        $plain = (string)preg_replace('/\\\\(\d)|\$\{(\d)\}/', '$$1$2', $target);
        $unchanged = ['source' => $source, 'target' => $plain, 'isSure' => false];
        if (!preg_match_all(self::PIECES, $source, $pieces)) {
            return $unchanged;
        }
        $depth = $groups = 0;
        $branches = [''];
        foreach ($pieces[0] as $piece) {
            if ($piece === '|' && $depth === 0) {
                $branches[] = '';
                continue;
            }
            $branches[array_key_last($branches)] .= $piece;
            $depth += match (true) {
                $piece[0] === '(' => 1,
                $piece === ')' => -1,
                default => 0,
            };
            $groups += $piece[0] === '(' && !in_array($piece, ['(?', '(*'], true) ? 1 : 0;
        }
        $all = static fn(string $expression): bool => preg_grep($expression, $branches, PREG_GREP_INVERT) === [];
        // Nothing can come before a domain.
        $before = !$all(self::FROM_START) && !preg_match('~^(https?:)?//~i', $plain);
        $after = !$all(self::TO_END);
        if (!$before && !$after) {
            return ['isSure' => true] + $unchanged;
        }
        $shift = (int)$before;
        $isOdd = str_contains($plain, '$0') || preg_match('/\$\d\d/', $plain) || $groups + $shift + (int)$after > self::GROUPS
            // Groups that are counted within the pattern, and what changes how the rest is read.
            || preg_match('~\\\\[1-9gQ]|\(\*|\(\?(?:[a-zA-Z^-]+\)|[|(R\d+&-]|P>)~', $source);
        if ($isOdd) {
            return $unchanged;
        }
        if (count($branches) > 1) {
            $source = "(?:$source)";
        }

        return [
            'source' => ($before ? '^(.*?)' : '') . $source . ($after ? '(.*)$' : ''),
            'target' => ($before ? '/$1' : '')
                . preg_replace_callback('/\$(\d)/', static fn(array $match): string => '$' . ((int)$match[1] + $shift), $plain)
                . ($after ? '$' . ($groups + $shift + 1) : ''),
            'isSure' => true,
        ];
    }
}
