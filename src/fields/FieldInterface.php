<?php

namespace wedevstudios\quickseo\fields;

use craft\base\FieldInterface as Craft5FieldInterface;
use wedevstudios\quickseo\helpers\Compat;

// Any field. On Craft 6 `craft\base\FieldInterface` is only for plugins' fields, and Craft's own don't have it.
class_alias(
    Compat::isCraft6() ? 'CraftCms\Cms\Field\Contracts\FieldInterface' : Craft5FieldInterface::class,
    __NAMESPACE__ . '\FieldInterface',
);

/** @phpstan-ignore-next-line */
if (false) {
    /**
     * Never declared: this is what editors and static analysis see.
     */
    interface FieldInterface extends Craft5FieldInterface
    {
    }
}
