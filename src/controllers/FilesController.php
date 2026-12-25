<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\helpers\Json;
use craft\models\Site;
use craft\web\Controller;
use wedevstudios\quickseo\helpers\PublicApi;
use wedevstudios\quickseo\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The files at the root of a host: sitemaps, robots.txt, ads.txt, security.txt, llms.txt, the API catalogue and the
 * IndexNow key. Site URL rules lead here; see {@see \wedevstudios\quickseo\Plugin::siteRules()}.
 */
class FilesController extends Controller
{
    protected array|int|bool $allowAnonymous = self::ALLOW_ANONYMOUS_LIVE;

    public $enableCsrfValidation = false;

    public function actionShow(string $name): Response
    {
        $file = Plugin::getInstance()->getRootFiles()->get($this->site(), $name);

        return $this->file($file['text'] ?? null, $file['type'] ?? '');
    }

    /**
     * The API catalogue of RFC 9727, for the host's public GraphQL API.
     */
    public function actionApiCatalog(): Response
    {
        $catalog = Plugin::getInstance()->getSettings()->apiCatalog ? PublicApi::catalog($this->site()) : null;
        $response = $this->file($catalog !== null ? Json::encode($catalog) : null);
        $response->getHeaders()
            ->set('Content-Type', 'application/linkset+json; profile="https://www.rfc-editor.org/info/rfc9727"')
            ->set('Link', '<' . PublicApi::catalogUrl($this->site()) . '>; rel="api-catalog"');

        return $response;
    }

    private function site(): Site
    {
        return Craft::$app->getSites()->getCurrentSite();
    }

    private function file(?string $content, string $type = 'text/plain'): Response
    {
        if ($content === null) {
            throw new NotFoundHttpException();
        }
        $response = $this->response;
        $response->format = Response::FORMAT_RAW;
        $response->content = $content;
        $headers = $response->getHeaders();
        $headers->set('Content-Type', "$type; charset=utf-8");
        // The files aren't pages for search results, and what's in them changes without the caches of pages knowing.
        $headers->set('X-Robots-Tag', 'noindex');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Cache-Control', 'no-cache, private');

        return $response;
    }
}
