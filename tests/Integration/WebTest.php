<?php

use wedevstudios\quickseo\helpers\HeadHtml;
use wedevstudios\quickseo\tests\Support\CraftApp;
use wedevstudios\quickseo\tests\Support\Web;

/**
 * A page's tags as text for comparing, without what differs between Craft 5 and 6 or from one run to the next:
 * where an image transform is stored, dates and IDs.
 */
function headOf(string $url): string
{
    $html = (string)Web::get($url)->getBody();
    preg_match('/<head>\s*(.*?)\s*<\/head>/s', $html, $match);

    return preg_replace([
        '#(qs-images/)[^"]*/([a-z]+\.jpg)[^"]*#',
        '/"(date\w+)":"[^"]*"/',
        '/variant=\d+/',
        '/"productGroupID":"\d+"/',
    ], ['$1…/$2', '"$1":"…"', 'variant=…', '"productGroupID":"…"'], $match[1] ?? $html) . "\n";
}

it('sends the expected head for every kind of page', function(string $name, string $url) {
    $this->withoutTransaction();
    if (CraftApp::isCraft6()) {
        $url = preg_replace('#/p(\d+)$#', '?page=$1', $url);
    }
    $head = headOf($url);
    if (CraftApp::isCraft6()) {
        // Craft 6 writes page numbers and the home page of a site in a folder differently.
        $head = preg_replace(['#\?page=(\d+)#', '#/de(["\#])#'], ['/p$1', '/de/$1'], $head);
    }
    $file = dirname(__DIR__) . "/fixtures/heads/$name.html";
    if (getenv('QS_UPDATE_FIXTURES')) {
        file_put_contents($file, $head);
    }

    expect($head)->toBe(file_get_contents($file));
})->with([
    ['home', 'https://test.example.test/'],
    ['home-german', 'https://test.example.test/de/'],
    ['about', 'https://test.example.test/about'],
    ['about-german', 'https://test.example.test/de/ueber-uns'],
    ['about-uk', 'https://uk.example.test/about'],
    ['team', 'https://test.example.test/about/team'],
    ['chapter', 'https://test.example.test/about/getting-started'],
    ['news-page-2', 'https://test.example.test/news/p2'],
    ['article', 'https://test.example.test/news/spring-launch'],
    ['event', 'https://test.example.test/news/open-day'],
]);

it('sends the expected head for categories and products', function(string $name, string $url) {
    $this->withoutTransaction();
    $file = dirname(__DIR__) . "/fixtures/heads/$name.html";
    $head = headOf($url);
    if (getenv('QS_UPDATE_FIXTURES')) {
        file_put_contents($file, $head);
    }
    expect($head)->toBe(file_get_contents($file));
})->with([
    ['category', 'https://test.example.test/topics/news'],
    ['product', 'https://test.example.test/shop/cycling-shirt'],
])->skip(fn() => CraftApp::isCraft6(), 'Craft 6 has neither yet');

it('keeps a staging site out of search', function() {
    $this->withoutTransaction();
    $response = Web::get('https://test.example.test/about', environment: 'staging');

    expect($response->getHeaderLine('X-Robots-Tag'))->toContain('noindex')
        ->and(HeadHtml::in((string)$response->getBody())->attributeOf('meta', 'name', 'robots', 'content'))->toBe('noindex, nofollow')
        ->and(Web::get('https://test.example.test/about')->hasHeader('X-Robots-Tag'))->toBeFalse();
});

it('answers with JSON only when the settings allow it', function() {
    $this->withoutTransaction();
    $url = 'https://test.example.test/actions/quick-seo/head/show?uri=about';
    expect(Web::get($url)->getStatusCode())->toBe(404);

    $path = 'plugins.quick-seo.settings.jsonEndpoint';
    Craft::$app->getProjectConfig()->set($path, true);
    try {
        $response = Web::get($url);
        $data = json_decode((string)$response->getBody(), true);
        expect($response->getStatusCode())->toBe(200)
            ->and($data['title'])->toBe('About us – Quick SEO Tests')
            ->and(HeadHtml::in((string)Web::get('https://test.example.test/about')->getBody())->attributeOf('meta', 'name', 'robots', 'content'))->toBe($data['robots'])
            ->and(json_decode((string)Web::get("$url&site=qsUk")->getBody(), true)['canonical'])->toBe('https://uk.example.test/about')
            ->and(Web::get('https://test.example.test/actions/quick-seo/head/show?uri=nope')->getStatusCode())->toBe(404)
            ->and(Web::get("$url&site=nope")->getStatusCode())->toBe(404);
    } finally {
        Craft::$app->getProjectConfig()->remove($path);
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    }
});
