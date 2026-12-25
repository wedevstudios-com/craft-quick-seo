<?php

use craft\elements\Entry;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\models\SeoValue;
use wedevstudios\quickseo\models\SiteIdentity;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\tests\Support\CraftApp;
use wedevstudios\quickseo\tests\Support\SeedProject;

function pageOf(string $key, string $site = 'default', int $page = 1): wedevstudios\quickseo\models\PageSeo
{
    return Plugin::getInstance()->getPages()->forElement(SeedProject::element($key, $site), $page);
}

function setSeo(string $key, array $values, string $site = 'default'): void
{
    $element = SeedProject::element($key, $site);
    $element->setFieldValue('qsSeo', $values);
    SeedProject::save($element);
}

function entryTypeUid(string $handle): string
{
    return Craft::$app->getEntries()->getEntryTypeByHandle($handle)->uid;
}

function sectionUid(string $handle): string
{
    return Craft::$app->getEntries()->getSectionByHandle($handle)->uid;
}

it('describes a page nobody configured', function() {
    $page = pageOf('about');

    expect($page->title)->toBe('About us – Quick SEO Tests')
        ->and($page->description)->toBe('Who we are and how the shop started.')
        ->and($page->url)->toBe('https://test.example.test/about')
        ->and($page->canonical)->toBe('https://test.example.test/about')
        ->and($page->robotsContent())->toBe('max-snippet:-1, max-image-preview:large, max-video-preview:-1')
        ->and($page->social['title'])->toBe('About us')
        ->and($page->social['locale'])->toBe('en_US')
        ->and($page->social['image']['alt'])->toBe('Four people around a table with a laptop')
        ->and([$page->social['image']['width'], $page->social['image']['height']])->toBe([1200, 630])
        ->and($page->social['image']['url'])->toStartWith('https://test.example.test/qs-images/')
        ->and($page->social['card'])->toBe('summary_large_image');
});

it('takes the description from the text when there is no summary', function() {
    expect(pageOf('history')->description)->toStartWith('This page is about our history.')
        ->and(mb_strlen(pageOf('history')->description))->toBeLessThanOrEqual(160);
});

it('gives the home page the site’s name until someone writes a title', function() {
    expect(pageOf('home')->title)->toBe('Quick SEO Tests')
        ->and(pageOf('home')->url)->toBe('https://test.example.test/');

    Plugin::getInstance()->getIdentities()->save(SeedProject::siteId('default'), SiteIdentity::from(['name' => 'Northwind Cycles']));
    expect(pageOf('home')->title)->toBe('Northwind Cycles')
        ->and(pageOf('about')->title)->toBe('About us – Northwind Cycles');

    setSeo('home', ['title' => 'Bicycles in the old town | {site.name}']);
    expect(pageOf('home')->title)->toBe('Bicycles in the old town | Northwind Cycles');
});

it('takes values from the field, then the entry type, the section and the site', function() {
    $defaults = Plugin::getInstance()->getDefaults();
    $main = Craft::$app->getSites()->getPrimarySite()->uid;
    $title = fn() => pageOf('launch')->title;

    $defaults->save('site', null, null, ['title' => '{title} (all sites)']);
    expect($title())->toBe('Spring launch (all sites)');
    $defaults->save('site', null, $main, ['title' => '{title} (site)']);
    expect($title())->toBe('Spring launch (site)')
        ->and(pageOf('launch', SeedProject::SITE_UK)->title)->toBe('Spring launch (all sites)');
    $defaults->save('section', sectionUid('qsNews'), null, ['title' => '{title} (section)', 'noindex' => true]);
    expect($title())->toBe('Spring launch (section)')
        ->and(pageOf('about')->title)->toBe('About us (site)');
    $defaults->save('section', sectionUid('qsNews'), $main, ['title' => '{title} (section, site)']);
    expect($title())->toBe('Spring launch (section, site)');
    $defaults->save('entryType', entryTypeUid('qsArticle'), null, ['title' => '{title} (type)', 'noindex' => false]);
    expect($title())->toBe('Spring launch (type)')
        ->and(pageOf('launch')->noindex)->toBeFalse()
        ->and(pageOf('event')->noindex)->toBeTrue();
    setSeo('launch', ['title' => 'Written by hand', 'noindex' => true]);
    expect($title())->toBe('Written by hand')
        ->and(pageOf('launch')->robotsContent())->toBe('noindex');
});

it('forgets defaults that are emptied', function() {
    $defaults = Plugin::getInstance()->getDefaults();
    $defaults->save('section', sectionUid('qsNews'), null, ['title' => 'X']);
    expect($defaults->get('section', sectionUid('qsNews')))->toBe(['title' => 'X']);
    $defaults->save('section', sectionUid('qsNews'), null, ['title' => ' ']);
    expect($defaults->get('section', sectionUid('qsNews')))->toBe([])
        ->and(pageOf('launch')->title)->toBe('Spring launch – Quick SEO Tests');
    expect(fn() => $defaults->save('section', 'a.b', null, []))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $defaults->save('elsewhere', null, null, []))->toThrow(InvalidArgumentException::class);
});

it('describes nested entries with a page of their own, and those without', function() {
    $chapter = pageOf('chapter1');
    $block = Plugin::getInstance()->getPages()->forElement(SeedProject::element('about')->getFieldValue('qsBlocks')->one());

    expect($chapter->title)->toBe('Getting started – Quick SEO Tests')
        ->and($chapter->canonical)->toBe('https://test.example.test/about/getting-started')
        ->and(array_column($chapter->alternates, 'hreflang'))->toBe(['en-US', 'de-DE', 'en-GB', 'x-default'])
        ->and($block->url)->toBe('')
        ->and($block->canonical)->toBeNull()
        ->and($block->alternates)->toBe([]);
});

it('lists the versions in other languages, all pointing at each other', function() {
    $expected = [
        ['hreflang' => 'en-US', 'url' => 'https://test.example.test/about/team'],
        ['hreflang' => 'de-DE', 'url' => 'https://test.example.test/de/ueber-uns/mannschaft'],
        ['hreflang' => 'en-GB', 'url' => 'https://uk.example.test/about/team'],
        ['hreflang' => 'x-default', 'url' => 'https://test.example.test/about/team'],
    ];
    foreach (['default', SeedProject::SITE_DE, SeedProject::SITE_UK] as $site) {
        expect(pageOf('team', $site)->alternates)->toBe($expected);
    }
});

it('leaves versions out that search engines may not show', function() {
    $languages = fn(string $site = 'default') => array_column(pageOf('team', $site)->alternates, 'hreflang');

    setSeo('team', ['noindex' => true], SeedProject::SITE_DE);
    expect($languages())->toBe(['en-US', 'en-GB', 'x-default'])
        ->and($languages(SeedProject::SITE_DE))->toBe([]);

    setSeo('team', ['canonical' => 'https://test.example.test/about/team'], SeedProject::SITE_UK);
    expect($languages())->toBe([]);

    setSeo('team', ['canonical' => '/about/team'], SeedProject::SITE_UK);
    setSeo('team', ['noindex' => false], SeedProject::SITE_DE);
    expect($languages())->toBe(['en-US', 'de-DE', 'en-GB', 'x-default']);

    // A version that's switched off.
    $german = SeedProject::element('team', SeedProject::SITE_DE);
    $german->setEnabledForSite(false);
    SeedProject::save($german);
    expect($languages())->toBe(['en-US', 'en-GB', 'x-default']);

    // A default that keeps a whole site out of search results.
    Plugin::getInstance()->getDefaults()->save('section', sectionUid('qsPages'), Craft::$app->getSites()->getSiteByHandle(SeedProject::SITE_UK)->uid, ['noindex' => true]);
    expect($languages())->toBe([]);
});

it('translates and propagates like any field', function() {
    setSeo('team', ['title' => 'The team']);

    expect(pageOf('team')->title)->toBe('The team')
        ->and(pageOf('team', SeedProject::SITE_DE)->title)->toBe('Mannschaft – Deutsch')
        // A new entry starts with the same value on every site.
        ->and(SeedProject::newEntry('qsPages', 'qsPage', 'New', 'new', ['qsSeo' => ['title' => 'Everywhere']])->id)->toBeInt();
    $id = Entry::find()->slug('new')->one()->id;
    foreach (['default', SeedProject::SITE_DE, SeedProject::SITE_UK] as $site) {
        expect(SeoField::valueOf(Entry::find()->id($id)->siteId(SeedProject::siteId($site))->one())->title)->toBe('Everywhere');
    }
});

it('keeps drafts and revisions apart from the page', function() {
    setSeo('launch', ['title' => 'Published']);
    $entry = SeedProject::element('launch');
    $draft = Craft::$app->getDrafts()->createDraft($entry, 1);
    $draft->setFieldValue('qsSeo', ['title' => 'In the draft']);
    SeedProject::save($draft);

    expect(pageOf('launch')->title)->toBe('Published')
        ->and(Plugin::getInstance()->getPages()->forElement($draft)->title)->toBe('In the draft');

    Craft::$app->getDrafts()->applyDraft($draft);
    expect(pageOf('launch')->title)->toBe('In the draft');

    $revision = Entry::find()->revisionOf($entry)->status(null)->orderBy('num asc')->one();
    expect(SeoField::valueOf($revision))->toBeInstanceOf(SeoValue::class);
});

it('keeps text that looks like code as text', function() {
    $title = '{{ craft.app.config.general.securityKey }} {% if 1 %} <script>alert(1)</script> {title} "x"';
    setSeo('launch', ['title' => $title, 'description' => '{field:qsSummary} {{ 7 * 7 }}']);
    Plugin::getInstance()->getIdentities()->save(SeedProject::siteId('default'), SiteIdentity::from(['name' => '{title} {{ 7 * 7 }}']));

    expect(pageOf('launch')->title)->toBe('{{ craft.app.config.general.securityKey }} {% if 1 %} <script>alert(1)</script> Spring launch "x"')
        ->and(pageOf('launch')->description)->toBe('Six new city bikes are in the shop. {{ 7 * 7 }}')
        // What a placeholder brings in isn't looked at again.
        ->and(pageOf('about')->title)->toBe('About us – {title} {{ 7 * 7 }}');
});

it('fills in every placeholder, and leaves separators out next to nothing', function() {
    $render = fn(string $template, string $key = 'team', array $context = []) => Plugin::getInstance()->getPlaceholders()->render(
        $template,
        $context + ['element' => SeedProject::element($key), 'siteId' => SeedProject::siteId('default'), 'separator' => '·'],
    );

    expect($render('{title} {separator} {parent.title} {separator} {site.name}'))->toBe('Team · About us · Quick SEO Tests')
        ->and($render('{title} {separator} {parent.title} {separator} {site.name}', 'about'))->toBe('About us · Quick SEO Tests')
        ->and($render('{parent.title} {separator} {title}', 'about'))->toBe('About us')
        ->and($render('{title} {separator} {field:qsBody}', 'team'))->toBe('Team')
        ->and($render('{section.name}/{type.name}'))->toBe('Pages/Page')
        ->and($render('{date}', 'launch'))->toBe('March 2, 2026')
        ->and($render('{field:nope|field:qsSummary|title}'))->toBe('The people in the workshop.')
        ->and($render('{parent.title}', 'chapter1'))->toBe('About us')
        ->and($render('{title} {separator} {page}', 'team', ['page' => 3]))->toBe('Team · Page 3')
        ->and($render('{year}'))->toBe(date('Y'))
        ->and(Plugin::getInstance()->getPlaceholders()->unknown('{title} {titel} {field:x|nope} {{ a }}'))->toBe(['titel', 'nope']);
});

it('names later pages of a list and points them at themselves', function() {
    $page = pageOf('newsIndex', page: 2);

    expect($page->title)->toBe('News – Quick SEO Tests – Page 2')
        ->and($page->canonical)->toBe('https://test.example.test/news' . (CraftApp::isCraft6() ? '?page=2' : '/p2'))
        ->and($page->alternates)->toBe([])
        ->and(pageOf('newsIndex', SeedProject::SITE_DE, 2)->title)->toContain('News index');
});

it('caches a page until something it shows changes', function() {
    // The cache has to see the changes, so they're committed.
    $this->withoutTransaction();
    pageOf('about');
    $queries = fn(callable $do) => queriesDuring($do);
    $about = SeedProject::element('about');
    expect($queries(fn() => Plugin::getInstance()->getPages()->forElement($about)))->toBe(0);

    // The asset it shows changes.
    $image = SeedProject::element('image');
    $alt = $image->alt;
    $image->alt = 'Changed';
    SeedProject::save($image);
    expect(pageOf('about')->social['image']['alt'])->toBe('Changed');
    $image->alt = $alt;
    SeedProject::save($image);
    expect(pageOf('about')->social['image']['alt'])->toBe($alt);
});

it('changes only what the user has permission for', function() {
    $field = SeoField::of(SeedProject::element('about'));
    $current = SeoValue::from(['title' => 'Old', 'canonical' => '/old', 'customSchema' => '{}']);
    $input = ['title' => 'New', 'noindex' => '1', 'canonical' => '/new', 'customSchema' => '[]'];
    $editor = userWith();
    $advanced = userWith(Permissions::EDIT_ADVANCED);
    $all = userWith(Permissions::EDIT_ADVANCED, Permissions::EDIT_CUSTOM_SCHEMA);

    expect($field->applyInput($input, $current, $editor)->toArray())->toEqualCanonicalizing(['title' => 'New', 'canonical' => '/old', 'customSchema' => '{}'])
        ->and($field->applyInput($input, $current, $advanced)->toArray())->toEqualCanonicalizing(['title' => 'New', 'noindex' => true, 'canonical' => '/new', 'customSchema' => '{}'])
        ->and($field->applyInput($input, $current, $all)->toArray())->toEqualCanonicalizing(['title' => 'New', 'noindex' => true, 'canonical' => '/new', 'customSchema' => '[]'])
        ->and($field->applyInput(['description' => 'Only this'], $current, $all)->title)->toBe('Old')
        ->and($field->applyInput('nonsense', $current, $all))->toBe($current);
});

it('refuses values that can’t work', function() {
    $entry = SeedProject::element('launch');
    $entry->setFieldValue('qsSeo', ['canonical' => 'javascript:alert(1)', 'customSchema' => '{broken']);

    expect(Craft::$app->getElements()->saveElement($entry))->toBeFalse()
        ->and(wedevstudios\quickseo\helpers\Compat::errors($entry))->toHaveCount(1);
});

it('gives the same output after its config is applied on another install', function() {
    $defaults = Plugin::getInstance()->getDefaults();
    $defaults->save('site', null, null, ['separator' => '|']);
    $defaults->save('section', sectionUid('qsNews'), null, ['title' => '{title} {separator} News', 'maxSnippet' => 100]);
    $before = pageOf('launch')->toArray();
    $config = Craft::$app->getProjectConfig()->get(Plugin::PROJECT_CONFIG_PATH);

    Craft::$app->getProjectConfig()->remove(Plugin::PROJECT_CONFIG_PATH);
    expect(pageOf('launch')->toArray())->not->toBe($before);
    Craft::$app->getProjectConfig()->set(Plugin::PROJECT_CONFIG_PATH, $config);
    expect(pageOf('launch')->toArray())->toBe($before);
});

it('keeps its defaults when Craft rebuilds the project config', function() {
    Plugin::getInstance()->getDefaults()->save('site', null, null, ['separator' => '|']);
    $event = new craft\events\RebuildConfigEvent(['config' => []]);
    Craft::$app->getProjectConfig()->trigger(craft\services\ProjectConfig::EVENT_REBUILD, $event);

    expect($event->config['quickSeo']['defaults']['site']['all'])->toBe(['separator' => '|']);
});

it('drops the defaults of a site that is gone', function() {
    $defaults = Plugin::getInstance()->getDefaults();
    $uid = Craft::$app->getSites()->getSiteByHandle(SeedProject::SITE_UK)->uid;
    $defaults->save('site', null, $uid, ['separator' => '|']);
    $defaults->save('section', sectionUid('qsNews'), $uid, ['title' => 'UK']);
    $defaults->save('section', sectionUid('qsNews'), null, ['title' => 'All']);
    $defaults->forget('site', $uid);

    expect($defaults->get('site', null, $uid))->toBe([])
        ->and($defaults->get('section', sectionUid('qsNews'), $uid))->toBe([])
        ->and($defaults->get('section', sectionUid('qsNews')))->toBe(['title' => 'All']);
    $defaults->forget('section', sectionUid('qsNews'));
    expect($defaults->get('section', sectionUid('qsNews')))->toBe([]);
});

it('describes pages that aren’t an element’s', function() {
    $page = Plugin::getInstance()->getPages()->forSite(SeedProject::siteId('default'), 'https://test.example.test/search', 'Search results');

    expect($page->title)->toBe('Search results – Quick SEO Tests')
        ->and($page->elementId)->toBeNull()
        ->and($page->canonical)->toBe('https://test.example.test/search');
});

it('describes categories and Commerce products', function() {
    expect(pageOf('topic')->title)->toBe('News – Quick SEO Tests')
        ->and(pageOf('topic')->canonical)->toBe('https://test.example.test/topics/news')
        ->and(pageOf('shirt')->title)->toBe('Cycling shirt – Quick SEO Tests')
        ->and(pageOf('shirt')->description)->toBe('A light shirt for warm days.')
        ->and(pageOf('shirt')->social['image']['alt'])->toBe('A red bicycle in front of a shop window');

    $type = craft\commerce\Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('qsClothing')->uid;
    Plugin::getInstance()->getDefaults()->save('productType', $type, null, ['title' => 'Buy {title}']);
    setSeo('topic', ['title' => 'All news']);
    expect(pageOf('shirt')->title)->toBe('Buy Cycling shirt')
        ->and(pageOf('topic')->title)->toBe('All news');
})->skip(fn() => CraftApp::isCraft6(), 'Craft Commerce has no Craft 6 release');

it('shows a site’s texts in its own language and direction', function() {
    $page = SeedProject::element('about', 'qsDe');
    $site = Craft::$app->getSites()->getSiteById($page->siteId);
    $previews = Plugin::getInstance()->getPreviews();
    expect($previews->forElement($page)['language'])->toBe(['lang' => 'de-DE', 'dir' => 'ltr']);

    $before = $site->language;
    try {
        $site->language = 'ar';
        expect($previews->forElement($page)['language'])->toBe(['lang' => 'ar', 'dir' => 'rtl']);
    } finally {
        $site->language = $before;
    }
});
