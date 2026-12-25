<?php

use craft\commerce\Plugin as Commerce;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\tests\Support\CraftApp;
use wedevstudios\quickseo\tests\Support\SeedProject;

function clothing(): string
{
    return Commerce::getInstance()->getProductTypes()->getProductTypeByHandle('qsClothing')->uid;
}

it('treats products like any other page', function() {
    indexAll();
    later();
    Plugin::getInstance()->getSettings()->llmsTxt = true;
    $shirt = SeedProject::element('shirt');
    $site = siteOf();
    // Lists, the sitemap and llms.txt.
    expect(found(['search' => 'Cycling shirt']))->toBe(['Cycling shirt'])
        ->and((string)Plugin::getInstance()->getSitemaps()->file($site, 'sitemap-default-products-qsClothing-1'))->toContain('/shop/cycling-shirt</loc>')
        ->and((string)Plugin::getInstance()->getLlmsTxt()->text($site))->toContain('/shop/cycling-shirt');

    // CSV files, both ways.
    $csv = pageFiles()->csv($site);
    expect($csv)->toContain("$shirt->id,default,");
    $report = importPages("id,title,schemaType\n$shirt->id,Shirt for summer,Product\n");
    expect(array_filter($report->counts('pages')))->toBe(['new' => 1])
        ->and(SeoField::valueOf(SeedProject::element('shirt'))->title)->toBe('Shirt for summer');

    // GraphQL, by URI and as a field of the product.
    $scope = ["sites.$site->uid:read", 'productTypes.' . clothing() . ':read', 'quickSeo:read'];
    $page = gql('{ quickSeo(uri: "shop/cycling-shirt") { title jsonLd } products { quickSeo { title } } }', $scope);
    expect($page['errors'] ?? [])->toBe([])
        ->and($page['data']['quickSeo']['title'])->toBe('Shirt for summer')
        ->and($page['data']['quickSeo']['jsonLd'])->toContain('"@type":"ProductGroup"')
        ->and($page['data']['products'][0]['quickSeo']['title'])->toBe('Shirt for summer')
        ->and(gql('{ quickSeo(uri: "shop/cycling-shirt") { title } }', ["sites.$site->uid:read", 'quickSeo:read']))->toBe(['data' => ['quickSeo' => null]]);
})->skip(fn() => CraftApp::isCraft6(), 'Craft Commerce has no Craft 6 release');

it('sends visitors on when a product gets another address', function() {
    wedevstudios\quickseo\tests\Support\IntegrationTestCase::settleCaches();
    craft\helpers\Db::delete(wedevstudios\quickseo\db\Table::REDIRECTS);
    $shirt = SeedProject::element('shirt');
    $shirt->slug = 'summer-shirt';
    SeedProject::save($shirt);
    runQueue();
    expect(answerFor('/shop/cycling-shirt'))->toBe([301, 'https://test.example.test/shop/summer-shirt'])
        // The address on the other site is still the old one.
        ->and(answerFor('/shop/cycling-shirt', site: 'qsUk'))->toBeNull();
})->skip(fn() => CraftApp::isCraft6(), 'Craft Commerce has no Craft 6 release');

it('shows products only to those who may see their type', function() {
    indexAll();
    $sources = static fn(string ...$permissions): array => Plugin::getInstance()->getPageIndex()->sourcesFor(savedUserWith('shop' . count($permissions), 'accessCp', Permissions::BULK_EDIT, ...$permissions));
    expect($sources())->toBe([])
        ->and($sources('accessPlugin-commerce', 'commerce-viewProductType:' . clothing()))->toBe(['productType:' . clothing()]);
})->skip(fn() => CraftApp::isCraft6(), 'Craft Commerce has no Craft 6 release');
