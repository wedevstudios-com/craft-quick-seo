<?php

namespace wedevstudios\quickseo\compat\craft6;

use Closure;
use craft\base\Field;
use craft\base\PreviewableFieldInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Yii2Adapter\Ui\LegacyHtml;

/**
 * What the SEO field is built on under Craft 6.
 */
abstract class SeoFieldBase extends Field implements PreviewableFieldInterface, InputSchemaFieldInterface
{
    /**
     * New fields hold a value per site.
     */
    protected TranslationMethod $_translationMethod = TranslationMethod::Site;

    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        // Inputs from a plugin's own HTML arrive under their full names; the adapter puts them back together.
        $value = app(LegacyHtml::class)->capturedFieldValue($value, $this->handle, $element?->getFieldParamNamespace());

        return $this->valueFromRequest($value, $element);
    }

    /**
     * @return array<int, mixed>
     */
    public function getElementRules(ElementInterface $element): array
    {
        return [
            function(string $attribute, mixed $value, Closure $fail) use ($element): void {
                foreach ($this->problemsWith($element) as $problem) {
                    $fail($problem);
                }
            },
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
