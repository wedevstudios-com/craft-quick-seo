<?php

use wedevstudios\quickseo\models\SiteIdentity;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\schema\Catalogue;
use wedevstudios\quickseo\schema\CustomSchema;
use wedevstudios\quickseo\tests\Support\CraftApp;
use wedevstudios\quickseo\tests\Support\IntegrationTestCase;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\SeedSamples;

/**
 * The graph of an element's page, by the last part of each item's ID (or its type without one), read back from
 * the JSON the page would have.
 */
function graphOf(craft\base\ElementInterface $element): array
{
    $page = Plugin::getInstance()->getPages()->forElement($element);
    $json = Plugin::getInstance()->getSchemas()->json($page->schema);
    $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
    expect($data['@context'])->toBe('https://schema.org');
    $graph = [];
    foreach ($data['@graph'] as $node) {
        $graph[ltrim(strrchr($node['@id'] ?? '', '#') ?: $node['@id'] ?? $node['@type'], '#')] = $node;
    }

    return $graph;
}

/** Every ID an item points to that isn't in the graph. */
function danglingReferences(array $graph): array
{
    $ids = array_column($graph, '@id');
    $missing = [];
    $walk = function(array $node) use (&$walk, &$missing, $ids): void {
        if (array_keys($node) === ['@id'] && !in_array($node['@id'], $ids, true)) {
            $missing[] = $node['@id'];
        }
        foreach ($node as $value) {
            if (is_array($value)) {
                $walk($value);
            }
        }
    };
    $walk($graph);

    return $missing;
}

function saveIdentity(array $values, string $site = 'default'): void
{
    Plugin::getInstance()->getIdentities()->save(SeedProject::siteId($site), SiteIdentity::from($values));
}

const SHOP = [
    'name' => 'Northwind Cycles', 'type' => 'localBusiness', 'businessType' => 'BikeStore', 'telephone' => '+49 40 123456',
    'street' => 'Market Square 4', 'locality' => 'Hamburg', 'postalCode' => '20095', 'country' => 'de', 'latitude' => 53.55, 'longitude' => 9.99,
    'openingHours' => [['days' => ['Tuesday', 'Saturday'], 'opens' => '10:00', 'closes' => '18:00']], 'priceRange' => '€€',
    'profiles' => ['https://social.example.test/northwind'], 'xHandle' => 'northwind',
    'shipping' => [
        ['country' => 'DE', 'rate' => 4.95, 'currency' => 'EUR', 'freeFrom' => 40, 'handlingMin' => 0, 'handlingMax' => 1, 'transitMin' => 1, 'transitMax' => 3],
        ['country' => 'US', 'regions' => 'NY, CA', 'rate' => 19, 'currency' => 'EUR', 'handlingMin' => 0, 'handlingMax' => 1, 'transitMin' => 5, 'transitMax' => 12],
    ],
    'returns' => ['countries' => 'DE, AT', 'policy' => 'finite', 'days' => 30, 'fees' => 'free', 'method' => 'mail', 'url' => '/about'],
];

it('describes the website, who it belongs to and the page in one graph', function() {
    saveIdentity(SHOP + ['alternateName' => 'Northwind']);
    $graph = graphOf(SeedProject::element('team'));
    $home = 'https://test.example.test/';

    expect(array_keys($graph))->toBe(['website', 'identity', 'webpage', 'breadcrumb'])
        ->and($graph['website'])->toMatchArray(['@type' => 'WebSite', '@id' => "$home#website", 'name' => 'Northwind Cycles', 'alternateName' => 'Northwind', 'publisher' => ['@id' => "$home#identity"]])
        ->and($graph['identity'])->toMatchArray(['@type' => 'BikeStore', 'name' => 'Northwind Cycles', 'telephone' => '+49 40 123456', 'geo' => ['@type' => 'GeoCoordinates', 'latitude' => 53.55, 'longitude' => 9.99]])
        ->and($graph['identity']['address'])->toMatchArray(['streetAddress' => 'Market Square 4', 'addressCountry' => 'DE'])
        ->and($graph['identity']['openingHoursSpecification'][0]['dayOfWeek'])->toBe(['https://schema.org/Tuesday', 'https://schema.org/Saturday'])
        ->and($graph['identity']['sameAs'])->toBe(['https://social.example.test/northwind', 'https://x.com/northwind'])
        ->and($graph['webpage'])->toMatchArray(['@type' => 'WebPage', '@id' => "{$home}about/team#webpage", 'isPartOf' => ['@id' => "$home#website"], 'breadcrumb' => ['@id' => "{$home}about/team#breadcrumb"]])
        ->and(array_column($graph['breadcrumb']['itemListElement'], 'name', 'item'))->toBe([$home => 'Home', "{$home}about" => 'About us', "{$home}about/team" => 'Team'])
        ->and(danglingReferences($graph))->toBe([]);

    $graph = graphOf(SeedProject::element('home'));
    expect(array_keys($graph))->toBe(['website', 'identity', 'returns', 'webpage'])
        ->and($graph['webpage']['about'])->toBe(['@id' => "$home#identity"])
        ->and($graph['identity']['hasMerchantReturnPolicy'])->toBe(['@id' => "$home#returns"])
        ->and($graph['returns'])->toMatchArray(['applicableCountry' => ['DE', 'AT'], 'merchantReturnDays' => 30, 'returnFees' => 'https://schema.org/FreeReturn', 'merchantReturnLink' => "{$home}about"])
        ->and(danglingReferences($graph))->toBe([]);

    saveIdentity(['type' => 'person', 'name' => 'Ada Berg', 'jobTitle' => 'Mechanic', 'legalName' => 'Ignored']);
    expect(graphOf(SeedProject::element('home'))['identity'])->toMatchArray(['@type' => 'Person', 'name' => 'Ada Berg', 'jobTitle' => 'Mechanic'])->not->toHaveKey('legalName');
});

it('makes complete structured data for every type', function(string $type) {
    saveIdentity(SHOP);
    $element = SeedSamples::element($type);
    $definition = Catalogue::type($type);
    $graph = graphOf($element);

    expect(Plugin::getInstance()->getSchemas()->problems($element))->toBe([])
        ->and($graph['webpage']['@type'])->toBe($definition['page'] ?? 'WebPage')
        ->and(danglingReferences($graph))->toBe([]);
    if (isset($definition['properties'])) {
        expect($graph['main']['@type'])->toBe($definition['main'] ?? $type)
            ->and($graph['webpage']['mainEntity'])->toBe(['@id' => $graph['main']['@id']]);
        array_walk_recursive($graph['main'], fn(mixed $value) => expect($value)->not->toBeNull()->not->toBe(''));
    } else {
        expect($graph)->not->toHaveKey('main');
    }
})->with(fn() => SeedSamples::types());

it('turns fields into what each property needs', function() {
    saveIdentity(SHOP);
    $main = static fn(string $type): array => graphOf(SeedSamples::element($type))['main'];

    $event = $main('Event');
    expect(new DateTime($event['startDate']))->toEqual(new DateTime('2027-06-04T18:30:00+00:00'))
        ->and($event['location'])->toBe(['@type' => 'Place', 'name' => 'Market Hall', 'address' => ['@type' => 'PostalAddress', 'streetAddress' => 'Market Square 4', 'addressLocality' => 'Hamburg', 'postalCode' => '20095', 'addressCountry' => 'DE']])
        ->and($event['offers'])->toBe(['@type' => 'Offer', 'price' => 24.5, 'priceCurrency' => 'EUR', 'url' => 'https://test.example.test/samples/night-ride', 'availability' => 'https://schema.org/InStock'])
        ->and($event['eventStatus'])->toBe('https://schema.org/EventScheduled')
        ->and($event['organizer'])->toBe(['@id' => 'https://test.example.test/#identity'])
        ->and(array_column($event['performer'], 'name'))->toBe(['Ada Berg', 'Jonas Lind']);

    $recipe = $main('Recipe');
    expect($recipe['recipeIngredient'])->toBe(['400 g pasta', '2 tomatoes', 'A handful of basil'])
        ->and($recipe['recipeInstructions'][0])->toBe(['@type' => 'HowToStep', 'text' => 'Boil the pasta.'])
        ->and([$recipe['prepTime'], $recipe['cookTime'], $recipe['totalTime']])->toBe(['PT15M', 'PT1H30M', 'PT1H45M'])
        ->and($recipe['nutrition'])->toBe(['@type' => 'NutritionInformation', 'calories' => '640 calories'])
        ->and($recipe['aggregateRating'])->toBe(['@type' => 'AggregateRating', 'ratingValue' => 4.6, 'ratingCount' => 18])
        ->and($recipe['image'][0])->toMatchArray(['@type' => 'ImageObject', 'width' => 1600, 'height' => 900]);

    $job = $main('JobPosting');
    expect($job['description'])->toStartWith('<p>This page is about bicycle mechanic.')->toContain('</p><p>')
        ->and($job['employmentType'])->toBe('FULL_TIME')
        ->and($job['baseSalary'])->toBe(['@type' => 'MonetaryAmount', 'value' => ['@type' => 'QuantitativeValue', 'value' => 24.5, 'unitText' => 'HOUR'], 'currency' => 'EUR'])
        ->and($job['directApply'])->toBeTrue()
        ->and($job['identifier'])->toMatch('/^NW-\d{4}$/');

    expect($main('VideoObject'))->toMatchArray(['contentUrl' => 'https://media.example.test/video.mp4', 'duration' => 'PT1H30M'])
        ->and($main('Dataset')['distribution'][0]['encodingFormat'])->toBe('text/csv')
        ->and(array_column($main('CourseList')['itemListElement'], 'url', 'position'))->toHaveCount(3)->toContain('https://test.example.test/samples/course-brakes')
        ->and($main('SoftwareApplication')['offers'])->toBe(['@type' => 'Offer', 'price' => 0, 'priceCurrency' => 'EUR'])
        ->and($main('Product')['offers']['shippingDetails'])->toBe([['@id' => 'https://test.example.test/#shipping-1'], ['@id' => 'https://test.example.test/#shipping-2']]);
});

it('says what is missing, and leaves out what means nothing alone', function() {
    $element = SeedSamples::element('Event');
    $element->setFieldValues(['qsWhen' => null, 'qsAddress' => [], 'qsPrice' => null, 'qsPeople' => '']);
    SeedProject::save($element);
    $problems = array_column(Plugin::getInstance()->getSchemas()->problems($element), 'level', 'property');

    expect($problems)->toBe(['startDate' => 'required', 'locationAddress' => 'required', 'performer' => 'recommended', 'price' => 'recommended'])
        ->and(graphOf($element)['main'])->not->toHaveKey('offers')->not->toHaveKey('startDate');

    $list = SeedSamples::element('CourseList');
    $list->setFieldValue('qsRelated', [SeedSamples::element('Course')->id]);
    SeedProject::save($list);
    expect(Plugin::getInstance()->getSchemas()->problems($list)[0]['message'])->toContain('at least 3');
});

it('only lists public pages', function() {
    $course = SeedSamples::element('Course');
    $course->enabled = false;
    SeedProject::save($course);
    IntegrationTestCase::settleCaches();

    expect(array_column(graphOf(SeedSamples::element('CourseList'))['main']['itemListElement'], 'url'))->toHaveCount(2)
        ->not->toContain('https://test.example.test/samples/course-brakes');
});

it('takes the type from the section, or from the page itself', function() {
    $defaults = Plugin::getInstance()->getDefaults();
    expect(graphOf(SeedProject::element('launch')))->not->toHaveKey('main');

    $defaults->save('entryType', entryTypeUid('qsArticle'), null, ['schemaType' => 'NewsArticle']);
    $graph = graphOf(SeedProject::element('launch'));
    expect($graph['main'])->toMatchArray(['@type' => 'NewsArticle', 'headline' => 'Spring launch', 'publisher' => ['@id' => $graph['identity']['@id']]])
        ->and(pageOf('launch')->social)->toMatchArray(['type' => 'article', 'publishedTime' => $graph['main']['datePublished']])
        ->and(pageOf('launch', 'default', 2)->schema)->toHaveCount(4);

    setSeo('launch', ['schemaType' => 'none']);
    expect(graphOf(SeedProject::element('launch')))->not->toHaveKey('main');
    setSeo('launch', ['schemaType' => 'FAQPage']);
    expect(graphOf(SeedProject::element('launch')))->not->toHaveKey('main');
});

it('never shows a username as an author', function() {
    $user = craft\elements\User::find()->id(1)->one();
    $user->fullName = null;
    SeedProject::save($user);
    $article = graphOf(SeedSamples::element('Article'));
    expect($article['main']['author'])->toBe(['@id' => $article['identity']['@id']])
        ->and(Plugin::getInstance()->getPlaceholders()->render('{author.name}', ['element' => SeedSamples::element('Article'), 'siteId' => 1]))->toBe('');

    $user->fullName = 'Ada Berg';
    SeedProject::save($user);
    IntegrationTestCase::settleCaches();
    expect(graphOf(SeedSamples::element('BlogPosting'))['main']['author'])->toBe([['@type' => 'Person', 'name' => 'Ada Berg']]);
});

it('adds custom structured data without letting it replace the plugin’s own', function() {
    $element = SeedProject::element('about');
    $element->setFieldValue('qsSeo', ['customSchema' => json_encode(['@context' => 'https://schema.org', '@graph' => [
        ['@type' => 'Service', '@id' => '#repair', 'name' => 'Repairs at {site.name}', 'provider' => ['@id' => '#identity'], 'description' => '</script><script>alert(1)</script>'],
        ['@type' => 'Thing', '@id' => 'https://other.example.test/thing', 'subjectOf' => ['@type' => 'FAQPage', 'name' => 'Gone']],
    ]])]);
    // Saved without the field's checks, as an import could.
    Craft::$app->getElements()->saveElement($element, false);
    $graph = graphOf(SeedProject::element('about'));
    expect($graph['custom-repair'])->toMatchArray(['@id' => 'https://test.example.test/about#custom-repair', 'name' => 'Repairs at Quick SEO Tests', 'provider' => ['@id' => 'https://test.example.test/#identity']])
        ->and($graph)->toHaveKey('https://other.example.test/thing')
        ->and(Plugin::getInstance()->getHead()->html(pageOf('about')))->not->toContain('FAQPage')->not->toContain('<script>alert')->toContain('\u003C/script\u003E');

    $nodes = CustomSchema::nodes(
        [['@type' => 'Organization', '@id' => '#identity', 'name' => 'Mine'], ['@type' => 'Organization', '@id' => 'https://x.test/#identity', 'name' => 'Mine too']],
        ['#identity' => 'https://x.test/#identity'],
        'https://x.test/page',
        fn(string $text): string => $text,
    );
    expect(array_column($nodes, '@id'))->toBe(['https://x.test/page#custom-identity', 'https://x.test/page#custom-identity']);
});

it('refuses custom structured data that can’t be used', function(string $json, string $problem) {
    expect(implode(' ', CustomSchema::problems($json)))->toContain($problem);

    $element = SeedProject::element('about');
    $element->setFieldValue('qsSeo', ['customSchema' => $json]);
    expect(Craft::$app->getElements()->saveElement($element))->toBeFalse();
})->with([
    'broken JSON' => ['{"@type": "Thing"', 'isn’t valid JSON'],
    'plain text' => ['"Thing"', 'isn’t valid JSON'],
    'no type' => ['{"name": "Thing"}', 'needs a “@type”'],
    'a list of texts' => ['["Thing"]', 'must be an item'],
    'another vocabulary' => ['{"@context": "https://other.example", "@type": "Thing"}', 'https://schema.org'],
    'one of the plugin’s items' => ['{"@type": "Organization", "@id": "#identity", "name": "X"}', 'makes the item “#identity” itself'],
    'a retired type' => ['{"@type": "FAQPage"}', 'no longer shows “FAQ”'],
    'a retired type inside' => ['{"@type": "WebPage", "potentialAction": {"@type": "https://schema.org/SearchAction"}}', 'no longer shows “Sitelinks search box”'],
]);

it('never emits a retired type', function() {
    $retired = array_keys((require dirname(__DIR__, 2) . '/src/data/schema.php')['retired']);
    foreach ((require dirname(__DIR__, 2) . '/src/data/schema.php')['types'] as $name => $type) {
        expect(array_intersect([$name, $type['main'] ?? '', $type['page'] ?? '', ...array_values($type['objects'] ?? [])], $retired))->toBe([]);
    }

    $text = static fn(string $text): string => $text;
    foreach ([
        ['@type' => 'FAQPage'], ['@type' => ['WebPage', 'FAQPage']], ['@type' => 'http://schema.org/HowTo'], ['@type' => 'schema:ClaimReview'], ['@type' => 'Car'],
        ['@type' => ['VideoObject', 'LearningResource']], ['@type' => 'Quiz', 'learningResourceType' => 'Practice Problem'], ['@type' => 'SpecialAnnouncement'],
    ] as $node) {
        expect(CustomSchema::nodes($node, [], 'https://x.test/', $text))->toBe([])
            ->and(json_encode(CustomSchema::nodes(['@type' => 'Thing', 'about' => [$node, ['@type' => 'Thing']]], [], 'https://x.test/', $text)))->toBe('[{"@type":"Thing","about":[{"@type":"Thing"}]}]');
    }
    // Still used by Google in other ways.
    foreach ([['@type' => ['Product', 'Car']], ['@type' => 'Quiz', 'about' => 'Bikes'], ['@type' => 'Recipe', 'recipeInstructions' => [['@type' => 'HowToStep', 'text' => 'Mix']]]] as $node) {
        expect(CustomSchema::nodes($node, [], 'https://x.test/', $text))->toBe([$node]);
    }
});

it('finds the way to a page', function() {
    $crumbs = static fn(string $key, string $site = 'default'): array => array_column(pageOf($key, $site)->breadcrumbs, 'title', 'url');
    $base = 'https://test.example.test/';

    expect($crumbs('home'))->toBe([])
        ->and($crumbs('launch'))->toBe([$base => 'Home', "{$base}news" => 'News', "{$base}news/spring-launch" => 'Spring launch'])
        ->and($crumbs('chapter1'))->toBe([$base => 'Home', "{$base}about" => 'About us', "{$base}about/getting-started" => 'Getting started'])
        ->and(array_values($crumbs('team', SeedProject::SITE_DE)))->toBe([Plugin::getInstance()->getBreadcrumbs()->forElement(SeedProject::element('team', SeedProject::SITE_DE))[0]['title'], 'Über uns', 'Mannschaft']);

    setSeo('about', ['breadcrumbTitle' => 'About']);
    setSeo('home', ['breadcrumbTitle' => 'Start']);
    IntegrationTestCase::settleCaches();
    expect(array_values($crumbs('team')))->toBe(['Start', 'About', 'Team']);

    $about = SeedProject::element('about');
    $about->enabled = false;
    SeedProject::save($about);
    IntegrationTestCase::settleCaches();
    expect(array_values($crumbs('team')))->toBe(['Start', 'Team']);
});

it('keeps pages cached when a page above them changes in ways they don’t show', function() {
    $caches = Plugin::getInstance()->getCaches();
    $made = 0;
    $read = function() use ($caches, &$made): void {
        $caches->remember('test-crumbs', function() use (&$made): int {
            Plugin::getInstance()->getBreadcrumbs()->forElement(SeedProject::element('launch'));

            return ++$made;
        });
    };
    // The entry itself was read in there too, but only the listing page and the home page are saved here.
    $read();
    $home = SeedProject::element('home');
    $home->setFieldValue('qsBody', 'Something else about the shop.');
    SeedProject::save($home);
    IntegrationTestCase::settleCaches();
    $read();
    expect($made)->toBe(1);

    $listing = SeedProject::element('newsIndex');
    $listing->title = 'All news';
    SeedProject::save($listing);
    IntegrationTestCase::settleCaches();
    $read();
    expect($made)->toBe(2);
})->skip(fn() => CraftApp::isCraft6(), 'Craft 6 caches nothing inside a transaction that already changed something.');

it('changes the graph with what a template sets', function() {
    $current = Plugin::getInstance()->getCurrentPage();
    $current->set([
        'element' => SeedProject::element('about'),
        'title' => 'Set by the template',
        'breadcrumbs' => [['title' => 'Start', 'url' => '/'], ['title' => 'Here', 'url' => '/about']],
        'schema' => ['@type' => 'Service', 'name' => 'Repairs'],
    ]);
    $page = $current->seo();
    $graph = array_column($page->schema, null, '@type');

    expect($graph['WebPage']['name'])->toBe('Set by the template')
        ->and(array_column($graph['BreadcrumbList']['itemListElement'], 'name'))->toBe(['Start', 'Here'])
        ->and($graph['Service']['name'])->toBe('Repairs')
        ->and((new wedevstudios\quickseo\variables\QuickSeoVariable())->breadcrumbs())->toBe([['title' => 'Start', 'url' => 'https://test.example.test/'], ['title' => 'Here', 'url' => 'https://test.example.test/about']]);
});

it('describes a Commerce product as a complete merchant listing', function() {
    saveIdentity(SHOP);
    $type = craft\commerce\Plugin::getInstance()->getProductTypes()->getProductTypeByHandle('qsClothing');
    Plugin::getInstance()->getDefaults()->save('productType', $type->uid, null, ['schemaMap' => ['Product' => [
        'brand' => 'text:Northwind', 'size' => 'attribute:title', 'itemCondition' => 'text:NewCondition', 'gtin' => 'text:4006381333931',
    ]]]);
    $shirt = SeedProject::element('shirt');
    $large = $shirt->getVariants()->last();
    $large->basePromotionalPrice = 36;
    SeedProject::save($large);
    IntegrationTestCase::settleCaches();
    $shirt = SeedProject::element('shirt');
    $graph = graphOf($shirt);
    $group = $graph['main'];

    expect(Plugin::getInstance()->getSchemas()->problems($shirt))->toBe([])
        ->and($group)->toMatchArray(['@type' => 'ProductGroup', 'name' => 'Cycling shirt', 'productGroupID' => (string)$shirt->id, 'variesBy' => ['https://schema.org/size'], 'brand' => ['@type' => 'Brand', 'name' => 'Northwind']])
        ->and($group)->not->toHaveKey('offers')
        ->and(array_column($group['hasVariant'], 'name'))->toBe(['Cycling shirt – Small', 'Cycling shirt – Medium', 'Cycling shirt – Large'])
        ->and(array_column($group['hasVariant'], 'sku'))->toBe(['SHIRT-S', 'SHIRT-M', 'SHIRT-L'])
        ->and($group['hasVariant'][0])->toHaveKeys(['image', 'size', 'gtin', 'url'])
        ->and($group['hasVariant'][0]['offers'])->toMatchArray([
            '@type' => 'Offer', 'price' => 39, 'priceCurrency' => 'USD', 'availability' => 'https://schema.org/InStock', 'itemCondition' => 'https://schema.org/NewCondition',
            'hasMerchantReturnPolicy' => ['@id' => 'https://test.example.test/#returns'],
        ])
        ->and($group['hasVariant'][0]['offers']['url'])->toContain('variant=')
        ->and($group['hasVariant'][0]['offers']['shippingDetails'])->toHaveCount(2)
        ->and($group['hasVariant'][2]['offers'])->toMatchArray(['price' => 36, 'priceSpecification' => ['@type' => 'UnitPriceSpecification', 'priceType' => 'https://schema.org/StrikethroughPrice', 'price' => 42, 'priceCurrency' => 'USD']])
        ->and($graph['shipping-1'])->toMatchArray(['shippingRate' => ['@type' => 'MonetaryAmount', 'value' => 4.95, 'currency' => 'EUR'], 'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'DE']])
        ->and($graph['shipping-1']['deliveryTime']['transitTime'])->toBe(['@type' => 'QuantitativeValue', 'minValue' => 1, 'maxValue' => 3, 'unitCode' => 'DAY'])
        ->and($graph['shipping-2']['shippingDestination']['addressRegion'])->toBe(['NY', 'CA'])
        ->and(danglingReferences($graph))->toBe([]);
})->skip(fn() => CraftApp::isCraft6(), 'Commerce has no release for Craft 6 yet.');

it('follows a product’s stock, and describes one with a single variant as a product', function() {
    $shirt = SeedProject::element('shirt');
    $variants = $shirt->getVariants();
    foreach ($variants->slice(1) as $variant) {
        Craft::$app->getElements()->deleteElement($variant);
    }
    $small = $variants->first();
    $small->inventoryTracked = true;
    SeedProject::save($small);
    $product = graphOf(SeedProject::element('shirt'))['main'];
    expect($product)->toMatchArray(['@type' => 'Product', 'sku' => 'SHIRT-S', 'name' => 'Cycling shirt', 'url' => 'https://test.example.test/shop/cycling-shirt'])
        ->and($product['offers']['availability'])->toBe('https://schema.org/OutOfStock');

    $small->allowOutOfStockPurchases = true;
    SeedProject::save($small);
    expect(graphOf(SeedProject::element('shirt'))['main']['offers']['availability'])->toBe('https://schema.org/BackOrder');

    $small->availableForPurchase = false;
    SeedProject::save($small);
    expect(graphOf(SeedProject::element('shirt'))['main']['offers']['availability'])->toBe('https://schema.org/OutOfStock');
})->skip(fn() => CraftApp::isCraft6(), 'Commerce has no release for Craft 6 yet.');

it('shows new catalog prices once Commerce’s job has worked them out', function() {
    $price = fn(): mixed => graphOf(SeedProject::element('shirt'))['main']['hasVariant'][0]['offers']['price'];
    expect($price())->toBe(39);

    // As the job does: straight in the database, without saving the product.
    Craft::$app->getDb()->createCommand()->update('{{%commerce_purchasables_stores}}', ['basePrice' => 31])->execute();
    expect($price())->toBe(39);
    $queue = Craft::$app->getQueue();
    $queue->trigger(craft\queue\Queue::EVENT_AFTER_EXEC, new yii\queue\ExecEvent(['job' => new craft\commerce\queue\jobs\CatalogPricing()]));
    expect($price())->toBe(31);
})->skip(fn() => CraftApp::isCraft6(), 'Commerce has no release for Craft 6 yet.');
