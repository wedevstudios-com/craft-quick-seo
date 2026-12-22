<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\web\Controller;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The tags of public pages as JSON, for front ends that don't use GraphQL. Off unless the settings turn it on.
 */
class HeadController extends Controller
{
    protected array|int|bool $allowAnonymous = ['show' => self::ALLOW_ANONYMOUS_LIVE];

    /**
     * `GET /actions/quick-seo/head/show?uri=about&site=default`
     */
    public function actionShow(string $uri = '', ?string $site = null, int $page = 1): Response
    {
        $plugin = Plugin::getInstance();
        if (!$plugin->getSettings()->jsonEndpoint) {
            throw new NotFoundHttpException();
        }
        $sites = Craft::$app->getSites();
        $found = $site !== null ? $sites->getSiteByHandle($site) : $sites->getCurrentSite();
        $element = $found !== null ? PublicPages::find($uri, $found) : null;
        if ($element === null) {
            throw new NotFoundHttpException(Craft::t('quick-seo', 'There’s no public page there.'));
        }

        return $this->asJson($plugin->getHead()->data($plugin->getPages()->forElement($element, max(1, $page))));
    }
}
