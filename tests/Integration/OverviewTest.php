<?php

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\models\SiteIdentity;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\widgets\Overview as OverviewWidget;
use wedevstudios\quickseo\widgets\Pages as PagesWidget;

function overviewOf(string $what, string $site = 'default'): array
{
    return Plugin::getInstance()->getOverview()->$what(Craft::$app->getSites()->getSiteByHandle($site));
}

beforeEach(function() {
    Plugin::getInstance()->getSettings()->productionEnvironments = ['test'];
    indexAll();
});
afterEach(function() {
    Plugin::getInstance()->getSettings()->productionEnvironments = [];
});

it('says in one sentence how the site is doing', function() {
    expect(overviewOf('verdict')['state'])->toBe('good')
        ->and(overviewOf('verdict')['text'])->toContain('of them open to search');

    setSeo('home', ['noindex' => true]);
    expect(overviewOf('verdict')['title'])->toBe('The home page is hidden from search');

    Plugin::getInstance()->getDefaults()->save('site', null, null, ['noindex' => true]);
    indexAll();
    expect(overviewOf('verdict')['title'])->toBe('No page can appear in search results');

    Plugin::getInstance()->getSettings()->productionEnvironments = ['live'];
    expect(overviewOf('verdict')['state'])->toBe('info');
});

it('lists what to do, the worst first', function() {
    Compat::$httpHandler = new MockHandler([new Response(200, [], '<html><head><title>x</title></head></html>'), new Response(200, [], "User-agent: *\nDisallow: /"), new Response(200, [], '<html></html>')]);
    $check = Plugin::getInstance()->getOverview()->checkHead(Craft::$app->getSites()->getPrimarySite());
    $steps = overviewOf('steps');

    expect($check['error'])->toBeString()
        ->and($steps[0]['state'])->toBe('bad')
        ->and($steps[0]['title'])->toBe('The tags don’t reach your pages')
        ->and($steps[1]['title'])->toBe('Your robots.txt needs a look')
        ->and($steps[1]['text'])->toContain('keeps Google out')
        ->and($steps[2]['title'])->toBe('Search engines can’t open the sitemap')
        ->and($steps[3]['title'])->toContain('no description')
        ->and($steps[3]['url'])->toContain('show=no-description');
});

it('knows what is set up', function() {
    Craft::$app->getUser()->setIdentity(savedUserWith('viewer', 'accessCp', Permissions::VIEW_OVERVIEW));
    $setup = array_column(overviewOf('setup'), null, 'label');
    expect(array_column($setup, 'isDone'))->toBe([true, false, Plugin::getInstance()->getDefaults()->areChanged(), false, false, false, false])
        // Nobody gets links to screens they can't open.
        ->and($setup['Site name and logo']['url'])->toBeNull();

    Compat::$httpHandler = new MockHandler([
        new Response(200, [], pageHtml('home')),
        new Response(200, [], Plugin::getInstance()->getRootFiles()->robots(Craft::$app->getSites()->getPrimarySite())),
        new Response(200, [], Plugin::getInstance()->getSitemaps()->index(Craft::$app->getSites()->getPrimarySite())),
    ]);
    Plugin::getInstance()->getOverview()->checkHead(Craft::$app->getSites()->getPrimarySite());
    Plugin::getInstance()->getDefaults()->save('site', null, null, ['separator' => '|']);
    Plugin::getInstance()->getIdentities()->save(SeedProject::siteId('default'), SiteIdentity::from(['name' => 'Northwind', 'logo' => SeedProject::element('launch')->getFieldValue('qsImage')->one()->id]));
    expect(array_column(overviewOf('setup'), 'isDone'))->toBe([true, true, true, true, true, false, false]);

    Plugin::getInstance()->getSettings()->alertEmails = 'seo@example.test';
    expect(array_column(overviewOf('setup'), 'isDone', 'label')['Alerts when something goes wrong'])->toBeTrue();
});

it('adds the SEO field to entry types that miss it', function() {
    $this->changesLayouts = true;
    $setup = Plugin::getInstance()->getFieldSetup();
    $type = Craft::$app->getEntries()->getEntryTypeByHandle('qsEvent');
    $layout = $type->getFieldLayout();
    foreach ($layout->getTabs() as $tab) {
        $tab->setElements(array_filter($tab->getElements(), static fn($element): bool => !method_exists($element, 'getField') || $element->getField()->handle !== 'qsSeo'));
    }
    $type->setFieldLayout($layout);
    Craft::$app->getEntries()->saveEntryType($type);
    $key = "entryType:$type->uid";
    expect($setup->places()[$key]['hasField'])->toBeFalse();

    $setup->add([$key, 'entryType:nothing']);
    $tabs = Craft::$app->getEntries()->getEntryTypeByHandle('qsEvent')->getFieldLayout()->getTabs();
    expect($setup->places()[$key]['hasField'])->toBeTrue()
        ->and(end($tabs)->name)->toBe('SEO')
        ->and(Craft::$app->getEntries()->getEntryTypeByHandle('qsEvent')->getFieldLayout()->getFieldByHandle('qsSeo'))->not->toBeNull();
});

it('has dashboard widgets for people who may see the overview', function() {
    $launch = SeedProject::element('launch');
    $launch->setFieldValue('qsSummary', '');
    SeedProject::save($launch);
    indexAll();
    Craft::$app->getUser()->setIdentity(savedUserWith('nobody', 'accessCp'));
    expect(OverviewWidget::isSelectable())->toBeFalse()
        ->and((new OverviewWidget())->getBodyHtml())->toContain('don’t have permission');

    $user = savedUserWith('widgets', 'accessCp', Permissions::VIEW_OVERVIEW, 'viewEntries:' . sectionUid('qsNews'), ...array_map(static fn($site): string => "editSite:$site->uid", Craft::$app->getSites()->getAllSites()));
    Craft::$app->getUser()->setIdentity($user);
    // Craft remembers which sites the user before could edit.
    Craft::$app->getSites()->refreshSites();
    $html = (new PagesWidget())->getBodyHtml();
    expect((new OverviewWidget())->getBodyHtml())->toContain('Search engines can read this site')
        ->and($html)->toContain('Spring launch')
        // Only pages of sections the user may open.
        ->and($html)->not->toContain('History');
});
