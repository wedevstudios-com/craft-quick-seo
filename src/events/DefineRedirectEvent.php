<?php

namespace wedevstudios\quickseo\events;

use craft\models\Site;
use yii\base\Event;

/**
 * Where an address without a page leads, before a visitor is sent there.
 */
class DefineRedirectEvent extends Event
{
    public Site $site;

    /** The path within the site that was asked for. */
    public string $path;

    public string $query = '';

    /** Null when nothing leads on from there. */
    public ?int $statusCode = null;

    /** A full URL or a path that starts with a slash; null for pages that are gone. */
    public ?string $url = null;
}
