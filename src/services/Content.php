<?php

namespace wedevstudios\quickseo\services;

use craft\base\Component;
use craft\base\ElementContainerFieldInterface;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;
use craft\elements\ElementCollection;
use craft\elements\Entry;
use craft\elements\User;
use wedevstudios\quickseo\elements\Asset;
use wedevstudios\quickseo\fields\FieldInterface;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Text;

/**
 * Reads an element's own content: the text and images its pages are described with when nobody wrote a
 * description or chose an image. Fields are read in the order of the field layout, nested entries included.
 */
class Content extends Component
{
    /** Handles of fields that usually hold a short summary, in the languages the plugin speaks. */
    private const SUMMARY_HANDLES = '/summary|excerpt|intro|teaser|lead(?!er)|description|standfirst|abstract|tagline|subtitle|dek$|zusammenfassung|einleitung|beschreibung|anriss|resume|chapo|accroche|resumen|entradilla|descripcion|samenvatting|inleiding|omschrijving/i';

    /** Handles of fields that usually hold the main image. */
    private const IMAGE_HANDLES = '/image|photo|picture|hero|cover|thumb|banner|feature|visual|bild|foto|imagen|afbeelding|portada|vignette/i';

    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];
    private const MIN_TEXT = 40;
    private const MAX_NESTED = 12;
    private const MAX_DEPTH = 3;

    /**
     * The text to describe an element with: a summary field if it has one, or the start of its text.
     */
    public function firstText(ElementInterface $element): string
    {
        return $this->findText($element, 0);
    }

    /**
     * What someone wrote into an element's summary field; empty when it has none.
     */
    public function summary(ElementInterface $element): string
    {
        foreach ($this->fieldsOf($element) as $field) {
            if ($this->isSummary($field) && $this->isText($field)) {
                $text = $this->textOf($element->getFieldValue($field->handle), $field);
                if ($text !== '') {
                    return $text;
                }
            }
        }

        return '';
    }

    /**
     * The image to show an element with, which social networks can read.
     */
    public function firstImage(ElementInterface $element): ?Asset
    {
        return $this->findImage($element, 0);
    }

    /**
     * The text of one field; empty when the element has no such field or it holds no text.
     */
    public function fieldText(ElementInterface $element, string $handle): string
    {
        $field = $this->field($element, $handle);

        return $field !== null ? $this->textOf($element->getFieldValue($handle), $field) : '';
    }

    /**
     * The first image in one field.
     */
    public function fieldImage(ElementInterface $element, string $handle): ?Asset
    {
        return $this->field($element, $handle) !== null ? $this->imageIn($element->getFieldValue($handle)) : null;
    }

    /**
     * The field with the most text, for types that want all of it, with its value.
     *
     * @return array{mixed, FieldInterface|null}
     */
    public function longestText(ElementInterface $element): array
    {
        $longest = [null, null];
        $length = 0;
        foreach ($this->fieldsOf($element) as $field) {
            if ($this->isText($field)) {
                $value = $element->getFieldValue($field->handle);
                $found = mb_strlen($this->textOf($value, $field));
                if ($found > $length) {
                    [$longest, $length] = [[$value, $field], $found];
                }
            }
        }

        return $length > 0 ? $longest : [$this->firstText($element) ?: null, null];
    }

    /**
     * The names of an entry's authors. A user without a name is left out: a username, often an email address,
     * is nobody else's business.
     *
     * @return string[]
     */
    public function authors(ElementInterface $element): array
    {
        $names = $element instanceof Entry ? array_map(static fn(User $user): string => trim((string)$user->fullName), $element->getAuthors()) : [];

        return array_values(array_filter($names, static fn(string $name): bool => $name !== ''));
    }

    /**
     * A field's value as plain text. Handles strings, rich text, Markdown, options, dates, numbers and the titles
     * of related elements. Rich text is read as it's stored, never rendered.
     */
    public function textOf(mixed $value, ?FieldInterface $field = null): string
    {
        if ($value === null || is_bool($value)) {
            return '';
        }
        if (is_scalar($value)) {
            return Text::plain(Text::fromMarkdown((string)$value) ?? (string)$value);
        }
        if ($value instanceof ElementQueryInterface) {
            return implode(', ', array_filter(array_map(static fn(ElementInterface $related): string => (string)$related->title, (clone $value)->limit(10)->all())));
        }
        if ($value instanceof ElementInterface) {
            return (string)$value->title;
        }
        if (is_object($value)) {
            // CKEditor content is split into text and nested entries; only the text is read here.
            if (method_exists($value, 'getChunks')) {
                $text = [];
                foreach ($value->getChunks() as $chunk) {
                    if ($chunk->getType() === 'markup') {
                        $text[] = Text::plain($chunk->rawHtml ?? $chunk->getHtml());
                    }
                }

                return implode(' ', array_filter($text));
            }
            foreach (['getRawContent', 'getHtml'] as $method) {
                if (method_exists($value, $method)) {
                    return Text::plain((string)$value->$method());
                }
            }
            if (method_exists($value, 'getLabel')) {
                return Text::plain((string)$value->getLabel());
            }
            if (isset($value->label) && is_string($value->label)) {
                return Text::plain($value->label);
            }
            if ($value instanceof \DateTimeInterface) {
                return $value->format('Y-m-d');
            }
        }
        if (is_iterable($value)) {
            $text = [];
            foreach ($value as $item) {
                $text[] = is_array($item) ? '' : $this->textOf($item);
            }

            return implode(', ', array_filter($text));
        }

        return '';
    }

    /**
     * The nested entries in a field's value (Matrix, CKEditor, content blocks), at most `$limit` of them.
     *
     * @return ElementInterface[]
     */
    public function nestedIn(mixed $value, int $limit = self::MAX_NESTED): array
    {
        if (is_object($value) && method_exists($value, 'getChunks')) {
            $entries = [];
            foreach ($value->getChunks() as $chunk) {
                $entry = $chunk->getType() !== 'markup' && method_exists($chunk, 'getEntry') ? $chunk->getEntry() : null;
                if ($entry !== null) {
                    $entries[] = $entry;
                }
            }

            return array_slice($entries, 0, $limit);
        }
        if ($value instanceof ElementQueryInterface) {
            return is_a($value->elementType, Asset::class, true) ? [] : (clone $value)->limit($limit)->all();
        }
        if ($value instanceof ElementCollection) {
            return $value->filter(static fn(ElementInterface $element): bool => !$element instanceof Asset)->take($limit)->values()->all();
        }

        return $value instanceof ElementInterface && !$value instanceof Asset ? [$value] : [];
    }

    /**
     * The fields whose value belongs to the element itself: its nested entries, not entries it links to.
     */
    public function isContainer(FieldInterface $field): bool
    {
        return $field instanceof ElementContainerFieldInterface;
    }

    /**
     * An element's fields, without the SEO field.
     *
     * @return FieldInterface[]
     */
    public function fieldsOf(ElementInterface $element): array
    {
        $fields = [];
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($field instanceof FieldInterface && !$field instanceof SeoField) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /**
     * The handles of an element's fields that hold text.
     *
     * @return string[]
     */
    public function textHandles(ElementInterface $element): array
    {
        return array_values(array_map(
            static fn(FieldInterface $field): string => (string)$field->handle,
            array_filter($this->fieldsOf($element), $this->isText(...)),
        ));
    }

    private function findText(ElementInterface $element, int $depth): string
    {
        $summary = $this->summary($element);
        if ($summary !== '') {
            return $summary;
        }
        $fields = $this->fieldsOf($element);
        foreach ($fields as $field) {
            if ($this->isText($field)) {
                $text = $this->textOf($element->getFieldValue($field->handle), $field);
                if (mb_strlen($text) >= self::MIN_TEXT) {
                    return $text;
                }
            }
        }
        if ($depth < self::MAX_DEPTH) {
            foreach ($fields as $field) {
                if ($this->isContainer($field)) {
                    foreach ($this->ownNested($element, $field) as $nested) {
                        $text = $this->findText($nested, $depth + 1);
                        if ($text !== '') {
                            return $text;
                        }
                    }
                }
            }
        }

        return '';
    }

    private function findImage(ElementInterface $element, int $depth): ?Asset
    {
        $fields = $this->fieldsOf($element);
        foreach ([true, false] as $named) {
            foreach ($fields as $field) {
                if (Compat::isField($field, 'Assets') && (!$named || preg_match(self::IMAGE_HANDLES, (string)$field->handle))) {
                    $image = $this->imageIn($element->getFieldValue($field->handle));
                    if ($image !== null) {
                        return $image;
                    }
                }
            }
        }
        if ($depth < self::MAX_DEPTH) {
            foreach ($fields as $field) {
                if ($this->isContainer($field)) {
                    foreach ($this->ownNested($element, $field) as $nested) {
                        $image = $this->findImage($nested, $depth + 1);
                        if ($image !== null) {
                            return $image;
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * Nested entries that are part of the element's page. Those with a page of their own describe themselves.
     *
     * @return ElementInterface[]
     */
    public function ownNested(ElementInterface $element, FieldInterface $field, int $limit = self::MAX_NESTED): array
    {
        return array_filter(
            $this->nestedIn($element->getFieldValue($field->handle), $limit),
            static fn(ElementInterface $nested): bool => $nested->uri === null,
        );
    }

    private function imageIn(mixed $value): ?Asset
    {
        if ($value instanceof ElementQueryInterface) {
            $value = (clone $value)->limit(5)->all();
        }
        foreach (is_iterable($value) ? $value : [$value] as $asset) {
            if ($asset instanceof Asset && in_array(strtolower($asset->getExtension()), self::IMAGE_EXTENSIONS, true)) {
                return $asset;
            }
        }

        return null;
    }

    /**
     * Whether a field is named like one for a short summary.
     */
    public function isSummary(FieldInterface $field): bool
    {
        return (bool)preg_match(self::SUMMARY_HANDLES, (string)$field->handle);
    }

    /**
     * Whether a field holds text: plain, Markdown or rich.
     */
    public function isText(FieldInterface $field): bool
    {
        if (Compat::isField($field, 'PlainText')) {
            return true;
        }
        $type = $field::phpType();

        return str_contains($type, 'MarkdownData') || str_contains($type, 'HtmlFieldData') || str_contains($type, 'ckeditor\data\FieldData');
    }

    private function field(ElementInterface $element, string $handle): ?FieldInterface
    {
        foreach ($this->fieldsOf($element) as $field) {
            if ($field->handle === $handle) {
                return $field;
            }
        }

        return null;
    }
}
