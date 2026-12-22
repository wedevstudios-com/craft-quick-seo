<?php

use wedevstudios\quickseo\helpers\RobotsTxt;

it('reads rules as search engines do', function(string $rules, string $agent, string $path, bool $isAllowed) {
    expect(RobotsTxt::allows($rules, $agent, $path))->toBe($isAllowed);
})->with([
    'nothing' => ['', 'Googlebot', '/', true],
    'everything open' => ["User-agent: *\nDisallow:", 'Googlebot', '/a', true],
    'everything closed' => ["User-agent: *\nDisallow: /", 'Googlebot', '/', false],
    'a folder' => ["User-agent: *\nDisallow: /private/", 'Googlebot', '/private/a', false],
    'beside the folder' => ["User-agent: *\nDisallow: /private/", 'Googlebot', '/privately', true],
    'the longest rule wins' => ["User-agent: *\nDisallow: /a\nAllow: /a/b", 'Googlebot', '/a/b/c', true],
    'the same length: allowed' => ["User-agent: *\nDisallow: /a\nAllow: /a", 'Googlebot', '/a', true],
    'a group of its own' => ["User-agent: *\nDisallow: /\n\nUser-agent: Googlebot\nDisallow:", 'Googlebot', '/', true],
    'someone else’s group' => ["User-agent: Bingbot\nDisallow: /", 'Googlebot', '/', true],
    'several names' => ["User-agent: Bingbot\nUser-agent: googlebot/2.1\nDisallow: /", 'Googlebot', '/', false],
    'groups of one name are one' => ["User-agent: Googlebot\nDisallow: /a\n\nUser-agent: *\nDisallow: /b\n\nUser-agent: Googlebot\nDisallow: /c", 'Googlebot', '/c', false],
    'a wildcard' => ["User-agent: *\nDisallow: /*.pdf$", 'Googlebot', '/files/a.pdf', false],
    'after the end' => ["User-agent: *\nDisallow: /*.pdf$", 'Googlebot', '/files/a.pdf?x', true],
    'a comment' => ["User-agent: * # all\nDisallow: / # nothing", 'Googlebot', '/', false],
    'only a comment' => ["# User-agent: *\n# Disallow: /", 'Googlebot', '/', true],
    'encoded' => ["User-agent: *\nDisallow: /gr%C3%B6sse", 'Googlebot', '/größe', true],
    'encoded the same' => ["User-agent: *\nDisallow: /gr%C3%B6%C3%9Fe", 'Googlebot', '/größe', false],
    'a sitemap between' => ["User-agent: *\nSitemap: https://a.test/s.xml\nDisallow: /", 'Googlebot', '/', false],
    'old line ends' => ["User-agent: *\r\nDisallow: /\r\n", 'Googlebot', '/', false],
]);
