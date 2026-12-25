<?php

use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\Db;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\models\SeoValue;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\PageIndex;
use wedevstudios\quickseo\tests\Support\SeedProject;

function pageIndex(): PageIndex
{
    return Plugin::getInstance()->getPageIndex();
}

function indexAll(): void
{
    Db::delete(Table::PAGES);
    // A rebuild that waits in the queue would make this one step aside.
    Craft::$app->getCache()->flush();
    pageIndex()->rebuildStep(null, 0, 'test');
}

/** @return string[] Names of the pages a filter finds, in order */
function found(array $criteria, string $site = 'default'): array
{
    return array_column(pageIndex()->find(SeedProject::siteId($site), $criteria, 100)['rows'], 'name');
}

function indexRow(string $key, string $site = 'default'): ?array
{
    $element = SeedProject::element($key, $site);
    pageIndex()->update($element::class, [$element->id]);

    return pageIndex()->rowFor($element);
}

beforeEach(fn() => indexAll());

it('lists the pages of each site', function() {
    $counts = pageIndex()->counts(SeedProject::siteId('default'));

    expect($counts['all'])->toBeGreaterThan(10)
        ->and(found([]))->toHaveCount($counts['all'])->toContain('About us', 'Northwind Cycles', 'Getting started')
        ->and(found([], SeedProject::SITE_DE))->toContain('Über uns')->not->toContain('About us');
});

it('knows where titles and descriptions come from', function() {
    expect(indexRow('launch'))->toMatchArray(['description' => 'Six new city bikes are in the shop.', 'descriptionSource' => 'summary'])
        ->and(found(['filter' => 'no-description']))->toContain('History')->not->toContain('Spring launch');
    expect(indexRow('history'))->toMatchArray(['titleSource' => 'default', 'descriptionSource' => 'content', 'noindex' => false, 'inSitemap' => true]);

    setSeo('history', ['title' => 'Our story', 'description' => 'How it all began.', 'noindex' => true]);
    expect(indexRow('history'))->toMatchArray(['title' => 'Our story', 'titleSource' => 'own', 'description' => 'How it all began.', 'descriptionSource' => 'own', 'noindex' => true, 'inSitemap' => false]);
});

it('finds pages with a poor score, and not all that could be better', function() {
    Db::update(Table::PAGES, ['score' => PageIndex::FAIR_SCORE], ['siteId' => SeedProject::siteId('default')]);
    Db::update(Table::PAGES, ['score' => PageIndex::FAIR_SCORE - 1], ['siteId' => SeedProject::siteId('default'), 'elementId' => SeedProject::element('history')->id]);

    expect(found(['filter' => 'low-score']))->toBe(['History'])
        ->and(pageIndex()->counts(SeedProject::siteId('default'))['low-score'])->toBe(1);
});

it('finds pages without a description, hidden pages and pages with the same title', function() {
    $before = pageIndex()->counts(SeedProject::siteId('default'))['same-title'];
    setSeo('about', ['title' => 'Same title', 'description' => 'Text']);
    setSeo('team', ['title' => 'SAME title']);
    setSeo('history', ['title' => 'Same title', 'noindex' => true]);
    indexAll();

    // Nobody sees the description of a hidden page.
    expect(found(['filter' => 'no-description']))->not->toContain('History')->not->toContain('About us')
        ->and(found(['filter' => 'hidden']))->toBe(['History'])
        // What search engines can't see doesn't compete.
        ->and(array_values(array_diff(found(['filter' => 'same-title']), ['News'])))->toEqualCanonicalizing(['About us', 'Team'])
        ->and(pageIndex()->counts(SeedProject::siteId('default')))->toMatchArray(['hidden' => 1, 'same-title' => $before + 2, 'scored' => pageIndex()->counts(SeedProject::siteId('default'))['all']]);
});

it('searches names, addresses and search titles', function() {
    expect(found(['search' => 'spring LAUNCH']))->toBe(['Spring launch'])
        ->and(found(['search' => 'about/team']))->toBe(['Team'])
        ->and(found(['search' => '%']))->toBe([])
        ->and(found(['source' => 'section:' . sectionUid('qsNews'), 'sort' => 'title']))->toBe(['Open day', 'Spring launch']);
});

it('leaves out pages nobody can open', function() {
    $entry = SeedProject::element('team');
    $entry->enabled = false;
    SeedProject::save($entry);
    $entry = SeedProject::element('history');
    $entry->expiryDate = new DateTime('-1 day');
    SeedProject::save($entry);
    Craft::$app->getElements()->deleteElement(SeedProject::element('launch'));
    indexAll();

    expect(found([]))->not->toContain('Team', 'History', 'Spring launch')->toContain('About us');
});

it('leaves out chapters of a page that nobody can open, until it’s back', function() {
    $rows = static fn(): array => (new Query())->select(['uri', 'liveFrom', 'liveUntil', 'inSitemap'])->from(Table::PAGES)
        ->where(['elementId' => [SeedProject::element('chapter1')->id, SeedProject::element('chapter2')->id], 'siteId' => SeedProject::siteId('default')])->indexBy('uri')->all();
    expect(array_column($rows(), 'inSitemap'))->toEqual([true, true]);

    $about = SeedProject::element('about');
    $about->enabled = false;
    SeedProject::save($about);
    // At once in the sitemap, and in the lists after the job.
    expect(array_filter(array_column($rows(), 'inSitemap')))->toBe([]);
    pageIndex()->update(Entry::class, [$about->id]);
    expect($rows())->toBe([]);

    $about->enabled = true;
    $about->expiryDate = new DateTime('+1 day');
    SeedProject::save($about);
    pageIndex()->update(Entry::class, [$about->id]);
    expect(array_column($rows(), 'inSitemap'))->toEqual([true, true])
        ->and(array_unique(array_column($rows(), 'liveUntil')))->toBe([Db::prepareDateForDb($about->expiryDate)]);

    // Another look has nothing to write.
    $before = $rows();
    pageIndex()->update(Entry::class, [$about->id]);
    expect($rows())->toBe($before);
});

it('only counts pages of the sections someone may see', function() {
    $user = userWith('viewEntries:' . sectionUid('qsNews'));
    $sources = pageIndex()->sourcesFor($user);

    expect($sources)->toBe(['section:' . sectionUid('qsNews')])
        ->and(pageIndex()->counts(SeedProject::siteId('default'), $sources)['all'])->toBe(2)
        ->and(pageIndex()->counts(SeedProject::siteId('default'), [])['all'])->toBe(0)
        ->and(pageIndex()->sourcesFor(new craft\elements\User(['admin' => true])))->toBeNull();
});

it('reads the rows of a whole list at once', function() {
    $entries = Entry::find()->section('qsPages')->all();
    expect(count($entries))->toBeGreaterThan(2)
        ->and(queriesDuring(static function() use ($entries): void {
            foreach ($entries as $entry) {
                pageIndex()->rowFor($entry);
            }
        }))->toBe(1);
});

it('offers columns only to people who may see them', function() {
    $columns = static fn(): array => array_keys(array_filter(Entry::tableAttributes(), static fn(string $key): bool => str_starts_with($key, 'quickSeo:'), ARRAY_FILTER_USE_KEY));
    setSeo('about', ['title' => 'A <b> title', 'noindex' => true]);
    indexAll();
    $entry = SeedProject::element('about');

    Craft::$app->getUser()->setIdentity(savedUserWith('nobody', 'accessCp'));
    expect($columns())->toBe([])
        ->and($entry->getAttributeHtml('quickSeo:title'))->toBe('');

    Craft::$app->getUser()->setIdentity(savedUserWith('somebody', 'accessCp', Permissions::VIEW_OVERVIEW));
    expect($columns())->toBe(['quickSeo:score', 'quickSeo:title', 'quickSeo:description', 'quickSeo:visibility'])
        ->and($entry->getAttributeHtml('quickSeo:title'))->toBe('A &lt;b&gt; title')
        ->and($entry->getAttributeHtml('quickSeo:visibility'))->toBe('Hidden');
});

it('saves only what somebody may change', function() {
    $entry = SeedProject::element('about');
    $section = sectionUid('qsPages');
    $peer = ["viewEntries:$section", "saveEntries:$section", "viewPeerEntries:$section", "savePeerEntries:$section", 'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid];
    $editor = Plugin::getInstance()->getPageEditor();

    expect($editor->save($entry, ['title' => 'New'], userWith()))->toBe('You can’t change this page.')
        ->and($editor->save($entry, ['title' => 'New', 'noindex' => true], userWith(...$peer)))->toBeNull();
    $value = SeedProject::element('about')->getFieldValue('qsSeo');
    expect($value)->toBeInstanceOf(SeoValue::class)
        ->and($value->title)->toBe('New')
        ->and($value->noindex)->toBeNull()
        ->and(pageIndex()->rowFor(SeedProject::element('about'))['title'])->toBe('New')
        ->and($editor->save($entry, ['noindex' => true], userWith(Permissions::EDIT_ADVANCED, ...$peer)))->toBeNull()
        ->and(SeedProject::element('about')->getFieldValue('qsSeo')->noindex)->toBeTrue()
        ->and($editor->save($entry, ['title' => '{nope}'], userWith(...$peer)))->toContain('{nope}');
});

it('has pages right after the install, before the queue has run', function() {
    Db::delete(Table::PAGES);
    pageIndex()->headStart();

    expect(found(['filter' => 'all']))->toContain('About us');
});
