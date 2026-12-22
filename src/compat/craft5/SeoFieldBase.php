<?php

namespace wedevstudios\quickseo\compat\craft5;

use craft\base\ElementInterface;
use craft\base\Field;
use craft\base\InputSchemaFieldInterface;
use craft\base\PreviewableFieldInterface;

/**
 * What the SEO field is built on under Craft 5.
 */
abstract class SeoFieldBase extends Field implements PreviewableFieldInterface, InputSchemaFieldInterface
{
    /**
     * New fields hold a value per site.
     */
    public string $translationMethod = self::TRANSLATION_METHOD_SITE;

    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        return $this->valueFromRequest($value, $element);
    }

    /**
     * @return array<int, mixed>
     */
    public function getElementValidationRules(): array
    {
        return [
            [
                function(ElementInterface $element): void {
                    foreach ($this->problemsWith($element) as $problem) {
                        $element->addError($this->handle, $problem);
                    }
                },
            ],
        ];
    }

    /**
     * What's wrong with an element's value, if anything.
     *
     * @return string[]
     */
    abstract protected function problemsWith(ElementInterface $element): array;

    abstract protected function valueFromRequest(mixed $value, ?ElementInterface $element): mixed;
}
