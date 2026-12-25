<?php

namespace wedevstudios\quickseo\events;

use craft\models\Site;
use yii\base\Event;

/**
 * Something that went wrong with a site, or is over.
 */
class AlertEvent extends Event
{
    public Site $site;

    /** One of the kinds in `services\Alerts`, such as `home`. */
    public string $kind;

    public bool $isOver = false;

    public string $title = '';

    public string $text = '';

    /** The control panel screen to look at. */
    public string $url = '';
}
