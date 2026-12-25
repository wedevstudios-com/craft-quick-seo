<?php

namespace wedevstudios\quickseo\schema;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Entry;
use wedevstudios\quickseo\fields\FieldInterface;
use wedevstudios\quickseo\Plugin;

/**
 * What a page is about, such as an article, an event or a product, made from the element's fields as the type's
 * mapping says.
 */
class MainItem
{
    /** @var array<string, mixed> The type's definition in the catalogue */
    protected readonly array $definition;

    /** @var array<string, string> Where each property comes from */
    protected readonly array $map;

    /**
     * @param array<string, string> $ids The page's items, by their short names
     */
    final public function __construct(protected readonly Subject $subject, protected readonly string $type, protected readonly array $ids)
    {
        $this->definition = Catalogue::type($type) ?? [];
        $this->map = $subject->defaults->schemaMap($type);
    }

    /**
     * @param array<string, string> $ids
     */
    public static function for(Subject $subject, string $type, array $ids): self
    {
        return $type === 'Product' && ProductItem::handles($subject->element)
            ? new ProductItem($subject, $type, $ids)
            : new self($subject, $type, $ids);
    }

    /**
     * The value of each property that has one, by its name in the catalogue.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        return $this->read(array_keys($this->definition['properties'] ?? []), $this->subject->element);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>|null
     */
    public function node(array $values): ?array
    {
        if (!isset($this->definition['properties'])) {
            return null;
        }
        $node = ['@type' => $this->definition['main'] ?? $this->type, '@id' => $this->ids['#main']] + $this->assemble($values);
        if (isset($node['offers'])) {
            $node['offers'] += $this->saleTerms($node['offers']);
        }
        foreach ($this->definition['fixed'] ?? [] as $property => $reference) {
            $node[$property] = match ($reference) {
                'language' => $this->subject->page->language,
                'url' => $this->subject->page->url,
                default => ['@id' => $this->ids["#$reference"]],
            };
        }

        return $node;
    }

    /**
     * Reads properties from an element, as the mapping says.
     *
     * @param string[] $names
     * @param ElementInterface|null $fallback Where to look for fields the element doesn't have
     * @param array<string, mixed> $known Values that are there already
     * @return array<string, mixed>
     */
    protected function read(array $names, ElementInterface $element, ?ElementInterface $fallback = null, array $known = []): array
    {
        $values = [];
        foreach ($names as $name) {
            $property = $this->definition['properties'][$name];
            $source = $this->map[$name] ?? 'auto';
            $value = null;
            if ($source !== 'auto' && $source !== 'none') {
                [$raw, $field] = $this->raw($source, $element, $fallback);
                $value = (new Values($element))->read($property, $raw, $field);
            }
            if ($value === null && $source !== 'none') {
                $value = $this->automatic($property, $element);
            }
            if ($value !== null) {
                $values[$name] = $value;
            }
        }

        return array_filter(
            $values,
            fn(string $name): bool => $this->applies($this->definition['properties'][$name], $values + $known),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Whether a property means something next to the others: a currency doesn't without a price.
     *
     * @param array<string, mixed> $property
     * @param array<string, mixed> $values
     */
    private function applies(array $property, array $values): bool
    {
        return !isset($property['with']) || array_intersect_key($values, array_flip((array)$property['with'])) !== [];
    }

    /**
     * What a source holds, before it's made into what the property needs.
     *
     * @return array{mixed, FieldInterface|null}
     */
    private function raw(string $source, ElementInterface $element, ?ElementInterface $fallback = null): array
    {
        [$kind, $name] = explode(':', $source, 2) + [1 => ''];
        if ($kind === 'field') {
            $found = (new Values($element))->field($name);

            return $found[1] === null && $found[0] === null && $fallback !== null ? (new Values($fallback))->field($name) : $found;
        }

        return match ($kind) {
            'attribute' => [$element->$name ?? null, null],
            'section' => [Entry::find()->section($name)->siteId($element->siteId), null],
            'text' => [Plugin::getInstance()->getPlaceholders()->render($name, ['element' => $element] + $this->subject->context), null],
            default => [null, null],
        };
    }

    /**
     * What a property gets when nobody chose a field for it.
     *
     * @param array<string, mixed> $property
     */
    private function automatic(array $property, ElementInterface $element): mixed
    {
        $subject = $this->subject;
        $source = $property['auto'] ?? null;
        [$raw, $field] = match ($source) {
            'title' => [(string)$subject->element->title, null],
            'description' => [$subject->page->description, null],
            'image' => [$subject->image, null],
            'postDate' => [$subject->element->postDate ?? $subject->element->dateCreated, null],
            'dateUpdated' => [$subject->element->dateUpdated, null],
            'expiryDate' => [$subject->element->expiryDate ?? null, null],
            'url' => [$subject->page->url, null],
            'text' => Plugin::getInstance()->getContent()->longestText($subject->element),
            // The currency of the money field the price comes from.
            'price', 'salary' => $this->raw($this->map[$source] ?? $this->map["{$source}From"] ?? '', $element),
            default => [null, null],
        };
        if ($source === 'author') {
            $people = Plugin::getInstance()->getContent()->authors($subject->element);

            return $people !== []
                ? array_map(static fn(string $name): array => ['@type' => 'Person', 'name' => $name], $people)
                : ['@id' => $this->ids['#identity']];
        }
        if ($source === 'identity') {
            return ['@id' => $this->ids['#identity']];
        }

        return $raw !== null ? (new Values($subject->element))->read($property, $raw, $field) : null;
    }

    /**
     * Puts values where they belong: `offers.price` is the price of an Offer.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    protected function assemble(array $values): array
    {
        $node = [];
        foreach ($values as $name => $value) {
            $path = explode('.', $this->definition['properties'][$name]['path'] ?? $name);
            $last = array_pop($path);
            $target = &$node;
            $prefix = [];
            foreach ($path as $step) {
                $prefix[] = $step;
                $target[$step] ??= ['@type' => $this->definition['objects'][implode('.', $prefix)] ?? 'Thing'];
                $target = &$target[$step];
            }
            $target[$last] = $value;
            unset($target);
        }

        return $node;
    }

    /**
     * How an offer is shipped and can be returned, from the site's identity. Only products are.
     *
     * @param array<string, mixed> $offer
     * @return array<string, mixed>
     */
    protected function saleTerms(array $offer, bool $isFree = false): array
    {
        if ($this->type !== 'Product') {
            return [];
        }
        $policies = new Policies(Plugin::getInstance()->getIdentities()->get($this->subject->page->siteId), $this->ids);

        return array_filter([
            'seller' => ['@id' => $this->ids['#identity']],
            'shippingDetails' => $policies->shippingFor($offer['price'] ?? null, $offer['priceCurrency'] ?? null, $isFree),
            'hasMerchantReturnPolicy' => $policies->returns() !== null ? ['@id' => $this->ids['#returns']] : null,
        ]);
    }

    /**
     * What Google would miss: required properties without a value, and recommended ones.
     *
     * @param array<string, mixed> $values
     * @return array<int, array{level: string, property: string, message: string}>
     */
    public function problems(array $values): array
    {
        $label = static fn(string $name, array $properties): string => Craft::t('quick-seo', $properties[$name]['label']);
        $properties = $this->definition['properties'] ?? [];
        $type = Craft::t('quick-seo', $this->definition['label'] ?? $this->type);
        $problems = [];
        foreach ($properties as $name => $property) {
            if (!isset($property['level'])) {
                continue;
            }
            $value = $values[$name] ?? null;
            $message = match (true) {
                $value === null && !$this->applies($property, $values) => null,
                $value === null && $property['level'] === 'required' => Craft::t('quick-seo', '{type}: “{property}” is missing. Google needs it.', ['type' => $type, 'property' => $label($name, $properties)]),
                $value === null => Craft::t('quick-seo', '{type}: “{property}” is missing. Google recommends it.', ['type' => $type, 'property' => $label($name, $properties)]),
                is_array($value) && count($value) < ($property['minimum'] ?? 0) => Craft::t('quick-seo', '{type}: “{property}” needs at least {number} entries.', ['type' => $type, 'property' => $label($name, $properties), 'number' => $property['minimum']]),
                is_string($value) && mb_strlen($value) < ($property['minimumLength'] ?? 0) => Craft::t('quick-seo', '{type}: “{property}” needs at least {number} characters.', ['type' => $type, 'property' => $label($name, $properties), 'number' => $property['minimumLength']]),
                default => null,
            };
            if ($message !== null) {
                $problems[] = ['level' => $property['level'], 'property' => $name, 'message' => $message];
            }
        }
        foreach ($this->definition['oneOf'] ?? [] as $group) {
            if (array_intersect_key($values, array_flip($group['properties'])) === []) {
                $names = implode(' / ', array_map(static fn(string $name): string => Craft::t('quick-seo', '“{name}”', ['name' => $label($name, $properties)]), $group['properties']));
                $problems[] = [
                    'level' => $group['level'],
                    'property' => $group['properties'][0],
                    'message' => $group['level'] === 'required'
                        ? Craft::t('quick-seo', '{type}: {properties} is missing. Google needs it.', ['type' => $type, 'properties' => $names])
                        : Craft::t('quick-seo', '{type}: {properties} is missing. Google recommends it.', ['type' => $type, 'properties' => $names]),
                ];
            }
        }

        return $problems;
    }
}
