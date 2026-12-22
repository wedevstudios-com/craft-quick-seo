<?php

namespace wedevstudios\quickseo\schema;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Address;
use craft\elements\Entry;
use craft\elements\User;
use DateInterval;
use DateTimeInterface;
use wedevstudios\quickseo\elements\Asset;
use wedevstudios\quickseo\fields\FieldInterface;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\helpers\Text;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;

/**
 * Turns the values of an element's fields into what structured data needs: ISO dates and durations, plain
 * numbers, full URLs, addresses, people. A value that can't be what the property wants is left out.
 */
final class Values
{
    private const MAX_ITEMS = 100;

    public function __construct(private readonly ElementInterface $element)
    {
    }

    /**
     * The value of a field, and the field. A path goes on into nested or related entries, or the columns of a
     * table: `venue.address`, `hours.day`.
     *
     * @return array{mixed, FieldInterface|null}
     */
    public function field(string $path): array
    {
        $handles = explode('.', $path);
        $element = $this->element;
        while (true) {
            $handle = array_shift($handles);
            $field = null;
            foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $candidate) {
                if ($candidate instanceof FieldInterface && $candidate->handle === $handle) {
                    $field = $candidate;
                }
            }
            if ($field === null) {
                return [null, null];
            }
            $value = $element->getFieldValue($handle);
            if ($handles === []) {
                return [$value, $field];
            }
            if (is_array($value) && array_is_list($value)) {
                return [array_values(array_filter(array_map(static fn(mixed $row): mixed => is_array($row) ? $row[$handles[0]] ?? null : null, $value))), null];
            }
            $element = Plugin::getInstance()->getContent()->nestedIn($value, 1)[0] ?? null;
            if ($element === null) {
                return [null, null];
            }
        }
    }

    /**
     * @param array<string, mixed> $property The property's definition in the catalogue
     */
    public function read(array $property, mixed $value, ?FieldInterface $field = null): mixed
    {
        $result = match ($property['kind']) {
            'text' => Text::truncate($this->text($value, $field), 5000),
            'html' => $this->html($value, $field),
            'date' => $this->date($value, $field),
            'duration' => $this->duration($value, $field),
            'number' => $this->number($value),
            'integer' => ($number = $this->number($value)) !== null ? (int)round($number) : null,
            'calories' => ($number = $this->number($value)) !== null ? "$number calories" : null,
            'currency' => $this->currency($value),
            'boolean' => $this->boolean($value),
            'flag' => $this->boolean($value) ? $property['value'] : null,
            'choice' => $this->choice($value, $property),
            'url' => $this->urls($value)[0] ?? null,
            'urls' => $this->urls($value),
            'images' => $this->images($value),
            'imageUrls' => array_column($this->images($value), 'url'),
            'list' => $this->list($value, $field),
            'steps' => $this->steps($value, $field),
            'people' => $this->people($value, $field),
            'organization' => $this->organization($value, $field),
            'address' => $this->address($value, $field),
            'countries' => array_map(static fn(string $name): array => ['@type' => 'Country', 'name' => $name], $this->list($value, $field)),
            'files' => $this->files($value),
            'pages' => $this->pages($value),
            default => null,
        };

        return $result === '' || $result === [] ? null : $result;
    }

    /**
     * The currency of a money field's value, or a code somebody wrote.
     */
    public function currency(mixed $value): ?string
    {
        $code = is_object($value) && method_exists($value, 'getCurrency') ? (string)$value->getCurrency() : strtoupper($this->text($value));

        return preg_match('/^[A-Z]{3}$/', $code) ? $code : null;
    }

    /**
     * A number without rounding errors: 39 rather than 39.0.
     */
    public static function plainNumber(float $number): int|float
    {
        $number = round($number, 4);

        return floor($number) === $number && abs($number) < 1e15 ? (int)$number : $number;
    }

    /**
     * An image as Google wants it: large, but not the original from the camera.
     *
     * @return array<string, mixed>|null
     */
    public static function image(Asset $asset, int $siteId): ?array
    {
        $picture = Plugin::getInstance()->getPages()->picture($asset, $siteId, ['mode' => 'fit', 'width' => 1920, 'height' => 1920]);

        return $picture !== null ? array_filter([
            '@type' => 'ImageObject',
            'url' => $picture['url'],
            'width' => $picture['width'],
            'height' => $picture['height'],
            'caption' => $picture['alt'],
        ]) : null;
    }

    private function text(mixed $value, ?FieldInterface $field = null): string
    {
        return Plugin::getInstance()->getContent()->textOf($value, $field);
    }

    /**
     * Rich text with its paragraphs and lists, but nothing that could do something.
     */
    private function html(mixed $value, ?FieldInterface $field): string
    {
        $html = '';
        if (is_object($value) && method_exists($value, 'getChunks')) {
            foreach ($value->getChunks() as $chunk) {
                $html .= $chunk->getType() === 'markup' ? ($chunk->rawHtml ?? $chunk->getHtml()) : '';
            }
        } elseif (is_object($value) && method_exists($value, 'getRawContent')) {
            $html = (string)$value->getRawContent();
        } elseif (is_string($value)) {
            $html = Text::fromMarkdown($value) ?? '';
        }
        if ($html === '') {
            $text = is_string($value) ? $value : $this->text($value, $field);

            // Plain text keeps its paragraphs.
            return implode('', array_map(
                static fn(string $paragraph): string => '<p>' . htmlspecialchars(Text::plain($paragraph), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>',
                array_filter(preg_split('/\R{2,}/', $text) ?: [], static fn(string $paragraph): bool => trim($paragraph) !== ''),
            ));
        }
        $html = (string)preg_replace('#<(script|style|iframe|object|svg|template|noscript)\b.*?</\1\s*>#is', '', $html);
        $html = strip_tags($html, ['p', 'br', 'ul', 'ol', 'li', 'strong', 'em', 'b', 'i', 'h2', 'h3', 'h4', 'h5', 'h6']);

        return trim((string)preg_replace('/<([a-z][a-z0-9]*)\b[^>]*>/i', '<$1>', $html));
    }

    /**
     * An ISO 8601 date, with the time and its offset unless the field only has a date.
     */
    private function date(mixed $value, ?FieldInterface $field): ?string
    {
        if (is_string($value)) {
            return preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2})?(Z|[+-]\d{2}:\d{2})?)?$/', trim($value)) && strtotime($value) !== false ? trim($value) : null;
        }
        if (!$value instanceof DateTimeInterface) {
            return null;
        }
        $hasTime = $field === null || !property_exists($field, 'showTime') || $field->showTime;

        return $value->format($hasTime ? DATE_ATOM : 'Y-m-d');
    }

    /**
     * An ISO 8601 duration, from minutes, `1:30`, or a duration already.
     */
    private function duration(mixed $value, ?FieldInterface $field): ?string
    {
        if ($value instanceof DateInterval) {
            $minutes = $value->d * 1440 + $value->h * 60 + $value->i;
            $seconds = $value->s;
        } elseif ($value instanceof DateTimeInterface) {
            // A time field: 01:30 is an hour and a half.
            [$minutes, $seconds] = [(int)$value->format('G') * 60 + (int)$value->format('i'), (int)$value->format('s')];
        } else {
            $text = trim(is_scalar($value) ? (string)$value : $this->text($value, $field));
            if (preg_match('/^P(?=.)(\d+[YMWD])*(T(?=.)(\d+H)?(\d+M)?(\d+(\.\d+)?S)?)?$/i', $text)) {
                return strtoupper($text);
            }
            if (preg_match('/^(\d{1,3}):(\d{2})(?::(\d{2}))?$/', $text, $match)) {
                [$minutes, $seconds] = [(int)$match[1] * 60 + (int)$match[2], (int)($match[3] ?? 0)];
            } elseif (preg_match('/^(\d+(?:\.\d+)?)\s*(?:m|min|mins|minutes?|minuten|minutos?)?\.?$/iu', $text, $match)) {
                [$minutes, $seconds] = [(int)$match[1], (int)round(fmod((float)$match[1], 1) * 60)];
            } else {
                return null;
            }
        }
        $time = ($minutes >= 60 ? intdiv($minutes, 60) . 'H' : '') . ($minutes % 60 > 0 ? $minutes % 60 . 'M' : '') . ($seconds > 0 ? $seconds . 'S' : '');

        return $time !== '' ? "PT$time" : null;
    }

    private function boolean(mixed $value): ?bool
    {
        return is_bool($value) ? $value : match (strtolower(is_string($value) ? trim($value) : '')) {
            '1', 'true', 'yes' => true,
            '0', 'false', 'no' => false,
            default => null,
        };
    }

    private function number(mixed $value): int|float|null
    {
        if (is_object($value) && method_exists($value, 'getAmount') && method_exists($value, 'getCurrency')) {
            $value = Compat::decimalAmount($value);
        }
        if (is_string($value) || is_object($value)) {
            $value = trim(is_string($value) ? $value : $this->text($value));
        }

        return is_numeric($value) ? self::plainNumber((float)$value) : null;
    }

    /**
     * One of the values a property allows, however an option field spells it: `full-time` is `FULL_TIME`.
     *
     * @param array<string, mixed> $property
     */
    private function choice(mixed $value, array $property): ?string
    {
        $simple = static fn(string $text): string => strtolower((string)preg_replace('/[^a-z0-9]/i', '', $text));
        $candidates = [];
        foreach ($this->each($value) as $option) {
            foreach ([is_object($option) && isset($option->value) ? $option->value : $option, is_object($option) ? $option->label ?? null : null] as $text) {
                $candidates[] = is_scalar($text) && !is_bool($text) ? $simple((string)preg_replace('#^https?://schema\.org/#i', '', (string)$text)) : '';
            }
        }
        foreach ($property['choices'] as $choice) {
            if (in_array($simple($choice), $candidates, true)) {
                return !empty($property['url']) ? "https://schema.org/$choice" : $choice;
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    private function urls(mixed $value): array
    {
        $urls = [];
        foreach ($this->each($value) as $item) {
            $url = match (true) {
                is_string($item) => trim($item),
                $item instanceof ElementInterface => (string)$item->getUrl(),
                is_object($item) && method_exists($item, 'getUrl') => (string)$item->getUrl(),
                default => '',
            };
            foreach (is_string($item) ? (preg_split('/\s+/', $url) ?: []) : [$url] as $one) {
                if (preg_match('#^(https?://|/)\S+$#i', $one)) {
                    $urls[] = Urls::absolute($one, (int)$this->element->siteId);
                }
            }
        }

        return array_values(array_unique($urls));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function images(mixed $value): array
    {
        $images = [];
        foreach ($this->each($value, 5) as $asset) {
            $image = $asset instanceof Asset && $asset->kind === 'image' ? self::image($asset, (int)$this->element->siteId) : null;
            if ($image !== null) {
                $images[] = $image;
            }
        }

        return $images;
    }

    /**
     * The items of a list: rows of a table, nested entries, options, list items or lines of text.
     *
     * @return string[]
     */
    private function list(mixed $value, ?FieldInterface $field): array
    {
        $items = [];
        if (is_string($value)) {
            $items = preg_split('/\R/', $value) ?: [];
        } elseif (is_object($value) && (method_exists($value, 'getChunks') || method_exists($value, 'getRawContent'))) {
            $html = $this->html($value, $field);
            preg_match_all('#<li>(.*?)</li>#is', $html, $matches);
            $items = $matches[1] !== [] ? $matches[1] : (preg_split('#</p>|<br>#i', $html) ?: []);
        } else {
            foreach ($this->each($value) as $item) {
                $items[] = match (true) {
                    // The first cell with text: tables often start with a number or a checkbox.
                    is_array($item) => (string)(array_values(array_filter($item, static fn(mixed $cell): bool => is_string($cell) && trim($cell) !== ''))[0] ?? ''),
                    $item instanceof ElementInterface => $this->entryText($item),
                    default => $this->text($item),
                };
            }
        }

        return array_slice(array_values(array_filter(array_map(Text::plain(...), $items), static fn(string $item): bool => $item !== '')), 0, self::MAX_ITEMS);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function steps(mixed $value, ?FieldInterface $field): array
    {
        return array_map(static fn(string $text): array => ['@type' => 'HowToStep', 'text' => $text], $this->list($value, $field));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function people(mixed $value, ?FieldInterface $field): array
    {
        $people = [];
        foreach ($this->each($value) as $item) {
            if ($item instanceof User) {
                $people[] = ['@type' => 'Person', 'name' => trim((string)$item->fullName)];
            } elseif ($item instanceof ElementInterface) {
                $people[] = ['@type' => 'Person', 'name' => (string)$item->title, 'url' => PublicPages::isPublic($item) ? Urls::absolute((string)$item->getUrl(), (int)$item->siteId) : null];
            } else {
                foreach (preg_split('/,|\R/', is_string($item) ? $item : $this->text($item, $field)) ?: [] as $name) {
                    $people[] = ['@type' => 'Person', 'name' => Text::plain($name)];
                }
            }
        }

        return array_values(array_map(array_filter(...), array_filter($people, static fn(array $person): bool => $person['name'] !== '')));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function organization(mixed $value, ?FieldInterface $field): ?array
    {
        $first = $this->each($value, 1)[0] ?? null;
        $name = $first instanceof ElementInterface ? (string)$first->title : $this->text($value, $field);
        $url = $first instanceof Entry && PublicPages::isPublic($first) ? Urls::absolute((string)$first->getUrl(), (int)$first->siteId) : null;

        return $name !== '' ? array_filter(['@type' => 'Organization', 'name' => $name, 'url' => $url]) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function address(mixed $value, ?FieldInterface $field): ?array
    {
        $first = $this->each($value, 1)[0] ?? null;
        if (!$first instanceof Address) {
            $text = $this->text($value, $field);

            return $text !== '' ? ['@type' => 'PostalAddress', 'streetAddress' => $text] : null;
        }
        $address = array_filter([
            'streetAddress' => implode(', ', array_filter([(string)$first->addressLine1, (string)$first->addressLine2])),
            'addressLocality' => (string)$first->locality,
            'addressRegion' => (string)$first->administrativeArea,
            'postalCode' => (string)$first->postalCode,
            'addressCountry' => (string)$first->countryCode,
        ]);

        return $address !== [] ? ['@type' => 'PostalAddress'] + $address : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function files(mixed $value): array
    {
        $files = [];
        foreach ($this->each($value, 20) as $asset) {
            $url = $asset instanceof Asset ? (string)$asset->getUrl() : '';
            if ($url !== '') {
                Craft::$app->getElements()->collectCacheInfoForElement($asset);
                $files[] = array_filter([
                    '@type' => 'DataDownload',
                    'contentUrl' => Urls::absolute($url, (int)$this->element->siteId),
                    'encodingFormat' => $asset->getMimeType(),
                ]);
            }
        }

        return $files;
    }

    /**
     * Public pages, as the items of a list.
     *
     * @return array<int, array<string, mixed>>
     */
    private function pages(mixed $value): array
    {
        $urls = [];
        foreach ($this->each($value, 50) as $entry) {
            if ($entry instanceof ElementInterface && PublicPages::isPublic($entry)) {
                $urls[] = Urls::absolute((string)$entry->getUrl(), (int)$entry->siteId);
            }
        }

        return array_map(
            static fn(string $url, int $index): array => ['@type' => 'ListItem', 'position' => $index + 1, 'url' => $url],
            array_values(array_unique($urls)),
            array_keys(array_values(array_unique($urls))),
        );
    }

    /**
     * What an entry in a list says: its title, unless it only has a text.
     */
    private function entryText(ElementInterface $entry): string
    {
        $content = Plugin::getInstance()->getContent();
        foreach ($content->fieldsOf($entry) as $field) {
            $text = $content->textOf($entry->getFieldValue($field->handle), $field);
            if ($text !== '') {
                return $text;
            }
        }

        return (string)$entry->title;
    }

    /**
     * A value's items: related elements, rows, or the value itself.
     *
     * @return mixed[]
     */
    private function each(mixed $value, int $limit = self::MAX_ITEMS): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        // Elements are iterable too: that would give their attributes.
        if ($value instanceof ElementInterface) {
            return [$value];
        }
        if ($value instanceof \craft\elements\db\ElementQueryInterface) {
            return (clone $value)->limit($limit)->all();
        }
        if (is_iterable($value)) {
            return array_slice(is_array($value) ? array_values($value) : iterator_to_array($value, false), 0, $limit);
        }

        return [$value];
    }
}
