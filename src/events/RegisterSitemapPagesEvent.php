<?php

namespace wedevstudios\quickseo\events;

use craft\models\Site;
use DateTimeInterface;
use yii\base\Event;

/**
 * Pages for a site's sitemap that no element stands for, such as those of a module's own route.
 */
class RegisterSitemapPagesEvent extends Event
{
    public Site $site;

    /** @var array<int, array{path: string, lastmod?: ?DateTimeInterface}> Paths within the site, such as `tools/calculator` */
    public array $pages = [];
}
