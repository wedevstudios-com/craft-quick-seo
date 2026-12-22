<?php

namespace wedevstudios\quickseo\helpers;

use craft\base\ElementInterface;

/**
 * The elements behind rows of the plugin's tables, read with one query for each type.
 */
final class ElementRows
{
    /**
     * @param array<array-key, array<string, mixed>> $rows With `elementId` and `elementType`
     * @return array<int, ElementInterface> By their IDs
     */
    public static function load(array $rows, int $siteId): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[$row['elementType']][] = (int)$row['elementId'];
        }
        $elements = [];
        foreach ($ids as $type => $typeIds) {
            if (is_subclass_of($type, ElementInterface::class)) {
                foreach ($type::find()->id(array_unique($typeIds))->siteId($siteId)->status(null)->all() as $element) {
                    $elements[(int)$element->id] = $element;
                }
            }
        }

        return $elements;
    }

    /**
     * Their names in the control panel, and where the signed-in user can edit them if they may.
     *
     * @param array<array-key, array<string, mixed>> $rows With `elementId` and `elementType`
     * @return array<int, array{title: string, editUrl: ?string}> By their IDs
     */
    public static function describe(array $rows, int $siteId): array
    {
        return array_map(static fn(ElementInterface $element): array => [
            'title' => $element->getUiLabel(),
            'editUrl' => Compat::canView($element) ? $element->getCpEditUrl() : null,
        ], self::load($rows, $siteId));
    }
}
