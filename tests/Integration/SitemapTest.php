<?php

use craft\elements\Entry;
use craft\helpers\Db;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Sitemaps;
use wedevstudios\quickseo\tests\Support\CraftApp;
use wedevstudios\quickseo\tests\Support\IntegrationTestCase;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\SeedSamples;
use wedevstudios\quickseo\tests\Support\Web;

function sitemaps(): Sitemaps
{
    return Plugin::getInstance()->getSitemaps();
}

function siteOf(string $handle = 'default'): craft\models\Site
{
    return Craft::$app->getSites()->getSiteById(SeedProject::siteId($handle));
}

/** What a request some time later would find. */
function later(): void
{
    IntegrationTestCase::settleCaches();
    Craft::$app->getCache()->flush();
}

/** @return array<string, string> The files of a host with what's in them, by name */
function sitemapFiles(string $site = 'default'): array
{
    $files = [];
    foreach (sitemaps()->files(siteOf($site)) as $file) {
        $files[$file['name']] = sitemaps()->file(siteOf($site), $file['name']);
    }

    return $files;
}

/** @return string[] All addresses in a host's sitemaps */
function listedUrls(string $site = 'default'): array
{
    preg_match_all('#<url><loc>(.*?)</loc>#', implode('', sitemapFiles($site)), $match);

    return array_map(static fn(string $url): string => html_entity_decode($url, ENT_XML1), $match[1]);
}

function setDefaults(string $scope, ?string $uid, array $values, ?string $siteUid = null): void
{
    Plugin::getInstance()->getDefaults()->save($scope, $uid, $siteUid, $values);
}

/** Checks a file against the schemas of sitemaps.org and Google. */
function schemaProblems(string $xml): array
{
    $folder = dirname(__DIR__, 2) . '/.test-runs/xsd';
    $isIndex = str_contains($xml, '<sitemapindex');
    $main = $isIndex ? 'siteindex' : 'sitemap';
    // sitemaps.org's schema wants to know every other element, and none of the published ones has xhtml:link.
    $schema = "$folder/all-" . getmypid() . '.xsd';
    file_put_contents($link = "$folder/link-" . getmypid() . '.xsd', '<xsd:schema xmlns:xsd="http://www.w3.org/2001/XMLSchema" targetNamespace="http://www.w3.org/1999/xhtml" elementFormDefault="qualified"><xsd:element name="link"><xsd:complexType><xsd:attribute name="rel" type="xsd:string" use="required" fixed="alternate"/><xsd:attribute name="hreflang" type="xsd:string" use="required"/><xsd:attribute name="href" type="xsd:anyURI" use="required"/></xsd:complexType></xsd:element></xsd:schema>');
    file_put_contents($schema, '<xsd:schema xmlns:xsd="http://www.w3.org/2001/XMLSchema">'
        . "<xsd:import namespace=\"http://www.sitemaps.org/schemas/sitemap/0.9\" schemaLocation=\"$main.xsd\"/>"
        . '<xsd:import namespace="http://www.w3.org/1999/xhtml" schemaLocation="' . basename($link) . '"/>'
        . '<xsd:import namespace="http://www.google.com/schemas/sitemap-image/1.1" schemaLocation="sitemap-image.xsd"/>'
        . '<xsd:import namespace="http://www.google.com/schemas/sitemap-video/1.1" schemaLocation="sitemap-video.xsd"/>'
        . '<xsd:import namespace="http://www.google.com/schemas/sitemap-news/0.9" schemaLocation="sitemap-news.xsd"/>'
        . '</xsd:schema>');
    $previous = libxml_use_internal_errors(true);
    $document = new DOMDocument();
    $isValid = $document->loadXML($xml) && $document->schemaValidate($schema);
    $problems = array_map(static fn(LibXMLError $error): string => "$error->line: " . trim($error->message), libxml_get_errors());
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    unlink($schema);
    unlink($link);

    return $isValid ? [] : ($problems ?: ['not valid']);
}

beforeEach(fn() => indexAll());

afterEach(function() {
    $fresh = new Settings();
    foreach (['sitemap', 'sitemapImages', 'sitemapPages', 'productionEnvironments'] as $name) {
        Plugin::getInstance()->getSettings()->$name = $fresh->$name;
    }
});

it('has a file for each section, group and product type of a host’s sites', function() {
    $names = array_column(sitemaps()->files(siteOf()), 'name');
    $expected = ['pages-1', 'entries-qsNews-1', 'entries-qsPages-1', 'entries-qsSamples-1', ...(CraftApp::isCraft6() ? [] : ['categories-qsTopics-1', 'products-qsClothing-1'])];

    expect($names)->toBe([...array_map(static fn(string $name): string => "sitemap-default-$name", $expected), ...array_map(static fn(string $name): string => "sitemap-qsDe-$name", $expected)])
        ->and(sitemaps()->files(siteOf(SeedProject::SITE_DE)))->toBe(sitemaps()->files(siteOf()))
        ->and(array_column(sitemaps()->files(siteOf(SeedProject::SITE_UK)), 'name'))->toBe(array_map(static fn(string $name): string => "sitemap-qsUk-$name", $expected))
        ->and(array_unique(array_map(static fn(array $file): string => dirname($file['url']), sitemaps()->files(siteOf()))))->toBe(['https://test.example.test'])
        ->and(sitemaps()->index(siteOf()))->toContain('<loc>https://test.example.test/sitemap-qsDe-entries-qsNews-1.xml</loc>')
        ->and(sitemaps()->file(siteOf(), 'sitemap-qsUk-pages-1'))->toBeNull()
        ->and(sitemaps()->file(siteOf(), 'sitemap-default-pages-2'))->toBeNull()
        ->and(sitemaps()->file(siteOf(), 'sitemap-default-news'))->toBeNull();
});

it('lists every page anyone may find, the home page first', function() {
    $urls = listedUrls();

    expect($urls[0])->toBe('https://test.example.test/')
        ->and($urls)->toContain(
            'https://test.example.test/about',
            'https://test.example.test/about/team',
            'https://test.example.test/about/getting-started',
            'https://test.example.test/news/spring-launch',
            'https://test.example.test/de/ueber-uns',
        )
        ->and(array_unique($urls))->toBe($urls)
        ->and(implode(' ', $urls))->not->toContain('uk.example.test')
        ->and(listedUrls(SeedProject::SITE_UK))->toContain('https://uk.example.test/about');
});

it('names other languages, the last change and images', function() {
    $file = sitemapFiles()['sitemap-default-entries-qsPages-1'];
    preg_match('#<url><loc>https://test.example.test/about</loc>.*?</url>#', $file, $match);
    $about = SeedProject::element('about');

    expect($match[0])
        ->toContain('<lastmod>' . (clone $about->dateUpdated)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s') . '+00:00</lastmod>')
        ->toContain('<xhtml:link rel="alternate" hreflang="de-DE" href="https://test.example.test/de/ueber-uns"/>')
        ->toContain('<xhtml:link rel="alternate" hreflang="en-GB" href="https://uk.example.test/about"/>')
        ->toContain('hreflang="x-default"')
        ->and(implode('', sitemapFiles()))->toMatch('#<image:loc>https://test.example.test/qs-images/[a-z]+\.png</image:loc>#');

    Plugin::getInstance()->getSettings()->sitemapImages = false;
    expect(implode('', sitemapFiles()))->not->toContain('image:');
});

it('never lists a page that nobody should find', function(Closure $change, string $gone, bool $isStored = true) {
    expect(listedUrls())->toContain($gone);
    $change();
    // At once, while the change still waits in the queue …
    IntegrationTestCase::settleCaches();
    expect(listedUrls())->not->toContain($gone);
    // … and after it, with everything made again.
    indexAll();
    later();
    expect(listedUrls())->not->toContain($gone)->toContain('https://test.example.test/news/open-day');
})->with([
    'disabled' => [function() {
        $entry = SeedProject::element('team');
        $entry->enabled = false;
        SeedProject::save($entry);
    }, 'https://test.example.test/about/team'],
    'disabled on this site' => [function() {
        $entry = SeedProject::element('team');
        $entry->setEnabledForSite([SeedProject::siteId('default') => false]);
        SeedProject::save($entry);
    }, 'https://test.example.test/about/team'],
    'disabled on another site' => [function() {
        $entry = SeedProject::element('team', SeedProject::SITE_DE);
        $entry->setEnabledForSite([SeedProject::siteId(SeedProject::SITE_DE) => false]);
        SeedProject::save($entry);
    }, 'https://test.example.test/de/ueber-uns/mannschaft'],
    'expired' => [function() {
        $entry = SeedProject::element('team');
        $entry->expiryDate = new DateTime('-1 minute');
        SeedProject::save($entry);
    }, 'https://test.example.test/about/team'],
    'not there yet' => [function() {
        $entry = SeedProject::element('team');
        $entry->postDate = new DateTime('+1 day');
        SeedProject::save($entry);
    }, 'https://test.example.test/about/team'],
    'deleted' => [fn() => Craft::$app->getElements()->deleteElement(SeedProject::element('launch')), 'https://test.example.test/news/spring-launch'],
    'noindex' => [fn() => setSeo('team', ['noindex' => true]), 'https://test.example.test/about/team'],
    'noindex by default' => [fn() => setDefaults('section', sectionUid('qsPages'), ['noindex' => true]), 'https://test.example.test/about/team'],
    'with another original' => [fn() => setSeo('team', ['canonical' => 'https://test.example.test/about']), 'https://test.example.test/about/team'],
    'taken out' => [fn() => setSeo('team', ['sitemap' => false]), 'https://test.example.test/about/team'],
    'taken out by default' => [fn() => setDefaults('entryType', entryTypeUid('qsPage'), ['sitemap' => false]), 'https://test.example.test/about/team'],
    'at another address' => [function() {
        $entry = SeedProject::element('team');
        $entry->slug = 'crew';
        SeedProject::save($entry);
    }, 'https://test.example.test/about/team'],
]);

it('looks at each page again when nothing told it about a change', function(array $table, array $change) {
    $id = SeedProject::element('team')->id;
    [$name, $key] = $table;
    Craft::$app->getDb()->createCommand()->update($name, $change, [$key => $id] + ($name === '{{%elements_sites}}' ? ['siteId' => SeedProject::siteId('default')] : []))->execute();
    later();

    expect(listedUrls())->not->toContain('https://test.example.test/about/team')->toContain('https://test.example.test/about');
})->with([
    [['{{%elements}}', 'id'], ['enabled' => false]],
    [['{{%elements}}', 'id'], ['dateDeleted' => '2026-01-01 00:00:00']],
    [['{{%elements}}', 'id'], ['archived' => true]],
    [['{{%elements_sites}}', 'elementId'], ['enabled' => false]],
    [['{{%entries}}', 'id'], ['expiryDate' => '2020-01-01 00:00:00']],
    [['{{%entries}}', 'id'], ['postDate' => '2090-01-01 00:00:00']],
]);

it('doesn’t list drafts', function() {
    $draft = Craft::$app->getDrafts()->createDraft(SeedProject::element('about'), null, 'A draft');
    $draft->title = 'Draft title';
    SeedProject::save($draft);
    $new = new Entry(['sectionId' => SeedProject::element('about')->sectionId, 'typeId' => SeedProject::element('about')->typeId, 'title' => 'Never saved', 'slug' => 'never-saved']);
    Craft::$app->getDrafts()->saveElementAsDraft($new, null, null, null, false);
    $before = count(listedUrls());
    indexAll();
    later();

    expect(listedUrls())->toHaveCount($before)
        ->and(implode(' ', listedUrls()))->not->toContain('never-saved')->not->toContain('__temp');
});

it('lists a page on the day it goes live, without anyone saving it', function() {
    $entry = SeedProject::element('team');
    $entry->postDate = new DateTime('+1 hour');
    SeedProject::save($entry);
    indexAll();
    expect(listedUrls())->not->toContain('https://test.example.test/about/team');

    // An hour later. The files may not be kept for longer than that.
    $lifetime = (new ReflectionMethod(Sitemaps::class, 'lifetime'))->invoke(sitemaps(), siteOf());
    expect($lifetime)->toBeGreaterThan(3500)->toBeLessThanOrEqual(3601);
    $date = Db::prepareDateForDb(new DateTime('-1 minute'));
    Db::update(Table::PAGES, ['liveFrom' => $date], ['elementId' => $entry->id]);
    Db::update('{{%entries}}', ['postDate' => $date], ['id' => $entry->id]);
    later();
    expect(listedUrls())->toContain('https://test.example.test/about/team');
});

it('adds pages without an entry', function() {
    Plugin::getInstance()->getSettings()->setAttributes(['sitemapPages' => [
        ['site' => '', 'path' => 'archive'],
        ['site' => siteOf(SeedProject::SITE_DE)->uid, 'path' => 'https://test.example.test/de/karte?x=1&y=2#z'],
        ['site' => '', 'path' => ' '],
        'nonsense',
    ]], false);
    later();
    $file = sitemapFiles();

    expect(Plugin::getInstance()->getSettings()->sitemapPages)->toHaveCount(2)
        ->and($file['sitemap-default-pages-1'])->toContain('<loc>https://test.example.test/archive</loc>')->not->toContain('karte')
        ->and($file['sitemap-qsDe-pages-1'])->toContain('<loc>https://test.example.test/de/archive</loc>');
});

it('has a file for Google News with the articles of the last two days', function() {
    expect(sitemaps()->file(siteOf(), 'sitemap-default-news'))->toBeNull();

    setDefaults('entryType', entryTypeUid('qsArticle'), ['news' => true]);
    $launch = SeedProject::element('launch');
    $launch->postDate = new DateTime('-3 days');
    SeedProject::save($launch);
    indexAll();
    later();
    $empty = sitemaps()->file(siteOf(), 'sitemap-default-news');
    expect(array_column(sitemaps()->files(siteOf()), 'name'))->not->toContain('sitemap-default-news')
        ->and($empty)->toContain('<urlset')->not->toContain('<url>');

    $launch->postDate = new DateTime('-1 day');
    $launch->title = 'Bikes & <b>more</b>';
    SeedProject::save($launch);
    indexAll();
    later();
    $file = sitemapFiles()['sitemap-default-news'];
    expect($file)
        ->toContain('<news:name>Quick SEO Tests</news:name><news:language>en</news:language>')
        ->toContain('<news:publication_date>' . (clone $launch->postDate)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s') . '+00:00</news:publication_date>')
        ->toContain('Bikes &amp; ')
        ->not->toContain('open-day')
        ->and(sitemapFiles()['sitemap-qsDe-news'])->toContain('<news:language>de</news:language>');
});

it('describes the video on a page about one', function() {
    $page = SeedSamples::element('VideoObject');
    $file = sitemapFiles()['sitemap-default-entries-qsSamples-1'];

    expect(substr_count($file, '<video:video>'))->toBe(1);
    preg_match('#<url><loc>' . preg_quote($page->getUrl(), '#') . '</loc>.*?</url>#', $file, $match);
    expect($match[0])->toContain('<video:thumbnail_loc>https://')->toContain('<video:title>')->toContain('<video:description>')
        ->toMatch('#<video:(content|player)_loc>https://#');
});

it('writes files that follow the schemas', function() {
    if (!is_file(dirname(__DIR__, 2) . '/.test-runs/xsd/sitemap.xsd')) {
        $this->markTestSkipped('Get the schemas with tests/schemas.');
    }
    setDefaults('entryType', entryTypeUid('qsArticle'), ['news' => true]);
    $launch = SeedProject::element('launch');
    $launch->postDate = new DateTime('-1 day');
    SeedProject::save($launch);
    $odd = SeedProject::newEntry('qsPages', 'qsPage', 'Größe & "Maß" <1>', 'größe-maß');
    SeedProject::save($odd);
    indexAll();
    later();

    $files = sitemapFiles() + sitemapFiles(SeedProject::SITE_UK);
    expect(implode('', $files))->toContain('<news:news>')->toContain('<video:video>')->toContain('<image:image>')->toContain('<xhtml:link')->not->toContain('größe');
    foreach ($files as $name => $xml) {
        expect(schemaProblems($xml))->toBe([], $name);
    }
    expect(schemaProblems(sitemaps()->index(siteOf())))->toBe([])
        // The check itself finds something.
        ->and(schemaProblems(str_replace('<image:loc>', '<image:nope>', str_replace('</image:loc>', '</image:nope>', $files['sitemap-default-entries-qsPages-1']))))->not->toBe([]);
});

it('shows changes at once and keeps what didn’t change', function() {
    // Craft 6 keeps nothing while a transaction that changed something is open.
    $this->withoutTransaction();
    indexAll();
    $all = static function(): void {
        sitemapFiles();
    };
    $all();
    expect(queriesDuring($all))->toBeLessThanOrEqual(2);

    $entry = SeedProject::element('team');
    try {
        $entry->enabled = false;
        SeedProject::save($entry);
        expect(listedUrls())->not->toContain('https://test.example.test/about/team');
        $entry->enabled = true;
        SeedProject::save($entry);
        pageIndex()->update(Entry::class, [$entry->id]);
        expect(listedUrls())->toContain('https://test.example.test/about/team')
            // Pages elsewhere name it as their version in another language.
            ->and(sitemapFiles(SeedProject::SITE_UK)['sitemap-qsUk-entries-qsPages-1'])->toContain('hreflang="en-US" href="https://test.example.test/about/team"');
    } finally {
        $entry->enabled = true;
        SeedProject::save($entry);
        indexAll();
    }
});

it('makes a file with few queries, however many pages are in it', function() {
    $count = static function(): int {
        later();
        sitemaps()->files(siteOf());

        return queriesDuring(static fn() => sitemaps()->file(siteOf(), 'sitemap-default-entries-qsPages-1'));
    };
    $before = $count();
    for ($i = 0; $i < 8; $i++) {
        SeedProject::save(SeedProject::newEntry('qsPages', 'qsPage', "Page $i", "page-$i"));
    }
    indexAll();

    expect(substr_count(sitemaps()->file(siteOf(), 'sitemap-default-entries-qsPages-1'), '<url>'))->toBeGreaterThan(8)
        ->and($count())->toBeLessThanOrEqual($before);
});

it('serves the files at the root of each host', function() {
    $this->withoutTransaction();
    indexAll();
    $index = Web::get('https://test.example.test/sitemap.xml');
    $file = Web::get('https://test.example.test/sitemap-qsDe-entries-qsPages-1.xml');

    expect($index->getStatusCode())->toBe(200)
        ->and($index->getHeaderLine('Content-Type'))->toBe('application/xml; charset=utf-8')
        ->and($index->getHeaderLine('X-Robots-Tag'))->toBe('noindex')
        ->and($index->getHeaderLine('Set-Cookie'))->toBe('')
        ->and((string)$index->getBody())->toContain('sitemap-default-pages-1.xml')
        ->and($file->getStatusCode())->toBe(200)
        ->and((string)$file->getBody())->toContain('https://test.example.test/de/ueber-uns')
        ->and((string)Web::get('https://test.example.test/sitemap.css')->getBody())->toContain('content: "Sitemaps of this website"')
        ->and(Web::get('https://test.example.test/sitemap-qsUk-entries-qsPages-1.xml')->getStatusCode())->toBe(404)
        ->and(Web::get('https://uk.example.test/sitemap-qsUk-entries-qsPages-1.xml')->getStatusCode())->toBe(200)
        ->and(Web::get('https://test.example.test/sitemap-default-nope-1.xml')->getStatusCode())->toBe(404);
});

it('names its files in the language of whoever looks', function() {
    $labels = static fn(string $language): array => Compat::withLanguage($language, static fn(): array => array_column(sitemaps()->files(siteOf()), 'label', 'name'));
    $name = 'sitemap-default-pages-1';

    expect($labels('en-US')[$name])->toBe('Single pages')
        ->and($labels('de')[$name])->toBe('Einzelne Seiten')
        ->and($labels('en-US')[$name])->toBe('Single pages');
});
