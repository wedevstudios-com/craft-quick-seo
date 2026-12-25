<?php

namespace wedevstudios\quickseo\events;

use craft\models\Site;
use yii\base\Event;

/**
 * The text of a file at the root of a host, before it's sent.
 */
class DefineFileEvent extends Event
{
    public Site $site;

    /** Such as `robots.txt`, `llms.txt` or `sitemap.xml`. */
    public string $file;

    public string $text;
}
