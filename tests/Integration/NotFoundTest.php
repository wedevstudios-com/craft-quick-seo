<?php

use craft\db\Query;
use craft\helpers\Db;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\NotFound;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\Web;

function notFound(): NotFound
{
    return Plugin::getInstance()->getNotFound();
}

function miss(string $path, ?string $referrer = null, string $userAgent = BROWSER, string $site = 'default'): bool
{
    return notFound()->note(Craft::$app->getSites()->getSiteByHandle($site), $path, $referrer, $userAgent);
}

/** @return array<int, array<string, mixed>> */
function misses(): array
{
    return (new Query())->from(Table::NOT_FOUND)->orderBy(['id' => SORT_ASC])->all();
}

/** Makes what was noted a little older, so that the next visit counts. */
function backdate(string $time = '-1 minute'): void
{
    Db::update(Table::NOT_FOUND, ['lastHit' => Db::prepareDateForDb(new DateTime($time)), 'dateCreated' => Db::prepareDateForDb(new DateTime($time))], [], [], false);
}

it('keeps one row for an address of a site, and no visitor data', function() {
    expect(miss('/Old-Catalog', 'https://www.google.com/search?q=secret'))->toBeTrue();
    backdate();
    miss('/old-catalog/');
    miss('/old-catalog', site: 'qsDe');
    $rows = misses();
    expect($rows)->toHaveCount(2)
        ->and((int)$rows[0]['hits'])->toBe(2)
        ->and($rows[0]['path'])->toBe('/Old-Catalog')
        ->and($rows[0]['referrer'])->toBe('google.com')
        ->and((int)$rows[1]['siteId'])->toBe(SeedProject::siteId('qsDe'))
        ->and(array_keys($rows[0]))->toEqualCanonicalizing(['id', 'siteId', 'path', 'pathHash', 'hits', 'lastHit', 'day', 'dayHits', 'referrer', 'isIgnored', 'dateCreated', 'dateUpdated', 'uid']);
});

it('says where visitors came from without saying who they are', function(?string $referrer, ?string $origin) {
    miss('/a', $referrer);
    expect(misses()[0]['referrer'])->toBe($origin);
})->with([
    [null, null],
    ['', null],
    ['not a url', null],
    ['https://news.example.org/story/12?user=5', 'news.example.org'],
    ['https://test.example.test/about/team?token=abc', '/about/team'],
    ['https://test.example.test/reset/me@example.org', null],
    ['javascript:alert(1)', null],
    ['https://"><script>/', null],
]);

it('leaves out programs, probes and personal addresses', function(string $path, string $userAgent = BROWSER, ?string $referrer = null) {
    expect(miss($path, $referrer, $userAgent))->toBeFalse()
        ->and(misses())->toBe([]);
})->with([
    ['/page', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'],
    ['/page', 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)'],
    ['/page', 'curl/8.7.1'],
    ['/page', 'python-requests/2.32'],
    ['/page', ''],
    ['/.env'],
    ['/.git/config'],
    ['/wp-admin/setup-config.php'],
    ['/xmlrpc.php'],
    ['/wp-login.php'],
    ['/backup.sql'],
    ['/favicon.ico'],
    ['/.well-known/traffic-advice'],
    ['/assets/app.js.map'],
    ['/a/../../etc/passwd'],
    ['/unsubscribe/me@example.org'],
    ['/' . str_repeat('a', 501)],
]);

it('notes old file names when a link leads to them', function() {
    expect(miss('/contact.php'))->toBeFalse()
        ->and(miss('/contact.php', 'https://blog.example.org/'))->toBeTrue()
        ->and(miss('/contact.html'))->toBeTrue()
        ->and(miss('/wp-content/logo.png'))->toBeTrue();
});

it('stays within its limits when flooded', function() {
    $written = 0;
    for ($i = 0; $i < 500; $i++) {
        $written += miss('/random-' . bin2hex(random_bytes(8))) ? 1 : 0;
    }
    expect($written)->toBe(NotFound::MAX_NEW)
        ->and(misses())->toHaveCount(NotFound::MAX_NEW);
    // One address asked for again and again is written once a second at most.
    $path = misses()[0]['path'];
    $written = 0;
    $start = time();
    for ($i = 0; $i < 200; $i++) {
        $written += miss($path) ? 1 : 0;
    }
    expect($written)->toBeLessThanOrEqual(time() - $start + 1);
});

it('makes room by forgetting the least important addresses', function() {
    $now = Db::prepareDateForDb(new DateTime('-1 hour'));
    $rows = [];
    for ($i = 0; $i < NotFound::MAX_ROWS; $i++) {
        $path = "/page-$i";
        $rows[] = [SeedProject::siteId('default'), $path, Addresses::hash($path), $i < 50 ? 9 : 1, $now, substr($now, 0, 10), $i >= 4990, $now, $now, craft\helpers\StringHelper::UUID()];
    }
    Craft::$app->getDb()->createCommand()->batchInsert(Table::NOT_FOUND, ['siteId', 'path', 'pathHash', 'hits', 'lastHit', 'day', 'isIgnored', 'dateCreated', 'dateUpdated', 'uid'], $rows)->execute();
    expect(miss('/new'))->toBeTrue()
        ->and(notFound()->count())->toBeLessThan(NotFound::MAX_ROWS)
        ->and((int)(new Query())->from(Table::NOT_FOUND)->count())->toBeLessThanOrEqual(NotFound::MAX_ROWS)
        ->and((int)(new Query())->from(Table::NOT_FOUND)->where(['hits' => 9])->count())->toBe(50)
        ->and((int)(new Query())->from(Table::NOT_FOUND)->where(['isIgnored' => true])->count())->toBe(10);
});

it('forgets addresses nobody asks for any more', function() {
    miss('/a');
    backdate('-91 days');
    miss('/b');
    expect(notFound()->purge())->toBe(1)
        ->and(array_column(misses(), 'path'))->toBe(['/b']);
});

it('is off when the settings say so', function() {
    Plugin::getInstance()->getSettings()->logNotFound = false;
    try {
        expect(miss('/a'))->toBeFalse();
    } finally {
        Plugin::getInstance()->getSettings()->logNotFound = true;
    }
});

it('forgets addresses that a redirect answers', function() {
    foreach (['/old', '/shop/a', '/shop/b', '/item-1', '/other'] as $path) {
        miss($path);
    }
    miss('/old', site: 'qsDe');
    $redirects = Plugin::getInstance()->getRedirects();
    $site = ['siteId' => SeedProject::siteId('default'), 'target' => '/about'];
    $redirects->save(new Redirect(['source' => '/old'] + $site));
    $redirects->save(new Redirect(['source' => '/shop/*'] + $site));
    $redirects->save(new Redirect(['source' => '^/item-\d+$', 'matchType' => 'regex'] + $site));
    expect(array_map(static fn(array $row): string => "$row[path] $row[siteId]", misses()))
        ->toBe(['/other ' . SeedProject::siteId('default'), '/old ' . SeedProject::siteId('qsDe')]);
});

it('forgets addresses that have a page now', function() {
    foreach (['/brand-new', '/later', '/other'] as $path) {
        miss($path);
    }
    miss('/brand-new', site: 'qsDe');
    SeedProject::newEntry('qsPages', 'qsPage', 'Brand new', 'brand-new');
    SeedProject::newEntry('qsPages', 'qsPage', 'Later', 'later', attributes: ['enabled' => false]);
    indexAll();
    expect(array_map(static fn(array $row): string => "$row[path] $row[siteId]", misses()))
        ->toBe(['/later ' . SeedProject::siteId('default'), '/other ' . SeedProject::siteId('default')]);
});

it('lists, ignores and clears addresses', function() {
    foreach (['/a', '/b', '/c'] as $path) {
        miss($path);
    }
    miss('/de', site: 'qsDe');
    backdate();
    miss('/b');
    $sites = [SeedProject::siteId('default')];
    $paths = static fn(array $criteria): array => array_column(notFound()->list($criteria)['rows'], 'path');
    expect($paths(['siteIds' => $sites])[0])->toBe('/b')
        ->and($paths(['search' => 'DE']))->toBe(['/de'])
        ->and(notFound()->count($sites))->toBe(3)
        ->and(notFound()->count($sites, 2))->toBe(1);
    $ids = array_map(intval(...), array_column(misses(), 'id'));
    // Only on the sites somebody may change.
    notFound()->ignore([$ids[0], $ids[3]], true, $sites);
    expect($paths(['siteIds' => $sites]))->toEqualCanonicalizing(['/b', '/c'])
        ->and($paths(['isIgnored' => true]))->toBe(['/a']);
    notFound()->clear($sites);
    expect(array_column(misses(), 'path'))->toEqualCanonicalizing(['/a', '/de']);
});

it('suggests the page somebody probably meant', function() {
    indexAll();
    $site = Craft::$app->getSites()->getSiteByHandle('default');
    $found = notFound()->suggest($site, ['/team', '/old/spring-launch.html', '/news/sprng-lanch', '/abuot', '/completely-different', '/jobs']);
    expect($found['/team']['path'])->toBe('/about/team')
        ->and($found['/old/spring-launch.html']['path'])->toBe('/news/spring-launch')
        ->and($found['/news/sprng-lanch']['path'])->toBe('/news/spring-launch')
        ->and($found)->not->toHaveKey('/completely-different')
        ->and($found)->not->toHaveKey('/jobs');
});

it('notes missing pages of real requests, and only those', function() {
    $this->withoutTransaction();
    Db::delete(Table::NOT_FOUND);
    try {
        $headers = ['User-Agent' => BROWSER, 'Referer' => 'https://links.example.org/list'];
        expect(Web::get('https://test.example.test/no-page?email=me@example.org', $headers)->getStatusCode())->toBe(404);
        Web::get('https://uk.example.test/keine', $headers);
        Web::get('https://test.example.test/about', $headers);
        Web::get('https://test.example.test/no-page-for-bots', ['User-Agent' => 'Googlebot/2.1']);
        Web::get('https://test.example.test/no-form', $headers, method: 'POST');
        Web::get('https://test.example.test/index.php?p=actions/quick-seo/nothing', $headers);
        $rows = misses();
        expect(array_column($rows, 'path'))->toBe(['/no-page', '/keine'])
            ->and($rows[0]['referrer'])->toBe('links.example.org')
            ->and((int)$rows[1]['siteId'])->toBe(SeedProject::siteId('qsUk'));
    } finally {
        Db::delete(Table::NOT_FOUND);
    }
});
