<?php

namespace wedevstudios\quickseo\helpers;

use Craft;

/**
 * Reads robots.txt as RFC 9309 says, which is how search engines do.
 */
final class RobotsTxt
{
    /** Lines crawlers know, or that say something to some of them. */
    private const FIELDS = ['user-agent', 'allow', 'disallow', 'sitemap', 'crawl-delay', 'content-signal', 'content-usage', 'clean-param', 'host', 'request-rate', 'visit-time', 'noindex'];
    private const RULES = ['allow', 'disallow', 'crawl-delay', 'content-signal', 'content-usage'];

    /**
     * What somebody typed that no crawler would understand.
     */
    public static function problem(string $text): ?string
    {
        $hasAgent = false;
        foreach (explode("\n", $text) as $i => $line) {
            $line = self::withoutComment($line);
            if ($line === '') {
                continue;
            }
            [$field, $value] = self::field($line);
            if ($value === null || !in_array($field, self::FIELDS, true)) {
                return Craft::t('quick-seo', 'Line {number} isn’t a rule: “{line}”. Rules look like “Disallow: /private/”.', ['number' => $i + 1, 'line' => mb_strimwidth($line, 0, 60, '…')]);
            }
            $hasAgent = $hasAgent || $field === 'user-agent';
            if (!$hasAgent && in_array($field, self::RULES, true)) {
                return Craft::t('quick-seo', 'Line {number} needs a line above it that says who it’s for, such as “User-agent: *”.', ['number' => $i + 1]);
            }
        }

        return null;
    }

    /**
     * Whether a crawler may open a path. The rules for its own name count, or else those for everyone; of the
     * rules that match, the longest wins.
     */
    public static function allows(string $text, string $agent, string $path): bool
    {
        $rules = ['own' => [], '*' => []];
        $hasOwn = false;
        $for = [];
        $isNaming = false;
        foreach (explode("\n", str_replace("\r", "\n", $text)) as $line) {
            [$field, $value] = self::field(self::withoutComment($line));
            if ($value === null) {
                continue;
            }
            if ($field === 'user-agent') {
                $for = $isNaming ? $for : [];
                $isNaming = true;
                if ($value === '*') {
                    $for[] = '*';
                } elseif (strcasecmp(self::token($value), $agent) === 0) {
                    $for[] = 'own';
                    $hasOwn = true;
                }
            } elseif (in_array($field, ['allow', 'disallow'], true)) {
                $isNaming = false;
                foreach ($value !== '' ? $for : [] as $who) {
                    $rules[$who][] = [$field === 'allow', $value];
                }
            } elseif ($field !== 'sitemap') {
                $isNaming = false;
            }
        }

        $best = ['length' => -1, 'isAllowed' => true];
        foreach ($rules[$hasOwn ? 'own' : '*'] as [$isAllowed, $pattern]) {
            $length = strlen($pattern);
            if (self::matches($pattern, $path) && ($length > $best['length'] || ($length === $best['length'] && $isAllowed))) {
                $best = ['length' => $length, 'isAllowed' => $isAllowed];
            }
        }

        return $best['isAllowed'];
    }

    /**
     * The crawlers that a text has rules for, in lower case.
     *
     * @return string[]
     */
    public static function agents(string $text): array
    {
        $agents = [];
        foreach (explode("\n", $text) as $line) {
            [$field, $value] = self::field(self::withoutComment($line));
            if ($field === 'user-agent' && (string)$value !== '') {
                $agents[$value === '*' ? '*' : strtolower(self::token((string)$value))] = true;
            }
        }

        return array_map(strval(...), array_keys($agents));
    }

    /**
     * Says what nobody may use the pages for, in the `Content-Signal` line for everyone. What such a line says already
     * stays.
     *
     * @param string[] $signals Such as `ai-train`
     */
    public static function withoutUses(string $text, array $signals): string
    {
        if ($signals === []) {
            return $text;
        }
        $say = static fn(array $names): string => implode(', ', array_map(static fn(string $name): string => "$name=no", $names));
        $line = 'Content-Signal: ' . $say($signals);
        $lines = explode("\n", $text);
        $after = null;
        $isNaming = $isForAll = false;
        foreach ($lines as $i => $content) {
            [$field, $value] = self::field(self::withoutComment($content));
            if ($value === null || $field === 'sitemap') {
                continue;
            }
            if ($field === 'user-agent') {
                $isForAll = ($isNaming && $isForAll) || $value === '*';
                $isNaming = true;
                // Below the names of the first group for everyone.
                $after = $isForAll && ($after === null || $after['isOpen']) ? ['line' => $i, 'isOpen' => true] : $after;
                continue;
            }
            $isNaming = false;
            if ($after !== null) {
                $after['isOpen'] = false;
            }
            if ($isForAll && $field === 'content-signal') {
                $missing = array_filter($signals, static fn(string $name): bool => !preg_match("/(^|[,\\s])$name\\s*=/i", $value));
                if ($missing !== []) {
                    $lines[$i] = 'Content-Signal: ' . implode(', ', array_filter([rtrim($value, ', '), $say($missing)]));
                }

                return implode("\n", $lines);
            }
        }
        if ($after === null) {
            return "User-agent: *\n$line\nDisallow:\n\n$text";
        }
        array_splice($lines, $after['line'] + 1, 0, [$line]);

        return implode("\n", $lines);
    }

    /**
     * What a line says; empty when it's only a comment.
     */
    public static function withoutComment(string $line): string
    {
        return trim(explode('#', $line, 2)[0]);
    }

    /**
     * A crawler's name without its version.
     */
    private static function token(string $agent): string
    {
        return (string)preg_replace('/[^a-z_-].*$/i', '', $agent);
    }

    private static function matches(string $pattern, string $path): bool
    {
        $isWhole = str_ends_with($pattern, '$');
        $parts = array_map(static fn(string $part): string => preg_quote(rawurldecode($part), '#'), explode('*', rtrim($pattern, '$')));

        return preg_match('#^' . implode('.*', $parts) . ($isWhole ? '$' : '') . '#s', rawurldecode($path)) === 1;
    }

    /**
     * @return array{string, ?string} The field in lower case, and its value; null when the line isn't one
     */
    private static function field(string $line): array
    {
        $parts = explode(':', $line, 2);

        return [strtolower(trim($parts[0])), isset($parts[1]) ? trim($parts[1]) : null];
    }
}
