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
                } elseif (strcasecmp((string)preg_replace('/[^a-z_-].*$/i', '', $value), $agent) === 0) {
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
     * What a line says; empty when it's only a comment.
     */
    public static function withoutComment(string $line): string
    {
        return trim(explode('#', $line, 2)[0]);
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
