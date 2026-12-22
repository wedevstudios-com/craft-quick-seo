<?php

namespace wedevstudios\quickseo\schema;

use Craft;

/**
 * Structured data somebody typed or pasted. It's only ever read as JSON: checked, cleaned and added next to the
 * plugin's own items, which it can point to but not replace.
 */
final class CustomSchema
{
    /** The plugin's own items, as custom structured data can point to them: `{"@id": "#identity"}`. */
    public const OWN = ['#website', '#identity', '#webpage', '#breadcrumb', '#main'];

    private const MAX_DEPTH = 20;
    private const MAX_ITEMS = 50;

    /**
     * What's wrong with it, in words for the editor. Empty when it can be used.
     *
     * @return string[]
     */
    public static function problems(string $json): array
    {
        $data = json_decode($json, true, self::MAX_DEPTH);
        if (!is_array($data)) {
            return [json_last_error() === JSON_ERROR_DEPTH
                ? Craft::t('quick-seo', 'The custom structured data has too many levels.')
                : Craft::t('quick-seo', 'The custom structured data isn’t valid JSON: {error}.', ['error' => json_last_error_msg()]), ];
        }
        $items = self::items($data);
        if ($items === null || $items === []) {
            return [Craft::t('quick-seo', 'The custom structured data must be an item with a “@type”, or a list of them.')];
        }

        $problems = [];
        if (count($items) > self::MAX_ITEMS) {
            $problems[] = Craft::t('quick-seo', 'The custom structured data can have {number} items at most.', ['number' => self::MAX_ITEMS]);
        }
        foreach ((array)($data['@context'] ?? []) as $context) {
            if (!is_string($context) || !preg_match('#^https?://schema\.org/?$#i', $context)) {
                $problems[] = Craft::t('quick-seo', 'The custom structured data can only use “https://schema.org” as its “@context”.');
                break;
            }
        }
        foreach ($items as $item) {
            if (Catalogue::typesOf($item) === []) {
                $problems[] = Craft::t('quick-seo', 'Every item of the custom structured data needs a “@type”.');
                break;
            }
        }
        foreach (Catalogue::nodesIn($items) as $node) {
            $retired = Catalogue::retired($node);
            if ($retired !== null) {
                $problems[] = Craft::t('quick-seo', 'Google no longer shows “{name}” results, so “{type}” isn’t added to pages.', ['name' => $retired, 'type' => implode(', ', Catalogue::typesOf($node))]);
            }
            $id = $node['@id'] ?? null;
            if (is_string($id) && count($node) > 1 && in_array($id, self::OWN, true)) {
                $problems[] = Craft::t('quick-seo', 'Quick SEO makes the item “{id}” itself. Use another “@id”.', ['id' => $id]);
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * The items to add to a page. Whatever {@see problems()} would refuse is left out, as the text may come from
     * an import or from before a type was retired.
     *
     * @param array<string, string> $ids The plugin's own items: their short names and full IDs
     * @param string $url The page's URL
     * @param callable(string): string $text Fills in placeholders
     * @return array<int, array<string, mixed>>
     */
    public static function nodes(mixed $data, array $ids, string $url, callable $text): array
    {
        $data = is_string($data) ? json_decode($data, true, self::MAX_DEPTH) : $data;
        $nodes = [];
        foreach (array_slice(is_array($data) ? self::items($data) ?? [] : [], 0, self::MAX_ITEMS) as $item) {
            unset($item['@context']);
            $item = self::clean($item, $ids, $url, $text, 0);
            if (is_array($item) && Catalogue::typesOf($item) !== []) {
                $nodes[] = $item;
            }
        }

        return $nodes;
    }

    /**
     * The items at the top: one, a list, or a `@graph`.
     *
     * @param array<mixed> $data
     * @return array<int, array<string, mixed>>|null
     */
    private static function items(array $data): ?array
    {
        $items = match (true) {
            isset($data['@graph']) && is_array($data['@graph']) => $data['@graph'],
            array_is_list($data) => $data,
            default => [$data],
        };
        foreach ($items as $item) {
            if (!is_array($item) || array_is_list($item)) {
                return null;
            }
        }

        return array_values($items);
    }

    /**
     * @param array<string, string> $ids
     * @param callable(string): string $text
     */
    private static function clean(mixed $value, array $ids, string $url, callable $text, int $depth): mixed
    {
        if (is_string($value)) {
            return $text($value);
        }
        if (!is_array($value) || $depth > self::MAX_DEPTH) {
            return is_scalar($value) ? $value : null;
        }
        if (Catalogue::retired($value) !== null) {
            return null;
        }

        $clean = [];
        foreach ($value as $key => $item) {
            if ($key === '@id') {
                $clean[$key] = is_string($item) ? self::id($item, $ids, $url, count($value) === 1) : null;
            } elseif ($key === '@type') {
                $clean[$key] = $item;
            } else {
                $clean[$key] = self::clean($item, $ids, $url, $text, $depth + 1);
            }
            if ($clean[$key] === null || $clean[$key] === []) {
                unset($clean[$key]);
            }
        }

        return array_is_list($value) ? array_values($clean) : $clean;
    }

    /**
     * A full ID that can't be one of the plugin's own, unless it only points to one.
     *
     * @param array<string, string> $ids
     */
    private static function id(string $id, array $ids, string $url, bool $isReference): string
    {
        if (isset($ids[$id])) {
            return $isReference ? $ids[$id] : "$url#custom-" . ltrim($id, '#');
        }
        if (in_array($id, $ids, true)) {
            return $isReference ? $id : $url . '#custom-' . substr((string)strrchr($id, '#'), 1);
        }

        return str_starts_with($id, '#') ? "$url#custom-" . substr($id, 1) : $id;
    }
}
