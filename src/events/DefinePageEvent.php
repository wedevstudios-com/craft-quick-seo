<?php

namespace wedevstudios\quickseo\events;

use craft\base\ElementInterface;
use wedevstudios\quickseo\models\PageSeo;
use yii\base\Event;

/**
 * What's said about an element's page, before it's shown anywhere and before it's cached.
 */
class DefinePageEvent extends Event
{
    public ElementInterface $element;

    /** Change it with `$event->page = $event->page->with(['title' => '…'])`. */
    public PageSeo $page;
}
