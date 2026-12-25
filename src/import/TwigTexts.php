<?php

namespace wedevstudios\quickseo\import;

/**
 * Turns the Twig code that people put into other plugins' texts into this plugin's placeholders. The code is only read,
 * never run: what isn't one of the usual things can't be brought over, and somebody has to look at it.
 */
final class TwigTexts
{
    /** What these print is the text of what they're given. */
    private const WRAPPERS = 'seomatic\.helper\.(?:extractTextFromField|extractTextFromTags|extractSummary|truncate|truncateOnWord)';

    private const ELEMENT = '(?:object\.)?(?:entry|category|product)\.';

    /**
     * @param callable(string): bool $isField Whether there's a field with a handle
     * @return string|null Null when there's code in it that can't be turned into placeholders
     */
    public static function convert(string $text, callable $isField): ?string
    {
        if (str_contains($text, '{%')) {
            return null;
        }
        $text = (string)preg_replace('/\{#.*?#\}/s', '', $text);
        $isKnown = true;
        $converted = preg_replace_callback('/\{\{(.*?)\}\}|\{([^{}]*)\}/s', static function(array $match) use ($isField, &$isKnown): string {
            $isTwig = !isset($match[2]);
            $placeholder = self::placeholder($isTwig ? trim($match[1], " \t\n\r-~") : trim($match[2]), $isField, !$isTwig);
            $isKnown = $isKnown && $placeholder !== null;

            return $placeholder ?? '';
        }, $text);

        return $isKnown && is_string($converted) ? trim($converted) : null;
    }

    /**
     * Whether there's anything in a text that isn't just text.
     */
    public static function hasCode(string $text): bool
    {
        return (bool)preg_match('/\{[{%#]|\{[a-z][\w.]*\}/i', $text);
    }

    /**
     * @param callable(string): bool $isField
     * @param bool $isShort Whether it's Craft's short form, in which `{title}` is the entry's title
     */
    private static function placeholder(string $code, callable $isField, bool $isShort): ?string
    {
        // Filters that make no difference to a text.
        $code = (string)preg_replace('/\s*\|\s*(raw|striptags|trim|e|escape|t)(\([^()]*\))?(?=\s*(\||$))/', '', $code);
        while (preg_match('/^' . self::WRAPPERS . '\((.*)\)$/s', $code, $match)) {
            $code = trim((string)preg_replace('/,\s*\d+\s*(,.*)?$/s', '', $match[1]));
        }
        $own = match (true) {
            preg_match('/^' . self::ELEMENT . '(.+)$/s', $code, $match) === 1 => $match[1],
            $isShort => $code,
            default => null,
        };
        if ($own !== null) {
            $placeholder = match (preg_replace('/^get(Parent|Section|Type|Group|Author)\(\)/', '$1', $own)) {
                'title' => '{title}',
                'section.name', 'Section.name', 'group.name', 'Group.name' => '{section.name}',
                'type.name', 'Type.name' => preg_match('/(^|\.)product\./', $code) ? '{section.name}' : '{type.name}',
                'parent.title', 'Parent.title' => '{parent.title}',
                'author', 'author.fullName', 'author.name', 'author.friendlyName', 'Author.fullName', 'Author.name' => '{author.name}',
                default => null,
            };
            if ($placeholder !== null) {
                return $placeholder;
            }
            if (preg_match('/^[a-zA-Z]\w*$/', $own) && $isField($own)) {
                return "{field:$own}";
            }
        }

        return match (true) {
            in_array($code, ['siteName', 'currentSite.name', 'seomatic.site.siteName', 'seomatic.meta.siteName'], true) => '{site.name}',
            in_array($code, ['seomatic.site.identity.genericDescription'], true) => '{site.description}',
            in_array($code, ['seomatic.config.separatorChar', 'seomatic.settings.separatorChar'], true) => '{separator}',
            preg_match('/^now\s*\|\s*date\(\s*([\'"])Y\1\s*\)$/', $code) === 1 => '{year}',
            default => null,
        };
    }
}
