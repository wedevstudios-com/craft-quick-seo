<?php

use wedevstudios\quickseo\import\RetourPattern;
use wedevstudios\quickseo\models\Redirect;

/**
 * What a rule makes of an address, as `Redirects` puts it together: several slashes in a row are one.
 */
function leadsTo(string $source, string $target, string $path): ?string
{
    $parts = Redirect::parts(Redirect::REGEX, $source, $path);
    if ($parts === null) {
        return null;
    }
    $url = (string)preg_replace_callback('/\$([0-9])/', static fn(array $match): string => $parts[(int)$match[1]] ?? '', $target);

    return str_starts_with($url, 'https://') ? $url : (string)preg_replace('#/{2,}#', '/', "/$url");
}

it('leads to the same addresses as Retour', function(string $source, string $target, array $paths, ?string $written = null) {
    ['source' => $new, 'target' => $to, 'isSure' => $isSure] = RetourPattern::convert($source, $target);
    expect($isSure)->toBeTrue();
    if ($written !== null) {
        expect("$new → $to")->toBe($written);
    }
    foreach ($paths as $path) {
        // This is what Retour does.
        $isMatch = preg_match("`$source`i", $path) === 1;
        $expected = $isMatch ? preg_replace("`$source`i", $target, $path, 1) : null;
        if ($expected !== null && !str_starts_with($expected, 'https://')) {
            $expected = preg_replace('#/{2,}#', '/', "/$expected");
        }
        expect(leadsTo($new, $to, $path))->toBe($expected, "$new → $to, for $path");
    }
})->with([
    'a whole address' => ['^/blog/(.*)$', '/news/$1', ['/blog/a', '/blog/a/b', '/en/blog/a', '/about'], '^/blog/(.*)$ → /news/$1'],
    'without an end that says so' => ['^/blog/(.*)', '/news/$1', ['/blog/a/b'], '^/blog/(.*) → /news/$1'],
    'a start only' => ['^/blog', '/news', ['/blog', '/blog/a', '/blogs', '/en/blog'], '^/blog(.*)$ → /news$1'],
    'anywhere' => ['/blog/', '/news/', ['/blog/a', '/en/blog/a/b', '/blog/blog/a'], '^(.*?)/blog/(.*)$ → /$1/news/$2'],
    'without a start' => ['/blog/(.*)', '/news/$1', ['/blog/a', '/en/blog/a', '/blog/blog/a'], '^(.*?)/blog/(.*) → /$1/news/$2'],
    'a part of a name' => ['old', 'new', ['/old', '/an-old-page', '/x/old/y']],
    'an ending' => ['\.html$', '', ['/about.html', '/a/b.html', '/about.htmls']],
    'any start' => ['.*/old/(\d+)', '/item/$1', ['/a/old/12', '/old/12/more']],
    'a lazy group at the end' => ['^/blog/(.*?)', '/news/$1', ['/blog/a/b']],
    'a class with brackets' => ['^/([^/()|\]]+)/x', '/$1/y', ['/a/x', '/a/x/b', '/a(/x']],
    'groups that count and those that don’t' => ['/(?:a|b)/(?<name>\d+)/(\w+)', '/c/$2/$1', ['/a/1/x', '/z/b/1/x/more']],
    'several patterns in one' => ['^/a/|^/b/', '/c/', ['/a/x', '/b/x', '/d/a/x'], '(?:^/a/|^/b/)(.*)$ → /c/$1'],
    'several, one of them anywhere' => ['^/a$|/b/', '/c/', ['/a', '/x/b/y', '/a/x']],
    'groups in other ways' => ['^/a/(\d+)/(\w+)$', '/b/\2/${1}', ['/a/1/x'], '^/a/(\d+)/(\w+)$ → /b/$2/$1'],
    'another website' => ['/shop/(\d+)/?$', 'https://shop.example.test/$1', ['/shop/12'], '/shop/(\d+)/?$ → https://shop.example.test/$1'],
    'another website, with the rest' => ['^/shop/', 'https://shop.example.test/', ['/shop/a/b']],
    'an escaped dollar sign' => ['^/a\$', '/b', ['/a$', '/a$/c']],
    'upper and lower case' => ['(?i)^/Blog/(.*)$', '/news/$1', ['/blog/a'], '^/Blog/(.*)$ → /news/$1'],
]);

it('says when it can’t tell', function(string $source, string $target) {
    expect(RetourPattern::convert($source, $target))->toBe(['source' => $source, 'target' => $target, 'isSure' => false]);
})->with([
    'a group within the pattern' => ['/(\w+)/\1/', '/$1/'],
    'the whole match' => ['/old/', '/archive$0'],
    'too many groups' => ['^/(a)(b)(c)(d)(e)(f)(g)(h)(i)', '/$1'],
    'a condition' => ['/(a)?(?(1)b|c)/', '/$1'],
]);
