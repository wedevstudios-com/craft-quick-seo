<?php

use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\Category;
use craft\elements\Entry;
use craft\helpers\Db;
use GuzzleHttp\Psr7\Response;
use wedevstudios\quickseo\audit\Kinds;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\PublicHosts;
use wedevstudios\quickseo\jobs\Tasks;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\AuditIssues;
use wedevstudios\quickseo\services\Audits;
use wedevstudios\quickseo\services\Links;
use wedevstudios\quickseo\tests\Support\CraftApp;
use wedevstudios\quickseo\tests\Support\FakeWeb;
use wedevstudios\quickseo\tests\Support\SeedProject;

function audits(): Audits
{
    return Plugin::getInstance()->getAudits();
}

function auditIssues(): AuditIssues
{
    return Plugin::getInstance()->getAuditIssues();
}

/** A page with nothing wrong, on a site where search engines are welcome. */
function goodPage(string $title, string $slug, array $values = []): Entry
{
    return SeedProject::newEntry('qsPages', 'qsPage', $title, $slug, $values + [
        'qsSummary' => "This page is about $title and nothing else, in a sentence that is long enough to be shown.",
        'qsBody' => 'Something about it.',
    ]);
}

/** The web as it is when all pages link to each other and nothing is wrong. */
function goodWeb(): FakeWeb
{
    $web = Compat::$httpHandler = new FakeWeb();
    PublicHosts::$resolver = static fn(string $host): array => ['93.184.215.14'];
    linkAll($web);

    return $web;
}

/** Has the home page link to all others, except some. */
function linkAll(FakeWeb $web, array $except = []): void
{
    $uris = (new Query())->select(['uri'])->from(Table::PAGES)->where(['siteId' => SeedProject::siteId('default')])->column();
    $web->pages['/']['around'] = '<footer>' . implode('', array_map(static fn(string $uri): string => "<a href=\"/$uri\">$uri</a>", array_diff($uris, $except, ['__home__']))) . '</footer>';
}

/** Runs an audit to its end. */
function audit(string $site = 'default'): ?array
{
    // Pages made in the same second as an audit are too new to be missed by anybody.
    Db::update(CraftTable::ELEMENTS, ['dateCreated' => '2026-03-01 00:00:00'], [], [], false);
    foreach (['getAudits', 'getLinks', 'getLinkChecks', 'getAuditIssues'] as $service) {
        Plugin::getInstance()->$service();
    }

    return audits()->runNow(siteOf($site), static fn() => null);
}

/** @return array<string, string[]> Titles of the pages with each kind of finding */
function auditFindings(string $site = 'default'): array
{
    $siteId = SeedProject::siteId($site);

    return array_map(
        static fn(string $kind): array => array_column(auditIssues()->rows($siteId, $kind, limit: 200), 'title'),
        array_combine($kinds = array_keys(auditIssues()->counts($siteId)), $kinds),
    );
}

/** @return array<string, mixed> The only finding of a kind */
function auditFinding(string $kind): array
{
    $rows = auditIssues()->rows(SeedProject::siteId('default'), $kind);
    expect($rows)->toHaveCount(1);

    return $rows[0];
}

/** Leaves only pages with nothing wrong, on a site where search engines are welcome. */
function onlyGoodPages(): void
{
    Plugin::getInstance()->getSettings()->productionEnvironments = ['test'];
    // The seeded pages say too little to be without findings, so only those made here are there.
    foreach (Entry::find()->section(['qsPages', 'qsNews'])->siteId(SeedProject::siteId('default'))->status(null)->all() as $entry) {
        Craft::$app->getElements()->deleteElement($entry);
    }
    // Craft 6 has no categories.
    foreach (CraftApp::isCraft6() ? [] : Category::find()->siteId(SeedProject::siteId('default'))->status(null)->all() as $topic) {
        Craft::$app->getElements()->deleteElement($topic);
    }
    foreach (['home' => 'Welcome', 'newsIndex' => 'All our news'] as $key => $text) {
        setSeo($key, ['description' => "$text, with a description that is long enough to be shown in search results."]);
    }
}

beforeEach(function() {
    onlyGoodPages();
});

afterEach(function() {
    PublicHosts::$resolver = null;
});

it('finds nothing on a site without problems', function() {
    goodPage('Saddles', 'saddles');
    goodPage('Mudguards', 'mudguards');
    indexAll();
    $web = goodWeb();
    $audit = audit();

    expect(auditFindings())->toBe([])
        ->and($audit)->toMatchArray(['state' => Audits::DONE, 'score' => 100, 'isComplete' => true, 'problem' => null])
        ->and($audit['done'])->toBe($audit['total'])->toBeGreaterThan(3)
        // As a visitor would, who isn't signed in, and each page once.
        ->and($web->count('https://test.example.test/saddles'))->toBe(1)
        ->and(array_filter($web->requests, static fn(array $request): bool => isset($request['headers']['Cookie']) || $request['method'] !== 'GET'))->toBe([]);
});

it('finds each planted problem, and none on the pages it should skip', function() {
    $long = str_repeat('A sentence of its own. ', 10);
    foreach (['silent', 'error', 'elsewhere', 'hidden', 'header', 'blocked', 'untitled', 'untagged', 'twice', 'canonical', 'json', 'languages', 'images', 'thin', 'no-heading', 'headings', 'links', 'lonely'] as $slug) {
        goodPage("Page $slug", $slug);
    }
    goodPage('Page nothing', 'nothing', ['qsSummary' => '', 'qsBody' => '']);
    goodPage('Same title', 'same-1');
    goodPage('Same title', 'same-2');
    foreach (['Alike one', 'Alike two'] as $i => $title) {
        goodPage($title, "alike-$i", ['qsSeo' => ['description' => $long]]);
    }
    goodPage('Page recipe', 'recipe', ['qsSeo' => ['schemaType' => 'Recipe']]);
    $noindex = goodPage('Page out', 'out', ['qsSeo' => ['noindex' => true]]);
    goodPage('Page copy', 'copy', ['qsSeo' => ['canonical' => 'https://test.example.test/out']]);
    goodPage('Page good copy', 'good-copy', ['qsSeo' => ['canonical' => 'https://test.example.test/thin']]);
    goodPage('Page list', 'list', ['qsSeo' => ['schemaType' => 'CollectionPage']]);
    savedRule('/old', '/links');
    savedRule('/older', '/old');
    savedRule('/lost', '/nowhere');
    $settings = Plugin::getInstance()->getSettings();
    indexAll();

    $web = goodWeb();
    linkAll($web, ['lonely']);
    $page = static fn(string $path): string => "https://test.example.test/$path";
    $web->answers = [
        $page('silent') => null,
        $page('error') => new Response(500, ['Content-Type' => 'text/html'], 'Oops'),
        $page('elsewhere') => FakeWeb::moved('/thin', 302),
        $page('out') => new Response(500),
        $page('gone') => new Response(410),
        'https://test.example.test/robots.txt' => new Response(200, [], "User-agent: *\nDisallow: /blocked\n\nSitemap: https://test.example.test/sitemap.xml"),
        'https://elsewhere.example/gone' => new Response(404),
    ];
    $about = FakeWeb::LONG;
    $web->pages = array_replace($web->pages, [
        '/hidden' => ['head' => '<meta name="robots" content="noindex">'],
        '/untitled' => ['without' => '#<title>.*?</title>#s'],
        '/untagged' => ['without' => '#<link[^>]+canonical[^>]*>#'],
        '/twice' => ['head' => '<title>Another</title><meta name="description" content="Another">'],
        '/canonical' => ['without' => '#<link[^>]+canonical[^>]*>#', 'head' => '<link rel="canonical" href="https://test.example.test/else">'],
        '/json' => ['head' => '<script type="application/ld+json">{"@type": "Thing",}</script>'],
        '/languages' => ['head' => '<link rel="alternate" hreflang="fr" href="https://test.example.test/fr">'],
        '/images' => ['main' => "$about<img src='/a%20b.jpg'><img src='/c.jpg'><img src='/d.jpg' alt=''><img src='/e.gif' width='1' height='1'><img src='/f.svg' role='presentation'>"],
        '/thin' => ['main' => '<p>Only a few words.</p>', 'around' => "<aside>$about</aside>"],
        '/headings' => ['main' => "<h2>Two</h2>$about<h4>Four</h4><h6>Six</h6>"],
        '/links' => ['main' => "$about<a href='/nowhere'>1</a><a href='gone#top'>2</a><a href='https://elsewhere.example/gone'>3</a><a href='/older'>4</a><a href='mailto:a@example.com'>5</a>"],
        '/list' => ['main' => '<h3>Hardly anything</h3>'],
        '/' => ['main' => '<h3>Hardly anything</h3>'] + $web->pages['/'],
        '/news' => ['main' => '<h3>Hardly anything</h3>'],
    ]);
    // A heading that's missing altogether.
    $web->answers[$page('no-heading')] = new Response(200, ['Content-Type' => 'text/html'], (string)preg_replace('#<h1>.*?</h1>#', '', (string)$web(new GuzzleHttp\Psr7\Request('GET', $page('no-heading')))->wait()->getBody()));
    $web->answers[$page('header')] = $web(new GuzzleHttp\Psr7\Request('GET', $page('header')))->wait()->withHeader('X-Robots-Tag', 'noindex, nofollow');

    $audit = audit();
    $found = auditFindings();
    $sorted = static function(array $names): array {
        sort($names);

        return $names;
    };

    expect($audit['state'])->toBe(Audits::DONE)
        ->and($found['silent'])->toBe(['Page silent'])
        ->and($found['error'])->toBe(['Page error'])
        ->and($found['elsewhere'])->toBe(['Page elsewhere'])
        ->and($sorted($found['hidden']))->toBe(['Page header', 'Page hidden'])
        ->and($found['blocked'])->toBe(['Page blocked'])
        ->and($found['no-title'])->toBe(['Page untitled'])
        ->and($found['no-tags'])->toBe(['Page untagged'])
        ->and($found['double-tags'])->toBe(['Page twice'])
        ->and($found['other-canonical'])->toBe(['Page canonical'])
        ->and($found['lost-canonical'])->toBe(['Page copy'])
        ->and($sorted(array_unique($found['schema'])))->toBe(['Page json', 'Page recipe'])
        ->and($found['languages'])->toBe(['Page languages'])
        ->and($found['no-alt'])->toBe(['Page images'])
        ->and($found['thin'])->toBe(['Page thin'])
        ->and($found['no-heading'])->toBe(['Page no-heading'])
        ->and($found['heading-order'])->toBe(['Page headings'])
        ->and($found['no-description'])->toBe(['Page nothing'])
        ->and($found['same-title'])->toBe(['Same title', 'Same title'])
        ->and($sorted($found['same-description']))->toBe(['Alike one', 'Alike two'])
        ->and($found['lonely'])->toBe(['Page lonely'])
        ->and($found['broken-link'])->toBe(['Page links', 'Page links', 'Page links'])
        ->and($found['detour'])->toBe(['Page links'])
        ->and($found['redirect-chain'])->toHaveCount(1)
        ->and($found['broken-redirect'])->toHaveCount(1)
        // The site's own files are fine, and there's nothing else.
        ->and(array_diff(Kinds::all(), array_keys($found)))->toEqualCanonicalizing(['robots', 'sitemap'])
        // Hidden pages aren't even opened.
        ->and($web->count($page('out')))->toBe(0)
        ->and($audit['score'])->toBeLessThan(50);

    expect(AuditIssues::detail(auditFinding('error')))->toBe('500, server error')
        ->and(AuditIssues::detail(auditFinding('no-alt')))->toBe('a b.jpg, c.jpg')
        ->and(AuditIssues::detail(auditFinding('thin')))->toBe('6 words')
        ->and(AuditIssues::detail(auditFinding('heading-order')))->toBe('“Four” is h4 after h2')
        ->and(AuditIssues::detail(auditFinding('elsewhere')))->toBe('To https://test.example.test/thin')
        ->and(AuditIssues::detail(auditFinding('double-tags')))->toBe('Title, Description')
        ->and(AuditIssues::detail(auditFinding('detour')))->toBe('Now at https://test.example.test/links')
        ->and(AuditIssues::detail(auditFinding('redirect-chain')))->toBe('/older → /old → /links')
        ->and(array_map(AuditIssues::detail(...), auditIssues()->rows(SeedProject::siteId('default'), 'broken-link')))->toEqualCanonicalizing(['404, not found', '410, gone for good', '404, not found']);
});

it('says once that a link in the template is broken', function() {
    goodPage('Saddles', 'saddles');
    goodPage('Mudguards', 'mudguards');
    indexAll();
    $web = goodWeb();
    foreach (['/saddles', '/mudguards', '/news'] as $path) {
        $web->pages[$path]['around'] = '<footer><a href="/imprint">Imprint</a></footer>';
    }
    audit();

    expect(auditFinding('broken-link')['data'])->toMatchArray(['url' => 'https://test.example.test/imprint', 'others' => 2, 'inTemplate' => true]);
});

it('finds links in the content on each page that has them', function() {
    $pages = [goodPage('Saddles', 'saddles'), goodPage('Mudguards', 'mudguards')];
    indexAll();
    // As if they were in a rich text field, which the seed has none of.
    foreach ($pages as $page) {
        Plugin::getInstance()->getLinks()->index($page, ['/nowhere', 'https://elsewhere.example/gone']);
    }
    $web = goodWeb();
    $web->answers['https://elsewhere.example/gone'] = new Response(404);
    foreach (['/saddles', '/mudguards'] as $path) {
        $web->pages[$path]['main'] = FakeWeb::LONG . '<a href="/nowhere">Gone</a>';
    }
    audit();
    $rows = auditIssues()->rows(SeedProject::siteId('default'), 'broken-link');

    expect(array_map(static fn(array $row): array => [$row['title'], $row['data']['url']], $rows))->toEqualCanonicalizing([
        ['Saddles', 'https://test.example.test/nowhere'],
        ['Mudguards', 'https://test.example.test/nowhere'],
    ])
        // What the pages don't show, such as a link in a field that the template leaves out, isn't checked.
        ->and($web->count('https://elsewhere.example/gone'))->toBe(0);
});

it('follows the pages of a listing to see what they link to', function() {
    goodPage('Saddles', 'saddles');
    indexAll();
    $web = goodWeb();
    linkAll($web, ['saddles']);
    $path = CraftApp::isCraft6() ? '/news?page=2' : '/news/p2';
    $web->pages['/news']['main'] = "<a href='$path'>Older</a><a href='/news?sort=title'>By title</a>";
    $web->answers["https://test.example.test$path"] = new Response(200, ['Content-Type' => 'text/html'], '<main><a href="/saddles">Saddles</a></main>');
    $web->answers['https://test.example.test/news?sort=title'] = new Response(200, ['Content-Type' => 'text/html'], '<main><a href="/nowhere">Trap</a></main>');
    audit();

    expect(auditFindings())->toBe([])
        ->and($web->count('https://test.example.test/nowhere'))->toBe(0);
});

it('counts a page in the menu as one that many link to', function() {
    foreach (range(1, 7) as $i) {
        goodPage("Bicycle $i", "bicycle-$i");
    }
    indexAll();
    $web = goodWeb();
    foreach (range(1, 7) as $i) {
        $web->pages["/bicycle-$i"]['around'] = '<nav>' . implode('', array_map(static fn(int $other): string => "<a href='/bicycle-$other'>$other</a>", range(1, 6))) . '</nav>';
    }
    audit();
    $few = array_column(Plugin::getInstance()->getLinks()->fewest(SeedProject::siteId('default')) ?? [], 'to', 'uri');
    // Each of the six is on every page, itself included. The seventh is only on the home page.
    expect($few)->toHaveKey('bicycle-7')
        ->and((int)$few['bicycle-7'])->toBe(1)
        ->and(array_filter(array_keys($few), static fn(string $uri): bool => in_array($uri, array_map(static fn(int $i): string => "bicycle-$i", range(1, 6)), true)))->toBe([]);
});

it('can’t say which pages nobody links to before it saw them all', function() {
    goodPage('Saddles', 'saddles');
    indexAll();
    goodWeb();

    expect(Plugin::getInstance()->getLinks()->lonely(SeedProject::siteId('default')))->toBeNull();
    linkAll(Compat::$httpHandler, ['saddles']);
    audit();
    expect(array_column(Plugin::getInstance()->getLinks()->lonely(SeedProject::siteId('default'))->all(), 'uri'))->toBe(['saddles']);
});

it('keeps ignored findings out of the list and the score, even after another audit', function() {
    goodPage('Saddles', 'saddles');
    indexAll();
    $web = goodWeb();
    $web->pages['/saddles']['main'] = 'Too little.';
    $siteId = SeedProject::siteId('default');
    $score = audit()['score'];
    $thin = auditFinding('thin');
    auditIssues()->ignore($siteId, [$thin['id']], true);

    expect($score)->toBeLessThan(100)
        ->and(auditFindings())->toBe([])
        ->and(audits()->last($siteId)['score'])->toBe(100)
        ->and(auditIssues()->counts($siteId, isIgnored: true))->toHaveKey('thin')
        ->and(audit()['score'])->toBe(100);

    // Fixed, then broken again: still ignored.
    $web->pages['/saddles']['main'] = FakeWeb::LONG;
    audit();
    expect(auditIssues()->counts($siteId, isIgnored: true))->toBe([]);
    $web->pages['/saddles']['main'] = 'Too little.';
    audit();
    expect(auditFindings())->toBe([]);
    auditIssues()->ignore($siteId, [$thin['id']], false);
    expect(auditFindings())->toBe(['thin' => ['Saddles']])
        ->and(audits()->last($siteId)['score'])->toBe($score);
});

it('forgets what’s fixed, and the pages that are gone', function() {
    $saddles = goodPage('Saddles', 'saddles');
    goodPage('Mudguards', 'mudguards');
    indexAll();
    $web = goodWeb();
    $web->pages['/saddles']['main'] = $web->pages['/mudguards']['main'] = 'Too little.';
    audit();
    expect(auditFindings()['thin'])->toHaveCount(2);

    $web->pages['/mudguards']['main'] = FakeWeb::LONG;
    Craft::$app->getElements()->deleteElement($saddles);
    indexAll();
    linkAll($web);
    audit();
    expect(auditFindings())->toBe([])
        ->and((int)(new Query())->from(Table::ISSUES)->where(['siteId' => SeedProject::siteId('default')])->count())->toBe(0);
});

it('gives up when the server can’t open its own pages', function() {
    goodPage('Saddles', 'saddles');
    indexAll();
    Compat::$httpHandler = static fn($request) => GuzzleHttp\Promise\Create::rejectionFor(new GuzzleHttp\Exception\ConnectException('No.', $request));
    $audit = audit();

    expect($audit)->toMatchArray(['state' => Audits::FAILED, 'problem' => Audits::UNREACHABLE])
        ->and(auditFindings())->toBe([])
        ->and(audits()->last(SeedProject::siteId('default')))->toBeNull()
        ->and(audits()->problem(SeedProject::siteId('default')))->toBe(Audits::UNREACHABLE);
});

it('runs once at a time, in steps that may stop or come twice', function() {
    for ($i = 0; $i < 15; $i++) {
        goodPage("Page $i", "page-$i");
    }
    indexAll();
    $web = goodWeb();
    $web->pages['/page-3']['main'] = 'Too little.';
    $site = siteOf();
    $id = audits()->start($site);
    expect($id)->toBeInt()
        ->and(audits()->start($site))->toBeNull()
        ->and(audits()->running((int)$site->id)['id'])->toBe($id);

    // Something goes wrong in the middle: what the step did is undone, and the next one does it again.
    $plugin = Plugin::getInstance();
    $plugin->set('links', new class() extends Links {
        private int $calls = 0;

        public function see(int $auditId, int $siteId, ?int $elementId, ?int $fromId, array $links, string $url): void
        {
            if (++$this->calls === 18) {
                throw new RuntimeException('The process was stopped.');
            }
            parent::see($auditId, $siteId, $elementId, $fromId, $links, $url);
        }
    });
    expect(static fn() => Tasks::run('audit', ['id' => $id]))->toThrow(RuntimeException::class);
    $half = audits()->running((int)$site->id);
    expect($half['done'])->toBeGreaterThan(0)->toBeLessThan($half['total']);

    $plugin->set('links', Links::class);
    Tasks::run('audit', ['id' => $id]);
    Tasks::run('audit', ['id' => $id]);
    $audit = audits()->last((int)$site->id);
    expect($audit['done'])->toBe($audit['total'])
        ->and(auditFindings())->toBe(['thin' => ['Page 3']])
        ->and(audits()->running((int)$site->id))->toBeNull()
        // Opened again only if it was in the step that was undone.
        ->and($web->count('https://test.example.test/page-14'))->toBe(1)
        ->and((int)(new Query())->from(Table::ISSUES)->where(['siteId' => $site->id])->count())->toBe(1);
});

it('lets another audit start when one has been stuck for hours', function() {
    indexAll();
    goodWeb();
    $site = siteOf();
    $id = audits()->start($site);
    Db::update(Table::AUDITS, ['dateUpdated' => Db::prepareDateForDb(new DateTime('-4 hours'))], ['id' => $id], [], false);

    expect(audits()->start($site))->toBeInt()->not->toBe($id);
});

it('starts by itself when the schedule says so', function(string $schedule, string $last, string $next) {
    Plugin::getInstance()->getSettings()->auditSchedule = $schedule;
    $zone = new DateTimeZone(Craft::$app->getTimeZone());

    expect(audits()->next((new DateTime($last, $zone))->getTimestamp())?->format('Y-m-d H:i'))->toBe($next);
})->with([
    'weekly' => [Settings::AUDIT_WEEKLY, '2026-12-16 11:00', '2026-12-21 06:00'],
    'weekly, right after one' => [Settings::AUDIT_WEEKLY, '2026-12-21 06:03', '2026-12-28 06:00'],
    'weekly, early on Monday' => [Settings::AUDIT_WEEKLY, '2026-12-21 02:00', '2026-12-21 06:00'],
    'weekly, over the change of the clocks' => [Settings::AUDIT_WEEKLY, '2026-10-20 08:00', '2026-10-26 06:00'],
    'daily' => [Settings::AUDIT_DAILY, '2026-12-31 06:10', '2027-01-01 06:00'],
    'monthly' => [Settings::AUDIT_MONTHLY, '2026-01-31 12:00', '2026-02-01 06:00'],
    'monthly, early on the first' => [Settings::AUDIT_MONTHLY, '2026-02-01 03:00', '2026-02-01 06:00'],
]);

it('starts no audits when they’re off, and the ones that are due', function() {
    $settings = Plugin::getInstance()->getSettings();
    $settings->auditSchedule = Settings::AUDIT_DAILY;
    expect(audits()->queueDue())->toBe(0);
    wedevstudios\quickseo\helpers\State::set('audits-since', time() - 3 * 86400);
    expect(audits()->queueDue())->toBe(3)
        ->and(audits()->queueDue())->toBe(0);

    $settings->auditSchedule = Settings::AUDIT_NEVER;
    Db::delete(Table::AUDITS);
    expect(audits()->queueDue())->toBe(0)
        ->and(audits()->next())->toBeNull();
});

it('leaves the control panel, actions and signing out alone', function() {
    goodPage('Saddles', 'saddles');
    indexAll();
    $web = goodWeb();
    $web->pages['/saddles']['around'] = '<a href="/admin/entries">Edit</a><a href="/actions/users/logout">Out</a><a href="/logout">Out</a><a href="/saddles?action=users/logout">Out</a>';
    audit();

    expect(auditFindings())->toBe([])
        ->and(array_filter($web->log, static fn(string $line): bool => (bool)preg_match('#/admin|logout#', $line)))->toBe([]);
});
