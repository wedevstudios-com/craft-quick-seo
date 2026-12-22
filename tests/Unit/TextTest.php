<?php

use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\Text;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\models\DefaultValues;
use wedevstudios\quickseo\models\SeoValue;
use wedevstudios\quickseo\models\SiteIdentity;

it('turns HTML into plain text', function(string $html, string $text) {
    expect(Text::plain($html))->toBe($text);
})->with([
    ['<p>One</p><p>Two &amp; three</p>', 'One Two & three'],
    ["Line one<br>line\u{00A0}two", 'Line one line two'],
    ['<script>alert(1)</script><style>p{}</style>Text', 'Text'],
    ['<b>Bo</b>ld', 'Bold'],
    ['5 < 6 and 7 > 6', '5 < 6 and 7 > 6'],
    ["  a \n\t b ", 'a b'],
]);

it('shortens text between words, at a sentence when one ends late', function() {
    $text = 'We repair bicycles. Our workshop is in the old town and it is open all week.';

    expect(Text::truncate($text, 100))->toBe($text)
        ->and(Text::truncate($text, 25))->toBe('We repair bicycles.')
        ->and(Text::truncate($text, 45))->toBe('We repair bicycles. Our workshop is in the…')
        ->and(mb_strlen(Text::truncate(str_repeat('自転車', 60), 50)))->toBeLessThanOrEqual(50)
        ->and(mb_strlen(Text::truncate(str_repeat('word ', 100), 160)))->toBeLessThanOrEqual(160);
});

it('cleans what comes in', function() {
    expect(Text::clean("A\x00B\u{202E}C\nD", 100))->toBe('ABC D')
        ->and(Text::clean("bad \xB1 bytes", 100))->toBe('bad ? bytes')
        ->and(Text::clean('abcdef', 3))->toBe('abc')
        ->and(Text::clean("a\nb", 100, true))->toBe("a\nb");
});

it('reads an SEO value from any input', function() {
    $value = SeoValue::from([
        'title' => ' My title ',
        'description' => ['not' => 'text'],
        'keywords' => 'City bikes, city BIKES, repairs, , a, b, c, d',
        'socialImage' => ['12'],
        'noindex' => '1',
        'nofollow' => '',
        'sitemap' => '0',
        'unknown' => 'x',
    ]);

    expect($value->toArray())->toBe([
        'title' => 'My title',
        'keywords' => ['City bikes', 'repairs', 'a', 'b', 'c'],
        'socialImage' => 12,
        'noindex' => true,
        'sitemap' => false,
    ])
        ->and(SeoValue::from(json_encode($value))->toArray())->toBe($value->toArray())
        ->and(SeoValue::from($value->toArray())->toArray())->toBe($value->toArray())
        ->and($value->with(['title' => '', 'noindex' => null])->toArray())->not->toHaveKeys(['title', 'noindex'])
        ->and(SeoValue::from(null)->isEmpty())->toBeTrue()
        ->and(SeoValue::from('not json')->isEmpty())->toBeTrue();
});

it('keeps only valid defaults', function() {
    expect(DefaultValues::sanitize([
        'title' => ' {title} ',
        'description' => '',
        'noindex' => '',
        'nofollow' => '1',
        'maxSnippet' => '-5',
        'maxImagePreview' => 'huge',
        'xCard' => 'summary',
        'socialImage' => 'field:hero; drop',
        'separator' => '|',
        'evil' => '{{ craft }}',
    ]))->toBe(['title' => '{title}', 'nofollow' => true, 'maxSnippet' => -1, 'xCard' => 'summary'])
        ->and(DefaultValues::sanitize(['separator' => '|', 'hreflang' => 'de'], true))->toBe(['separator' => '|', 'hreflang' => 'de'])
        ->and(DefaultValues::sanitize(['socialImage' => 'field:heroImage']))->toBe(['socialImage' => 'field:heroImage']);
});

it('takes the most specific default', function() {
    $defaults = new DefaultValues([
        ['level' => 'entryType:site', 'values' => []],
        ['level' => 'entryType', 'values' => ['noindex' => false]],
        ['level' => 'section', 'values' => ['noindex' => true, 'title' => 'S']],
    ]);

    expect($defaults->flag('noindex'))->toBeFalse()
        ->and($defaults->source('noindex'))->toBe('entryType')
        ->and($defaults->get('title'))->toBe('S')
        ->and($defaults->source('separator'))->toBe('builtIn')
        ->and($defaults->get('maxImagePreview'))->toBe('large');
});

it('cleans a site identity', function() {
    $identity = SiteIdentity::from([
        'type' => 'nonsense',
        'name' => 'Northwind',
        'country' => 'de',
        'xHandle' => 'https://x.com/northwind',
        'fediverseHandle' => '@shop@social.example',
        'profiles' => "https://example.com/a\njavascript:alert(1)\nhttps://example.com/a",
        'latitude' => '91',
        'longitude' => '8.5',
        'openingHours' => [
            ['days' => ['Monday', 'Someday'], 'opens' => '09:00', 'closes' => '18:00'],
            ['days' => ['Sunday'], 'opens' => '9', 'closes' => '25:00'],
        ],
        'verification' => ['google' => '<meta name="google-site-verification" content="abc-DEF_123">', 'bing' => '"><script>'],
    ]);

    expect($identity->toArray())->toBe([
        'type' => 'organization',
        'name' => 'Northwind',
        'country' => 'DE',
        'longitude' => 8.5,
        'openingHours' => [['days' => ['Monday'], 'opens' => '09:00', 'closes' => '18:00']],
        'profiles' => ['https://example.com/a'],
        'xHandle' => 'northwind',
        'fediverseHandle' => 'shop@social.example',
        'verification' => ['google' => 'abc-DEF_123'],
    ])->and(SiteIdentity::from($identity->toArray())->toArray())->toBe($identity->toArray());
});

it('tells a live environment by its name', function(string $name, array $production, bool $devMode, bool $live) {
    expect(Indexing::isLiveEnvironment($name, $production, $devMode))->toBe($live);
})->with([
    ['production', [], false, true],
    ['production', [], true, true],
    ['staging', [], false, false],
    ['staging-2', [], false, false],
    ['my_dev', [], false, false],
    ['', [], false, true],
    ['', [], true, false],
    ['acme', [], false, true],
    ['Acme', ['acme'], true, true],
    ['production', ['acme'], false, false],
]);

it('compares URLs as pages', function() {
    expect(Urls::same('https://Example.com:443/a/', 'https://example.com/a'))->toBeTrue()
        ->and(Urls::same('https://example.com/%C3%BCber', 'https://example.com/über'))->toBeTrue()
        ->and(Urls::same('https://example.com/a#b', 'https://example.com/a'))->toBeTrue()
        ->and(Urls::same('https://example.com/a?b=1', 'https://example.com/a'))->toBeFalse()
        ->and(Urls::same('http://example.com/a', 'https://example.com/a'))->toBeFalse();
});
