<?php

namespace wedevstudios\quickseo\compat\craft5;

use Craft;
use craft\web\Application;
use craft\web\Response;
use craft\web\View;
use wedevstudios\quickseo\helpers\ClassEvents;
use yii\base\Event;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;

/**
 * Craft 5 only: answers requests for pages that don't exist.
 */
final class MissingPages
{
    public static function answer(HttpException $exception, int $status, ?string $url): void
    {
        $response = Craft::$app->getResponse();
        if ($url !== null) {
            $response->redirect($url, $status);
            Craft::$app->end();
        }
        $prefix = Craft::$app->getConfig()->getGeneral()->errorTemplatePrefix;
        if (Craft::$app->getView()->doesTemplateExist("$prefix$status", View::TEMPLATE_MODE_SITE)) {
            $exception->statusCode = $status;

            return;
        }
        // The site's page for missing pages, with a status that says there never will be one again.
        $response->on(Response::EVENT_BEFORE_SEND, static function(Event $event) use ($status): void {
            /** @var Response $response */
            $response = $event->sender;
            if (!$response->getIsRedirection()) {
                $response->setStatusCode($status);
            }
        });
    }

    /**
     * Treats a page as missing when the callback says so, before Craft looks for it.
     *
     * @param callable(): bool $isMissing
     */
    public static function before(callable $isMissing): void
    {
        ClassEvents::on(Application::class, Application::EVENT_BEFORE_REQUEST, static function() use ($isMissing): void {
            if ($isMissing()) {
                throw new NotFoundHttpException();
            }
        });
    }
}
