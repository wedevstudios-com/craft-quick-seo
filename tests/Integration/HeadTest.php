<?php

use craft\models\GqlSchema;
use wedevstudios\quickseo\helpers\HeadHtml;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\models\SiteIdentity;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\tests\Support\CraftApp;
use wedevstudios\quickseo\tests\Support\IntegrationTestCase;
use wedevstudios\quickseo\tests\Support\SeedProject;

function asPage(string $key, string $site = 'default', array $changes = []): void
{
    Plugin::getInstance()->getCurrentPage()->set(['element' => SeedProject::element($key, $site)] + $changes);
}

function injected(string $html, int $status = 200): string
{
    return Plugin::getInstance()->getHead()->inject($html, $status);
}

/**
 * Says the site is live, so tags aren't all noindex.
 */
function onLiveSite(): void
{
    Plugin::getInstance()->getSettings()->productionEnvironments = ['test'];
}

function gql(string $query, array $scope): array
{
    $schema = new GqlSchema(['name' => 'Test ' . uniqid(), 'scope' => $scope, 'isPublic' => false]);
    Craft::$app->getGql()->flushCaches();
    // Craft 5 and Commerce keep arguments of the types that were just flushed: a request only has one schema.
    if (!CraftApp::isCraft6()) {
        Craft::$app->set('gql', craft\services\Gql::class);
    }
    if (Craft::$app->getPlugins()->getPlugin('commerce') !== null) {
        \craft\commerce\Plugin::getInstance()->set('variants', \craft\commerce\services\Variants::class);
    }

    return Craft::$app->getGql()->executeQuery($schema, $query);
}

beforeEach(function() {
    onLiveSite();
});

afterEach(function() {
    Plugin::getInstance()->getSettings()->productionEnvironments = [];
    Plugin::getInstance()->getSettings()->jsonEndpoint = false;
});

it('puts the tags where the title was', function() {
    asPage('about');
    $html = injected("<html>\n<head>\n<meta charset=utf-8>\n<!-- <title>Not this</title> -->\n<title>\n Old </title>\n<script>var a = '<title>x</title>'</script></head><body><svg><title>Icon</title></svg></body></html>");

    expect($html)->toStartWith("<html>\n<head>\n<meta charset=utf-8>\n<!-- <title>Not this</title> -->\n<title>About us – Quick SEO Tests</title>\n<meta name=\"description\"")
        ->and($html)->toEndWith("]}</script>\n<script>var a = '<title>x</title>'</script></head><body><svg><title>Icon</title></svg></body></html>")
        ->and($html)->not->toContain(' Old ')
        ->and(Plugin::getInstance()->getCurrentPage()->ownTitles())->toBe(['qs/entry' => 'Old']);
});

it('puts the tags after the character set, or first, when there is no title', function() {
    asPage('about');

    expect(injected('<head><meta charset="utf-8"><link rel="x"></head>'))->toStartWith("<head><meta charset=\"utf-8\">\n<title>About us")
        ->and(injected('<HEAD class="a"><link rel="x"></HEAD>'))->toStartWith("<HEAD class=\"a\">\n<title>About us")
        ->and(injected('<head><body>'))->toStartWith("<head>\n<title>About us")->toEndWith('<body>');
});

it('leaves what isn’t a page alone', function(string $html) {
    asPage('about');
    expect(injected($html))->toBe($html);
})->with(['', '<div>Fragment</div>', '{"head": true}', '<header><title>x</title></header>', '<!-- <head></head> --><p>x</p>']);

it('adds nothing when the template printed the tags', function() {
    asPage('about');
    $variable = new wedevstudios\quickseo\variables\QuickSeoVariable();
    $printed = (string)$variable->head();

    expect($printed)->toStartWith('<title>About us')
        ->and(injected("<head>$printed</head>"))->toBe("<head>$printed</head>");
});

it('prints stored text as text, never as code', function() {
    $evil = '"><script>alert(1)</script>{{ 7919 * 7907 }}\' onload=\'x {% dump %}</title>';
    setSeo('about', ['title' => $evil, 'description' => $evil, 'socialTitle' => $evil, 'socialDescription' => $evil, 'canonical' => '/a"><script>']);
    Plugin::getInstance()->getIdentities()->save(SeedProject::siteId('default'), SiteIdentity::from(['name' => $evil]));
    asPage('about');
    $html = injected('<head><title>x</title></head>');
    $head = HeadHtml::in($html);

    // The only script is the structured data, where the same text can't end it.
    preg_match_all('#<script[^>]*>(.*?)</script>#s', $html, $scripts);
    expect(substr_count($html, '<script'))->toBe(1)
        ->and($scripts[1])->toHaveCount(1)
        ->and(array_column(json_decode($scripts[1][0], true)['@graph'], 'name', '@type'))->toBe(['WebSite' => $evil, 'Organization' => $evil, 'WebPage' => $evil])
        ->and($html)->not->toContain('62615533')
        ->and($head->title())->toBe($evil)
        ->and($head->attributeOf('meta', 'name', 'description', 'content'))->toBe($evil)
        ->and($head->attributeOf('meta', 'property', 'og:title', 'content'))->toBe($evil)
        ->and($head->attributeOf('meta', 'property', 'og:site_name', 'content'))->toBe($evil)
        ->and($head->attributeOf('link', 'rel', 'canonical', 'href'))->toBe('https://test.example.test/a"><script>');

    // The same through GraphQL and JSON: the text as it is, for the front end to escape.
    $data = Plugin::getInstance()->getHead()->data(Plugin::getInstance()->getPages()->forElement(SeedProject::element('about')));
    expect($data['title'])->toBe($evil)->and(substr_count($data['html'], '<script'))->toBe(1);
});

it('lets a template change the page', function() {
    asPage('about', changes: [
        'title' => 'Chosen & set', 'description' => 'From the template', 'canonical' => '/elsewhere', 'nofollow' => true,
        'socialImage' => '/share.png', 'nonsense' => 1,
    ]);
    $head = HeadHtml::in(injected('<head><title>x</title></head>'));

    expect($head->title())->toBe('Chosen & set')
        ->and($head->attributeOf('meta', 'property', 'og:title', 'content'))->toBe('Chosen & set')
        ->and($head->attributeOf('meta', 'name', 'description', 'content'))->toBe('From the template')
        ->and($head->attributeOf('meta', 'name', 'robots', 'content'))->toStartWith('nofollow, max-snippet')
        ->and($head->attributeOf('link', 'rel', 'canonical', 'href'))->toBe('https://test.example.test/elsewhere')
        ->and($head->attributeOf('meta', 'property', 'og:image', 'content'))->toBe('https://test.example.test/share.png')
        // A copy of another page isn't a version in another language.
        ->and($head->has('link', 'rel', 'alternate'))->toBeFalse();
});

it('keeps what the template says on pages that aren’t an element’s', function() {
    $html = injected('<head><title>Search results</title><meta name="description" content="Mine"></head>');
    $head = HeadHtml::in($html);

    expect($html)->toStartWith("<head><title>Search results</title>\n<meta name=\"robots\"")
        ->and(substr_count($html, 'name="description"'))->toBe(1)
        ->and($head->attributeOf('meta', 'property', 'og:title', 'content'))->toBe('Search results')
        ->and(injected('<head></head>'))->toContain('<title>Quick SEO Tests</title>')
        // A page that keeps itself out of search needs nothing from the plugin.
        ->and(injected('<head><title>Invoice</title><meta name="robots" content="NOINDEX"></head>'))->toBe('<head><title>Invoice</title><meta name="robots" content="NOINDEX"></head>');
});

it('says only noindex on error pages', function() {
    asPage('about');
    expect(injected('<head><title>Not found</title></head>', 404))->toBe("<head><title>Not found</title>\n<meta name=\"robots\" content=\"noindex\"></head>")
        ->and(injected('<head><meta name="robots" content="noindex, x"></head>', 500))->toBe('<head><meta name="robots" content="noindex, x"></head>');
});

it('keeps every page out of search away from the live site', function() {
    Plugin::getInstance()->getSettings()->productionEnvironments = [];
    asPage('about');
    $head = HeadHtml::in(injected('<head></head>'));
    $data = Plugin::getInstance()->getHead()->data(Plugin::getInstance()->getPages()->forElement(SeedProject::element('about')));

    expect($head->attributeOf('meta', 'name', 'robots', 'content'))->toBe('noindex, nofollow')
        ->and($head->has('link', 'rel', 'alternate'))->toBeFalse()
        ->and($data['robots'])->toBe('noindex, nofollow')
        ->and($data['alternates'])->toBe([]);
});

it('prints verification codes and accounts', function() {
    Plugin::getInstance()->getIdentities()->save(SeedProject::siteId('default'), SiteIdentity::from([
        'verification' => ['google' => 'google-1', 'bing' => 'bing-1'], 'xHandle' => '@northwind', 'fediverseHandle' => '@shop@social.example',
    ]));
    asPage('about');

    expect(injected('<head></head>'))->toContain('<meta name="google-site-verification" content="google-1">')
        ->toContain('<meta name="msvalidate.01" content="bing-1">')
        ->toContain('<meta name="twitter:site" content="@northwind">')
        ->toContain('<meta name="fediverse:creator" content="@shop@social.example">');
});

it('finds only pages the public can open', function() {
    $sites = Craft::$app->getSites();
    $main = $sites->getPrimarySite();
    expect(PublicPages::find('about', $main)?->id)->toBe(SeedProject::element('about')->id)
        ->and(PublicPages::find('', $main)?->uri)->toBe('__home__')
        ->and(PublicPages::find('/about/', $main))->not->toBeNull()
        ->and(PublicPages::find('ueber-uns', $main))->toBeNull()
        ->and(PublicPages::find('ueber-uns', $sites->getSiteByHandle(SeedProject::SITE_DE)))->not->toBeNull();

    $entry = SeedProject::element('launch');
    $entry->expiryDate = new DateTime('-1 day');
    SeedProject::save($entry);
    expect(PublicPages::find('news/spring-launch', $main))->toBeNull();
    $entry->expiryDate = null;
    $entry->postDate = new DateTime('+1 day');
    SeedProject::save($entry);
    expect(PublicPages::find('news/spring-launch', $main))->toBeNull();
});

it('tells which site and page a URL is for', function(string $url, ?array $expected) {
    $found = PublicPages::locate($url);
    expect($found !== null ? [$found['site']->handle, $found['uri'], $found['page']] : null)->toBe($expected);
})->with(fn() => [
    ['https://test.example.test/', ['default', '', 1]],
    ['https://TEST.example.test/about/?utm_source=x#a', ['default', 'about', 1]],
    ['https://test.example.test/de/ueber-uns', ['qsDe', 'ueber-uns', 1]],
    ['https://test.example.test/desk', ['default', 'desk', 1]],
    ['https://uk.example.test/about', ['qsUk', 'about', 1]],
    ['https://test.example.test/news' . (CraftApp::isCraft6() ? '?page=3' : '/p3'), ['default', 'news', 3]],
    ['https://test.example.test:8080/about', null],
    ['https://example.com/about', null],
]);

it('gives GraphQL what the page prints', function() {
    $sections = array_map(fn($handle) => 'sections.' . sectionUid($handle) . ':read', ['qsPages', 'qsNews']);
    $site = 'sites.' . Craft::$app->getSites()->getPrimarySite()->uid . ':read';
    $fields = 'title description url canonical robots noindex language alternates { hreflang url } social { title description siteName image { url width height alt } } html tags { tag content attributes { name value } }';
    $query = "{ quickSeo(uri: \"about\") { $fields } entries(slug: \"about\") { quickSeo { $fields } } }";
    $result = gql($query, [...$sections, $site, 'quickSeo:read']);

    asPage('about');
    $head = HeadHtml::in(injected('<head></head>'));
    $page = $result['data']['quickSeo'] ?? null;
    expect($result['errors'] ?? [])->toBe([])
        ->and("<head>\n{$page['html']}</head>")->toBe(injected('<head></head>'))
        ->and($page['title'])->toBe($head->title())
        ->and($page['canonical'])->toBe($head->attributeOf('link', 'rel', 'canonical', 'href'))
        ->and($page['social']['image']['alt'])->toBe('Four people around a table with a laptop')
        ->and($result['data']['entries'][0]['quickSeo'])->toBe($page)
        ->and(array_map(fn(array $tag) => ['tag' => $tag['tag'], 'attributes' => array_column($tag['attributes'], 'value', 'name'), 'content' => (string)$tag['content']], $page['tags']))->toBe($head->tags());
});

it('shows GraphQL only what the schema may read', function() {
    $site = 'sites.' . Craft::$app->getSites()->getPrimarySite()->uid . ':read';
    $pages = 'sections.' . sectionUid('qsPages') . ':read';
    $about = '{ quickSeo(uri: "about") { title } }';

    // Without the component there's no such query or field.
    expect(json_encode(gql($about, [$site, $pages])))->not->toContain('About us')
        ->and(json_encode(gql('{ entries(slug: "about") { quickSeo { title } } }', [$site, $pages])))->not->toContain('About us')
        // Without the section, or the site, the page isn't there.
        ->and(gql($about, [$site, $pages, 'quickSeo:read'])['data']['quickSeo']['title'] ?? null)->toBe('About us – Quick SEO Tests')
        ->and(gql($about, [$site, 'sections.' . sectionUid('qsNews') . ':read', 'quickSeo:read']))->toBe(['data' => ['quickSeo' => null]])
        ->and(gql('{ quickSeo(uri: "ueber-uns", site: "qsDe") { title } }', [$site, $pages, 'quickSeo:read']))->toBe(['data' => ['quickSeo' => null]]);
});

it('reads and writes the SEO field through GraphQL', function() {
    $site = 'sites.' . Craft::$app->getSites()->getPrimarySite()->uid . ':read';
    $pages = 'sections.' . sectionUid('qsPages');
    setSeo('about', ['title' => 'Set', 'noindex' => true, 'keywords' => ['a', 'b']]);
    $result = gql('{ entries(slug: "about") { ... on qsPage_Entry { qsSeo { title noindex nofollow keywords } } } }', [$site, "$pages:read"]);

    expect($result)->toBe(['data' => ['entries' => [['qsSeo' => ['title' => 'Set', 'noindex' => true, 'nofollow' => null, 'keywords' => ['a', 'b']]]]]]);
});

it('says where each value comes from', function() {
    Plugin::getInstance()->getDefaults()->save('section', sectionUid('qsPages'), null, ['title' => '{title}!', 'noindex' => false]);
    setSeo('about', ['description' => 'Mine']);

    expect(Plugin::getInstance()->getInspector()->sources(SeedProject::element('about')))->toBe([
        'title' => 'section', 'description' => 'field', 'robots' => 'section', 'canonical' => 'url', 'socialImage' => 'content', 'schemaType' => 'builtIn',
    ]);
});

it('is up to date inside Craft’s template cache', function() {
    $view = Craft::$app->getView();
    $template = '{% cache globally using key "qs-head-test" %}{% do craft.quickSeo.set({element: page}) %}{{ craft.quickSeo.head() }}{% endcache %}';
    $render = static function() use ($view, $template): string {
        IntegrationTestCase::resetPluginServices();
        IntegrationTestCase::settleCaches();

        return (string)HeadHtml::in('<head>' . $view->renderString($template, ['page' => SeedProject::element('about')], 'site') . '</head>')?->title();
    };
    $view->setTemplateMode('site');

    $render();
    expect(queriesDuring($render))->toBeLessThan(10)->and($render())->toBe('About us – Quick SEO Tests');

    Plugin::getInstance()->getIdentities()->save(SeedProject::siteId('default'), SiteIdentity::from(['name' => 'Renamed']));
    expect($render())->toBe('About us – Renamed');
    Plugin::getInstance()->getDefaults()->save('section', sectionUid('qsPages'), null, ['title' => '{title} here']);
    expect($render())->toBe('About us here');
    setSeo('about', ['title' => 'By hand']);
    expect($render())->toBe('By hand');
});
