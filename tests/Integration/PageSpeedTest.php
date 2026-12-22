<?php

use craft\db\Query;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\PublicHosts;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\PageSpeed;
use wedevstudios\quickseo\tests\Support\SeedProject;

function pageSpeed(): PageSpeed
{
    return Plugin::getInstance()->getPageSpeed();
}

/** What Google says about a page, as in its documentation. */
function speedAnswer(float $score, array $more = []): array
{
    return array_replace_recursive([
        'lighthouseResult' => [
            'finalUrl' => 'https://test.example.test/',
            'categories' => ['performance' => ['score' => $score]],
            'audits' => [
                'largest-contentful-paint' => ['title' => 'Largest Contentful Paint', 'score' => 0.5, 'displayValue' => '3.1 s', 'numericValue' => 3104.5],
                'total-blocking-time' => ['title' => 'Total Blocking Time', 'score' => 0.9, 'numericValue' => 120],
                'cumulative-layout-shift' => ['title' => 'Cumulative Layout Shift', 'score' => 1, 'numericValue' => 0.0123],
                'image-delivery-insight' => ['title' => 'Improve image delivery', 'score' => 0, 'displayValue' => 'Est savings of 210 KiB', 'metricSavings' => ['LCP' => 900, 'FCP' => 0]],
                'render-blocking-insight' => ['title' => 'Render blocking requests', 'score' => 0.5, 'displayValue' => 'Est savings of 300 ms', 'metricSavings' => ['LCP' => 300]],
                'fine' => ['title' => 'Fine', 'score' => 1, 'metricSavings' => ['LCP' => 2000]],
                'nothing' => ['title' => 'Nothing', 'score' => null, 'metricSavings' => ['LCP' => 2000]],
            ],
        ],
        'loadingExperience' => ['metrics' => [
            'LARGEST_CONTENTFUL_PAINT_MS' => ['percentile' => 2300, 'category' => 'FAST'],
            'INTERACTION_TO_NEXT_PAINT' => ['percentile' => 250, 'category' => 'AVERAGE'],
            'CUMULATIVE_LAYOUT_SHIFT_SCORE' => ['percentile' => 27, 'category' => 'SLOW'],
        ]],
    ], $more);
}

/** Has Google answer, and measures all pages. */
function measure(Response ...$answers): array
{
    $requests = [];
    Compat::$httpHandler = static function($request) use (&$requests, &$answers) {
        $requests[] = $request;

        return Create::promiseFor(count($answers) > 1 ? array_shift($answers) : $answers[0]);
    };
    $siteId = SeedProject::siteId('default');
    pageSpeed()->start(siteOf());
    foreach (array_keys(pageSpeed()->of($siteId)['pages'] ?? []) as $i) {
        if (pageSpeed()->isRunning($siteId)) {
            pageSpeed()->step($siteId, $i, 3, false);
        }
    }

    return $requests;
}

beforeEach(function() {
    putenv('QUICK_SEO_PAGESPEED_KEY=a-made-up-key');
    $_SERVER['QUICK_SEO_PAGESPEED_KEY'] = $_ENV['QUICK_SEO_PAGESPEED_KEY'] = 'a-made-up-key';
    PublicHosts::$resolver = static fn(string $host): array => ['93.184.215.14'];
    indexAll();
});

afterEach(function() {
    putenv('QUICK_SEO_PAGESPEED_KEY');
    unset($_SERVER['QUICK_SEO_PAGESPEED_KEY'], $_ENV['QUICK_SEO_PAGESPEED_KEY']);
    PublicHosts::$resolver = null;
});

it('measures the home page and one page of each section', function() {
    $requests = measure(new Response(200, [], json_encode(speedAnswer(0.62))));
    $state = pageSpeed()->of(SeedProject::siteId('default'));
    parse_str($requests[0]->getUri()->getQuery(), $query);

    // Craft 6's seed has a section less.
    $number = min(6, (int)(new Query())->select(['source'])->distinct()->from(Table::PAGES)->where(['siteId' => SeedProject::siteId('default')])->count());
    expect($state['pages'])->toHaveCount($number)
        ->and($state['pages'][0]['url'])->toBe('https://test.example.test/')
        ->and(array_unique(array_column($state['pages'], 'source')))->toHaveCount($number)
        ->and(count($requests))->toBe($number)
        ->and($state['step'])->toBeNull()
        ->and($state['pages'][0]['now'])->toMatchArray([
            'score' => 62,
            'lab' => ['lcp' => 3104.5, 'tbt' => 120, 'cls' => 0.012],
            'field' => ['isSite' => false, 'lcp' => 2300, 'inp' => 250, 'cls' => 0.27],
            'tips' => [['title' => 'Improve image delivery', 'value' => 'Est savings of 210 KiB'], ['title' => 'Render blocking requests', 'value' => 'Est savings of 300 ms']],
        ])
        ->and($query)->toBe(['url' => 'https://test.example.test/', 'strategy' => 'mobile', 'category' => 'performance', 'locale' => siteOf()->language])
        // The key isn't in the address, which could end up in a log.
        ->and((string)$requests[0]->getUri())->not->toContain('made-up')
        ->and($requests[0]->getHeaderLine('X-Goog-Api-Key'))->toBe('a-made-up-key');
});

it('keeps the last result to compare with', function() {
    measure(new Response(200, [], json_encode(speedAnswer(0.62))));
    measure(new Response(200, [], json_encode(speedAnswer(0.91))));
    $page = pageSpeed()->of(SeedProject::siteId('default'))['pages'][0];

    expect([$page['last']['score'], $page['now']['score']])->toBe([62, 91])
        ->and(pageSpeed()->startWhenDue(siteOf()))->toBeFalse();
});

it('copes without figures of real visitors, or with those of the whole site', function() {
    $none = speedAnswer(1.0);
    unset($none['loadingExperience']);
    $site = speedAnswer(1.0, ['loadingExperience' => ['origin_fallback' => true]]);
    measure(new Response(200, [], json_encode($none)), new Response(200, [], json_encode($site)));
    $pages = pageSpeed()->of(SeedProject::siteId('default'))['pages'];

    expect($pages[0]['now'])->toMatchArray(['score' => 100, 'field' => null])
        ->and($pages[1]['now']['field']['isSite'])->toBeTrue();
});

it('says why there’s no result, and stops when the others would fail too', function(Response $answer, string $problem, bool $isForAll) {
    $requests = measure($answer);
    $pages = pageSpeed()->of(SeedProject::siteId('default'))['pages'];

    expect($pages[0]['now']['problem'])->toBe($problem)
        ->and(count($requests))->toBe($isForAll ? 1 : count($pages))
        ->and(PageSpeed::explain($problem))->not->toBe('');
})->with([
    'a wrong key' => [new Response(400, [], '{"error":{"code":400,"message":"API key not valid.","details":[{"reason":"API_KEY_INVALID"}]}}'), PageSpeed::KEY, true],
    'an API that’s off' => [new Response(403, [], '{"error":{"code":403,"details":[{"reason":"SERVICE_DISABLED"}]}}'), PageSpeed::DISABLED, true],
    'too many requests' => [new Response(429, [], '{"error":{"code":429}}'), PageSpeed::QUOTA, true],
    'a page that doesn’t load' => [new Response(500, [], '{"error":{"code":500,"message":"Lighthouse returned error: ERRORED_DOCUMENT_REQUEST."}}'), PageSpeed::PAGE, false],
    'an error in the result' => [new Response(200, [], '{"lighthouseResult":{"runtimeError":{"code":"NO_FCP"},"categories":{"performance":{"score":null}}}}'), PageSpeed::PAGE, false],
    'something else' => [new Response(502, [], '<html>'), PageSpeed::BUSY, false],
]);

it('sends Google nothing without a key, or about a site that isn’t public', function() {
    PublicHosts::$resolver = static fn(string $host): array => ['10.0.0.8'];
    $requests = measure(new Response(200, [], '{}'));
    expect($requests)->toBe([])
        ->and(pageSpeed()->of(SeedProject::siteId('default'))['pages'][0]['now']['problem'])->toBe(PageSpeed::PRIVATE);

    putenv('QUICK_SEO_PAGESPEED_KEY');
    unset($_SERVER['QUICK_SEO_PAGESPEED_KEY'], $_ENV['QUICK_SEO_PAGESPEED_KEY']);
    expect(pageSpeed()->isSetUp())->toBeFalse()
        ->and(pageSpeed()->start(siteOf()))->toBeFalse();
});

it('tells good from bad where Google does', function() {
    expect(PageSpeed::rate('lcp', 2500))->toBe('good')
        ->and(PageSpeed::rate('lcp', 2501))->toBe('warn')
        ->and(PageSpeed::rate('inp', 501))->toBe('bad')
        ->and(PageSpeed::rate('cls', 0.1))->toBe('good')
        ->and(PageSpeed::rate('cls', 0.26))->toBe('bad')
        ->and(array_map(PageSpeed::rateScore(...), [90, 89, 50, 49]))->toBe(['good', 'warn', 'warn', 'bad']);
});
