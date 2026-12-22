<?php

namespace wedevstudios\quickseo\schema;

use Craft;
use craft\models\FieldLayout;
use wedevstudios\quickseo\fields\FieldInterface;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;

/**
 * Helps someone choose where the properties of a structured data type come from: the fields there are, and which
 * one looks right for a property.
 */
final class Mapping
{
    /** The fields that can hold each kind of value, the most fitting first. */
    private const FITTING = [
        'text' => ['PlainText', 'Dropdown', 'RadioButtons', 'ButtonGroup', 'ckeditor', 'Entries', 'Categories', 'Tags', 'Country'],
        'html' => ['ckeditor', 'PlainText', 'Matrix'],
        'date' => ['Date'],
        'duration' => ['Time', 'Number', 'PlainText'],
        'number' => ['Money', 'Number', 'PlainText'],
        'integer' => ['Number', 'PlainText'],
        'calories' => ['Number', 'PlainText'],
        'currency' => ['Money', 'Dropdown', 'PlainText'],
        'boolean' => ['Lightswitch'],
        'flag' => ['Lightswitch'],
        'choice' => ['Dropdown', 'RadioButtons', 'ButtonGroup'],
        'url' => ['Link', 'Url', 'PlainText', 'Assets'],
        'urls' => ['Table', 'Link', 'Url', 'PlainText'],
        'images' => ['Assets'],
        'imageUrls' => ['Assets'],
        'files' => ['Assets'],
        'list' => ['Table', 'Tags', 'Categories', 'MultiSelect', 'Checkboxes', 'Matrix', 'Entries', 'PlainText'],
        'steps' => ['Matrix', 'Table', 'ckeditor', 'PlainText'],
        'people' => ['Users', 'Entries', 'PlainText'],
        'organization' => ['Entries', 'PlainText'],
        'address' => ['Addresses', 'PlainText'],
        'countries' => ['Country', 'Table', 'PlainText'],
        'pages' => ['Entries'],
    ];

    /** Words that say nothing about which field is meant. */
    private const VAGUE = ['date', 'time', 'name', 'page', 'text', 'number', 'field', 'from', 'full', 'content', 'info', 'type', 'item'];

    /**
     * The fields of some layouts, and those inside their containers, as `field:handle` or `field:handle.handle`.
     *
     * @param FieldLayout[] $layouts
     * @return array<string, array{label: string, field: FieldInterface}>
     */
    public static function fields(array $layouts): array
    {
        $fields = [];
        foreach ($layouts as $layout) {
            foreach ($layout->getCustomFields() as $field) {
                if ($field instanceof SeoField || !$field instanceof FieldInterface) {
                    continue;
                }
                $name = Craft::t('site', $field->layoutElement?->label() ?? $field->name);
                $fields["field:$field->handle"] ??= ['label' => $name, 'field' => $field];
                foreach (self::layoutsIn($field) as $inner) {
                    foreach ($inner->getCustomFields() as $nested) {
                        if ($nested instanceof FieldInterface && !$nested instanceof SeoField) {
                            $fields["field:$field->handle.$nested->handle"] ??= [
                                'label' => "$name › " . Craft::t('site', $nested->layoutElement?->label() ?? $nested->name),
                                'field' => $nested,
                            ];
                        }
                    }
                }
            }
        }

        return $fields;
    }

    /**
     * The field that looks right for a property: one that can hold it, with a name like the property's.
     *
     * @param array<string, mixed> $property Its definition in the catalogue
     * @param array<string, array{label: string, field: FieldInterface}> $fields
     */
    public static function suggest(string $name, array $property, array $fields): ?string
    {
        $wanted = self::words("$name {$property['label']} " . Craft::t('quick-seo', $property['label']));
        $best = [null, 0];
        foreach ($fields as $source => $option) {
            $fit = self::fit($option['field'], $property['kind']);
            if ($fit === 0) {
                continue;
            }
            $score = 0;
            foreach (self::words("{$option['field']->handle} {$option['field']->name} {$option['label']}") as $word) {
                foreach ($wanted as $other) {
                    $score += $word === $other ? 20 : (str_starts_with($word, $other) || str_starts_with($other, $word) ? 10 : 0);
                }
            }
            if ($score > 0 && $score + $fit > $best[1]) {
                $best = [$source, $score + $fit];
            }
        }

        return $best[0];
    }

    /**
     * What `auto` stands for, for people.
     */
    public static function automaticLabel(?string $source): ?string
    {
        return match ($source) {
            'title' => Craft::t('quick-seo', 'The page’s title'),
            'description' => Craft::t('quick-seo', 'The search description'),
            'image' => Craft::t('quick-seo', 'The page’s image'),
            'postDate' => Craft::t('quick-seo', 'Post date'),
            'dateUpdated' => Craft::t('quick-seo', 'Date of the last change'),
            'expiryDate' => Craft::t('quick-seo', 'Expiry date'),
            'url' => Craft::t('quick-seo', 'The page’s URL'),
            'text' => Craft::t('quick-seo', 'The page’s text'),
            'price', 'salary' => Craft::t('quick-seo', 'The currency of the amount'),
            'author' => Craft::t('quick-seo', 'The entry’s authors'),
            'identity' => Craft::t('quick-seo', 'The site’s identity'),
            default => null,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'attribute:title' => Craft::t('quick-seo', 'Title'),
            'attribute:postDate' => Craft::t('quick-seo', 'Post date'),
            'attribute:expiryDate' => Craft::t('quick-seo', 'Expiry date'),
            'attribute:dateUpdated' => Craft::t('quick-seo', 'Date of the last change'),
            'attribute:dateCreated' => Craft::t('quick-seo', 'Date it was made'),
        ];
    }

    /**
     * How well a field can hold a kind of value; 0 when it can't.
     */
    private static function fit(FieldInterface $field, string $kind): int
    {
        $types = self::FITTING[$kind] ?? [];
        foreach ($types as $i => $type) {
            if ($type === 'ckeditor' ? str_contains($field::class, 'ckeditor') : Compat::isField($field, $type)) {
                return count($types) - $i;
            }
        }

        return 0;
    }

    /**
     * The words of a name such as `startDate` or “Start of the event”, without the vague ones.
     *
     * @return string[]
     */
    private static function words(string $text): array
    {
        $text = (string)preg_replace('/(?<=\p{Ll})(?=\p{Lu})/u', ' ', $text);
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($text)) ?: [];

        return array_values(array_unique(array_filter($words, static fn(string $word): bool => mb_strlen($word) > 3 && !in_array($word, self::VAGUE, true))));
    }

    /**
     * @return FieldLayout[]
     */
    private static function layoutsIn(FieldInterface $field): array
    {
        if (Compat::isField($field, 'Matrix') && method_exists($field, 'getEntryTypes')) {
            return array_map(static fn(object $type): FieldLayout => $type->getFieldLayout(), $field->getEntryTypes());
        }
        if (Compat::isField($field, 'ContentBlock') && method_exists($field, 'getFieldLayout')) {
            return [$field->getFieldLayout()];
        }

        return [];
    }
}
