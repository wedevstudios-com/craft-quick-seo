<?php

use craft\db\Query;
use craft\helpers\Db;
use GuzzleHttp\Psr7\Response;
use wedevstudios\quickseo\audit\Answer;
use wedevstudios\quickseo\audit\Probe;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\PublicHosts;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\LinkChecks;
use wedevstudios\quickseo\services\Links;
use wedevstudios\quickseo\tests\Support\FakeWeb;
use wedevstudios\quickseo\tests\Support\SeedProject;

/** Audits a site with one page that has some links. */
function auditLinks(array $links, array $answers): FakeWeb
{
    goodPage('Saddles', 'saddles');
    indexAll();
    $web = goodWeb();
    $web->pages['/saddles']['around'] = implode('', array_map(static fn(string $url): string => "<a href=\"$url\">Link</a>", $links));
    $web->answers = $answers;
    audit();

    return $web;
}

/** @return array{state: string, status: ?int, problem: ?string, target: ?string} What's known about an address */
function addressOf(string $url): array
{
    return (new Query())->select(['state', 'status', 'problem', 'target'])->from(Table::ADDRESSES)->where(['forSiteId' => SeedProject::siteId('default'), 'url' => $url])->one() ?: [];
}

/** Makes what was checked look like it was some days ago. */
function daysAgo(int $days): void
{
    Db::update(Table::ADDRESSES, ['dateChecked' => Db::prepareDateForDb(new DateTime("-$days days"))], [], [], false);
}

beforeEach(function() {
    onlyGoodPages();
});

afterEach(function() {
    PublicHosts::$resolver = null;
});

it('tells broken links from those it can’t check', function(Answer $answer, int $fails, string $state) {
    expect(LinkChecks::judge($answer, $fails)[0])->toBe($state);
})->with([
    'fine' => [new Answer('https://a.example/', 200), 0, Links::FINE],
    'moved for good' => [new Answer('https://a.example/b', 200, null, [['status' => 301, 'url' => 'https://a.example/b']]), 0, Links::MOVED],
    'moved for now' => [new Answer('https://a.example/b', 200, null, [['status' => 302, 'url' => 'https://a.example/b']]), 0, Links::FINE],
    'missing' => [new Answer('https://a.example/', 404), 0, Links::BROKEN],
    'gone' => [new Answer('https://a.example/', 410), 0, Links::BROKEN],
    'signing in' => [new Answer('https://a.example/', 401), 5, Links::UNSURE],
    'no access' => [new Answer('https://a.example/', 403), 5, Links::UNSURE],
    'too many requests' => [new Answer('https://a.example/', 429), 5, Links::UNSURE],
    'turned away' => [new Answer('https://a.example/', 999), 5, Links::UNSURE],
    'an error once' => [new Answer('https://a.example/', 503), 0, Links::UNSURE],
    'an error three times' => [new Answer('https://a.example/', 503), 2, Links::BROKEN],
    'silent once' => [new Answer('https://a.example/', null, Answer::NO_ANSWER), 0, Links::UNSURE],
    'silent three times' => [new Answer('https://a.example/', null, Answer::NO_ANSWER), 2, Links::BROKEN],
    'an unknown host' => [new Answer('https://a.example/', null, Answer::UNKNOWN_HOST), 0, Links::UNSURE],
    'an unknown host again' => [new Answer('https://a.example/', null, Answer::UNKNOWN_HOST), 1, Links::BROKEN],
    'private' => [new Answer('https://a.example/', null, Answer::PRIVATE), 9, Links::UNSURE],
]);

it('never opens a private address, not even after a redirect', function() {
    PublicHosts::$resolver = null;
    $links = ['http://127.0.0.1/admin', 'http://169.254.169.254/latest/meta-data/', 'http://localhost:9200/', 'https://inside.example/', 'https://trap.example/', 'https://chain.example/'];
    goodPage('Saddles', 'saddles');
    indexAll();
    $web = goodWeb();
    PublicHosts::$resolver = static fn(string $host): array => [$host === 'inside.example' ? '10.0.0.8' : '93.184.215.14'];
    $web->pages['/saddles']['around'] = implode('', array_map(static fn(string $url): string => "<a href=\"$url\">Link</a>", $links));
    $web->answers = [
        'https://trap.example/' => FakeWeb::moved('http://169.254.169.254/latest/meta-data/'),
        'https://chain.example/' => FakeWeb::moved('https://next.example/', 302),
        'https://next.example/' => FakeWeb::moved('https://inside.example/secret', 302),
    ];
    audit();
    $hosts = array_unique(array_map(static fn(array $request): string => (string)parse_url($request['url'], PHP_URL_HOST), $web->requests));

    expect(array_values(array_diff($hosts, ['test.example.test'])))->toEqualCanonicalizing(['trap.example', 'chain.example', 'next.example']);
    foreach ($links as $url) {
        expect(addressOf($url))->toMatchArray(['state' => Links::UNSURE, 'problem' => Answer::PRIVATE]);
    }
    expect(auditFindings())->toBe([]);
});

it('connects to the address it checked, not to what the DNS says later', function() {
    $web = auditLinks(['https://elsewhere.example/a'], []);
    $request = array_values(array_filter($web->requests, static fn(array $request): bool => $request['url'] === 'https://elsewhere.example/a'))[0];

    expect($request['options']['curl'][CURLOPT_RESOLVE])->toBe(['elsewhere.example:443:93.184.215.14'])
        ->and($request['options']['allow_redirects'])->toBeFalse()
        ->and($request['method'])->toBe('HEAD')
        // Nothing about this site or who's signed in goes along.
        ->and(array_diff(array_keys($request['headers']), ['Host', 'Accept', 'User-Agent']))->toBe([]);
});

it('asks for the whole page when a website doesn’t answer for its headers', function() {
    goodWeb();
    $web = new FakeWeb();
    wedevstudios\quickseo\helpers\Compat::$httpHandler = static function($request, array $options) use ($web) {
        $web($request, $options);

        return GuzzleHttp\Promise\Create::promiseFor(new Response($request->getMethod() === 'HEAD' ? 405 : 200));
    };

    expect((new Probe([]))->open(['https://elsewhere.example/'])[0]->status)->toBe(200)
        ->and($web->log)->toBe(['HEAD https://elsewhere.example/', 'GET https://elsewhere.example/']);
});

it('opens links that were fine again after some days, and the others each time', function() {
    $links = ['https://fine.example/', 'https://gone.example/', 'https://closed.example/'];
    $web = auditLinks($links, ['https://gone.example/' => new Response(404), 'https://closed.example/' => new Response(403)]);
    $asked = static fn(): array => array_map(static fn(string $url): int => count(array_filter($web->log, static fn(string $line): bool => $line === "HEAD $url")), $links);
    expect($asked())->toBe([1, 1, 1]);

    daysAgo(2);
    audit();
    expect($asked())->toBe([1, 2, 2]);
    daysAgo(7);
    audit();
    expect($asked())->toBe([2, 3, 3]);

    // It's back.
    unset($web->answers['https://gone.example/']);
    daysAgo(2);
    audit();
    expect(addressOf('https://gone.example/')['state'])->toBe(Links::FINE)
        ->and(auditFindings())->toBe([]);
});

it('gives a website that doesn’t answer three chances', function() {
    auditLinks(['https://silent.example/'], ['https://silent.example/' => null]);
    expect(auditFindings())->toBe([]);
    daysAgo(2);
    audit();
    expect(auditFindings())->toBe([]);
    daysAgo(2);
    audit();
    expect(auditFindings())->toBe(['broken-link' => ['Saddles']])
        ->and(auditFinding('broken-link')['data'])->toMatchArray(['problem' => Answer::NO_ANSWER]);
});

it('leaves other websites alone when that’s off', function() {
    Plugin::getInstance()->getSettings()->checkLinks = false;
    $web = auditLinks(['https://elsewhere.example/a'], []);

    expect(array_filter($web->log, static fn(string $line): bool => str_contains($line, 'elsewhere')))->toBe([])
        ->and(Plugin::getInstance()->getLinkChecks()->counts(SeedProject::siteId('default')))->toMatchArray(['total' => 1, 'unchecked' => 1]);
});

it('asks one host for one page at a time, with a pause', function() {
    $times = [];
    $links = ['https://slow.example/1', 'https://slow.example/2', 'https://other.example/1'];
    goodPage('Saddles', 'saddles');
    indexAll();
    $web = goodWeb();
    $web->pages['/saddles']['around'] = implode('', array_map(static fn(string $url): string => "<a href=\"$url\">Link</a>", $links));
    wedevstudios\quickseo\helpers\Compat::$httpHandler = static function($request, array $options) use ($web, &$times) {
        $times[(string)$request->getUri()] ??= microtime(true);

        return $web($request, $options);
    };
    audit();

    expect(abs($times['https://slow.example/2'] - $times['https://slow.example/1']))->toBeGreaterThan(0.9)
        ->and(abs($times['https://other.example/1'] - min($times['https://slow.example/1'], $times['https://slow.example/2'])))->toBeLessThan(0.9);
});

it('uses what another site of this install found out today', function() {
    $web = auditLinks(['https://gone.example/'], ['https://gone.example/' => new Response(404)]);
    $web->pages['/']['around'] .= '<a href="https://gone.example/">Link</a>';
    $web->pages['/de']['around'] = '<a href="https://gone.example/">Link</a>';
    audit('qsDe');
    $asked = count(array_filter($web->log, static fn(string $line): bool => str_contains($line, 'gone.example')));

    // For its headers and then the page, once.
    expect($asked)->toBe(2)
        ->and(auditFindings('qsDe'))->toHaveKey('broken-link');
});
