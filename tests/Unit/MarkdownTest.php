<?php

use wedevstudios\quickseo\helpers\Markdown;
use wedevstudios\quickseo\services\MarkdownViews;

function asMarkdown(string $body): string
{
    return Markdown::fromPage("<!doctype html><html><head><title>T</title></head><body>$body</body></html>", 'https://example.test/about/team');
}

it('writes HTML as Markdown', function(string $html, string $markdown) {
    expect(asMarkdown($html))->toBe($markdown);
})->with([
    'headings and paragraphs' => ['<h1>One <em>big</em></h1><p>First.</p><p>Second<br>line.</p><h3> Three </h3>', "# One _big_\n\nFirst.\n\nSecond  \nline.\n\n### Three"],
    'umlauts and emoji' => ['<p>Größe für 🚲 – “gut”</p>', 'Größe für 🚲 – “gut”'],
    'marks around words' => ['<p>A<strong> strong </strong>word, <i>slanted</i> and <s>gone</s>.</p>', 'A **strong** word, _slanted_ and ~~gone~~.'],
    'links' => ['<p><a href="/a (b)">A</a> <a href="../news?x=1&amp;y=2">N</a> <a href="//cdn.test/f">C</a> <a href="mailto:a@b.test">M</a></p>', '[A](https://example.test/a%20%28b%29) [N](https://example.test/news?x=1&y=2) [C](https://cdn.test/f) [M](mailto:a@b.test)'],
    'links that aren’t for opening' => ['<p><a href="#top">Top</a> <a href="javascript:alert(1)">Run</a> <a>None</a></p>', 'Top Run None'],
    'a card in a link' => ['<a href="/x"><h2>Title</h2><p>Text</p></a>', '[Title Text](https://example.test/x)'],
    'images' => ['<p><img src="/i.jpg" alt="A [red] bike"><img src="/deco.jpg" alt=""></p>', '![A \\[red\\] bike](https://example.test/i.jpg)'],
    'lists' => ['<ul><li>One</li><li>Two<ul><li>Deep</li></ul></li></ul><ol start="3"><li><p>Three</p></li><li>Four</li></ol>', "- One\n- Two\n  - Deep\n\n3. Three\n4. Four"],
    'a list with paragraphs' => ['<ul><li><p>One</p><p>More</p></li><li>Two</li></ul>', "- One\n\n  More\n\n- Two"],
    'a quote' => ['<blockquote><p>Said.</p><p>Done.</p></blockquote>', "> Said.\n> \n> Done."],
    'code' => ["<pre><code>if (a &lt; b) {\n  c();\n}</code></pre><p>Use <code>a*b</code>.</p>", "```\nif (a < b) {\n  c();\n}\n```\n\nUse `a*b`."],
    'code with a fence in it' => ["<pre>```\nx\n```</pre>", "````\n```\nx\n```\n````"],
    'a table' => ['<table><caption>Sizes</caption><thead><tr><th>Size</th><th>A|B</th></tr></thead><tbody><tr><td colspan="2">Both</td></tr></tbody></table>', "Sizes\n\n| Size | A\\|B |\n| --- | --- |\n| Both |  |"],
    'text that looks like Markdown' => ["<p># 1. *not* a_b _c_ [x] &lt;b&gt; &amp;amp;</p><p>- no</p><p>2. no</p><p>-5 degrees</p>", "\\# 1. \\*not\\* a_b \\_c\\_ \\[x\\] \\<b> \\&amp;\n\n\\- no\n\n2\\. no\n\n-5 degrees"],
    'a definition list' => ['<dl><dt>Term</dt><dd>What it is</dd></dl>', "**Term**\n\nWhat it is"],
    'only the main part' => ['<header>Logo</header><nav>Menu</nav><main><header><h1>T</h1></header><nav>Crumbs</nav><p>Text</p></main><footer>Legal</footer>', "# T\n\nText"],
    'without a main part' => ['<header>Logo</header><div><article><header><h2>T</h2></header><p>Text</p><footer>By me</footer></article></div><aside>Ad</aside><footer>Legal</footer>', "## T\n\nText\n\nBy me"],
    'what’s hidden or for using' => ['<main><p hidden>No</p><p aria-hidden="true">No</p><script>no()</script><style>no{}</style><form><input value="No"><button>No</button></form><div role="search">No</div><template><p>No</p></template><p>Yes</p><div hidden="until-found">Folded</div></main>', "Yes\n\nFolded"],
    'an element of its own' => ['<my-tabs><p>One</p><p>Two</p></my-tabs><p>A <my-tag>tag</my-tag>.</p>', "One\n\nTwo\n\nA tag."],
    'nothing' => ['', ''],
]);

it('survives broken and very deep pages', function() {
    expect(asMarkdown('<p>Open <b>bold <p>Next</div></p>'))->toContain('Next')
        ->and(asMarkdown(str_repeat('<div>', 5000) . 'x' . str_repeat('</div>', 5000)))->toBeString()
        ->and(Markdown::fromPage("<body><p>\xFF\xFE bad</p>", 'https://example.test/'))->toContain('bad')
        ->and(Markdown::fromPage('<body><p>Text</p>', 'http:///'))->toBe('');
});

it('is quick with long pages', function() {
    $html = str_repeat('<h2>Title</h2><p>Some <strong>text</strong> with a <a href="/x">link</a> and more words in it.</p><ul><li>One</li><li>Two</li></ul>', 2000);
    $before = getrusage();
    asMarkdown("<main>$html</main>");
    $after = getrusage();
    // The processor's time, as the clock's says more about what else is running.
    expect(($after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec']) + ($after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec']) / 1e6)->toBeLessThan(1.0);
});

it('knows who asks for Markdown', function(string $accept, bool $isWanted) {
    expect(MarkdownViews::prefersMarkdown($accept))->toBe($isWanted);
})->with([
    ['', false],
    ['*/*', false],
    ['text/*', false],
    ['text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', false],
    ['text/markdown', true],
    ['Text/Markdown; charset=utf-8, */*;q=0.1', true],
    ['text/markdown, text/html;q=0.9, */*;q=0.8', true],
    ['text/markdown;q=0.5, text/html', false],
    ['text/markdown;q=0', false],
    ['text/markdown, text/html', true],
]);
