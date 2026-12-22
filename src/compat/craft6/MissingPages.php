<?php

namespace wedevstudios\quickseo\compat\craft6;

use Closure;
use Craft;
use craft\web\View;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use wedevstudios\quickseo\helpers\Compat;

/**
 * Craft 6 only: answers requests for pages that don't exist. The adapter sends what's in the older response object
 * once that's a redirect or counts as sent.
 */
final class MissingPages
{
    /** @var (callable(): bool)|null */
    private static $isMissing = null;

    /** The router the middleware was added to. */
    private static ?object $router = null;

    private static bool $isRendering = false;

    public static function answer(int $status, ?string $url): void
    {
        $response = Craft::$app->getResponse();
        if ($url !== null) {
            $response->redirect($url, $status);

            return;
        }
        if (self::$isRendering) {
            return;
        }
        // The site's page for this status, or else the one for missing pages.
        self::$isRendering = true;
        try {
            $handle = Craft::$app->getSites()->getCurrentSite()->handle;
            $isOwn = Compat::view()->doesTemplateExist("$handle/errors/$status", View::TEMPLATE_MODE_SITE)
                || Compat::view()->doesTemplateExist("errors/$status", View::TEMPLATE_MODE_SITE);
            $page = app(ExceptionHandler::class)->render(request(), $isOwn ? new HttpException($status) : new NotFoundHttpException());
        } finally {
            self::$isRendering = false;
        }
        $response->setStatusCode($status);
        $response->format = $response::FORMAT_RAW;
        $response->getHeaders()->set('Content-Type', (string)$page->headers->get('Content-Type', 'text/html; charset=UTF-8'));
        $response->content = (string)$page->getContent();
        $response->isSent = true;
    }

    public static function isRendering(): bool
    {
        return self::$isRendering;
    }

    /**
     * Treats a page as missing when the callback says so, before Craft looks for it.
     *
     * @param callable(): bool $isMissing
     */
    public static function before(callable $isMissing): void
    {
        self::$isMissing = $isMissing;
        $router = app(Router::class);
        if (self::$router !== $router) {
            self::$router = $router;
            $router->pushMiddlewareToGroup('craft', self::class);
        }
    }

    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        if (self::$isMissing !== null && (self::$isMissing)()) {
            throw new NotFoundHttpException();
        }

        return $next($request);
    }
}
