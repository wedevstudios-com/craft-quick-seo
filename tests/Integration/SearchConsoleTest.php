<?php

use craft\db\Query;
use craft\helpers\Db;
use Psr\Http\Message\ResponseInterface;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\errors\GoogleException;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Google;
use wedevstudios\quickseo\services\IndexMonitor;
use wedevstudios\quickseo\services\SearchConsole;
use wedevstudios\quickseo\tests\Support\FakeGoogle;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\Web;

const CALLBACK = 'https://test.example.test/admin/quick-seo/google/callback';

function google(): Google
{
    return Plugin::getInstance()->getGoogle();
}

function searchConsole(): SearchConsole
{
    return Plugin::getInstance()->getSearchConsole();
}

/** Connects with a stand-in for Google, and gives the main site its property. */
function connected(?FakeGoogle $fake = null, ?string $property = FakeGoogle::PROPERTY): FakeGoogle
{
    Compat::$httpHandler = $fake ??= new FakeGoogle();
    google()->connect('good', CALLBACK, null);
    if ($property !== null) {
        searchConsole()->setProperty(siteOf(), $property);
    }

    return $fake;
}

/** Fetches a site's figures to the end, as the jobs would. */
function fetchFigures(string $site = 'default', int $steps = 100): int
{
    $isStart = true;
    for ($done = 1; $done <= $steps; $done++) {
        if (!searchConsole()->syncStep(SeedProject::siteId($site), $isStart, 1, false)) {
            break;
        }
        $isStart = false;
    }

    return $done;
}

/** The text of a screen. Craft 6 sends its HTML inside JSON. */
function screenText(string $name, string $path, ?array $form = null): string
{
    $html = (string)Web::cp($name, $path, $form)->getBody();
    $html = (string)preg_replace_callback('/\\\\u([0-9a-f]{4})/i', static fn(array $match): string => mb_chr((int)hexdec($match[1])), $html);

    return html_entity_decode(stripslashes($html));
}

function waitingJobs(): int
{
    return (int)(new Query())->from(Compat::isCraft6() ? '{{%jobs}}' : '{{%queue}}')->count();
}

/** @return array<string, int> Clicks by page or query on a day */
function clicksOn(string $kind, string $day): array
{
    return array_map(intval(...), (new Query())
        ->select(['k.value', 'd.clicks'])
        ->from(['d' => Table::GSC_DAYS])
        ->innerJoin(['k' => Table::GSC_KEYS], '[[k.id]] = [[d.keyId]]')
        ->where(['d.kind' => $kind, 'd.day' => $day])
        ->orderBy(['d.clicks' => SORT_DESC])
        ->pairs());
}

beforeEach(function() {
    putenv('QS_TEST_GOOGLE_ID=fake-id');
    putenv('QS_TEST_GOOGLE_SECRET=fake-secret');
    $_SERVER['QS_TEST_GOOGLE_ID'] = $_ENV['QS_TEST_GOOGLE_ID'] = 'fake-id';
    $_SERVER['QS_TEST_GOOGLE_SECRET'] = $_ENV['QS_TEST_GOOGLE_SECRET'] = 'fake-secret';
    $settings = Plugin::getInstance()->getSettings();
    $settings->googleClientId = '$QS_TEST_GOOGLE_ID';
    $settings->googleClientSecret = '$QS_TEST_GOOGLE_SECRET';
    $settings->productionEnvironments = ['test'];
});

afterEach(function() {
    $settings = Plugin::getInstance()->getSettings();
    $settings->googleClientId = '$QUICK_SEO_GOOGLE_CLIENT_ID';
    $settings->googleClientSecret = '$QUICK_SEO_GOOGLE_CLIENT_SECRET';
    $settings->productionEnvironments = [];
    Craft::$app->getCache()->flush();
});

it('needs a client ID and secret from the environment', function() {
    $settings = Plugin::getInstance()->getSettings();
    expect(google()->isConfigured())->toBeTrue()
        ->and(google()->isConnected())->toBeFalse();
    $settings->googleClientSecret = '$QS_TEST_NOT_SET';
    expect(google()->isConfigured())->toBeFalse();
    $settings->googleClientSecret = '$QS_TEST_GOOGLE_SECRET';
    $settings->googleClientId = '$QS_TEST_NOT_SET';
    expect(google()->isConfigured())->toBeFalse();

    // The secret itself would end up in project config.
    $settings->googleClientSecret = 'GOCSPX-typed';
    expect($settings->validate(['googleClientSecret']))->toBeFalse();
    $settings->googleClientSecret = '$QS_TEST_GOOGLE_SECRET';
    expect($settings->validate(['googleClientSecret']))->toBeTrue();
});

it('asks Google for no more than it needs', function() {
    parse_str((string)parse_url(google()->authUrl(CALLBACK, 'proof', false), PHP_URL_QUERY), $query);
    expect($query)->toBe(['client_id' => 'fake-id', 'redirect_uri' => CALLBACK, 'response_type' => 'code', 'scope' => Google::READ, 'access_type' => 'offline', 'prompt' => 'consent', 'state' => 'proof'])
        ->and(google()->authUrl(CALLBACK, 'proof', true))->toContain(rawurlencode(Google::WRITE));
});

it('keeps the key to Google encrypted, and gives it back', function() {
    $fake = connected(property: null);
    expect(google()->isConnected())->toBeTrue()
        ->and(google()->canWrite())->toBeFalse()
        ->and(searchConsole()->properties())->toBe(['http://other.example.test/', FakeGoogle::PROPERTY, 'sc-domain:example.test']);
    $stored = json_encode((new Query())->from(Table::STATE)->all());
    expect($stored)->not->toContain('refresh-secret')->not->toContain('access-1')->not->toContain('fake-secret');

    expect(google()->disconnect())->toBeTrue()
        ->and(google()->isConnected())->toBeFalse()
        ->and(end($fake->requests))->toBe(['url' => Google::REVOKE, 'body' => ['token' => 'refresh-secret']])
        ->and(google()->connection())->toBeNull();
});

it('doesn’t connect without access to Search Console', function() {
    $fake = new FakeGoogle();
    $fake->scope = 'openid';
    expect(fn() => connected($fake))->toThrow(GoogleException::class, 'scope')
        ->and(google()->isConnected())->toBeFalse()
        ->and($fake->log)->toContain('POST ' . Google::REVOKE)
        ->and(function() {
            Compat::$httpHandler = new FakeGoogle();
            google()->connect('stolen', CALLBACK, null);
        })->toThrow(GoogleException::class, 'ended');
    putenv('QS_TEST_GOOGLE_SECRET=wrong');
    $_SERVER['QS_TEST_GOOGLE_SECRET'] = $_ENV['QS_TEST_GOOGLE_SECRET'] = 'wrong';
    expect(fn() => connected())->toThrow(GoogleException::class, 'client');
});

it('gets new access when the old one ends, and notices when there’s none any more', function() {
    $fake = connected(property: null);
    searchConsole()->properties();
    searchConsole()->properties();
    expect($fake->tokens)->toBe(1);

    // It ran out by the clock, then before its time.
    Craft::$app->getCache()->flush();
    searchConsole()->properties();
    expect($fake->tokens)->toBe(2);
    $fake->next = [FakeGoogle::error(401, 'UNAUTHENTICATED', 'authError')];
    expect(searchConsole()->properties())->toHaveCount(3)
        ->and($fake->tokens)->toBe(3);

    $fake->isRevoked = true;
    expect(fn() => searchConsole()->properties())->toThrow(GoogleException::class, 'ended')
        ->and(google()->isConnected())->toBeFalse()
        ->and(google()->connection()['ended'])->not->toBeNull()
        ->and(google()->connection()['token'])->toBeNull();
});

it('knows what Google’s errors mean', function(int $status, string $name, string $reason, string $expected) {
    $fake = connected(property: null);
    $fake->next = [FakeGoogle::error($status, $name, $reason)];
    expect(fn() => searchConsole()->properties())->toThrow(GoogleException::class)
        ->and(GoogleException::explain($expected))->not->toBe(GoogleException::explain('nope'));
    $fake->next = [FakeGoogle::error($status, $name, $reason)];
    try {
        searchConsole()->properties();
    } catch (GoogleException $e) {
        expect($e->reason)->toBe($expected);
    }
})->with([
    'too much' => [429, 'RESOURCE_EXHAUSTED', 'rateLimitExceeded', GoogleException::QUOTA],
    'too much, as 403' => [403, 'PERMISSION_DENIED', 'quotaExceeded', GoogleException::QUOTA],
    'the API is off' => [403, 'PERMISSION_DENIED', 'accessNotConfigured', GoogleException::DISABLED],
    'no access' => [403, 'PERMISSION_DENIED', 'forbidden', GoogleException::FORBIDDEN],
    'Google is down' => [503, 'UNAVAILABLE', 'backendError', GoogleException::BUSY],
]);

it('finds the property for each site', function() {
    $properties = ['sc-domain:example.test', 'https://test.example.test/', 'https://test.example.test/de/', 'http://test.example.test/', 'sc-domain:ample.test'];
    $best = static fn(string $site): ?string => searchConsole()->bestFor(siteOf($site), $properties);
    expect($best('default'))->toBe('https://test.example.test/')
        ->and($best('qsDe'))->toBe('https://test.example.test/de/')
        ->and($best('qsUk'))->toBe('sc-domain:example.test')
        ->and(searchConsole()->bestFor(siteOf('qsUk'), ['https://test.example.test/', 'sc-domain:ample.test']))->toBeNull();
});

it('fetches the totals first, then each day’s pages and queries, back to where Google has any', function() {
    $fake = new FakeGoogle();
    $fake->history = 90;
    connected($fake);
    expect(waitingJobs())->toBeGreaterThan(0);

    $steps = fetchFigures();
    $state = searchConsole()->stateOf(siteOf()->id);
    expect($steps)->toBe(3)
        ->and($state)->toMatchArray(['lastDay' => FakeGoogle::day(3), 'newestDay' => FakeGoogle::day(3), 'oldestDay' => FakeGoogle::day(90), 'problem' => null])
        // The German pages are another site's, and a part of a page is the page.
        ->and(clicksOn('page', FakeGoogle::day(3)))->toBe(['https://test.example.test/' => 10, 'https://test.example.test/about' => 5])
        ->and(clicksOn('query', FakeGoogle::day(90)))->toBe(['northwind cycles' => 6, 'fix a flat tire' => 3])
        ->and((new Query())->from(Table::GSC_KEYS)->count())->toEqual(4);
    $position = (new Query())->select(['position'])->from(Table::GSC_DAYS)->where(['day' => FakeGoogle::day(3), 'clicks' => 5, 'kind' => 'page'])->column()[0];
    expect((float)$position)->toEqualWithDelta((8 * 80 + 4 * 20) / 100, 0.001);

    // The next day only what's new is asked for.
    $fake->delay = 2;
    $fake->requests = [];
    expect(fetchFigures())->toBe(1)
        ->and(searchConsole()->stateOf(siteOf()->id)['newestDay'])->toBe(FakeGoogle::day(2))
        ->and($fake->requests)->toHaveCount(4)
        ->and((new Query())->from(Table::GSC_DAYS)->where(['kind' => 'site'])->count())->toEqual(89);

    // Fetching again changes nothing.
    fetchFigures();
    expect((new Query())->from(Table::GSC_DAYS)->where(['kind' => 'site'])->count())->toEqual(89);
});

it('counts only a site’s own pages in a property that has more', function() {
    $fake = connected(property: 'sc-domain:example.test');
    $fake->history = 5;
    $fake->pages['https://shop.example.test/'] = [100, 1000, 1.0];
    searchConsole()->setProperty(siteOf('qsDe'), 'sc-domain:example.test');
    fetchFigures();
    fetchFigures('qsDe');
    $clicks = static fn(string $site): int => Plugin::getInstance()->getSearchReports()->trend(SeedProject::siteId($site), 3)['now']['clicks'];
    expect($clicks('default'))->toBe(45)
        ->and($clicks('qsDe'))->toBe(6);
});

it('waits when Google’s limit is reached, and goes on where it was', function() {
    $fake = connected();
    $fake->history = 20;
    $site = siteOf()->id;
    searchConsole()->syncStep($site, true);
    $before = waitingJobs();
    $fake->delay = 1;
    $fake->next = [FakeGoogle::error(429, 'RESOURCE_EXHAUSTED', 'quotaExceeded')];
    expect(searchConsole()->syncStep($site, true))->toBeFalse()
        ->and(searchConsole()->stateOf($site)['problem'])->toBe(GoogleException::QUOTA)
        ->and(waitingJobs())->toBe($before + 1);

    // After a few times it's left for the next day.
    $fake->next = [FakeGoogle::error(429, 'RESOURCE_EXHAUSTED', 'quotaExceeded')];
    searchConsole()->syncStep($site, true, 3);
    expect(waitingJobs())->toBe($before + 1);

    searchConsole()->syncStep($site, true);
    expect(searchConsole()->stateOf($site))->toMatchArray(['problem' => null, 'newestDay' => FakeGoogle::day(1)]);
});

it('fetches nothing for a copy of the site under another address', function() {
    $fake = connected(property: 'http://other.example.test/');
    $fake->requests = [];
    expect(searchConsole()->syncStep(siteOf()->id, true))->toBeFalse()
        ->and($fake->requests)->toBe([])
        ->and(searchConsole()->stateOf(siteOf()->id)['problem'])->toBe(GoogleException::FORBIDDEN);
});

it('fetches once a day', function() {
    expect(searchConsole()->syncDue())->toBe(0);
    connected();
    expect(searchConsole()->syncDue())->toBe(0);
    Db::update(Table::GSC_SITES, ['dateSynced' => Db::prepareDateForDb(new DateTime('-1 day'))]);
    expect(searchConsole()->syncDue())->toBe(1)
        ->and(searchConsole()->syncDue())->toBe(0);
});

it('compares with the days before, without Google’s delay', function() {
    $fake = new FakeGoogle();
    $fake->history = 100;
    // Twice as busy in the last week that Google has figures for.
    $fake->factor = static fn(string $what, string $day): float => $day > FakeGoogle::day(10) ? 2.0 : 1.0;
    connected($fake);
    fetchFigures();
    $reports = Plugin::getInstance()->getSearchReports();
    $trend = $reports->trend(siteOf()->id, 7);
    expect($trend['period'])->toBe(['from' => FakeGoogle::day(9), 'to' => FakeGoogle::day(3), 'beforeFrom' => FakeGoogle::day(16), 'beforeTo' => FakeGoogle::day(10)])
        ->and($trend['now'])->toMatchArray(['clicks' => 210, 'impressions' => 2800, 'rate' => 0.075])
        ->and($trend['before']['clicks'])->toBe(105)
        ->and(array_values($trend['days'])[0])->toBe(['clicks' => 30, 'before' => 15])
        ->and($trend['days'])->toHaveCount(7)
        ->and($reports->trend(siteOf()->id, 7, SearchConsole::AI)['now']['clicks'])->toBe(21)
        ->and($reports->trend(siteOf()->id, 90)['before']['clicks'])->toBeLessThan(400);

    $top = $reports->top(siteOf()->id, SearchConsole::PAGE, 7);
    expect(array_column($top, 'clicks', 'value'))->toBe(['https://test.example.test/' => 140, 'https://test.example.test/about' => 70])
        ->and($top[1]['before'])->toBe(35)
        ->and(round($top[1]['position'], 1))->toBe(7.2)
        ->and($reports->top(siteOf()->id, SearchConsole::QUERY, 7, 1))->toHaveCount(1)
        ->and($reports->ofPage(SeedProject::element('about'), 7))->toMatchArray(['now' => ['clicks' => 70, 'impressions' => 1400, 'rate' => 0.05, 'position' => 7.2]])
        ->and($reports->ofPage(SeedProject::element('team'), 7)['now']['clicks'])->toBe(0)
        ->and($reports->ofPage(SeedProject::element('home'), 7)['now']['clicks'])->toBe(140);
});

it('finds pages that lose clicks', function() {
    $fake = new FakeGoogle();
    $fake->history = 460;
    $fake->pages['https://test.example.test/news/spring-launch'] = [10, 100, 3.0];
    $fake->pages['https://test.example.test/news/rare'] = [0, 5, 3.0];
    $fake->factor = static fn(string $what, string $day): float => str_contains($what, 'spring-launch') && $day > FakeGoogle::day(93) ? 0.4 : 1.0;
    connected($fake);
    fetchFigures();
    $reports = Plugin::getInstance()->getSearchReports();
    $losing = $reports->losing(siteOf()->id);
    expect($losing)->toHaveCount(1)
        ->and($losing[0])->toMatchArray(['value' => 'https://test.example.test/news/spring-launch', 'clicks' => 360, 'before' => 900, 'yearAgo' => 900]);
    indexAll();
    expect($reports->pagesAt(siteOf(), ['https://test.example.test/news/spring-launch', 'https://test.example.test/', 'https://test.example.test/nope', 'https://uk.example.test/about']))
        ->toHaveKeys(['https://test.example.test/news/spring-launch', 'https://test.example.test/'])->toHaveCount(2);
});

it('forgets figures after sixteen months, and with another property all of them', function() {
    $fake = connected();
    $fake->history = 10;
    fetchFigures();
    Db::update(Table::GSC_DAYS, ['day' => FakeGoogle::day(500)], ['day' => FakeGoogle::day(10)], [], false);
    expect(searchConsole()->purge())->toBe(6);
    searchConsole()->setProperty(siteOf(), 'sc-domain:example.test');
    expect((new Query())->from(Table::GSC_DAYS)->count())->toEqual(0)
        ->and((new Query())->from(Table::GSC_KEYS)->count())->toEqual(0)
        ->and(searchConsole()->stateOf(siteOf()->id)['lastDay'])->toBeNull();
    searchConsole()->setProperty(siteOf(), null);
    expect(searchConsole()->stateOf(siteOf()->id))->toBeNull();
});

it('asks for a page’s queries and hands over the sitemap', function() {
    $fake = connected();
    $fake->history = 10;
    fetchFigures();
    expect(searchConsole()->queriesOf(SeedProject::element('about'), 7))->toHaveCount(2)
        ->and(end($fake->requests)['body']['dimensionFilterGroups'][0]['filters'][0]['expression'])->toBe('https://test.example.test/about');
    searchConsole()->submitSitemap(siteOf());
    expect(end($fake->log))->toBe('PUT https://www.googleapis.com/webmasters/v3/sites/https%3A%2F%2Ftest.example.test%2F/sitemaps/https%3A%2F%2Ftest.example.test%2Fsitemap.xml')
        ->and(searchConsole()->sitemapState(siteOf()))->toBe(['isPending' => false, 'errors' => 0, 'warnings' => 1, 'lastRead' => '2026-12-20T10:00:00.123Z'])
        ->and(searchConsole()->sitemapState(siteOf('qsUk')))->toBeNull();
});

it('understands what the index says', function(array $status, string $state) {
    expect(IndexMonitor::stateOf($status))->toBe($state)
        ->and(IndexMonitor::explain($state, $status['coverageState'])['label'])->not->toBeEmpty();
})->with([
    [FakeGoogle::indexed('x'), 'indexed'],
    [FakeGoogle::unindexed('URL is unknown to Google'), 'unknown'],
    [FakeGoogle::unindexed('Discovered - currently not indexed'), 'discovered'],
    [FakeGoogle::unindexed('Crawled - currently not indexed', 'SUCCESSFUL', 'INDEXING_ALLOWED', 'ALLOWED'), 'crawled'],
    [FakeGoogle::unindexed('Duplicate, Google chose different canonical than user', 'SUCCESSFUL'), 'duplicate'],
    [FakeGoogle::unindexed('Alternate page with proper canonical tag', 'SUCCESSFUL'), 'alternate'],
    [FakeGoogle::unindexed('Excluded by ‘noindex’ tag', 'SUCCESSFUL', 'BLOCKED_BY_META_TAG'), 'noindex'],
    [FakeGoogle::unindexed('Blocked by robots.txt', 'BLOCKED_ROBOTS_TXT', robots: 'DISALLOWED'), 'robots'],
    [FakeGoogle::unindexed('Not found (404)', 'NOT_FOUND'), 'missing'],
    [FakeGoogle::unindexed('Soft 404', 'SOFT_404'), 'empty'],
    [FakeGoogle::unindexed('Server error (5xx)', 'SERVER_ERROR'), 'server'],
    [FakeGoogle::unindexed('Page with redirect'), 'redirect'],
    [FakeGoogle::unindexed('Something new'), 'other'],
]);

it('asks Google’s index about every page, within what’s allowed a day', function() {
    $monitor = Plugin::getInstance()->getIndexMonitor();
    indexAll();
    expect($monitor->queueDue())->toBe(0);
    $fake = connected();
    $fake->index['https://test.example.test/about/team'] = FakeGoogle::unindexed('Crawled - currently not indexed', 'SUCCESSFUL');
    setSeo('history', ['noindex' => true]);
    indexAll();
    expect($monitor->queueDue())->toBe(1)
        ->and($monitor->queueDue())->toBe(0)
        ->and($monitor->step(FakeGoogle::PROPERTY))->toBeFalse();

    $counts = $monitor->counts(siteOf()->id);
    expect($counts['asked'])->toBe($counts['pages'])->toBeGreaterThan(5)
        ->and($counts['states'])->toBe(['crawled' => 1])
        ->and($counts['indexed'])->toBe($counts['pages'] - 1)
        ->and($monitor->missing(siteOf()->id))->toHaveCount(1)
        ->and($monitor->missing(siteOf()->id)[0])->toMatchArray(['url' => 'https://test.example.test/about/team', 'state' => 'crawled', 'coverage' => 'Crawled - currently not indexed'])
        ->and($monitor->of(SeedProject::element('history')))->toBeNull()
        ->and($monitor->of(SeedProject::element('about'))['lastCrawl']->format('Y-m-d H:i'))->toBe('2026-12-18 06:12');

    // Nothing is asked again until some time later, and first about what wasn't in the index.
    $asked = count($fake->requests);
    $monitor->step(FakeGoogle::PROPERTY);
    expect($fake->requests)->toHaveCount($asked);
    Db::update(Table::GSC_PAGES, ['dateInspected' => Db::prepareDateForDb(new DateTime('-10 days'))]);
    $monitor->step(FakeGoogle::PROPERTY);
    expect($fake->requests)->toHaveCount($asked + 1);

    // The day's number is used up. Somebody who asks still gets an answer, up to Google's own limit.
    $use = static fn(int $number) => State::set('google-inspections', ['day' => FakeGoogle::day(0), 'numbers' => [sha1(FakeGoogle::PROPERTY) => $number]]);
    Db::delete(Table::GSC_PAGES);
    $use(1800);
    $monitor->step(FakeGoogle::PROPERTY);
    expect($fake->requests)->toHaveCount($asked + 1)
        ->and($monitor->inspect(SeedProject::element('team'))['state'])->toBe('crawled');
    $use(1980);
    expect(fn() => $monitor->inspect(SeedProject::element('team')))->toThrow(GoogleException::class, 'quota');
});

it('asks about no pages away from the live site', function() {
    connected();
    indexAll();
    Plugin::getInstance()->getSettings()->productionEnvironments = ['production'];
    expect(Plugin::getInstance()->getIndexMonitor()->queueDue())->toBe(0);
});

it('shows the figures to those who may see them', function() {
    $this->withoutTransaction();
    try {
        $fake = new FakeGoogle();
        $fake->history = 60;
        $fake->index['https://test.example.test/about/team'] = FakeGoogle::unindexed('Crawled - currently not indexed', 'SUCCESSFUL');
        indexAll();
        connected($fake);
        fetchFigures();
        Plugin::getInstance()->getIndexMonitor()->step(FakeGoogle::PROPERTY, 1, false);
        // The site's own server knows no client ID, so it asks Google nothing and says that the connection ended.
        $about = SeedProject::element('about');
        $page = static fn(string $name, int $id): ResponseInterface => Web::cp($name, 'actions/quick-seo/search-console/page', json: ['elementId' => $id, 'siteId' => $about->siteId]);
        asUser([Permissions::VIEW_OVERVIEW, Permissions::VIEW_SEARCH_CONSOLE, ...mayEditSection('qsPages')], function(string $name) use ($about, $page) {
            $report = screenText($name, 'quick-seo/search-console?days=7');
            expect($report)->toContain('https://test.example.test/about')
                ->toContain('northwind cycles')
                ->toContain('Visited, but left out')
                ->toContain('Google no longer accepts the connection')
                ->not->toContain('settings/google')
                ->and(screenText($name, 'quick-seo/search-console?state=duplicate'))->not->toContain('Google read the page')
                ->and(screenText($name, 'quick-seo'))->toContain('Google Search, last 28 days')->toContain('isn’t in Google’s index')
                ->and(screenText($name, "content/entries/qsPages/$about->id"))->toContain('quick-seo/search-console/page');

            $answer = $page($name, (int)$about->id);
            expect($answer->getStatusCode())->toBe(200)
                ->and(html_entity_decode(json_decode((string)$answer->getBody(), true)['html']))->toContain('In Google’s index')->toContain('Average position')
                ->and($page($name, (int)SeedProject::element('launch')->id)->getStatusCode())->toBe(403)
                ->and($page($name, 999999)->getStatusCode())->toBe(404)
                ->and(Web::cp($name, 'actions/quick-seo/search-console/submit-sitemap', ['site' => 'default'])->getStatusCode())->toBe(403);
        });
        asUser([Permissions::VIEW_OVERVIEW, ...mayEditSection('qsPages')], function(string $name) use ($about, $page) {
            expect($page($name, (int)$about->id)->getStatusCode())->toBe(403)
                ->and(screenText($name, 'quick-seo'))->not->toContain('Google Search, last')
                ->and(screenText($name, "content/entries/qsPages/$about->id"))->not->toContain('quick-seo/search-console/page');
        });
    } finally {
        searchConsole()->forget();
        State::set('google', null);
    }
});

it('takes no answer from Google that this session didn’t ask for', function() {
    $this->withoutTransaction();
    asUser([Permissions::MANAGE_SETTINGS, Permissions::MANAGE_CONNECTIONS], function(string $name) {
        expect(Web::cp($name, 'quick-seo/settings/google/callback?code=good&state=guess')->getStatusCode())->toBe(400)
            ->and(Web::cp($name, 'quick-seo/settings/google/callback?code=good&state=')->getStatusCode())->toBe(400)
            ->and(Web::cp($name, 'quick-seo/settings/google/callback?code=good')->getStatusCode())->toBe(400);
        foreach (['connect', 'disconnect', 'save', 'fetch'] as $action) {
            expect(Web::cp($name, "actions/quick-seo/google/$action")->getStatusCode())->toBeIn([400, 405]);
        }
    });
});
