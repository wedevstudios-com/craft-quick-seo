<?php

use craft\db\Query;
use craft\models\Site;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Csv;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\import\Report;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\PageFiles;
use wedevstudios\quickseo\tests\Support\SeedProject;

function pageFiles(): PageFiles
{
    return Plugin::getInstance()->getPageFiles();
}

function mainSite(): Site
{
    return Craft::$app->getSites()->getPrimarySite();
}

/** Imports a file, as somebody or from the console. */
function importPages(string $csv, ?int $userId = null, bool $isDryRun = false): Report
{
    $data = pageFiles()->read($csv, mainSite());
    $imports = Plugin::getInstance()->getImports();
    if ($userId === null) {
        return $imports->run('pages', $isDryRun, true, $data)['report'];
    }
    $id = $imports->start('pages', $isDryRun, true, $data, $userId);
    while ($imports->step($id, false)) {
        // Goes on where it stopped.
    }

    return $imports->get($id)['report'];
}

/** The rows of a file by ID, with their values by column. */
function pageRows(string $csv): array
{
    $rows = Csv::decode($csv, 1000);
    $names = array_shift($rows);

    return array_column(array_map(static fn(array $row): array => array_combine($names, $row), $rows), null, 'id');
}

/** Every value there is, with characters that files and spreadsheets trip over. */
const TRICKY = [
    'title' => "=HYPERLINK(\"https://example.test\";\"x\")",
    'description' => "Line one, with \"quotes\"; a semicolon\tand a tab – “Ünï” 🚲",
    'keywords' => ['city bike', '+plus', "l'atelier"],
    'socialTitle' => "'=already marked",
    'socialDescription' => '-5 % on @bikes',
    'noindex' => true,
    'nofollow' => false,
    'noimageindex' => true,
    'nosnippet' => false,
    'canonical' => 'https://example.test/über?a=1&b=2',
    'sitemap' => false,
    'schemaType' => 'NewsArticle',
    'customSchema' => "{\n    \"@type\": \"Thing\",\n    \"name\": \"A, \\\"b\\\"\"\n}",
    'breadcrumbTitle' => '12',
];

it('writes a file and reads it back without losing anything', function() {
    setSeo('about', TRICKY + ['socialImage' => SeedProject::element('image')->id]);
    setSeo('team', []);
    indexAll();
    $state = static fn(): array => array_map(static fn(string $key): array => SeoField::valueOf(SeedProject::element($key))->toArray(), ['about', 'team', 'history', 'launch']);
    $before = $state();
    expect(count($before[0]))->toBe(15);
    $file = pageFiles()->csv(mainSite());
    $rows = pageRows($file);
    $about = (string)SeedProject::element('about')->id;
    expect(array_keys($rows[$about]))->toBe([...PageFiles::ABOUT, ...PageFiles::VALUES])
        ->and($rows[$about])->toMatchArray(['site' => 'default', 'url' => 'https://test.example.test/about', 'name' => 'About us', 'noindex' => 'yes', 'nofollow' => 'no'])
        // Spreadsheets would run it as a formula.
        ->and($file)->toContain("'=HYPERLINK")
        ->and(count($rows))->toBe((int)(new Query())->from(Table::PAGES)->where(['siteId' => mainSite()->id])->count());

    $report = importPages($file);
    expect($report->notes())->toBe([])
        ->and(array_filter($report->counts('pages')))->toBe(['same' => count($rows)])
        ->and($state())->toBe($before);

    // Also when everything has been taken away in between.
    foreach (['about', 'team', 'history', 'launch'] as $key) {
        setSeo($key, []);
    }
    expect($state())->toBe([[], [], [], []]);
    importPages($file);
    expect($state())->toBe($before)
        // The rows' order is that of the last changes.
        ->and(pageRows(pageFiles()->csv(mainSite())))->toEqual($rows);
});

it('only changes the columns that a file has', function() {
    setSeo('about', ['title' => 'Before', 'description' => 'Stays', 'noindex' => true]);
    $id = SeedProject::element('about')->id;
    $dry = importPages("ID;Title;Social title\n$id;After;\n", isDryRun: true);
    expect(array_filter($dry->counts('pages')))->toBe(['replaced' => 1])
        ->and(SeoField::valueOf(SeedProject::element('about'))->title)->toBe('Before');
    importPages("ID;Title;Social title\n$id;After;\n");
    expect(SeoField::valueOf(SeedProject::element('about'))->toArray())->toEqual(['title' => 'After', 'description' => 'Stays', 'noindex' => true]);
    // An empty cell takes the value away.
    importPages("id,site,noindex,title\n$id,default,,After\n");
    expect(SeoField::valueOf(SeedProject::element('about'))->toArray())->toEqual(['title' => 'After', 'description' => 'Stays']);
});

it('says which rows it can’t use', function() {
    $id = SeedProject::element('about')->id;
    $team = SeedProject::element('team')->id;
    $history = SeedProject::element('history')->id;
    $image = SeedProject::element('image')->id;
    $report = importPages(implode("\n", [
        'id,site,title,noindex,socialImage',
        ",default,No ID,,",
        "$id,nowhere,No site,,",
        "$id,default,Fine,,",
        "$id,default,Twice,,",
        "999999,default,No page,,",
        "$image,default,An image,,",
        "$team,default,Unclear,maybe,",
        "$history,default,No image,,999999",
    ]));
    expect(array_filter($report->counts('pages')))->toEqual(['new' => 1, 'left' => 7])
        ->and(noteOn($report, 'Line 2'))->toContain('no ID')
        ->and(noteOn($report, 'Line 3'))->toContain('no site “nowhere”')
        ->and(noteOn($report, 'Line 5'))->toContain('Line 4')
        ->and(noteOn($report, 'Line 6'))->toContain('no page with this ID')
        ->and(noteOn($report, 'Line 7'))->toContain('no SEO field')
        ->and(noteOn($report, 'Line 8'))->toContain('“maybe”')
        ->and(noteOn($report, 'Line 9'))->toContain('no image')
        ->and(SeoField::valueOf(SeedProject::element('team'))->title)->toBeNull();
    expect(pageFiles()->read("name,title\nx,y\n", mainSite())['problems'][0]['message'])->toContain('“id”')
        ->and(pageFiles()->read('', mainSite())['rows'])->toBe([]);
});

it('changes nothing that its owner couldn’t change', function() {
    setSeo('about', ['title' => 'Before', 'canonical' => '/team']);
    $about = SeedProject::element('about')->id;
    $launch = SeedProject::element('launch')->id;
    $site = mainSite()->uid;
    $user = savedUserWith('importer', 'accessCp', Permissions::BULK_EDIT, "editSite:$site", ...mayEditSection('qsPages'));
    $report = importPages("id,title,canonical,customSchema\n$about,After,/history,{}\n$launch,After,,\n", (int)$user->id);
    expect(SeoField::valueOf(SeedProject::element('about'))->toArray())->toBe(['title' => 'After', 'canonical' => '/team'])
        ->and(SeoField::valueOf(SeedProject::element('launch'))->title)->toBeNull()
        ->and(array_filter($report->counts('pages')))->toBe(['replaced' => 1, 'left' => 1])
        ->and(noteOn($report, 'canonical'))->toContain('can’t change these columns')
        ->and(noteOn($report, 'Line 3'))->toContain('no page with this ID');
    // Columns that wouldn't change anything are no reason for a note.
    $again = importPages("id,title,canonical,customSchema\n$about,After,/team,\n", (int)$user->id);
    expect(array_filter($again->counts('pages')))->toBe(['same' => 1])->and($again->notes())->toBe([])
        ->and(array_filter(importPages("id,canonical\n$about,/history\n", (int)$user->id)->counts('pages')))->toBe(['kept' => 1]);
    // It counts as theirs.
    expect((new Query())->select(['userId'])->from(Table::ACTIVITY)->where(['elementId' => $about])->orderBy(['id' => SORT_DESC])->scalar())->toEqual($user->id);
});

it('goes on from where it stopped, and forgets a file when it’s done', function() {
    $imports = Plugin::getInstance()->getImports();
    $id = SeedProject::element('about')->id;
    $data = pageFiles()->read("id,title\n$id,After\n", mainSite());
    $user = savedUserWith('owner', 'accessCp');
    $dry = $imports->start('pages', true, true, $data, (int)$user->id);
    expect($imports->start('pages', true, true, $data, (int)$user->id))->toBeNull()
        ->and($imports->get($dry)['state'])->toBe('running')
        ->and($imports->step($dry))->toBeFalse()
        ->and($imports->get($dry)['state'])->toBe('done');
    $stored = static fn(int $id): mixed => (new Query())->select(['data'])->from(Table::IMPORTS)->where(['id' => $id])->scalar();
    expect($stored($dry))->not->toBeNull();
    $real = $imports->repeat($dry, (int)$user->id);
    $imports->step($real);
    expect($imports->get($real)['state'])->toBe('done')
        ->and($stored($dry))->toBeNull()
        ->and($stored($real))->toBeNull()
        // What isn't there any more can't be done again.
        ->and($imports->repeat($real, (int)$user->id))->toBeNull();

    // One that nothing has happened to for an hour isn't going to go on.
    $stuck = $imports->start('pages', true, true, $data, (int)$user->id);
    Craft::$app->getDb()->createCommand()->update(Table::IMPORTS, ['dateUpdated' => gmdate('Y-m-d H:i:s', time() - 4000)], ['id' => $stuck])->execute();
    expect($imports->get($stuck)['state'])->toBe('failed')
        ->and($imports->start('pages', true, true, $data, (int)$user->id))->toBeInt();
});
