<?php

use craft\base\ElementInterface;
use craft\ckeditor\data\FieldData;
use craft\ckeditor\Field as RichText;
use craft\elements\Entry;
use craft\elements\User;
use wedevstudios\quickseo\analysis\Reader;
use wedevstudios\quickseo\analysis\Structure;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\Text;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Analysis;
use wedevstudios\quickseo\services\Content;
use wedevstudios\quickseo\tests\Support\CraftApp;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\Web;

function analysis(): Analysis
{
    return Plugin::getInstance()->getAnalysis();
}

/** @return array<string, string> What a page's checks found */
function findingsOf(string $key, string $site = 'default'): array
{
    $found = [];
    foreach (analysis()->forElement(SeedProject::element($key, $site))->checks as $check) {
        $found[$check->id] = $check->finding;
    }

    return $found;
}

/** @return array<string, mixed> What an element's SEO field is given, and what's in its inputs */
function fieldOf(ElementInterface $element): array
{
    $seo = SeoField::valueOf($element);

    return [
        'config' => Plugin::getInstance()->getPreviews()->forElement($element),
        'analysis' => analysis()->forEditor($element),
        'rules' => analysis()->rules(),
        'typed' => ['title' => (string)$seo->title, 'description' => (string)$seo->description, 'socialTitle' => (string)$seo->socialTitle, 'socialDescription' => (string)$seo->socialDescription, 'keywords' => $seo->keywords],
    ];
}

/** Reads one value of a rich text field, without a site that has one. */
function readRichText(object $field, mixed $value): Structure
{
    $content = new class($field) extends Content {
        public function __construct(private readonly object $field)
        {
            parent::__construct();
        }

        public function fieldsOf(ElementInterface $element): array
        {
            return $element->id === null ? [$this->field] : parent::fieldsOf($element);
        }
    };
    $element = new class() extends Entry {
        public static mixed $value = null;

        public function getFieldValue(string $fieldHandle): mixed
        {
            return self::$value;
        }
    };
    $element::$value = $value;

    return Reader::read($element, $content, ['test.example.test']);
}

it('stores the score the SEO field shows', function() {
    $node = PHP_OS_FAMILY === 'Windows' ? '' : trim((string)shell_exec('node --version 2>/dev/null'));
    if (!version_compare(ltrim($node, 'v'), '20.19', '>=')) {
        $this->markTestSkipped('Needs Node 20.19 or newer.');
    }
    setSeo('about', ['title' => 'About our bicycle shop', 'keywords' => ['bicycle shop', 'repairs']]);
    setSeo('history', ['description' => 'How a shop with one workbench became the place where the whole town has its bicycles repaired, and who worked there.', 'keywords' => ['workbench']]);
    setSeo('launch', ['title' => '{title}: six new city bikes {separator} {site.name}', 'keywords' => ['city bikes', 'nothing like it']]);
    indexAll();

    [$stored, $pages] = [[], []];
    foreach (Craft::$app->getSites()->getAllSites() as $site) {
        foreach (Entry::find()->siteId($site->id)->status(null)->uri(':notempty:')->all() as $entry) {
            $row = pageIndex()->rowFor($entry);
            if ($row !== null && SeoField::of($entry) !== null) {
                $stored["$site->handle $entry->uri"] = $row['score'];
                $pages[] = fieldOf($entry);
            }
        }
    }
    $process = proc_open(['node', dirname(__DIR__) . '/js/score.mjs'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
    fwrite($pipes[0], json_encode($pages, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $shown = json_decode((string)stream_get_contents($pipes[1]), true);
    proc_close($process);

    expect(count($stored))->toBeGreaterThan(15)
        ->and(count(array_unique($stored)))->toBeGreaterThan(4)
        ->and(array_combine(array_keys($stored), $shown))->toBe($stored);
});

it('checks each site’s text in its own language', function() {
    $german = 'Wir putzen die Kette, weil sie schmutzig wird. Dann ölen wir sie. Außerdem prüfen wir die Bremsen. Das dauert nicht lang. ';
    $element = SeedProject::element('about', SeedProject::SITE_DE);
    $element->setFieldValue('qsBody', str_repeat($german, 4));
    SeedProject::save($element, false);

    expect(findingsOf('about', SeedProject::SITE_DE))->toMatchArray(['ease' => 'good', 'transitions' => 'good'])
        ->and(analysis()->forElement(SeedProject::element('about', SeedProject::SITE_DE))->ease)->toBeGreaterThan(60);
});

it('reads nested entries without a page, and leaves out those that have one', function() {
    $facts = analysis()->forEditor(SeedProject::element('about'))['facts'];

    expect(implode(' ', $facts['sentences']))->toContain('we opened in 1998')->not->toContain('longer ride')
        ->and($facts['headings'])->not->toContain('Getting started')
        ->and($facts['alts'])->toContain('four people around a table with a laptop');
});

it('checks the owner’s page again when a nested entry changes', function() {
    $before = indexRow('about')['score'];
    expect(findingsOf('about')['keyword-text'] ?? null)->toBeNull();
    setSeo('about', ['keywords' => ['workbench']]);
    expect(findingsOf('about'))->toMatchArray(['keyword-text' => 'good'])->not->toHaveKey('keyword');
    pageIndex()->flush();
    runQueue();
    $withKeyword = pageIndex()->rowFor(SeedProject::element('about'))['score'];
    expect($withKeyword)->toBeGreaterThan($before);

    $block = SeedProject::element('about')->getFieldValue('qsBlocks')->type('qsText')->one();
    $block->setFieldValue('qsBody', 'We opened in 1998 with one table and a kettle.');
    SeedProject::save($block);
    pageIndex()->flush();
    runQueue();
    expect(pageIndex()->rowFor(SeedProject::element('about'))['score'])->toBeLessThan($withKeyword);
});

it('checks pages again when an image’s alternative text changes', function() {
    indexAll();
    $image = SeedProject::element('image');
    expect(pageIndex()->rowFor(SeedProject::element('team'))['issues'])->not->toContain('alt.missing');

    foreach (['' => true, 'Four people around a table' => false] as $alt => $isMissing) {
        $image->alt = $alt !== '' ? $alt : null;
        SeedProject::save($image);
        pageIndex()->flush();
        runQueue();
        foreach (['team', 'about'] as $key) {
            expect(str_contains(implode(' ', (array)pageIndex()->rowFor(SeedProject::element($key))['issues']), 'alt.missing'))->toBe($isMissing);
        }
    }
});

it('opens images only for users who may, and only when that helps', function() {
    $image = SeedProject::element('image');
    $image->alt = null;
    SeedProject::save($image);
    $shown = static function(): array {
        foreach (analysis()->forEditor(SeedProject::element('team'))['checks'] as $check) {
            if ($check['id'] === 'alt') {
                return $check['images'][0];
            }
        }

        return [];
    };

    Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
    expect($shown())->toMatchArray(['id' => $image->id, 'name' => 'team.png', 'note' => '']);
    Craft::$app->getUser()->setIdentity(savedUserWith('noimages', 'accessCp'));
    expect($shown())->toMatchArray(['id' => null, 'note' => '']);
});

it('reads rich text of CKEditor as it’s stored', function() {
    $nested = SeedProject::element('about')->getFieldValue('qsBlocks')->type('qsText')->one();
    $html = '<h2>Tools</h2><p>You need <a href="{entry:' . $nested->ownerId . '@1:url||https://test.example.test/about}">a brush</a>.</p><p>{{ 7 * 7 }}</p>'
        . '<figure class="image"><img src="{asset:5:url||https://test.example.test/a.png}" alt=""></figure>';
    $structure = readRichText(new RichText(['handle' => 'body', 'name' => 'Body']), new FieldData($html, SeedProject::siteId('default')));

    expect($structure->text())->toContain('You need a brush.')->toContain('{{ 7 * 7 }}')
        ->and(array_column($structure->headings(), 'text'))->toBe(['Tools'])
        ->and(array_map(count(...), [$structure->internalLinks, $structure->externalLinks, $structure->images]))->toBe([1, 0, 1]);
})->skip(fn() => !class_exists(RichText::class) || CraftApp::isCraft6(), 'CKEditor isn’t installed.');

it('reads plain text that’s written in Markdown as a visitor sees it', function(string $text, ?string $plain) {
    $html = Text::fromMarkdown($text);

    expect($html === null ? null : Text::plain($html))->toBe($plain);
})->with([
    'a link' => ['See [last year’s](/about/old-routes "Old") routes.', 'See last year’s routes.'],
    'a picture' => ['A ride ![Bikes](/bikes.jpg)', 'A ride'],
    'a heading' => ["## Tools\n\nBring a pump.", 'Tools Bring a pump.'],
    'strong words' => ['Bring **two** tubes.', 'Bring two tubes.'],
    'plain text' => ["Two * three * four, #1 of [all] (really).\n\nSee /about.", null],
    'broken text' => ["[a](\xB1) b", 'a b'],
]);

it('reads Markdown in a plain text field', function() {
    $field = new craft\fields\PlainText(['handle' => 'body', 'name' => 'Body', 'multiline' => true]);
    $structure = readRichText($field, "## Tools\n\nYou need [a brush](/about/brushes) and ![](/oil.jpg) oil.\n\n- One\n- Two\n");

    expect(array_column($structure->headings(), 'text'))->toBe(['Tools'])
        ->and($structure->text())->toContain('You need a brush and')->not->toContain('brushes')
        ->and(array_map(count(...), [$structure->internalLinks, $structure->images]))->toBe([1, 1])
        ->and($structure->lists)->toBe(1)
        ->and(readRichText($field, 'Only words.')->hasMarkupField)->toBeFalse();
});

it('reads Craft 6’s Markdown', function() {
    $class = 'CraftCms\\Cms\\Field\\Markdown';
    $field = new $class(['handle' => 'body', 'name' => 'Body']);
    $structure = readRichText($field, $field->normalizeValue("## Tools\n\nYou need [a brush](https://other.example/brush).\n\n- Oil\n- Water\n", null));

    expect(array_column($structure->headings(), 'text'))->toBe(['Tools'])
        ->and($structure->text())->toContain('You need a brush.')
        ->and([count($structure->externalLinks), $structure->lists])->toBe([1, 1]);
})->skip(fn() => !CraftApp::isCraft6(), 'Only Craft 6 has a Markdown field.');

it('answers people who may see the page', function() {
    $this->withoutTransaction();
    $about = SeedProject::element('about');
    $path = static fn(int $id, ?int $siteId = null): string => 'actions/quick-seo/analysis/page?' . http_build_query(['elementId' => $id, 'siteId' => $siteId ?? $about->siteId]);
    asUser([Permissions::VIEW_OVERVIEW], function(string $name) use ($path, $about) {
        expect(Web::cp($name, $path($about->id), json: [])->getStatusCode())->toBe(403);
    });
    asUser(mayEditSection('qsPages'), function(string $name) use ($path, $about) {
        $response = Web::cp($name, $path($about->id), json: []);
        $data = json_decode((string)$response->getBody(), true);
        expect($response->getStatusCode())->toBe(200)
            ->and($data['config']['values']['title'])->toBe('About us')
            ->and($data['analysis']['facts']['address'])->toBe('about')
            ->and(array_column($data['analysis']['checks'], 'id'))->toContain('length', 'alt')
            // Another section, something without the SEO field, and nothing at all.
            ->and(Web::cp($name, $path(SeedProject::element('launch')->id), json: [])->getStatusCode())->toBe(403)
            ->and(Web::cp($name, $path(SeedProject::element('image')->id), json: [])->getStatusCode())->toBe(404)
            ->and(Web::cp($name, $path(99999999), json: [])->getStatusCode())->toBe(404);
    });
    // Someone who may edit the section, but not on this site.
    $german = Craft::$app->getSites()->getSiteByHandle(SeedProject::SITE_DE);
    $user = savedUserWith('onlygerman', 'accessCp', 'accessPlugin-quick-seo', "editSite:$german->uid", ...mayEditSection('qsPages'));
    try {
        expect(Web::cp('onlygerman', $path($about->id), json: [])->getStatusCode())->toBe(403)
            ->and(Web::cp('onlygerman', $path($about->id, $german->id), json: [])->getStatusCode())->toBe(200);
    } finally {
        Craft::$app->getElements()->deleteElement($user, true);
    }
});

it('checks a text of 5,000 words fast enough to do it after every autosave', function() {
    $element = SeedProject::element('history');
    $words = 'We clean the chain because it gets dirty. Then a drop of oil keeps it quiet, and you need a brush and some warm water. For example, an old tooth brush will do. ';
    $element->setFieldValue('qsBody', implode("\n\n", array_fill(0, 50, str_repeat($words, 3))));
    $element->setFieldValue('qsSeo', ['keywords' => ['bicycle chain', 'clean chain', 'warm water']]);
    analysis()->forElement($element);
    // Processor time: other programs on the computer make everything take longer.
    $processor = static function(): float {
        $used = getrusage();

        return $used['ru_utime.tv_sec'] + $used['ru_stime.tv_sec'] + ($used['ru_utime.tv_usec'] + $used['ru_stime.tv_usec']) / 1e6;
    };
    $start = $processor();
    $report = analysis()->forElement($element);

    // It takes about 12 ms.
    expect($report->words)->toBeGreaterThan(4500)->and($processor() - $start)->toBeLessThan(0.1);
});

it('doesn’t ask the database for more on a page with a long text', function() {
    $element = SeedProject::element('about');
    analysis()->forElement($element);
    $queries = queriesDuring(static fn() => analysis()->forElement(SeedProject::element('about')));

    // The element itself, its image, its blocks, and what they show.
    expect($queries)->toBeLessThan(25);
});
