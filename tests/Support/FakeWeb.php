<?php

namespace wedevstudios\quickseo\tests\Support;

use Craft;
use craft\base\Element;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\RequestInterface;
use Throwable;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\Plugin;

/**
 * Stands in for the web: the pages of the test site as their template would make them, and pages elsewhere.
 */
final class FakeWeb
{
    public const LONG = '<p>' . self::WORDS . '</p>';
    private const WORDS = 'one two three four five six seven eight nine ten one two three four five six seven eight nine ten '
        . 'one two three four five six seven eight nine ten one two three four five six seven eight nine ten '
        . 'one two three four five six seven eight nine ten one two three four five six seven eight nine ten '
        . 'one two three four five six seven eight nine ten one two three four five six seven eight nine ten '
        . 'one two three four five six seven eight nine ten one two three four five six seven eight nine ten one two';

    /** @var array<string, Response|int|null> What addresses answer: null is nothing, a number is cURL's error */
    public array $answers = [];

    /** @var array<string, array{head?: string, main?: string, around?: string, without?: string}> Changes to pages, by path */
    public array $pages = [];

    /** @var string[] */
    public array $log = [];

    /** @var array<int, array{url: string, method: string, body: string, headers: array<string, string[]>, options: array<string, mixed>}> */
    public array $requests = [];

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(RequestInterface $request, array $options = []): PromiseInterface
    {
        $url = (string)$request->getUri();
        $this->log[] = $request->getMethod() . " $url";
        $this->requests[] = ['url' => $url, 'method' => $request->getMethod(), 'body' => (string)$request->getBody(), 'headers' => $request->getHeaders(), 'options' => $options];
        $answer = array_key_exists($url, $this->answers) ? $this->answers[$url] : $this->own($url);
        if ($answer instanceof Response) {
            $answer->getBody()->rewind();
            try {
                isset($options['on_headers']) && $options['on_headers']($answer, $request);
            } catch (Throwable $e) {
                return Create::rejectionFor(RequestException::create($request, null, $e));
            }

            return Create::promiseFor($answer);
        }
        isset($options['on_stats']) && $options['on_stats'](new TransferStats($request, null, 0.0, $answer ?? 28));

        return Create::rejectionFor(new ConnectException('No answer.', $request));
    }

    /** How often an address was opened. */
    public function count(string $url): int
    {
        return count(array_filter($this->requests, static fn(array $request): bool => $request['url'] === $url));
    }

    public static function moved(string $url, int $status = 301): Response
    {
        return new Response($status, ['Location' => $url]);
    }

    private function own(string $url): Response
    {
        $place = Addresses::within($url);
        if ($place === null) {
            return new Response(200, ['Content-Type' => 'text/html'], '<title>Elsewhere</title>');
        }
        $plugin = Plugin::getInstance();
        $path = '/' . trim((string)parse_url($url, PHP_URL_PATH), '/');
        if ($path === '/robots.txt') {
            return new Response(200, ['Content-Type' => 'text/plain'], $plugin->getRootFiles()->robots($place['site']));
        }
        if ($path === '/sitemap.xml') {
            return new Response(200, ['Content-Type' => 'application/xml'], '<?xml-stylesheet href="/sitemap.css"?><sitemapindex/>');
        }
        $uri = trim($place['path'], '/');
        $element = Craft::$app->getElements()->getElementByUri($uri === '' ? Element::HOMEPAGE_URI : $uri, $place['site']->id, true);
        if ($element === null) {
            $redirect = $plugin->getRedirects()->resolve($place['site'], $place['path'], (string)($place['query'] ?? ''));

            return $redirect !== null && $redirect['url'] !== null ? self::moved($redirect['url'], $redirect['status']) : new Response(404, ['Content-Type' => 'text/html'], 'Not found');
        }
        $changes = ($this->pages[$path] ?? []) + ['head' => '', 'main' => self::LONG, 'around' => '', 'without' => ''];
        $head = $plugin->getHead()->html($plugin->getPages()->forElement($element));
        if ($changes['without'] !== '') {
            $head = (string)preg_replace($changes['without'], '', $head);
        }

        return new Response(200, ['Content-Type' => 'text/html; charset=UTF-8'], "<!doctype html><html><head>$head$changes[head]</head><body><nav><a href=\"/\">Home</a></nav><main><h1>$element->title</h1>$changes[main]</main>$changes[around]</body></html>");
    }
}
