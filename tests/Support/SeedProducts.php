<?php

namespace wedevstudios\quickseo\tests\Support;

use Craft;
use craft\base\ElementInterface;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\models\ProductType;
use craft\commerce\models\ProductTypeSite;
use craft\commerce\models\SiteStore;
use craft\commerce\Plugin as Commerce;
use craft\commerce\records\SiteStore as SiteStoreRecord;
use craft\fieldlayoutelements\CustomField;
use craft\models\FieldLayoutTab;
use DateTime;
use RuntimeException;

/**
 * The seed project's Craft Commerce part (Craft 5 only): a product type and a shirt in three sizes.
 */
final class SeedProducts
{
    public static function structure(): void
    {
        $siteSettings = [];
        $stores = Commerce::getInstance()->getStores();
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if (!SiteStoreRecord::find()->where(['siteId' => $site->id])->exists()) {
                $stores->saveSiteStore(new SiteStore(['siteId' => $site->id, 'storeId' => $stores->getPrimaryStore()->id, 'uid' => $site->uid]));
            }
            $siteSettings[$site->id] = new ProductTypeSite(['siteId' => $site->id, 'hasUrls' => true, 'uriFormat' => 'shop/{slug}', 'template' => 'qs/entry']);
        }
        $type = new ProductType(['name' => 'Clothing', 'handle' => 'qsClothing', 'hasVariantTitleField' => true, 'maxVariants' => null]);
        $type->setSiteSettings($siteSettings);
        $layout = $type->getProductFieldLayout();
        $tab = $layout->getTabs()[0] ?? new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements([...$tab->getElements(), new CustomField(SeedProject::field('qsSummary')), new CustomField(SeedProject::field('qsImage')), new CustomField(SeedProject::field('qsSeo'))]);
        $layout->setTabs([$tab, ...array_slice($layout->getTabs(), 1)]);
        if (!Commerce::getInstance()->getProductTypes()->saveProductType($type)) {
            throw new RuntimeException('Product type could not be saved: ' . json_encode($type->getErrors()));
        }
    }

    public static function content(): void
    {
        $product = new Product();
        $product->typeId = Commerce::getInstance()->getProductTypes()->getProductTypeByHandle('qsClothing')->id;
        $product->title = 'Cycling shirt';
        $product->slug = 'cycling-shirt';
        $product->postDate = new DateTime('2026-03-02 09:00:00');
        $product->setFieldValues(['qsSummary' => 'A light shirt for warm days.', 'qsImage' => [SeedProject::element('wideImage')->id]]);
        $variants = [];
        foreach (['Small' => 39, 'Medium' => 39, 'Large' => 42] as $size => $price) {
            $variant = new Variant();
            $variant->title = $size;
            $variant->sku = 'SHIRT-' . strtoupper($size[0]);
            $variant->basePrice = $price;
            $variant->inventoryTracked = false;
            $variants[] = $variant;
        }
        $product->setVariants($variants);
        // As the control panel's form does; without it Commerce saves the product alone.
        $product->setDirtyAttributes(['variants']);
        SeedProject::save($product);
    }

    public static function remove(): void
    {
        $types = Commerce::getInstance()->getProductTypes();
        if ($type = $types->getProductTypeByHandle('qsClothing')) {
            $types->deleteProductTypeById($type->id);
        }
    }

    public static function shirt(int $siteId): ?ElementInterface
    {
        return Product::find()->type('qsClothing')->slug('cycling-shirt')->siteId($siteId)->one();
    }
}
