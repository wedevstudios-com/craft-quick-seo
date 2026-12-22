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

    public function actionIndex(): Response
    {
        return $this->file(Plugin::getInstance()->getSettings()->sitemap ? Plugin::getInstance()->getSitemaps()->index($this->site()) : null, 'application/xml');
    }

    public function actionSitemap(string $name): Response
    {
        return $this->file(Plugin::getInstance()->getSettings()->sitemap ? Plugin::getInstance()->getSitemaps()->file($this->site(), $name) : null, 'application/xml');
    }

    /**
     * What makes a sitemap readable in a browser.
     */
    public function actionStyles(): Response
    {
        $css = (string)file_get_contents(__DIR__ . '/../web/assets/sitemap.css');
        $text = static fn(string $text): string => '"' . addcslashes($text, "\"\\\n\r") . '"';

        return $this->file(strtr($css, [
            '"INDEX"' => $text(Craft::t('quick-seo', 'Sitemaps of this website')),
            '"PAGES"' => $text(Craft::t('quick-seo', 'Pages in this sitemap')),
            '"HINT"' => $text(Craft::t('quick-seo', 'Search engines read this file to find the pages. The date is when a page last changed.')),
        ]), 'text/css');
    }

    public function actionRobots(): Response
    {
        return $this->file(Plugin::getInstance()->getSettings()->robotsTxt ? Plugin::getInstance()->getRootFiles()->robots($this->site()) : null);
    }

    public function actionAds(): Response
    {
        return $this->file(Plugin::getInstance()->getRootFiles()->ads($this->site()));
    }

    public function actionSecurity(): Response
    {
        return $this->file(Plugin::getInstance()->getRootFiles()->security($this->site()));
    }

    public function actionIndexNowKey(): Response
    {
        return $this->file(Plugin::getInstance()->getSettings()->indexNow ? Plugin::getInstance()->getIndexNow()->key() : null);
    }

    public function actionLlms(): Response
    {
        return $this->file(Plugin::getInstance()->getLlmsTxt()->text($this->site()), 'text/markdown');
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
