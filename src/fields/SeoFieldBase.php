<?php

namespace wedevstudios\quickseo\fields;

use wedevstudios\quickseo\compat\craft5\SeoFieldBase as Craft5SeoFieldBase;
use wedevstudios\quickseo\compat\craft6\SeoFieldBase as Craft6SeoFieldBase;
use wedevstudios\quickseo\helpers\Compat;

// The interfaces and properties a field class declares differ between Craft 5 and Craft 6.
class_alias(Compat::isCraft6() ? Craft6SeoFieldBase::class : Craft5SeoFieldBase::class, __NAMESPACE__ . '\SeoFieldBase');

/** @phpstan-ignore-next-line */
if (false) {
    /**
     * Never declared: this is what editors and static analysis see.
     */
    abstract class SeoFieldBase extends Craft5SeoFieldBase
    {
    }
}
