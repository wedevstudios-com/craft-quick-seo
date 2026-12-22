<?php

namespace wedevstudios\quickseo\schema;

use Craft;
use craft\base\ElementInterface;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;
use DateTime;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Urls;

/**
 * A Craft Commerce product: its price, availability and SKU come from its variants. A product with several
 * variants is a ProductGroup with a Product for each.
 */
final class ProductItem extends MainItem
{
    /** On every page with prices. Prices can change without the product being saved. */
    public const PRICES_TAG = 'quick-seo:prices';

    private const MAX_VARIANTS = 100;
    private const CACHE_SECONDS = 3600;

    /** What can differ between variants. */
    private const VARIANT_PROPERTIES = ['image', 'sku', 'gtin', 'mpn', 'color', 'size', 'material', 'pattern', 'itemCondition', 'priceValidUntil'];
    private const VARIES_BY = ['color', 'size', 'material', 'pattern'];

    /** @var Variant[]|null */
    private ?array $variants = null;

    public static function handles(ElementInterface $element): bool
    {
        return class_exists(Product::class) && $element instanceof Product;
    }

    /**
     * Whether what a visitor sees may be only for them: old-style sales can be for some user groups. Catalog
     * prices are always read as a guest's.
     */
    public static function isPersonal(ElementInterface $element): bool
    {
        if (!self::handles($element) || Craft::$app->getUser()->getIdentity() === null || Commerce::getInstance()->getCatalogPricingRules()->canUseCatalogPricingRules()) {
            return false;
        }
        foreach (Commerce::getInstance()->getSales()->getAllSales() as $sale) {
            if (!$sale->allGroups) {
                return true;
            }
        }

        return false;
    }

    public function values(): array
    {
        $names = array_keys($this->definition['properties']);
        $variants = $this->variants();
        if (count($variants) > 1) {
            $names = array_diff($names, ['sku', 'gtin', 'mpn', ...self::VARIES_BY]);
        }
        $values = $this->read(array_values($names), $this->subject->element);

        // The checks look at the first variant; if it's complete the others have the same fields.
        return isset($variants[0]) ? $this->variantValues($variants[0]) + $values : $values;
    }

    public function node(array $values): ?array
    {
        $variants = $this->variants();
        if ($variants === []) {
            return parent::node($values);
        }
        $product = $this->subject->element;
        if (count($variants) === 1) {
            $node = $this->assemble(array_diff_key($values, array_flip(['price', 'priceCurrency', 'availability', 'offerUrl'])));
            unset($node['offers']);

            return ['@type' => 'Product', '@id' => $this->ids['#main']] + $node + [
                'url' => $this->subject->page->url,
                'offers' => $this->offer($variants[0], $values, $this->subject->page->url),
            ];
        }

        $own = array_diff_key($values, array_flip([...self::VARIANT_PROPERTIES, 'price', 'priceCurrency', 'availability', 'offerUrl']));
        $images = $this->read(['image'], $product);
        $items = [];
        $different = [];
        foreach ($variants as $variant) {
            $variantValues = $this->variantValues($variant);
            foreach (array_intersect_key($variantValues, array_flip(self::VARIES_BY)) as $name => $value) {
                $different[$name][] = $value;
            }
            $url = $this->absolute((string)$variant->getUrl());
            $details = $this->assemble(array_diff_key($variantValues, array_flip(['price', 'priceCurrency', 'availability', 'itemCondition', 'priceValidUntil', 'offerUrl'])));
            $title = trim((string)$variant->title);
            $items[] = [
                '@type' => 'Product',
                'name' => $title !== '' && $title !== (string)$product->title ? "$product->title – $title" : (string)$product->title,
            ] + $details + ['url' => $url, 'offers' => $this->offer($variant, $variantValues, $url)];
        }
        $variesBy = array_keys(array_filter($different, static fn(array $all): bool => count(array_unique($all)) > 1));

        return ['@type' => 'ProductGroup', '@id' => $this->ids['#main']] + $this->assemble($own + $images) + [
            'url' => $this->subject->page->url,
            'productGroupID' => (string)$product->id,
        ] + ($variesBy !== [] ? ['variesBy' => array_map(static fn(string $name): string => "https://schema.org/$name", $variesBy)] : []) + ['hasVariant' => $items];
    }

    /**
     * @return array<string, mixed>
     */
    private function variantValues(Variant $variant): array
    {
        $available = $variant->getIsAvailable();
        $tracked = $variant::hasInventory() && $variant->inventoryTracked;
        $price = $variant->getSalePrice();

        $values = array_filter([
            'sku' => $variant->getSku(),
            'price' => $price !== null ? Values::plainNumber($price) : null,
            'priceCurrency' => $variant->getStore()->getCurrency()?->getCode(),
            'availability' => 'https://schema.org/' . match (true) {
                !$available => 'OutOfStock',
                $tracked && $variant->getStock() < 1 => 'BackOrder',
                default => 'InStock',
            },
        ], static fn(mixed $value): bool => $value !== null && $value !== '');

        return $this->read(self::VARIANT_PROPERTIES, $variant, $this->subject->element, $values) + $values;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>|null
     */
    private function offer(Variant $variant, array $values, string $url): ?array
    {
        if (!isset($values['price'], $values['priceCurrency'])) {
            return null;
        }
        $offer = ['@type' => 'Offer', 'url' => $url] + array_intersect_key($values, array_flip(['price', 'priceCurrency', 'availability', 'itemCondition', 'priceValidUntil']));
        $regular = $variant->getPrice();
        if ($regular !== null && $regular > $values['price']) {
            $offer['priceSpecification'] = [
                '@type' => 'UnitPriceSpecification',
                'priceType' => 'https://schema.org/StrikethroughPrice',
                'price' => Values::plainNumber($regular),
                'priceCurrency' => $values['priceCurrency'],
            ];
        }

        return $offer + $this->saleTerms($offer, $variant->freeShipping);
    }

    /**
     * The product's variants as a guest sees them, in their order.
     *
     * @return Variant[]
     */
    private function variants(): array
    {
        if ($this->variants === null) {
            $product = $this->subject->element;
            /** @var Product $product */
            $this->variants = Variant::find()
                ->ownerId($product->id)
                ->siteId($product->siteId)
                ->forCustomer(false)
                ->limit(self::MAX_VARIANTS)
                ->all();
            $elements = Craft::$app->getElements();
            foreach ($this->variants as $variant) {
                $variant->setOwner($product);
                $elements->collectCacheInfoForElement($variant);
            }
            Compat::dependOn([self::PRICES_TAG], new DateTime('+' . self::CACHE_SECONDS . ' seconds'));
        }

        return $this->variants;
    }

    private function absolute(string $url): string
    {
        return Urls::absolute($url, $this->subject->page->siteId);
    }
}
