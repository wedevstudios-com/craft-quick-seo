<?php

namespace wedevstudios\quickseo\widgets;

use Craft;
use craft\models\Site;
use wedevstudios\quickseo\Plugin;

/**
 * How a site is doing, and the first things to do.
 */
class Overview extends BaseWidget
{
    private const STEPS = 3;

    public static function displayName(): string
    {
        return Craft::t('quick-seo', 'SEO overview');
    }

    protected function body(Site $site): array
    {
        $overview = Plugin::getInstance()->getOverview();
        $steps = $overview->steps($site);

        return ['overview', ['verdict' => $overview->verdict($site), 'steps' => array_slice($steps, 0, self::STEPS), 'more' => max(0, count($steps) - self::STEPS)]];
    }
}
