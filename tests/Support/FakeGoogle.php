<?php

namespace wedevstudios\quickseo\tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * Stands in for Google's APIs, with answers in the formats of their documentation, and for the connection service of
 * WeDevStudios. That one checks signatures as the real one does.
 */
final class FakeGoogle
{
    public const PROPERTY = 'https://test.example.test/';
    public const SERVICE = 'https://connect.wedevstudios.com';

    /** @var string[] */
    public array $log = [];

    /** @var array<int, array{url: string, body: array<string, mixed>}> */
    public array $requests = [];

    /** @var Response[] Answers for the next API requests, instead of the usual ones */
    public array $next = [];

    /** @var string[] */
    public array $properties = [self::PROPERTY, 'sc-domain:example.test', 'http://other.example.test/'];

    /** @var string[] What Google lists without giving any figures */
    public array $unverified = ['https://nobody.example.test/'];

    /** Whether somebody took back the access in the Google account */
    public bool $isRevoked = false;

    /** How often the service gave access. */
    public int $tokens = 0;

    /** @var array<string, array<Response|callable(): Response>> Answers of the service for the next requests of a kind, instead of the usual ones */
    public array $service = [];

    /** Seconds the site's clock is behind. */
    public int $isBehind = 0;

    /** Whether the service has a new seal, and so gives each site a new key. */
    public bool $hasNewSeal = false;
    public int $inspections = 1800;

    /** @var bool[] The connections that were ended, and whether that was for all sites of the Google account */
    public array $ended = [];

    /** @var array<string, array{int, int, float}> Each page's clicks, times shown and position a day */
    public array $pages = [
        'https://test.example.test/' => [10, 100, 3.0],
        'https://test.example.test/about' => [4, 80, 8.0],
        'https://test.example.test/about#history' => [1, 20, 4.0],
        'https://test.example.test/de/ueber-uns' => [2, 50, 9.0],
    ];

    /** @var array<string, array{int, int, float}> */
    public array $queries = ['northwind cycles' => [6, 30, 1.5], 'fix a flat tire' => [3, 90, 7.0]];

    /** @var array<string, array<string, mixed>> The index's answer for a page */
    public array $index = [];

    /** @var callable(string, string): float How busy a day is for a page or query, 1 being usual */
    public $factor;

    /** Days since Google had final figures, and since when it has any. */
    public int $delay = 3;
    public int $history = 1000;

    public function __construct()
    {
        $this->factor = static fn(string $what, string $day): float => 1.0;
    }

    /**
     * Has the web server's stand-in list the same properties, or the usual ones again with null.
     */
    public static function share(?self $fake): void
    {
        $file = self::shared();
        if ($fake !== null) {
            file_put_contents($file, json_encode([$fake->properties, $fake->unverified]));
        } elseif (is_file($file)) {
            unlink($file);
        }
    }

    /**
     * The web server's stand-in.
     */
    public static function forServer(): self
    {
        $fake = new self();
        if (is_file(self::shared())) {
            [$fake->properties, $fake->unverified] = json_decode((string)file_get_contents(self::shared()), true);
        }

        return $fake;
    }

    private static function shared(): string
    {
        return getenv('QS_TEST_RUN') . '/storage/google.json';
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(RequestInterface $request, array $options = []): PromiseInterface
    {
        return Create::promiseFor($this->answer($request));
    }

    public static function day(int $ago): string
    {
        return (new DateTimeImmutable("today -$ago days", new DateTimeZone('America/Los_Angeles')))->format('Y-m-d');
    }

    private function answer(RequestInterface $request): Response
    {
        $url = (string)$request->getUri();
        $body = (string)$request->getBody();
        $this->log[] = $request->getMethod() . ' ' . $url;
        $json = json_decode($body, true) ?? [];
        $this->requests[] = ['url' => $url, 'body' => $json];
        if (str_starts_with($url, self::SERVICE . '/v1/')) {
            return $this->serve($request, substr($url, strlen(self::SERVICE . '/v1/')), $json);
        }
        if (!str_ends_with($request->getUri()->getHost(), '.googleapis.com')) {
            throw new RuntimeException("A test tried to open $url.");
        }
        if ($this->next !== []) {
            return array_shift($this->next);
        }
        if ($this->isRevoked || !preg_match('/^Bearer access-\d+$/', $request->getHeaderLine('Authorization'))) {
            return self::error(401, 'UNAUTHENTICATED', 'authError');
        }
        if (str_ends_with($url, '/v3/sites')) {
            return self::json(['siteEntry' => [
                ...array_map(static fn(string $property): array => ['siteUrl' => $property, 'permissionLevel' => 'siteOwner'], $this->properties),
                ...array_map(static fn(string $property): array => ['siteUrl' => $property, 'permissionLevel' => 'siteUnverifiedUser'], $this->unverified),
                ['siteUrl' => 'sc-creator-profile:tiktok.com/user/xyz', 'permissionLevel' => 'siteOwner'],
            ]]);
        }
        if (str_ends_with($url, 'index:inspect')) {
            return self::json(['inspectionResult' => [
                'inspectionResultLink' => 'https://search.google.com/search-console/inspect?resource_id=x',
                'indexStatusResult' => $this->index[$json['inspectionUrl']] ?? self::indexed($json['inspectionUrl']),
                'mobileUsabilityResult' => ['verdict' => 'VERDICT_UNSPECIFIED'],
            ]]);
        }
        if (str_ends_with($url, '/sitemaps')) {
            return self::json(['sitemap' => [['path' => 'https://test.example.test/sitemap.xml', 'lastSubmitted' => '2026-12-01T10:00:00.123Z', 'isPending' => false, 'isSitemapsIndex' => true, 'lastDownloaded' => '2026-12-20T10:00:00.123Z', 'warnings' => '1', 'errors' => '0']]]);
        }
        return $this->figures($json);
    }

    /**
     * The connection service. A key has the site's secret in it, as the real one does, only that anybody could read it.
     *
     * @param array<string, mixed> $values
     */
    private function serve(RequestInterface $request, string $what, array $values): Response
    {
        if (!preg_match('/^\d+\./', $request->getHeaderLine('X-Quick-SEO-Version'))) {
            return self::refuse('version', 426);
        }
        if (($this->service[$what] ?? []) !== []) {
            $answer = array_shift($this->service[$what]);

            return $answer instanceof Response ? $answer : $answer();
        }
        $isHex = static fn(mixed $value): bool => is_string($value) && preg_match('/^[0-9a-f]{64}$/', $value) === 1;
        if ($what === 'redeem') {
            return $values['code'] === 'good' && $isHex($values['proof']) && $isHex($values['secret'])
                ? self::json(['key' => self::seal($values['secret'], 1)])
                : self::refuse('code', 400);
        }
        [, $seal, $secret] = explode('-', $values['key']);
        $time = $request->getHeaderLine('X-Quick-SEO-Time');
        $signature = hash_hmac('sha256', "POST\n/v1/$what\n$time\n" . hash('sha256', (string)$request->getBody()), (string)hex2bin($secret));
        if (!hash_equals($signature, $request->getHeaderLine('X-Quick-SEO-Signature'))) {
            return self::refuse('signature', 401);
        }
        if (abs(time() + $this->isBehind - (int)$time) > 300) {
            return self::json(['error' => 'clock', 'time' => time() + $this->isBehind], 401);
        }
        if ($what === 'disconnect') {
            $this->ended[] = $values['everywhere'];

            return self::json(['revoked' => $values['everywhere'] ? true : null]);
        }
        if ($this->ended !== []) {
            return self::refuse('blocked', 403);
        }
        if ($this->isRevoked) {
            return self::refuse('ended', 403);
        }
        if ($what === 'speed') {
            return self::json(['lighthouseResult' => ['categories' => ['performance' => ['score' => 0.9]]]]);
        }
        $this->tokens++;

        return self::json(['access' => "access-$this->tokens", 'seconds' => 3599, 'inspections' => $this->inspections] + ($this->hasNewSeal && $seal === '1' ? ['key' => self::seal($secret, 2)] : []));
    }

    private static function seal(string $secret, int $seal): string
    {
        return "sealed-$seal-$secret";
    }

    /** What the service says when it doesn't do something. */
    public static function refuse(string $reason, int $status): Response
    {
        return self::json(['error' => $reason], $status);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function figures(array $query): Response
    {
        $dimension = $query['dimensions'][0];
        $sums = [];
        for ($ago = $this->delay; $ago <= $this->history; $ago++) {
            $day = self::day($ago);
            if ($day < $query['startDate'] || $day > $query['endDate']) {
                continue;
            }
            foreach ($dimension === 'query' ? $this->queries : $this->pages as $what => [$clicks, $impressions, $position]) {
                if ($dimension !== 'query' && !self::passes($what, $query)) {
                    continue;
                }
                $factor = ($this->factor)($what, $day) * (isset($query['scope']) ? 0.1 : 1);
                $key = $dimension === 'date' ? $day : $what;
                $sums[$key] ??= [0, 0, 0];
                $sums[$key][0] += round($clicks * $factor);
                $sums[$key][1] += round($impressions * $factor);
                $sums[$key][2] += $position * round($impressions * $factor);
            }
        }
        $rows = [];
        foreach ($sums as $key => [$clicks, $impressions, $positions]) {
            if ($impressions > 0) {
                $rows[] = ['keys' => [$key], 'clicks' => $clicks, 'impressions' => $impressions, 'ctr' => $clicks / $impressions] + (isset($query['scope']) ? [] : ['position' => $positions / $impressions]);
            }
        }
        usort($rows, static fn(array $a, array $b): int => $dimension === 'date' ? $a['keys'] <=> $b['keys'] : $b['clicks'] <=> $a['clicks']);

        return self::json(($rows !== [] ? ['rows' => array_slice($rows, 0, $query['rowLimit'] ?? 1000)] : []) + ['responseAggregationType' => 'byProperty']);
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function passes(string $page, array $query): bool
    {
        foreach ($query['dimensionFilterGroups'][0]['filters'] ?? [] as $filter) {
            $matches = match ($filter['operator']) {
                'includingRegex' => (bool)preg_match('~' . $filter['expression'] . '~', $page),
                'excludingRegex' => !preg_match('~' . $filter['expression'] . '~', $page),
                'equals' => $page === $filter['expression'],
            };
            if (!$matches) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public static function indexed(string $url): array
    {
        return ['verdict' => 'PASS', 'coverageState' => 'Submitted and indexed', 'robotsTxtState' => 'ALLOWED', 'indexingState' => 'INDEXING_ALLOWED', 'lastCrawlTime' => '2026-12-18T06:12:23.123456789Z', 'pageFetchState' => 'SUCCESSFUL', 'googleCanonical' => $url, 'userCanonical' => $url, 'crawledAs' => 'MOBILE'];
    }

    /**
     * @return array<string, mixed>
     */
    public static function unindexed(string $coverage, string $fetch = 'PAGE_FETCH_STATE_UNSPECIFIED', string $indexing = 'INDEXING_STATE_UNSPECIFIED', string $robots = 'ROBOTS_TXT_STATE_UNSPECIFIED'): array
    {
        return ['verdict' => 'NEUTRAL', 'coverageState' => $coverage, 'robotsTxtState' => $robots, 'indexingState' => $indexing, 'pageFetchState' => $fetch];
    }

    public static function error(int $status, string $name, string $reason): Response
    {
        return self::json(['error' => ['code' => $status, 'message' => "Problem: $reason", 'status' => $name, 'errors' => [['message' => "Problem: $reason", 'domain' => 'usageLimits', 'reason' => $reason]]]], $status);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function json(array $data, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string)json_encode($data));
    }
}
