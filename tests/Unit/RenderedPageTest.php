<?php

use wedevstudios\quickseo\audit\RenderedPage;

it('counts the words of the page itself, not of what’s around it', function(string $body, int $words) {
    expect(RenderedPage::read("<!doctype html><html><head><title>Not this</title></head><body>$body</body></html>")->words)->toBe($words);
})->with([
    'the main part' => ['<header>No no</header><main>One two <b>three</b></main><footer>No</footer>', 3],
    'a main part by its role' => ['<p>No</p><div role="main">One two</div>', 2],
    'all but what’s around' => ['<nav>No</nav><header>No</header><div>One two<aside>No</aside></div><footer>No</footer>', 2],
    'what’s hidden' => ['<main>One<p hidden>No</p><p aria-hidden="true">No</p><template>No</template><script>no()</script><style>no{}</style></main>', 1],
    'forms' => ['<main>One<form><label>No</label></form></main>', 1],
    'paragraphs that touch' => ['<main><p>One</p><p>two</p></main>', 2],
    'other letters' => ['<main>Größe und Übermut</main>', 3],
    'nothing' => ['', 0],
]);

it('lists headings, links and images without an alternative text', function() {
    $page = RenderedPage::read('<html><head><base href="/sub/"></head><body><h1> One
        two </h1><h2>Two</h2><h4>Four</h4><h3 hidden>No</h3>'
        . '<a href="/a#top">A</a><a href="/a">A</a><a>None</a><a href="">None</a><map><area href="b"></map>'
        . '<img src="/x%20y.png"><img src="/described.png" alt="Yes"><img src="/empty.png" alt=""><img src="/skip.png" role="none"><img data-src="/late.png"><img src="data:image/png;base64,AAAA">'
        . '</body></html>');

    expect($page->headings)->toBe([['level' => 1, 'text' => 'One two'], ['level' => 2, 'text' => 'Two'], ['level' => 4, 'text' => 'Four']])
        ->and($page->skippedHeading())->toBe(['from' => 2, 'to' => 4, 'text' => 'Four'])
        ->and(array_values($page->links))->toBe(['/a', 'b'])
        ->and(array_values($page->silentImages))->toBe(['x y.png', 'late.png', 'data:'])
        ->and($page->base)->toBe('/sub/');
});

it('copes with pages that aren’t what they should be', function(string $html) {
    expect(RenderedPage::read($html))->toBeInstanceOf(RenderedPage::class);
})->with(['', ' ', 'text', "\xC3\x28\x00", '<main>', '<frameset></frameset>', str_repeat('<div>', 3000) . 'deep']);
