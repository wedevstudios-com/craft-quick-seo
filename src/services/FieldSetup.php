<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\fieldlayoutelements\CustomField;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use RuntimeException;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;

/**
 * Puts the SEO field where pages are edited. Pages work without it, with the defaults, but only the field lets
 * someone say something else about one page.
 */
class FieldSetup extends Component
{
    /**
     * Everything with pages whose layout can have the field.
     *
     * @return array<string, array{label: string, hasField: bool, layoutId: int}> By `entryType:` and so on with a UID
     */
    public function places(): array
    {
        return array_map(static fn(array $place): array => [
            'label' => $place['label'],
            'hasField' => self::has($place['owner']->getFieldLayout()),
            'layoutId' => (int)$place['owner']->getFieldLayout()?->id,
        ], $this->owners());
    }

    /**
     * Adds the field to the layouts of some places, in a tab of its own. Makes the field when there is none.
     *
     * @param string[] $keys Of `places()`
     */
    public function add(array $keys): void
    {
        $field = $this->field();
        foreach (array_intersect_key($this->owners(), array_flip($keys)) as $place) {
            /** @var FieldLayout $layout */
            $layout = $place['owner']->getFieldLayout();
            if (self::has($layout)) {
                continue;
            }
            $tab = new FieldLayoutTab(['name' => 'SEO', 'layout' => $layout]);
            $tab->setElements([new CustomField($field)]);
            $layout->setTabs([...$layout->getTabs(), $tab]);
            $place['owner']->setFieldLayout($layout);
            if (!$place['save']()) {
                throw new RuntimeException("The SEO field couldn't be added to {$place['label']}: " . json_encode(Compat::errors($place['owner'])));
            }
        }
    }

    private function field(): SeoField
    {
        $fields = Craft::$app->getFields();
        foreach ($fields->getAllFields() as $field) {
            if ($field instanceof SeoField) {
                return $field;
            }
        }
        $handle = $fields->getFieldByHandle('seo') === null ? 'seo' : 'quickSeo';
        $field = new SeoField(['name' => 'SEO', 'handle' => $handle]);
        if (!$fields->saveField($field)) {
            throw new RuntimeException("The SEO field couldn't be made: " . json_encode(Compat::errors($field)));
        }

        return $field;
    }

    private static function has(?FieldLayout $layout): bool
    {
        foreach ($layout?->getCustomFields() ?? [] as $field) {
            if ($field instanceof SeoField) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, array{label: string, owner: mixed, save: callable(): bool}>
     */
    private function owners(): array
    {
        $owners = [];
        $entries = Craft::$app->getEntries();
        foreach ($entries->getAllSections() as $section) {
            if (array_filter($section->getSiteSettings(), static fn(object $settings): bool => (bool)$settings->hasUrls) === []) {
                continue;
            }
            foreach ($section->getEntryTypes() as $type) {
                // The section's version of a type can have another name; the layout is the type's own.
                $type = $entries->getEntryTypeById((int)$type->id) ?? $type;
                $owners["entryType:$type->uid"] ??= [
                    'label' => Craft::t('site', $type->name),
                    'owner' => $type,
                    'save' => static fn(): bool => $entries->saveEntryType($type),
                ];
            }
        }
        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            $owners["categoryGroup:$group->uid"] = [
                'label' => Craft::t('site', $group->name),
                'owner' => $group,
                'save' => static fn(): bool => Craft::$app->getCategories()->saveGroup($group),
            ];
        }
        if (class_exists(\craft\commerce\Plugin::class) && Craft::$app->getPlugins()->isPluginEnabled('commerce')) {
            $productTypes = \craft\commerce\Plugin::getInstance()->getProductTypes();
            foreach ($productTypes->getAllProductTypes() as $type) {
                $owners["productType:$type->uid"] = [
                    'label' => Craft::t('site', $type->name),
                    'owner' => $type,
                    'save' => static fn(): bool => $productTypes->saveProductType($type),
                ];
            }
        }

        return $owners;
    }
}
