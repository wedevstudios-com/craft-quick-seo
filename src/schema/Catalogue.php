<?php

namespace wedevstudios\quickseo\schema;

use Craft;

/**
 * The structured data types the plugin knows, read from `src/data/schema.php`.
 */
final class Catalogue
{
    /** @var array<string, mixed>|null */
    private static ?array $data = null;

    /**
     * What can be chosen for a page, by type.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return array_map(static fn(array $type): string => Craft::t('quick-seo', $type['label']), self::data()['types']);
    }

    /**
     * @return array<string, string>
     */
    public static function businesses(): array
    {
        return array_map(static fn(string $label): string => Craft::t('quick-seo', $label), self::data()['businesses']);
    }

    /**
     * A type's definition; null when the plugin doesn't know it.
     *
     * @return array<string, mixed>|null
     */
    public static function type(string $name): ?array
    {
        return self::data()['types'][$name] ?? null;
    }

    /**
     * The properties of a type that can come from fields.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function properties(string $type): array
    {
        return self::type($type)['properties'] ?? [];
    }

    /**
     * Which of Google's retired features an item is for, if any.
     *
     * @param array<string, mixed> $node
     */
    public static function retired(array $node): ?string
    {
        $types = self::typesOf($node);
        foreach ($types as $type) {
            $rule = self::data()['retired'][$type] ?? null;
            if ($rule === null
                || (isset($rule['with']) && !in_array($rule['with'], $types, true))
                || (isset($rule['unless']) && in_array($rule['unless'], $types, true))
            ) {
                continue;
            }
            foreach ($rule['where'] ?? [] as $property => $value) {
                $values = array_map(static fn(mixed $item): string => is_scalar($item) ? strtolower((string)$item) : '', (array)($node[$property] ?? []));
                if (!in_array(strtolower($value), $values, true)) {
                    continue 2;
                }
            }

            return $rule['name'];
        }

        return null;
    }

    /**
     * Every item in some structured data, at any depth.
     *
     * @param array<mixed> $data
     * @return array<int, array<string, mixed>>
     */
    public static function nodesIn(array $data): array
    {
        $nodes = isset($data['@type']) || isset($data['@id']) ? [$data] : [];
        foreach ($data as $value) {
            if (is_array($value)) {
                $nodes = [...$nodes, ...self::nodesIn($value)];
            }
        }

        return $nodes;
    }

    /**
     * An item's types, without the vocabulary's address.
     *
     * @param array<string, mixed> $node
     * @return string[]
     */
    public static function typesOf(array $node): array
    {
        $types = [];
        foreach ((array)($node['@type'] ?? []) as $type) {
            if (is_string($type)) {
                $types[] = (string)preg_replace('#^(https?://schema\.org/|schema:)#i', '', trim($type));
            }
        }

        return $types;
    }

    /**
     * @return array<string, mixed>
     */
    private static function data(): array
    {
        return self::$data ??= require dirname(__DIR__) . '/data/schema.php';
    }
}
