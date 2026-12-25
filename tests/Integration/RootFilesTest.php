<?php

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\RobotsTxt;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\RootFiles;
use wedevstudios\quickseo\tests\Support\FakeWeb;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\Web;

function rootFiles(): RootFiles
{
    return Plugin::getInstance()->getRootFiles();
}

beforeEach(function() {
    Plugin::getInstance()->getSettings()->productionEnvironments = ['test'];
});

afterEach(function() {
    $fresh = new Settings();
    foreach (['sitemap', 'robotsTxt', 'productionEnvironments'] as $name) {
        Plugin::getInstance()->getSettings()->$name = $fresh->$name;
    }
});

it('lets everyone in and says where the sitemap is', function() {
    expect(rootFiles()->robots(siteOf()))->toBe("User-agent: *\nDisallow:\n\nSitemap: https://test.example.test/sitemap.xml\n")
        ->and(rootFiles()->robots(siteOf(SeedProject::SITE_DE)))->toBe(rootFiles()->robots(siteOf()))
        ->and(rootFiles()->robots(siteOf(SeedProject::SITE_UK)))->toContain('Sitemap: https://uk.example.test/sitemap.xml');

    Plugin::getInstance()->getSettings()->sitemap = false;
    expect(rootFiles()->robots(siteOf()))->toBe("User-agent: *\nDisallow:\n");
});

it('uses the rules of the host’s first site', function() {
    setDefaults('site', null, ['robotsTxt' => "User-agent: *\r\nDisallow: /search\nSitemap: https://test.example.test/sitemap.xml"], siteOf()->uid);
    // Rules on a site in a folder would never be read.
    setDefaults('site', null, ['robotsTxt' => "User-agent: *\nDisallow: /"], siteOf(SeedProject::SITE_DE)->uid);

    expect(rootFiles()->robots(siteOf()))->toBe("User-agent: *\nDisallow: /search\nSitemap: https://test.example.test/sitemap.xml\n")
        ->and(rootFiles()->robots(siteOf(SeedProject::SITE_DE)))->toContain('Disallow: /search')
        ->and(rootFiles()->robots(siteOf(SeedProject::SITE_UK)))->toStartWith("User-agent: *\nDisallow:\n");
});

it('lets search engines read “noindex” on a copy, and keeps everyone else out', function() {
    Plugin::getInstance()->getSettings()->productionEnvironments = ['live'];
    setDefaults('site', null, ['robotsTxt' => "User-agent: Googlebot\nDisallow: /"], siteOf()->uid);
    $text = rootFiles()->robots(siteOf());

    expect(RobotsTxt::allows($text, 'Googlebot', '/a'))->toBeTrue()
        ->and(RobotsTxt::allows($text, 'Bingbot', '/a'))->toBeTrue()
        ->and(RobotsTxt::allows($text, 'GPTBot', '/a'))->toBeFalse()
        ->and($text)->not->toContain('Sitemap:');
});

it('adds to security.txt what it has to say', function() {
    expect(rootFiles()->security(siteOf()))->toBeNull()
        ->and(rootFiles()->ads(siteOf()))->toBeNull();
    setDefaults('site', null, ['securityTxt' => 'Contact: mailto:security@example.test', 'adsTxt' => 'google.com, pub-1, DIRECT'], siteOf()->uid);
    $text = rootFiles()->security(siteOf());
    preg_match('/^Expires: (\S+)$/m', $text, $match);

    expect($text)->toContain('Contact: mailto:security@example.test')
        ->toContain('Canonical: https://test.example.test/.well-known/security.txt')
        ->and(strtotime($match[1]))->toBeGreaterThan(strtotime('+5 months'))->toBeLessThan(strtotime('+1 year'))
        ->and(rootFiles()->ads(siteOf()))->toBe("google.com, pub-1, DIRECT\n");

    setDefaults('site', null, ['securityTxt' => "Contact: https://example.test/\nExpires: 2030-01-01T00:00:00Z"], siteOf()->uid);
    expect(substr_count(rootFiles()->security(siteOf()), 'Expires:'))->toBe(1);
});

it('says what’s wrong with what somebody typed', function() {
    expect(rootFiles()->problems([]))->toBe([])
        ->and(rootFiles()->problems(['robotsTxt' => "User-agent: *\nDisallow: /a", 'adsTxt' => "# mine\ngoogle.com, pub-1, DIRECT, f08\nOWNERDOMAIN=example.test", 'securityTxt' => 'Contact: mailto:a@example.test']))->toBe([])
        ->and(array_keys(rootFiles()->problems(['robotsTxt' => 'Hello', 'adsTxt' => 'google.com DIRECT', 'securityTxt' => 'mail me'])))->toBe(['robotsTxt', 'adsTxt', 'securityTxt']);
});

it('says which line no crawler understands', function(string $rules, ?string $problem) {
    expect(RobotsTxt::problem($rules) !== null)->toBe($problem !== null);
    if ($problem !== null) {
        expect(RobotsTxt::problem($rules))->toContain($problem);
    }
})->with([
    ['', null],
    ["# Hello\n\nUser-agent: *\nDisallow: /a # why\nSitemap: https://a.test/s.xml", null],
    ["User-agent: GPTBot\nContent-Signal: ai-train=no\nContent-Usage: train-ai=n\nDisallow: /", null],
    ["Sitemap: https://a.test/s.xml", null],
    ["User-agent: *\nDisalow: /", 'Line 2'],
    ['<b>', 'Line 1'],
    ["\nDisallow: /", 'Line 2'],
]);

it('notices when crawlers get something else', function(Response $robots, Response $sitemap, ?string $robotsProblem, ?string $sitemapProblem) {
    Compat::$httpHandler = new MockHandler([$robots, $sitemap]);
    // The Craft 6 site has a robots.txt of its own in its web folder.
    $webroot = Craft::getAlias('@webroot');
    Craft::setAlias('@webroot', '/nowhere');
    $problems = rootFiles()->check(siteOf());
    Craft::setAlias('@webroot', $webroot);

    foreach (['robots' => $robotsProblem, 'sitemap' => $sitemapProblem] as $file => $problem) {
        if ($problem === null) {
            expect($problems[$file])->toBeNull();
        } else {
            expect($problems[$file])->toContain($problem);
        }
    }
})->with(function() {
    $good = "User-agent: *\nDisallow:\n\nSitemap: https://test.example.test/sitemap.xml\n";
    $xml = '<?xml version="1.0"?><?xml-stylesheet type="text/css" href="https://test.example.test/sitemap.css"?><sitemapindex/>';

    return [
        'all well' => [new Response(200, [], $good), new Response(200, [], $xml), null, null],
        'the server answers' => [new Response(404), new Response(200, [], $xml), 'status 404', null],
        'everything closed' => [new Response(200, [], "User-agent: *\nDisallow: /"), new Response(200, [], $xml), 'keeps Google out', null],
        'other rules' => [new Response(200, [], "User-agent: *\nDisallow:"), new Response(500), 'without the line', 'status 500'],
        'another sitemap' => [new Response(200, [], $good), new Response(200, [], '<urlset/>'), null, 'Something else answers'],
    ];
});

it('goes where a file has moved to, but never to another host', function(string $target, array $asked) {
    $web = Compat::$httpHandler = new FakeWeb();
    $web->answers = [
        'https://test.example.test/robots.txt' => new Response(301, ['Location' => $target]),
        'https://uk.example.test/robots.txt' => new Response(200, [], "User-agent: *\nDisallow: /"),
        'http://169.254.169.254/latest' => new Response(200, [], 'secret'),
    ];
    Plugin::getInstance()->getSettings()->sitemap = false;
    rootFiles()->check(siteOf());
    expect($web->log)->toBe(array_map(static fn(string $url): string => "GET $url", $asked));
})->with([
    'another site here' => ['https://uk.example.test/robots.txt', ['https://test.example.test/robots.txt', 'https://uk.example.test/robots.txt']],
    'elsewhere' => ['https://example.com/robots.txt', ['https://test.example.test/robots.txt']],
    'the server’s own network' => ['http://169.254.169.254/latest', ['https://test.example.test/robots.txt']],
    'round in circles' => ['/robots.txt', array_fill(0, 4, 'https://test.example.test/robots.txt')],
]);

it('serves the files at the root of a host', function() {
    $this->withoutTransaction();
    expect(Web::get('https://test.example.test/ads.txt')->getStatusCode())->toBe(404);
    try {
        setDefaults('site', null, ['robotsTxt' => "User-agent: *\nDisallow: /search", 'securityTxt' => 'Contact: mailto:a@example.test', 'adsTxt' => 'google.com, pub-1, DIRECT'], siteOf()->uid);
        $robots = Web::get('https://test.example.test/robots.txt');

        expect($robots->getHeaderLine('Content-Type'))->toBe('text/plain; charset=utf-8')
            ->and((string)$robots->getBody())->toBe("User-agent: *\nDisallow: /search\n\nSitemap: https://test.example.test/sitemap.xml\n")
            ->and((string)Web::get('https://test.example.test/robots.txt', environment: 'staging')->getBody())->toContain('This isn')
            ->and((string)Web::get('https://test.example.test/ads.txt')->getBody())->toBe("google.com, pub-1, DIRECT\n")
            ->and((string)Web::get('https://test.example.test/.well-known/security.txt')->getBody())->toContain('Expires: ')
            ->and(Web::get('https://test.example.test/security.txt')->getStatusCode())->toBe(200)
            ->and(Web::get('https://uk.example.test/ads.txt')->getStatusCode())->toBe(404);
    } finally {
        setDefaults('site', null, [], siteOf()->uid);
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    }
});
