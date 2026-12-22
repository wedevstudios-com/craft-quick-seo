<?php

namespace wedevstudios\quickseo\elements;

use craft\elements\Asset as Craft5Asset;
use wedevstudios\quickseo\helpers\Compat;

// Craft's own asset class. On Craft 6 `craft\elements\Asset` is a subclass that relations don't return, so
// code that takes any asset uses this name.
class_alias(Compat::isCraft6() ? 'CraftCms\Cms\Asset\Elements\Asset' : Craft5Asset::class, __NAMESPACE__ . '\Asset');

/** @phpstan-ignore-next-line */
if (false) {
    /**
     * Never declared: this is what editors and static analysis see.
     */
    class Asset extends Craft5Asset
    {
    }
}
