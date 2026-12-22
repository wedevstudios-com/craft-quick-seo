<?php

namespace wedevstudios\quickseo\analysis;

use Craft;
use craft\base\ElementInterface;
use craft\elements\db\ElementQueryInterface;
use craft\elements\Entry;
use wedevstudios\quickseo\elements\Asset;
use wedevstudios\quickseo\fields\FieldInterface;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Text;
use wedevstudios\quickseo\services\Content;

/**
 * Reads the text, headings, links and images of an element's fields, in the order of the field layout, nested
 * entries included. Rich text is read as it's stored: nothing is rendered, and no Twig runs.
 */
final class Reader
{
    /** Handles of short text fields that are usually shown as a heading. */
    private const HEADING_HANDLES = '/heading|headline|title$|überschrift|ueberschrift|titel$|titre$|titulo$|kop$|kopje$/i';

    private const MAX_NESTED = 100;
    private const MAX_DEPTH = 4;
    private const MAX_IMAGES = 30;

    private readonly Structure $structure;

    /**
     * @param string[] $hosts
     */
    private function __construct(private readonly Content $content, array $hosts)
    {
        $this->structure = new Structure($hosts);
    }

    /**
     * @param string[] $hosts The hosts of the installation's sites; links to other hosts lead to other sites
     */
    public static function read(ElementInterface $element, Content $content, array $hosts): Structure
    {
        $reader = new self($content, $hosts);
        $reader->readFields($element, 0);

        return $reader->structure;
    }

    private function readFields(ElementInterface $element, int $depth): void
    {
        foreach ($this->content->fieldsOf($element) as $field) {
            $value = $element->getFieldValue($field->handle);
            $name = Craft::t('site', (string)$field->name);
            if ($this->content->isText($field)) {
                $this->readText($field, $value, $name, $depth);
            } elseif (Compat::isField($field, 'Assets')) {
                $this->structure->hasImageField = true;
                $this->readImages($value, $name);
            } elseif (Compat::isField($field, 'Link') || Compat::isField($field, 'Url')) {
                $this->readLink($value);
            } elseif ($this->content->isContainer($field)) {
                $this->structure->hasTextField = true;
                foreach ($this->content->ownNested($element, $field, self::MAX_NESTED) as $nested) {
                    $this->readNested($nested, $depth + 1);
                }
            }
        }
    }

    private function readNested(ElementInterface $nested, int $depth): void
    {
        if ($depth > self::MAX_DEPTH || $this->structure->isFull()) {
            return;
        }
        if ($nested instanceof Entry && $nested->getType()->hasTitleField) {
            $this->structure->addHeading((string)$nested->title, 0);
        }
        $this->readFields($nested, $depth);
    }

    private function readText(FieldInterface $field, mixed $value, string $name, int $depth): void
    {
        $structure = $this->structure;
        if (Compat::isField($field, 'PlainText')) {
            $isLong = (bool)($field->multiline ?? false);
            // A summary says what the text is about; it isn't the text.
            $structure->hasTextField = $structure->hasTextField || ($isLong && !$this->content->isSummary($field));
            if (!$isLong && preg_match(self::HEADING_HANDLES, (string)$field->handle)) {
                $structure->addHeading((string)$value, 0);
            } elseif ($isLong && ($html = Text::fromMarkdown((string)$value)) !== null) {
                $structure->hasMarkupField = true;
                $structure->addHtml($html, $name);
            } else {
                $structure->addPlain((string)$value);
            }

            return;
        }
        $structure->hasTextField = $structure->hasMarkupField = $structure->hasImageField = true;
        if (!is_object($value)) {
            $structure->addHtml((string)$value, $name);
        } elseif (method_exists($value, 'getChunks')) {
            foreach ($value->getChunks() as $chunk) {
                if ($chunk->getType() === 'markup') {
                    $structure->addHtml($chunk->rawHtml ?? $chunk->getHtml(), $name);
                } elseif (method_exists($chunk, 'getEntry')) {
                    $entry = $chunk->getEntry();
                    if ($entry instanceof ElementInterface && $entry->uri === null) {
                        $this->readNested($entry, $depth + 1);
                    }
                }
            }
        } elseif (method_exists($value, 'getRawContent')) {
            $structure->addHtml((string)$value->getRawContent(), $name);
        } elseif (method_exists($value, 'getHtml')) {
            $structure->addHtml((string)$value->getHtml(), $name);
        }
    }

    private function readImages(mixed $value, string $name): void
    {
        $assets = $value instanceof ElementQueryInterface ? (clone $value)->limit(self::MAX_IMAGES)->all() : $value;
        foreach (is_iterable($assets) ? $assets : [] as $asset) {
            if ($asset instanceof Asset && $asset->kind === 'image') {
                $alt = trim((string)($asset->alt ?? ''));
                $this->structure->addImage((int)$asset->id, (string)$asset->getFilename(), $name, $alt !== '' ? $alt : null);
            }
        }
    }

    private function readLink(mixed $value): void
    {
        $this->structure->hasMarkupField = true;
        if (!is_object($value) || !method_exists($value, 'getUrl')) {
            $this->structure->addLink(is_string($value) ? $value : '');

            return;
        }
        $target = method_exists($value, 'getElement') ? $value->getElement() : null;
        if (!$target instanceof Asset) {
            $this->structure->addLink((string)$value->getUrl());
        }
    }
}
