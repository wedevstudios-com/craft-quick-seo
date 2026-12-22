<?php

namespace wedevstudios\quickseo\schema;

use craft\base\ElementInterface;
use wedevstudios\quickseo\elements\Asset;
use wedevstudios\quickseo\models\DefaultValues;
use wedevstudios\quickseo\models\PageSeo;
use wedevstudios\quickseo\models\SeoValue;

/**
 * What structured data is made from: an element, what its page says, and what was set for it.
 */
final class Subject
{
    /**
     * @param array{element: ElementInterface, siteId: int, separator: string, page: int} $context For placeholders
     * @param Asset|null $image The image that stands for the page
     */
    public function __construct(
        public readonly PageSeo $page,
        public readonly ElementInterface $element,
        public readonly SeoValue $value,
        public readonly DefaultValues $defaults,
        public readonly array $context,
        public readonly ?Asset $image,
    ) {
    }

    /**
     * The structured data type of the page: what its editor chose, or the default for its section or type.
     * Null when it has none of its own.
     */
    public function type(): ?string
    {
        return self::typeFor($this->element, $this->value->schemaType ?? $this->defaults->text('schemaType'));
    }

    /**
     * What a choice means for an element: `auto` depends on what it is.
     */
    public static function typeFor(ElementInterface $element, string $type): ?string
    {
        if ($type === 'auto') {
            return ProductItem::handles($element) ? 'Product' : null;
        }

        return Catalogue::type($type) !== null ? $type : null;
    }
}
