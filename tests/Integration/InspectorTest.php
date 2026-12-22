<?php

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\tests\Support\SeedSamples;

function inspected(string $path, Response ...$responses): array
{
    Compat::$httpHandler = new MockHandler($responses);

    return Plugin::getInstance()->getInspector()->inspect("https://test.example.test$path");
}

/** The page as Quick SEO would send it, with more in its head and body. */
function pageHtml(string $key, string $head = '', string $body = ''): string
{
    return '<html><head>' . Plugin::getInstance()->getHead()->html(pageOf($key)) . "$head</head><body>$body</body></html>";
}

it('finds nothing wrong with a page that says what the plugin says', function() {
    $result = inspected('/about', new Response(200, [], pageHtml('about')));

    expect($result['issues'])->toBe([])
        ->and($result['status'])->toBe(200)
        ->and($result['page']->title)->toBe('About us – Quick SEO Tests')
        ->and($result['sources'])->toMatchArray(['title' => 'content', 'canonical' => 'url', 'schemaType' => 'builtIn'])
        ->and(array_column($result['tags'], 'tag'))->toContain('title', 'script');
});

it('finds what a template does twice or wrong', function() {
    $html = pageHtml('about', '<title>Another</title><link rel="canonical" href="/x"><meta name="robots" content="noindex">', implode('', [
        '<script type="application/ld+json">{"@type": "FAQPage"</script>',
        '<script type=\'application/ld+json\'>{"@context": "https://schema.org", "@graph": [{"@type": "WebPage", "mainEntity": {"@type": "FAQPage"}}]}</script>',
        '<script>{"@type": "HowTo"}</script>',
    ]));
    $messages = implode("\n", array_column(inspected('/about', new Response(200, [], $html))['issues'], 'message'));

    expect($messages)->toContain('more than one title')
        ->toContain('more than one canonical URL')
        ->toContain('(noindex)')
        ->toContain('isn’t valid JSON')
        ->toContain('“FAQ”')
        ->not->toContain('How-to');
});

it('says which properties the structured data misses', function() {
    $event = SeedSamples::element('Event');
    $event->setFieldValue('qsWhen', null);
    Craft::$app->getElements()->saveElement($event);
    $issues = inspected('/samples/night-ride', new Response(200, [], '<head><title>x</title></head>'))['issues'];

    expect($issues)->toContain(['level' => 'error', 'message' => 'Event: “Start” is missing. Google needs it.']);
});

it('only opens pages of this install', function(string $url) {
    Compat::$httpHandler = new MockHandler([]);
    expect(Plugin::getInstance()->getInspector()->inspect($url)['error'])->toContain('isn’t a page of one of this install’s sites');
})->with(['https://other.example.test/', 'file:///etc/hosts', 'http://127.0.0.1:5432/', 'about', 'https://test.example.test.evil.example/']);

it('shows redirects and errors as they are', function() {
    expect(inspected('/about', new Response(301, ['Location' => 'https://test.example.test/new']))['redirect'])->toBe('https://test.example.test/new')
        ->and(inspected('/nothing', new Response(404, [], '<head></head>'))['issues'][0]['level'])->toBe('error')
        ->and(inspected('/nothing', new Response(404, [], '<head></head>'))['element'])->toBeNull();
});
