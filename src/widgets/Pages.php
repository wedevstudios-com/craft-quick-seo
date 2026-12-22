<?php

namespace wedevstudios\quickseo\widgets;

use Craft;
use craft\models\Site;
use wedevstudios\quickseo\Plugin;

/**
 * The pages that changed last and still have no description.
 */
class Pages extends BaseWidget
{
    private const LIMIT = 6;

    public static function displayName(): string
    {
        return Craft::t('quick-seo', 'Pages without a description');
    }

    protected function body(Site $site): array
    {
        $index = Plugin::getInstance()->getPageIndex();
        $user = Craft::$app->getUser()->getIdentity();
        $found = $index->find($site->id, ['filter' => 'no-description', 'sources' => $user !== null ? $index->sourcesFor($user) : []], self::LIMIT);

        return ['pages', $found];
    }
}
