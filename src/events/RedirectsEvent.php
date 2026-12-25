<?php

namespace wedevstudios\quickseo\events;

use wedevstudios\quickseo\models\Redirect;
use yii\base\Event;

/**
 * Redirects that were added, changed or deleted.
 */
class RedirectsEvent extends Event
{
    /** @var Redirect[] The rules as they were and as they are. After an import, only those that count for addresses with a page. */
    public array $redirects = [];
}
