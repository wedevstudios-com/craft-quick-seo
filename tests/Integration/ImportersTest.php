<?php

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\StoredSettings;
use wedevstudios\quickseo\import\Report;
use wedevstudios\quickseo\import\Retour;
use wedevstudios\quickseo\import\Seomatic;
use wedevstudios\quickseo\import\SeomaticTexts;
use wedevstudios\quickseo\import\TwigTexts;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Imports;
use wedevstudios\quickseo\tests\Support\OtherPluginData;
use wedevstudios\quickseo\tests\Support\SeedProject;

/** Runs an import from start to end. */
function import(string $kind, bool $isDryRun = false, bool $isReplacing = false): Report
{
    $run = Plugin::getInstance()->getImports()->run($kind, $isDryRun, $isReplacing);
    expect($run['state'])->toBe(Imports::DONE, json_encode($run['report']->notes()));

    return $run['report'];
}

/** The outcomes there are in a part. */
function outcomes(Report $report, string $part): array
{
    return array_filter($report->counts($part));
}

/** What a note says about something, with what it says it's about. */
function noteOn(Report $report, string $subject): ?string
{
    foreach ($report->notes() as $note) {
        foreach ($note['subjects'] as $about) {
            if ($about === $subject || str_starts_with($about, "$subject: ")) {
                return "$note[message] $about";
            }
        }
    }

    return null;
}

function seoOf(string $key, string $site = 'default'): array
{
    return SeoField::valueOf(SeedProject::element($key, $site))->toArray();
}

function seoDefaults(string $section, ?string $site = null): array
{
    $siteUid = $site !== null ? Craft::$app->getSites()->getSiteByHandle($site)->uid : null;

    return Plugin::getInstance()->getDefaults()->get('section', Craft::$app->getEntries()->getSectionByHandle($section)->uid, $siteUid);
}

afterEach(function() {
    OtherPluginData::refresh();
});

it('finds nothing where there was no other plugin', function() {
    expect(Plugin::getInstance()->getImports()->plugins())->toBe([]);
});

it('brings Retour’s redirects over, with counts that match', function() {
    $source = OtherPluginData::retour();
    expect(array_keys(Plugin::getInstance()->getImports()->plugins()))->toBe(['retour']);
    $rules = static fn(): int => (int)(new Query())->from(Table::REDIRECTS)->count();
    $before = $rules();

    $dry = import('retour', isDryRun: true);
    expect($rules())->toBe($before)
        ->and((int)(new Query())->from(Table::NOT_FOUND)->count())->toBe(0);

    $report = import('retour');
    expect($report->toArray())->toBe($dry->toArray())
        ->and($report->total(Retour::REDIRECTS))->toBe(count($source['static_redirects']))
        ->and(outcomes($report, Retour::REDIRECTS))->toBe(['new' => 10, 'left' => 1])
        ->and($rules())->toBe($before + 10)
        ->and(noteOn($report, '/broken/('))->toContain('regular expression');

    $rule = static fn(string $source): Redirect => array_values(array_filter(Plugin::getInstance()->getRedirects()->list(['search' => $source], null)['rows'], static fn(Redirect $rule): bool => $rule->source === $source))[0];
    expect($rule('/old-about'))->toMatchArray(['target' => '/about', 'statusCode' => 301, 'siteId' => null, 'hits' => 42, 'origin' => 'import', 'matchType' => 'exact'])
        ->and($rule('/old-about')->lastHit->format('Y-m-d'))->toBe('2026-12-01')
        ->and($rule('/Old-Team')->statusCode)->toBe(302)
        ->and($rule('/closed'))->toMatchArray(['statusCode' => 410, 'target' => null])
        ->and($rule('/off')->enabled)->toBeFalse()
        // Retour keeps what's before the part that a pattern matches.
        ->and($rule('^(.*?)/blog/(.*)'))->toMatchArray(['matchType' => 'regex', 'target' => '/$1/news/$2', 'priority' => 0])
        ->and($rule('/campaign?ref=1'))->toMatchArray(['siteId' => SeedProject::siteId('default'), 'target' => '/news']);

    // They work, whichever way Retour wrote them.
    $site = Craft::$app->getSites()->getPrimarySite();
    $leads = static fn(string $path, string $query = ''): ?string => Plugin::getInstance()->getRedirects()->resolve($site, $path, $query)['url'] ?? null;
    expect($leads('/blog/a-ride'))->toBe('https://test.example.test/news/a-ride')
        ->and($leads('/shop-2/blog/a-ride'))->toBe('https://test.example.test/shop-2/news/a-ride')
        ->and($leads('/shop/12/'))->toBe('https://shop.example.test/item/12')
        ->and($leads('/café'))->toEndWith('/about')
        ->and($leads('/campaign', 'ref=1'))->toEndWith('/news');
});

it('brings Retour’s missing addresses over, without who asked for them', function() {
    $source = OtherPluginData::retour();
    $report = import('retour');
    expect($report->total(Retour::MISSING))->toBe(count($source['stats']))
        ->and(outcomes($report, Retour::MISSING))->toBe(['new' => 3, 'left' => 2])
        ->and(noteOn($report, '/wp-login.php'))->toContain('scanners')
        ->and(noteOn($report, '/old-about'))->toContain('redirect takes care');
    $rows = (new Query())->select(['path', 'hits', 'siteId'])->from(Table::NOT_FOUND)->orderBy(['hits' => SORT_DESC, 'path' => SORT_ASC])->all();
    expect(array_map(static fn(array $row): array => [$row['path'], (int)$row['hits'], (int)$row['siteId']], $rows))->toBe([
        ['/missing-page', 3, SeedProject::siteId('default')],
        ['/news/gone', 1, SeedProject::siteId('default')],
        ['/weg', 1, SeedProject::siteId('qsDe')],
    ]);
});

it('knows in a check which missing addresses a redirect will take care of', function() {
    OtherPluginData::retour();
    $row = array_diff_key((new Query())->from('{{%retour_stats}}')->where(['redirectSrcUrl' => '/missing-page'])->one(), ['id' => true]);
    foreach (['exactmatch' => ['/no-page', '/no-page'], 'regexmatch' => ['^/none/(.*)$', '/none/at-all']] as $kind => [$source, $address]) {
        $rule = array_diff_key((new Query())->from('{{%retour_static_redirects}}')->where(['enabled' => true, 'redirectHttpCode' => 301])->one(), ['id' => true]);
        Db::insert('{{%retour_static_redirects}}', ['siteId' => null, 'redirectMatchType' => $kind, 'redirectSrcMatch' => 'pathonly', 'redirectSrcUrl' => $source, 'redirectSrcUrlParsed' => $source, 'redirectDestUrl' => '/about', 'uid' => StringHelper::UUID()] + $rule);
        Db::insert('{{%retour_stats}}', ['redirectSrcUrl' => $address, 'handledByRetour' => false, 'uid' => StringHelper::UUID()] + $row);
    }
    $dry = import('retour', isDryRun: true);
    expect(outcomes($dry, Retour::MISSING))->toBe(['new' => 3, 'left' => 4])
        ->and(noteOn($dry, '/none/at-all'))->toContain('redirect takes care')
        ->and(import('retour')->toArray())->toBe($dry->toArray());
});

it('leaves out missing addresses that have a page now', function() {
    OtherPluginData::retour();
    Db::update('{{%retour_stats}}', ['redirectSrcUrl' => '/about'], ['redirectSrcUrl' => '/missing-page'], [], false);
    $dry = import('retour', isDryRun: true);
    expect(noteOn($dry, '/about'))->toContain('a page now')
        ->and(outcomes($dry, Retour::MISSING))->toBe(['new' => 2, 'left' => 3])
        ->and(import('retour')->toArray())->toBe($dry->toArray());
});

it('says which patterns may lead somewhere else than with Retour', function(string $source, string $target, int $elementId, bool $isSure, string $written) {
    OtherPluginData::retour();
    Craft::$app->getDb()->createCommand()->delete('{{%retour_static_redirects}}')->execute();
    $now = '2026-05-01 10:00:00';
    OtherPluginData::insert('retour_static_redirects', [
        'associatedElementId' => $elementId, 'enabled' => true, 'redirectMatchType' => 'regexmatch', 'redirectSrcUrl' => $source, 'redirectSrcUrlParsed' => $source,
        'redirectDestUrl' => $target, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID(),
    ]);
    $report = import('retour');
    $rule = (new Query())->select(['source', 'target'])->from(Table::REDIRECTS)->where(['origin' => 'import'])->orderBy(['id' => SORT_DESC])->one();
    expect(outcomes($report, Retour::REDIRECTS))->toBe(['new' => 1])
        ->and("$rule[source] → $rule[target]")->toBe($written)
        ->and(str_contains((string)json_encode($report->toArray(), JSON_UNESCAPED_SLASHES), 'may lead somewhere else'))->toBe(!$isSure);
})->with([
    'one it can rewrite' => ['^/journal/', '/news/', 0, true, '^/journal/(.*)$ → /news/$1'],
    'one it can’t' => ['/(\w+)/\1/', '/$1/', 0, false, '/(\w+)/\1/ → /$1/'],
    'one that leads to an element' => ['^/journal/', '/news', 12, true, '^/journal/ → /news'],
]);

it('takes an address from an environment variable, but no secret', function(string $value, array $outcome) {
    OtherPluginData::retour();
    Craft::$app->getDb()->createCommand()->delete('{{%retour_static_redirects}}')->execute();
    $now = '2026-05-01 10:00:00';
    OtherPluginData::insert('retour_static_redirects', ['associatedElementId' => 0, 'enabled' => true, 'redirectSrcUrl' => '/from-env', 'redirectSrcUrlParsed' => '/from-env', 'redirectDestUrl' => '$QS_TEST_TARGET', 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => craft\helpers\StringHelper::UUID()]);
    putenv("QS_TEST_TARGET=$value");
    $_SERVER['QS_TEST_TARGET'] = $_ENV['QS_TEST_TARGET'] = $value;
    try {
        $report = import('retour');
        expect(outcomes($report, Retour::REDIRECTS))->toBe($outcome)
            ->and(json_encode($report->toArray()))->not->toContain('hunter2');
    } finally {
        putenv('QS_TEST_TARGET');
        unset($_SERVER['QS_TEST_TARGET'], $_ENV['QS_TEST_TARGET']);
    }
})->with([
    ['https://shop.example.com/new', ['new' => 1]],
    ['/new', ['new' => 1]],
    ['hunter2', ['left' => 1]],
]);

it('understands addresses of sites in a folder, as Retour does', function(?string $site, string $source, string $target, bool $isPattern, array $expected) {
    OtherPluginData::retour();
    Craft::$app->getDb()->createCommand()->delete('{{%retour_static_redirects}}')->execute();
    OtherPluginData::insert('retour_static_redirects', [
        'siteId' => $site !== null ? SeedProject::siteId($site) : null, 'associatedElementId' => 0, 'enabled' => true, 'redirectSrcUrl' => $source, 'redirectSrcUrlParsed' => $source,
        'redirectMatchType' => $isPattern ? 'regexmatch' : 'exactmatch', 'redirectDestUrl' => $target, 'dateCreated' => '2026-01-01 00:00:00', 'dateUpdated' => '2026-01-01 00:00:00', 'uid' => craft\helpers\StringHelper::UUID(),
    ]);
    $report = import('retour');
    expect(outcomes($report, Retour::REDIRECTS))->toBe(['new' => 1], json_encode($report->notes()));
    $rule = (new Query())->select(['siteId', 'source', 'target'])->from(Table::REDIRECTS)->where(['origin' => 'import'])->orderBy(['id' => SORT_DESC])->one();
    expect([$rule['siteId'] !== null ? Craft::$app->getSites()->getSiteById((int)$rule['siteId'])->handle : null, $rule['source'], $rule['target']])->toBe($expected);
})->with([
    'with the folder' => ['qsDe', '/de/alt', '/de/neu', false, ['qsDe', '/alt', '/neu']],
    'without it' => ['qsDe', '/alt', '/neu', false, ['qsDe', '/alt', '/neu']],
    'for all sites' => [null, '/de/alt', '/neu', false, ['qsDe', '/alt', '/neu']],
    'only looks like it' => [null, '/deals', '/de/angebote', false, [null, '/deals', '/de/angebote']],
    'a pattern' => [null, '^\/de\/blog/(.*)$', '/de/aktuell/$1', true, ['qsDe', '^\/blog/(.*)$', '/aktuell/$1']],
]);

it('changes nothing when Retour is imported again', function() {
    OtherPluginData::retour();
    import('retour');
    $state = static fn(): array => [(new Query())->from(Table::REDIRECTS)->orderBy('id')->all(), (new Query())->from(Table::NOT_FOUND)->orderBy('id')->all()];
    $after = $state();
    $again = import('retour');
    expect(outcomes($again, Retour::REDIRECTS))->toBe(['same' => 10, 'left' => 1])
        ->and(outcomes($again, Retour::MISSING))->toBe(['same' => 3, 'left' => 2])
        ->and($again->hasChanges())->toBeFalse()
        ->and($state())->toBe($after);

    // A rule that somebody has changed since stays, unless they say otherwise.
    Craft::$app->getDb()->createCommand()->update(Table::REDIRECTS, ['target' => '/elsewhere'], ['source' => '/old-about'])->execute();
    expect(outcomes(import('retour'), Retour::REDIRECTS))->toBe(['kept' => 1, 'same' => 9, 'left' => 1])
        ->and((new Query())->select(['target'])->from(Table::REDIRECTS)->where(['source' => '/old-about'])->scalar())->toBe('/elsewhere')
        ->and(outcomes(import('retour', isReplacing: true), Retour::REDIRECTS))->toBe(['replaced' => 1, 'same' => 9, 'left' => 1])
        ->and((new Query())->select(['target'])->from(Table::REDIRECTS)->where(['source' => '/old-about'])->scalar())->toBe('/about');
});

it('brings over whose site it is', function() {
    $source = OtherPluginData::seomatic();
    $report = import('seomatic');
    $identities = Plugin::getInstance()->getIdentities();
    expect($report->total(Seomatic::IDENTITY))->toBe(count(array_filter($source['metabundles'], static fn(array $row): bool => $row['sourceBundleType'] === '__GLOBAL_BUNDLE__')))
        ->and($identities->get(SeedProject::siteId('default'))->toArray())->toBe([
            'type' => 'localBusiness',
            'name' => 'Northwind Cycles',
            'alternateName' => 'Northwind',
            'description' => 'The bicycle shop in the old town.',
            'legalName' => 'Northwind Cycles Ltd',
            'businessType' => 'BikeStore',
            'logo' => (int)SeedProject::element('image')->id,
            'email' => 'shop@example.test',
            'telephone' => '+44 20 7946 0000',
            'street' => 'Market Square 4',
            'locality' => 'Oldtown',
            'region' => 'Kent',
            'postalCode' => 'ZZ1 1ZZ',
            'country' => 'GB',
            'latitude' => 51.5,
            'longitude' => -0.12,
            'openingHours' => [
                ['days' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'opens' => '09:00', 'closes' => '18:00'],
                ['days' => ['Saturday'], 'opens' => '10:00', 'closes' => '14:00'],
            ],
            'priceRange' => '$$',
            'foundingDate' => '1998-04-01',
            'profiles' => ['https://x.com/northwindcycles', 'https://www.instagram.com/northwindcycles'],
            'xHandle' => 'northwindcycles',
            'verification' => ['google' => 'google-code-1', 'bing' => 'BINGCODE1', 'pinterest' => 'pinterest-code-1', 'facebook' => 'facebook-code-1'],
        ]);
});

it('brings over what applies to each kind of pages', function() {
    $source = OtherPluginData::seomatic();
    $report = import('seomatic');
    $found = array_filter($source['metabundles'], static fn(array $row): bool => $row['sourceBundleType'] !== '__GLOBAL_BUNDLE__');
    // Craft 6 has no category groups.
    expect($report->total(Seomatic::DEFAULTS))->toBe(count($found));

    expect(Plugin::getInstance()->getDefaults()->get('site'))->toEqual(['title' => '{site.name} {separator} {title}', 'separator' => '|', 'xCard' => 'summary'])
        ->and(seoDefaults('qsHome', 'default'))->toEqual(['title' => '{site.name} {separator} Bicycles in the old town', 'description' => 'City bikes, repairs and rentals.', 'socialTitle' => 'Bicycles in the old town'])
        ->and(seoDefaults('qsPages', 'default'))->toEqual(['title' => '{title} | {section.name}', 'description' => '{field:qsBody}', 'socialImage' => 'field:qsImage', 'socialTitle' => '{title} | {section.name}'])
        ->and(seoDefaults('qsNews', 'default'))->toEqual(['description' => '{field:qsSummary}', 'socialImage' => 'field:qsImage', 'news' => true, 'schemaType' => 'NewsArticle'])
        ->and(seoDefaults('qsNews', 'qsDe'))->toEqual(['xCard' => 'summary_large_image', 'title' => '{site.name} {separator} Aktuell: {title}', 'description' => '{field:qsSummary}', 'socialTitle' => 'Aktuell: {title}'])
        ->and(seoDefaults('qsSamples', 'default'))->toEqual(['description' => 'An example of {type.name}.', 'noindex' => true, 'nofollow' => true, 'sitemap' => false])
        // SEOmatic's sections have a card of their own, which isn't the site's. What's the same in all sites is saved once.
        ->and(seoDefaults('qsNewsIndex'))->toBe(['xCard' => 'summary_large_image'])
        ->and(seoDefaults('qsNewsIndex', 'default'))->toBe([]);
    $site = Craft::$app->getSites()->getPrimarySite()->getName();
    expect(noteOn($report, "Samples – $site"))->toContain('Twig code')->toContain('{%')
        // A single has one page, so its image can go there.
        ->and(seoOf('home'))->toBe(['socialImage' => (int)SeedProject::element('wideImage')->id]);
});

it('brings over what editors have said about pages', function() {
    $source = OtherPluginData::seomatic();
    $before = seoOf('history');
    $dry = import('seomatic', isDryRun: true);
    expect(seoOf('history'))->toBe($before);
    $report = import('seomatic');
    expect($report->toArray())->toBe($dry->toArray());

    // Two of the values in the fixture are of pages where nobody has typed anything.
    $isTyped = static fn(array $value): bool => array_filter($value['value']['metaGlobalVars']) !== [];
    expect($report->total(Seomatic::PAGES))->toBe(count(array_filter($source['values'], $isTyped)))
        ->and(outcomes($report, Seomatic::PAGES))->toBe(['new' => 5])
        // SEOmatic leaves the site's name out for all of this section's pages.
        ->and(seoOf('about'))->toBe([
            'title' => 'Who we are',
            'description' => 'The people behind the shop, since 1998.',
            'socialTitle' => 'Meet the shop',
            'socialDescription' => 'Say hello.',
            'socialImage' => (int)SeedProject::element('wideImage')->id,
        ])
        // Editors don't see where the site's name goes, so SEOmatic ignores that one says something else.
        ->and(seoOf('about', 'qsDe'))->toBe(['title' => '{site.name} {separator} Wer wir sind', 'socialTitle' => 'Wer wir sind'])
        ->and(seoOf('team'))->toBe(['noindex' => true, 'canonical' => '/about', 'sitemap' => false])
        ->and(seoOf('history'))->toBe(['title' => '{title} since 1998', 'description' => '{field:qsSummary}', 'keywords' => ['history', 'workshop', 'kettle'], 'socialTitle' => '{title} since 1998'])
        ->and(seoOf('launch'))->toBe(['socialImage' => (int)SeedProject::element('image')->id])
        ->and(noteOn($report, 'Spring launch – ' . Craft::$app->getSites()->getPrimarySite()->getName()))->toContain('Twig code');
});

it('brings over further addresses for the sitemap', function() {
    OtherPluginData::seomatic();
    expect(outcomes(import('seomatic'), Seomatic::ADDRESSES))->toBe(['new' => 1])
        ->and(StoredSettings::get()->sitemapPages)->toContain(['site' => 'default', 'path' => 'shop-window']);
});

it('keeps social titles as SEOmatic makes them', function(array $vars, string $position, ?string $otherwise, ?string $expected) {
    $texts = new SeomaticTexts($vars, [], static fn(): bool => false);
    expect($texts->social($position, $otherwise)['socialTitle'] ?? null)->toBe($expected);
})->with([
    'the title for search, without the site’s name' => [['seoTitle' => 'Sale'], 'none', 'Sale {separator} {site.name}', 'Sale'],
    'the same as there would be anyway' => [['seoTitle' => 'Sale'], 'after', 'Sale {separator} {site.name}', null],
    'the title of each page' => [['seoTitle' => '{title}'], 'none', '{title}', null],
    'the title of each page, with the site’s name' => [['seoTitle' => '{title}'], 'before', '{title}', '{site.name} {separator} {title}'],
    'one of its own' => [['seoTitle' => 'Sale', 'ogTitle' => 'Big sale'], 'none', 'Sale', 'Big sale'],
    'only one for X' => [['seoTitle' => 'Sale', 'ogTitle' => '{{ seomatic.meta.seoTitle }}', 'twitterTitle' => 'Big sale'], 'none', 'Sale', 'Big sale'],
    'nothing' => [[], 'none', null, null],
]);

it('gives a page its own social title where its kind has another', function() {
    OtherPluginData::seomatic();
    foreach ((new Query())->from('{{%seomatic_metabundles}}')->where(['sourceHandle' => 'qsPages', 'sourceSiteId' => SeedProject::siteId('qsDe')])->all() as $row) {
        Db::update('{{%seomatic_metabundles}}', ['metaGlobalVars' => Json::encode(['siteNamePosition' => 'after', 'ogSiteNamePosition' => 'after'] + Json::decode($row['metaGlobalVars']))], ['id' => $row['id']], [], false);
    }
    import('seomatic');
    expect(seoDefaults('qsPages', 'qsDe')['socialTitle'])->toEndWith('{separator} {site.name}')
        ->and(seoOf('about', 'qsDe'))->toBe(['title' => 'Wer wir sind {separator} {site.name}', 'socialTitle' => 'Wer wir sind {separator} {site.name}']);
});

it('changes nothing when SEOmatic is imported again', function() {
    OtherPluginData::seomatic();
    import('seomatic');
    $state = static fn(): array => [
        Craft::$app->getProjectConfig()->get(Plugin::PROJECT_CONFIG_PATH),
        StoredSettings::get()->getAttributes(),
        array_map(static fn(string $key): array => seoOf($key), ['home', 'about', 'team', 'history', 'launch']),
        (new Query())->select(['siteId', 'identity', 'description', 'socialImageId'])->from(Table::SITES)->orderBy('siteId')->all(),
        (new Query())->select(['dateUpdated'])->from('{{%elements}}')->orderBy('id')->column(),
        (int)(new Query())->from('{{%revisions}}')->count(),
        (int)(new Query())->from(Table::ACTIVITY)->count(),
    ];
    $after = $state();
    $again = import('seomatic');
    expect($again->hasChanges())->toBeFalse()
        ->and(outcomes($again, Seomatic::PAGES))->toBe(['same' => 5])
        // SEOmatic's own robots.txt, which nobody has changed.
        ->and(outcomes($again, Seomatic::FILES))->toHaveKey('same')
        ->and($state())->toBe($after);

    // What somebody has changed since stays, unless they say otherwise.
    $about = SeedProject::element('about');
    $about->setFieldValue('qsSeo', ['title' => 'Mine'] + SeoField::valueOf($about)->all());
    // Only on this site: when Craft 5 copies a page to its other sites, it drops the values of fields whose plugin is gone.
    Craft::$app->getElements()->saveElement($about, false, false);
    Plugin::getInstance()->getDefaults()->save('site', null, null, ['separator' => '·'] + Plugin::getInstance()->getDefaults()->get('site'));
    $kept = import('seomatic');
    expect(outcomes($kept, Seomatic::PAGES))->toBe(['kept' => 1, 'same' => 4])
        ->and(noteOn($kept, mainSite()->getName()))->toContain('stays')->toEndWith(': Separator')
        ->and(seoOf('about')['title'])->toBe('Mine')
        ->and(Plugin::getInstance()->getDefaults()->get('site')['separator'])->toBe('·')
        ->and(outcomes(import('seomatic', isReplacing: true), Seomatic::PAGES))->toBe(['replaced' => 1, 'same' => 4])
        ->and(seoOf('about')['title'])->toBe('Who we are')
        ->and(Plugin::getInstance()->getDefaults()->get('site')['separator'])->toBe('|');
});

it('says so where the project config can’t change, and brings over the rest', function() {
    OtherPluginData::seomatic();
    $before = Craft::$app->getProjectConfig()->get(Plugin::PROJECT_CONFIG_PATH);
    Craft::$app->getConfig()->getGeneral()->allowAdminChanges = false;
    try {
        $report = import('seomatic');
    } finally {
        Craft::$app->getConfig()->getGeneral()->allowAdminChanges = true;
    }
    expect($report->counts(Seomatic::DEFAULTS)['new'])->toBe(0)
        ->and(implode(' ', array_column($report->notes(), 'message')))->toContain('part of the project config')
        ->and(Craft::$app->getProjectConfig()->get(Plugin::PROJECT_CONFIG_PATH))->toBe($before)
        ->and(outcomes($report, Seomatic::PAGES))->toBe(['new' => 5])
        ->and(outcomes($report, Seomatic::ADDRESSES))->toBe(['left' => 1]);
});

it('turns the usual Twig code into placeholders, and leaves the rest to people', function(string $twig, ?string $text) {
    expect(TwigTexts::convert($twig, static fn(string $handle): bool => $handle === 'intro'))->toBe($text);
})->with([
    ['Just text', 'Just text'],
    ['{{ entry.title }} – {{ siteName }}', '{title} – {site.name}'],
    ['{entry.title} | {title}', '{title} | {title}'],
    ['{{ object.entry.title|striptags|raw }}', '{title}'],
    ['{{ seomatic.helper.extractSummary(seomatic.helper.extractTextFromField(entry.intro)) }}', '{field:intro}'],
    ['{{ seomatic.helper.truncateOnWord(entry.intro, 150, "…") }}', '{field:intro}'],
    ['{{ entry.intro }} by {{ entry.author.fullName }}', '{field:intro} by {author.name}'],
    ['{{ category.group.name }}, {{ product.type.name }}, {{ entry.type.name }}', '{section.name}, {section.name}, {type.name}'],
    ['{{ entry.getParent().title }} {{ now|date("Y") }}', '{parent.title} {year}'],
    ['{# a note #}{{- seomatic.site.siteName -}}', '{site.name}'],
    ['{{ entry.unknownField }}', null],
    ['{{ entry.title|upper }}', null],
    ['{{ craft.app.config.general.securityKey }}', null],
    ['{% if entry.intro %}yes{% endif %}', null],
    ['{{ entry.intro ?? entry.title }}', null],
]);
