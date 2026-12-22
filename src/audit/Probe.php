<?php

namespace wedevstudios\quickseo\audit;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Pool;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\RequestOptions;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\PublicHosts;
use wedevstudios\quickseo\helpers\Urls;

/**
 * Opens several addresses at a time, as a visitor who isn't signed in would.
 *
 * The install's own pages are read. Other websites are only asked whether they have the page, and every step on the way
 * there has to be on the public internet.
 */
final class Probe
{
    private const REDIRECTS = 5;
    private const MAX_BYTES = 4000000;
    private const TIMEOUT = 15;
    private const TIMEOUT_ELSEWHERE = 8;

    /** Some servers don't know HEAD, or answer it with something else than GET. */
    private const AGENT = 'Mozilla/5.0 (compatible; QuickSeoAudit/1.0)';

    private const HEADERS = ['Content-Type', 'X-Robots-Tag', 'Location'];

    /** What cURL calls it when nobody answers: no proxy, no such host, no connection, no answer in time. */
    private const LOST = [5, self::UNKNOWN_HOST, 7, 28];
    private const UNKNOWN_HOST = 6;
    private const SECURITY = [35, 51, 53, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];

    private readonly Client $client;

    /**
     * What happened to each request. Guzzle's exceptions say that differently in each version.
     *
     * @var array<array-key, array{response?: ResponseInterface, error?: int}>
     */
    private array $notes = [];

    /**
     * @param string[] $ownHosts The hosts of the install's sites, with their ports when these aren't the usual ones
     */
    public function __construct(private readonly array $ownHosts, private readonly int $concurrency = 3)
    {
        $this->client = Compat::httpClient();
    }

    public function isOwn(string $url): bool
    {
        $parts = parse_url($url) ?: [];

        return in_array(strtolower($parts['host'] ?? '') . (isset($parts['port']) ? ":{$parts['port']}" : ''), $this->ownHosts, true);
    }

    /**
     * @param array<array-key, string> $urls
     * @param bool $follows Whether to go on where an address redirects to
     * @return array<array-key, Answer> With the same keys
     */
    public function open(array $urls, bool $follows = true): array
    {
        $answers = [];
        $open = array_map(static fn(string $url): array => ['url' => $url, 'method' => null, 'steps' => []], $urls);
        while ($open !== []) {
            $requests = [];
            foreach ($open as $key => $state) {
                $isOwn = $this->isOwn($state['url']);
                $addresses = $isOwn ? [] : PublicHosts::resolve($state['url']);
                if (!$isOwn && ($addresses === null || $addresses === [])) {
                    $answers[$key] = new Answer($state['url'], null, $addresses === null ? Answer::PRIVATE : Answer::UNKNOWN_HOST, $state['steps']);
                    continue;
                }
                $open[$key]['method'] = $state['method'] ?? ($isOwn ? 'GET' : 'HEAD');
                $requests[$key] = $this->request($key, $open[$key]['method'], $state['url'], $isOwn, (array)$addresses);
            }
            $results = [];
            $this->notes = [];
            (new Pool($this->client, $requests, [
                'concurrency' => $this->concurrency,
                'fulfilled' => static function(ResponseInterface $response, int|string $key) use (&$results): void {
                    $results[$key] = $response;
                },
                'rejected' => function(mixed $reason, int|string $key) use (&$results): void {
                    // A page that isn't read to its end still answered.
                    $results[$key] = $this->noted($key)['response'] ?? null;
                },
            ]))->promise()->wait();

            $next = [];
            foreach ($results as $key => $result) {
                $state = $open[$key];
                $status = $result?->getStatusCode();
                $error = $this->noted($key)['error'] ?? 0;
                // Asking again in another way doesn't bring back a server that's gone.
                if ($state['method'] === 'HEAD' && ($status === null ? !in_array($error, self::LOST, true) : $status >= 400)) {
                    $next[$key] = ['method' => 'GET'] + $state;
                    continue;
                }
                $url = $result !== null && $status >= 300 && $status < 400 ? self::join($state['url'], $result->getHeaderLine('Location')) : null;
                if ($url !== null) {
                    $state['steps'][] = ['status' => (int)$status, 'url' => $url];
                    if ($follows && count($state['steps']) <= self::REDIRECTS) {
                        $next[$key] = ['url' => $url, 'method' => null, 'steps' => $state['steps']];
                        continue;
                    }
                    if ($follows) {
                        $answers[$key] = new Answer($url, null, Answer::LOOP, $state['steps']);
                        continue;
                    }
                }
                $answers[$key] = $result !== null ? $this->answer($state, $result) : new Answer($state['url'], null, match (true) {
                    $error === self::UNKNOWN_HOST => Answer::UNKNOWN_HOST,
                    in_array($error, self::SECURITY, true) => Answer::SECURITY,
                    default => Answer::NO_ANSWER,
                }, $state['steps']);
            }
            $open = $next;
        }

        return $answers;
    }

    /**
     * Where a link on a page leads, without what's after `#`; null when it isn't to a page or file.
     */
    public static function join(string $base, string $link): ?string
    {
        $link = trim($link);
        if ($link === '' || str_starts_with($link, '#') || (preg_match('/^([a-z][a-z0-9+.-]*):/i', $link, $match) && !in_array(strtolower($match[1]), ['http', 'https'], true))) {
            return null;
        }
        try {
            $uri = UriResolver::resolve(new Uri(Urls::encode($base)), new Uri(Urls::encode($link)))->withFragment('');
        } catch (Throwable) {
            return null;
        }

        return $uri->getHost() !== '' ? (string)($uri->getPath() === '' ? $uri->withPath('/') : $uri) : null;
    }

    /**
     * @return array{response?: ResponseInterface, error?: int}
     */
    private function noted(int|string $key): array
    {
        return $this->notes[$key] ?? [];
    }

    /**
     * @param string[] $addresses
     * @return Closure(): PromiseInterface
     */
    private function request(int|string $key, string $method, string $url, bool $isOwn, array $addresses): Closure
    {
        $options = [
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::TIMEOUT => $isOwn ? self::TIMEOUT : self::TIMEOUT_ELSEWHERE,
            RequestOptions::CONNECT_TIMEOUT => 5,
            RequestOptions::HEADERS => ['Accept' => 'text/html,*/*;q=0.8', 'User-Agent' => self::AGENT],
            'protocols' => ['http', 'https'],
            RequestOptions::ON_STATS => function(TransferStats $stats) use ($key): void {
                $error = $stats->getHandlerErrorData();
                $this->notes[$key]['error'] = is_int($error) ? $error : 0;
            },
            RequestOptions::ON_HEADERS => function(ResponseInterface $response) use ($key, $isOwn): void {
                $isPage = $isOwn && str_contains(strtolower($response->getHeaderLine('Content-Type')), 'html') && (int)$response->getHeaderLine('Content-Length') <= self::MAX_BYTES;
                if (!$isPage) {
                    $this->notes[$key]['response'] = $response;
                    throw new EnoughException();
                }
            },
        ];
        if ($addresses !== []) {
            $host = (string)parse_url($url, PHP_URL_HOST);
            $port = parse_url($url, PHP_URL_PORT) ?: (str_starts_with(strtolower($url), 'https') ? 443 : 80);
            // The connection goes to the addresses that were checked, whatever the DNS says by now.
            $options['curl'] = [CURLOPT_RESOLVE => ["$host:$port:" . implode(',', array_map(static fn(string $ip): string => str_contains($ip, ':') ? "[$ip]" : $ip, $addresses))]];
        }

        return fn(): PromiseInterface => $this->client->requestAsync($method, Urls::encode($url), $options);
    }

    /**
     * @param array{url: string, method: ?string, steps: array<int, array{status: int, url: string}>} $state
     */
    private function answer(array $state, ResponseInterface $response): Answer
    {
        $headers = [];
        foreach (self::HEADERS as $name) {
            if ($response->hasHeader($name)) {
                $headers[$name] = $response->getHeaderLine($name);
            }
        }
        $html = null;
        if ($this->isOwn($state['url']) && str_contains(strtolower($headers['Content-Type'] ?? ''), 'html')) {
            $body = $response->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $html = $body->isReadable() ? $body->read(self::MAX_BYTES) : '';
        }

        return new Answer($state['url'], $response->getStatusCode(), null, $state['steps'], $headers, $html);
    }
}
