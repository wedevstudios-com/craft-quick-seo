<?php

use wedevstudios\quickseo\analysis\Check;
use wedevstudios\quickseo\analysis\Language;
use wedevstudios\quickseo\analysis\Structure;
use wedevstudios\quickseo\analysis\TextChecks;
use wedevstudios\quickseo\analysis\Words;

/**
 * What the checks find in a text, by check.
 *
 * @param array{language?: string, authors?: string[], months?: int, images?: array<int, array{string, ?string}>, fields?: string} $options
 * @return array<string, string>
 */
function findings(string $html, array $options = []): array
{
    $structure = new Structure(['example.com']);
    $structure->hasTextField = ($options['fields'] ?? '') !== 'none';
    $structure->hasMarkupField = $structure->hasImageField = !in_array($options['fields'] ?? '', ['none', 'plain'], true);
    $structure->addHtml($html, 'Body');
    foreach ($options['images'] ?? [] as $i => [$name, $alt]) {
        $structure->addImage($i + 1, $name, 'Image', $alt);
    }
    $found = [];
    foreach ((new TextChecks($structure, Language::of($options['language'] ?? 'en'), $options['authors'] ?? null, $options['months'] ?? 0))->run() as $check) {
        $found[$check->id] = "$check->finding $check->state";
    }

    return $found;
}

/** Sentences of eight short words, each different enough. */
function paragraphs(int $words, int $size = 40): string
{
    $sentences = ['We clean the chain because it gets dirty.', 'Then a drop of oil keeps it quiet.', 'You need a brush and some warm water.', 'For example, an old tooth brush will do.', 'It takes ten minutes, so do it often.'];
    $html = '';
    for ($i = 0; $i * $size < $words; $i++) {
        $html .= '<p>' . implode(' ', array_map(static fn(int $n): string => $sentences[$n % 5], range(0, intdiv($size, 8) - 1))) . '</p>';
    }

    return $html;
}

test('how long a text is', function() {
    expect(findings('')['length'])->toBe('empty bad')
        ->and(findings(paragraphs(80))['length'])->toBe('short bad')
        ->and(findings(paragraphs(240))['length'])->toBe('short warn')
        ->and(findings(paragraphs(320))['length'])->toBe('good good');
});

test('links to other pages and other sites', function() {
    $long = paragraphs(320);

    expect(findings($long))->toMatchArray(['links' => 'none warn', 'sources' => 'none warn'])
        ->and(findings('<p>See <a href="{entry:12@1:url||https://example.com/a}">this</a>.</p>'))->toMatchArray(['links' => 'good good'])->not->toHaveKey('sources')
        ->and(findings("$long<p><a href=\"/about\">Us</a> <a href=\"https://other.example/\">Them</a></p>"))->toMatchArray(['links' => 'good good', 'sources' => 'good good']);
    // These lead to no page.
    foreach (['#top', 'mailto:hello@example.com', 'tel:+123', '{asset:5:url||https://example.com/a.pdf}', 'javascript:void(0)'] as $url) {
        expect(findings("<p><a href=\"$url\">Link</a></p>")['links'])->toBe('none warn');
    }
});

test('headings', function() {
    expect(findings('<p>Text.</p>'))->not->toHaveKey('headings')
        ->and(findings('<h2>One</h2><h3>Two</h3><h2>Three</h2>')['headings'])->toBe('good good')
        ->and(findings('<h1>One</h1>')['headings'])->toBe('main warn')
        ->and(findings('<h2>One</h2><h4>Two</h4>')['headings'])->toBe('skipped warn')
        ->and(findings('<h3>One</h3>')['headings'])->toBe('skipped warn');
});

test('answers in a long text', function() {
    $rest = '<h2>What do you need?</h2><ul><li>A brush</li></ul>' . paragraphs(320);

    expect(findings("<p>Clean the chain with a brush and warm water.</p>$rest"))->toMatchArray(['answer' => 'good good', 'questions' => 'good good', 'lists' => 'good good'])
        ->and(findings(paragraphs(72, 72) . $rest)['answer'])->toBe('long warn')
        ->and(findings("<p>How do you clean the chain of a bicycle?</p>$rest")['answer'])->toBe('question warn')
        ->and(findings('<h2>Tools</h2>' . paragraphs(320)))->toMatchArray(['questions' => 'none warn', 'lists' => 'none warn'])
        ->and(findings('<table><tr><td>A</td></tr></table>' . paragraphs(320))['lists'])->toBe('good good')
        ->and(findings(paragraphs(80)))->not->toHaveKeys(['answer', 'questions', 'lists']);
});

test('images and their alternative texts', function(array $images, array $expected) {
    expect(findings('<p>Text.</p>', ['images' => $images]))->toMatchArray($expected);
})->with([
    'no image' => [[], ['images' => 'none warn']],
    'fine' => [[['a.jpg', 'A red bicycle in front of a shop']], ['images' => 'good good', 'alt' => 'good good', 'alt-quality' => 'good good']],
    'missing' => [[['a.jpg', null], ['b.jpg', 'A red bicycle']], ['alt' => 'missing bad']],
    'a word many times' => [[['a.jpg', 'Bicycle, bicycle shop, bicycle repairs']], ['alt-quality' => 'words bad']],
    'a file name' => [[['a.jpg', 'IMG_2041.jpg']], ['alt-quality' => 'file warn']],
    'a file name without an ending' => [[['a.jpg', 'red-bicycle_shop-front']], ['alt-quality' => 'file warn']],
    'a camera’s name' => [[['a.jpg', 'DSC 00123']], ['alt-quality' => 'file warn']],
    'image of' => [[['a.jpg', 'An image of a red bicycle']], ['alt-quality' => 'phrase warn']],
    'very short' => [[['a.jpg', 'Ab']], ['alt-quality' => 'short warn']],
    'very long' => [[['a.jpg', 'A red bicycle leans on the wall of a small shop in the old town while two people drink coffee outside, a dog sleeps under their table and rain clouds gather far behind the church']], ['alt-quality' => 'long warn']],
    'the same for two' => [[['a.jpg', 'A red bicycle'], ['b.jpg', 'A red bicycle']], ['alt-quality' => 'same warn']],
]);

it('takes an empty alternative text in rich text as decoration', function() {
    expect(findings('<p><img src="{asset:3:url||https://example.com/line.png}" alt=""></p>'))->toMatchArray(['alt' => 'good good'])->not->toHaveKey('alt-quality')
        ->and(findings('<p><img src="{asset:3:url||https://example.com/line.png}"></p>')['alt'])->toBe('missing bad');
});

test('the author and the age of an article', function() {
    expect(findings('<p>Text.</p>'))->not->toHaveKeys(['author', 'age'])
        ->and(findings('<p>Text.</p>', ['authors' => ['Ada Berg'], 'months' => 3]))->toMatchArray(['author' => 'good good'])->not->toHaveKey('age')
        ->and(findings('<p>Text.</p>', ['authors' => []])['author'])->toBe('none warn')
        ->and(findings('<p>Text.</p>', ['authors' => ['Admin'], 'months' => 14]))->toMatchArray(['author' => 'nobody warn', 'age' => 'old info']);
});

test('an easy text', function() {
    expect(findings(paragraphs(80)))->toMatchArray([
        'ease' => 'good good', 'sentences' => 'good good', 'paragraphs' => 'good good', 'passive' => 'good good', 'transitions' => 'good good', 'openings' => 'good good',
    ])->and(findings('<h2>One</h2>' . paragraphs(200) . '<h2>Two</h2>' . paragraphs(200))['sections'])->toBe('good good');
});

test('a hard text', function() {
    $hard = '<p>' . str_repeat('Comprehensive organizational considerations necessitate interdisciplinary collaboration regarding infrastructural modernization initiatives. ', 6) . '</p>';
    $fair = '<p>' . str_repeat('We repair many old bicycles and deliver them to people in the region. ', 6) . '</p>';
    $endless = '<p>' . str_repeat('We take the chain off the bike and put it in a bath of warm water and wait for an hour and then we dry it with a cloth. ', 4) . '</p>';
    $some = '<p>' . str_repeat('We ride. ', 5) . str_repeat('We take the chain off the bike and put it in a bath of warm water and wait for an hour and then we dry it. ', 2) . '</p>';
    $passive = '<p>' . str_repeat('The chain was cleaned by the shop on Monday. We ride home. Our bikes are quiet now. ', 4) . '</p>';
    $rarely = '<p>' . str_repeat('The chain was cleaned by us. We ride home. Our bikes are quiet now. The town is small. You see the hill. It is far. Old roads are nice. ', 2) . '</p>';

    expect(findings($hard)['ease'])->toBe('hard bad')
        ->and(findings($fair)['ease'])->toBe('fair warn')
        ->and(findings($endless)['sentences'])->toBe('long bad')
        ->and(findings($some)['sentences'])->toBe('long warn')
        ->and(findings($passive)['passive'])->toBe('many bad')
        ->and(findings($rarely)['passive'])->toBe('many warn')
        ->and(findings($passive)['transitions'])->toBe('few bad')
        ->and(findings(str_repeat('<p>We ride home. Then we rest. Our bikes are quiet now. The town is small and old.</p>', 4))['transitions'])->toBe('few warn')
        ->and(findings($hard)['openings'])->toBe('same warn')
        ->and(findings(paragraphs(160, 160))['paragraphs'])->toBe('long warn')
        ->and(findings(paragraphs(320))['sections'])->toBe('long warn')
        ->and(findings(paragraphs(400))['sections'])->toBe('long bad');
});

it('leaves out what an entry has no fields for', function() {
    expect(findings('', ['fields' => 'none']))->toBe([])
        ->and(findings(paragraphs(320), ['fields' => 'plain']))->not->toHaveKeys(['links', 'sources', 'lists', 'images'])->toHaveKeys(['length', 'answer', 'ease']);
});

it('says when it can’t read a language', function() {
    $polish = '<p>' . str_repeat('Rower stoi przed sklepem. Czyścimy łańcuch co tydzień. Potem jedziemy do domu. ', 6) . '</p>';

    expect(findings($polish, ['language' => 'pl']))->toMatchArray(['ease' => 'language info', 'paragraphs' => 'good good'])->not->toHaveKeys(['sentences', 'passive', 'transitions', 'openings']);
});

it('reads five languages', function(string $language, string $easy, string $hard, string $question, string $image, string $abbreviated, int $sentences) {
    $data = Language::of($language);
    $easy = '<p>' . str_repeat("$easy ", 6) . '</p>';
    $hard = '<p>' . str_repeat("$hard ", 20) . '</p>';

    expect(findings($easy, ['language' => $language]))->toMatchArray(['ease' => 'good good', 'sentences' => 'good good', 'transitions' => 'good good'])
        ->and(findings($hard, ['language' => $language]))->toMatchArray(['ease' => 'hard bad', 'transitions' => 'few bad'])
        ->and($data->isQuestion($question))->toBeTrue()
        ->and($data->startsLikeImage($image))->toBeTrue()
        ->and(Words::sentences($abbreviated, $data))->toHaveCount($sentences);
})->with([
    'English' => ['en-GB', 'We ride home because it is late. The sun is low.', 'Comprehensive organizational considerations necessitate interdisciplinary collaboration.', 'How long does it take', 'A photo of a bicycle', 'Dr. Smith has one, e.g. This one. It is red.', 2],
    'German' => ['de-CH', 'Wir fahren los, weil es spät ist. Der Weg ist lang.', 'Organisatorische Rahmenbedingungen erfordern interdisziplinäre Zusammenarbeitsvereinbarungen.', 'Wie lange dauert das', 'Ein Bild von einem Rad', 'Am 4. Juni kam Dr. Berg, z. B. Mittags. Es war warm.', 2],
    'French' => ['fr', 'On part car il est tard. La route est belle.', 'Considérations organisationnelles interdisciplinaires nécessitant collaborations institutionnelles approfondies.', 'Comment faire', 'Photo d’un vélo', 'M. Martin arrive. Il a un vélo.', 2],
    'Spanish' => ['es-MX', 'Nos vamos porque es tarde. El sol se va ya.', 'Consideraciones organizacionales interdisciplinarias necesitan colaboraciones institucionales extraordinarias.', '¿Cuánto tarda?', 'Una foto de una bici', 'El Sr. García viene. Trae una bici.', 2],
    'Dutch' => ['nl-BE', 'We gaan nu, omdat het laat is. De weg is lang.', 'Organisatorische randvoorwaarden vereisen interdisciplinaire samenwerkingsovereenkomsten.', 'Hoe lang duurt het', 'Een foto van een fiets', 'Dhr. Smit komt. Hij heeft bijv. Een fiets.', 2],
]);

it('counts words and sentences', function() {
    expect(Words::count('We’ll ride the well-known 20 km'))->toBe(6)
        ->and(Words::count('自転車のチェーン'))->toBe(4)
        ->and(Words::sentences("One. Two!\n\nThree without an end\n\nVersion 2.5 is out. \"Yes.\" J. Smith said so.", Language::of('en')))->toHaveCount(6)
        ->and(Words::sentences('He said (it was late.) Then we left. “Why?” asked Ada. She knew.', Language::of('en')))->toHaveCount(4)
        ->and(Words::sentences('Öäüßé öäüßé öäüßé öäüßé z. B. Öl. Und Fett.', Language::of('de')))->toHaveCount(2)
        ->and(Words::sentences('自転車です。油を使います。', Language::of('ja')))->toHaveCount(2);
});

it('reads rich text in order', function() {
    $structure = new Structure(['example.com']);
    $structure->addHtml('<h2>Tools &amp; oil</h2><p>You need a <strong>brush</strong><br>and water.</p><script>alert(1)</script><ul><li>Oil</li><li><p>A cloth that does not lose its threads when wet.</p></li></ul><blockquote><p>It works very well for me every time.</p></blockquote><table><tr><th>Size</th><td>12 mm</td></tr></table>loose text', 'Body');

    expect(array_map(static fn(array $block): array => [$block['kind'], $block['text']], $structure->blocks))->toBe([
        ['heading', 'Tools & oil'],
        ['prose', 'You need a brush and water.'],
        ['piece', 'Oil'],
        ['prose', 'A cloth that does not lose its threads when wet.'],
        ['prose', 'It works very well for me every time.'],
        ['piece', 'Size'],
        ['piece', '12 mm'],
        ['piece', 'loose text'],
    ])->and([$structure->lists, $structure->tables, $structure->intro()])->toBe([1, 1, 'You need a brush and water.']);
});

it('survives broken and huge markup', function() {
    $structure = new Structure();
    $structure->addHtml('<p>One <b>two</p><div><p>three</div></b>' . "\xC3\x28" . '&nope; <a href="http://[bad">x</a>', 'Body');
    $structure->addHtml(str_repeat('<div>', 500) . 'deep' . str_repeat('</div>', 500), 'Body');
    $start = microtime(true);
    $structure->addHtml(str_repeat('<p>We clean the chain because it gets dirty.</p>', 20000), 'Body');

    expect($structure->text())->toContain('One two')
        ->and($structure->words)->toBeLessThanOrEqual(Structure::MAX_WORDS + 8)
        ->and(microtime(true) - $start)->toBeLessThan(3);
});

it('has a message, a case that passes and one that fails for every check', function() {
    $source = (string)file_get_contents(dirname(__DIR__, 2) . '/src/analysis/Messages.php');
    preg_match_all("/^            '([a-z-]+)\\.([a-z]+)' => \\[/m", $source, $matches);
    $keys = array_map(static fn(string $id, string $finding): string => "$id.$finding", $matches[1], $matches[2]);
    $tested = [];
    foreach (json_decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/analysis.json'), true)['checks'] as $case) {
        array_push($tested, ...$case['expected']);
    }
    $ids = array_unique(array_map(static fn(string $key): string => explode('.', $key)[0], $keys));
    // The checks of the text are tested in this file, by their finding.
    $own = (string)file_get_contents(__FILE__);
    foreach (array_diff($keys, $tested) as $key) {
        [$id, $finding] = explode('.', $key);
        expect((bool)preg_match("/'$id'(?:\\]\\)->toBe\\(| => )'$finding (?:good|warn|bad|info)'/", $own))->toBeTrue("No test for $key");
    }
    expect(array_diff(array_keys(Check::WEIGHTS), $ids))->toBe([]);
});
