<?php

use craft\db\Query;
use craft\helpers\Db;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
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

const CALLBACK = 'https://test.example.test/admin/quick-seo/settings/google/callback';
const PROOF = '6b1f0c5d6b1f0c5d6b1f0c5d6b1f0c5d6b1f0c5d6b1f0c5d6b1f0c5d6b1f0c5d';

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
    google()->connect('good', PROOF, null);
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
    return plainText((string)Web::cp($name, $path, $form)->getBody());
}

function plainText(string $html): string
{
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

/** What's stored about the connection, with other values. */
function changeConnection(array $values): void
{
    State::set(Google::STATE, $values + State::get(Google::STATE));
}

beforeEach(function() {
    Plugin::getInstance()->getSettings()->productionEnvironments = ['test'];
});

afterEach(function() {
    Plugin::getInstance()->getSettings()->productionEnvironments = [];
    Craft::$app->getCache()->flush();
});

it('sends people to the connection service without telling it a secret', function() {
    $url = google()->connectUrl(CALLBACK, 'a-state', $proof = str_repeat('ab', 32));
    parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
    expect($url)->toStartWith(FakeGoogle::SERVICE . '/connect?')->not->toContain($proof)
        ->and($query)->toMatchArray(['back' => CALLBACK, 'state' => 'a-state', 'proof' => hash('sha256', $proof), 'language' => Craft::$app->language])
        ->and(array_keys($query))->toBe(['back', 'state', 'proof', 'version', 'language'])
        ->and($query['version'])->toMatch('/^\d+\.\d+/');
});

it('knows which addresses the service brings people back to', function(string $address, bool $isGood) {
    expect(Google::takesBack($address))->toBe($isGood);
})->with([
    ['https://example.com/admin/quick-seo', true],
    ['http://example.com/admin/quick-seo', false],
    ['http://localhost:8080/admin', true],
    ['http://craft.localhost/admin', true],
    ['http://127.0.0.1:8080/admin', true],
    ['http://[::1]/admin', true],
    ['http://mysite.test/admin', false],
    ['http://notlocalhost/admin', false],
    ['/admin', false],
]);

it('keeps the sealed key encrypted, and ends the connection at the service', function() {
    $fake = connected(property: null);
    $secret = $fake->requests[0]['body']['secret'];
    expect(google()->isConnected())->toBeTrue()
        ->and($fake->requests[0])->toBe(['url' => FakeGoogle::SERVICE . '/v1/redeem', 'body' => ['code' => 'good', 'proof' => PROOF, 'secret' => $secret]])
        ->and($secret)->toMatch('/^[0-9a-f]{64}$/')
        ->and(searchConsole()->properties())->toBe(['http://other.example.test/', FakeGoogle::PROPERTY, 'sc-domain:example.test']);
    $stored = json_encode((new Query())->from(Table::STATE)->all());
    expect($stored)->not->toContain('sealed-')->not->toContain($secret)->not->toContain('access-1')->not->toContain(PROOF);

    expect(google()->disconnect())->toBeTrue()
        ->and(google()->isConnected())->toBeFalse()
        ->and(google()->connection())->toBeNull()
        // The other sites of the same Google account go on.
        ->and($fake->ended)->toBe([false])
        ->and(google()->disconnect())->toBeTrue()
        ->and($fake->ended)->toHaveCount(1);
});

it('ends the access of all sites only when somebody asks for it, and says when that wasn’t confirmed', function() {
    $fake = connected(property: null);
    expect(google()->disconnect(true))->toBeTrue()
        ->and($fake->ended)->toBe([true]);

    foreach ([
        // [everywhere, the answer, whether it's confirmed, whether to try again later]
        [false, FakeGoogle::refuse('busy', 503), false, true],
        [false, FakeGoogle::refuse('limit', 429), false, true],
        [false, new Response(200, [], '<html>'), false, true],
        [false, FakeGoogle::refuse('blocked', 403), true, false],
        [true, FakeGoogle::refuse('busy', 503), false, true],
        [true, FakeGoogle::json(['revoked' => false]), false, false],
        [true, FakeGoogle::refuse('blocked', 403), false, false],
    ] as [$isEverywhere, $answer, $isDone, $isLeft]) {
        $fake = connected(property: null);
        $fake->service['disconnect'] = [$answer];
        expect(google()->disconnect($isEverywhere))->toBe($isDone)
            ->and(google()->connection())->toBeNull()
            ->and(count(State::get(Google::ENDINGS) ?? []))->toBe((int)$isLeft);
        State::set(Google::ENDINGS, null);
    }
});

it('goes on trying to end a connection until the service has confirmed it', function() {
    $change = static fn(array $values) => State::set(Google::ENDINGS, array_map(static fn(array $ending): array => $values + $ending, State::get(Google::ENDINGS)));
    $fake = connected(property: null);
    $secret = $fake->requests[0]['body']['secret'];
    $fake->service['disconnect'] = array_fill(0, 2, FakeGoogle::refuse('busy', 503));
    expect(google()->disconnect(true))->toBeFalse()
        ->and(json_encode((new Query())->from(Table::STATE)->all()))->not->toContain('sealed-')->not->toContain($secret);

    // A new connection doesn't get in its way, and goes on.
    google()->connect('good', PROOF, null);
    expect(google()->endLeft())->toBe(0)
        ->and($fake->service['disconnect'])->toBe([])
        // Not again before an hour is over.
        ->and(google()->endLeft())->toBe(0)
        ->and($fake->ended)->toBe([]);
    $change(['next' => time() - 1]);
    expect(google()->endLeft())->toBe(1)
        // The others of the Google account aren't ended this late: somebody could have connected them anew.
        ->and($fake->ended)->toBe([false])
        ->and(end($fake->requests)['body']['key'])->toContain($secret)
        ->and(State::get(Google::ENDINGS))->toBeNull()
        ->and(google()->isConnected())->toBeTrue()
        ->and(google()->endLeft())->toBe(0)
        ->and($fake->ended)->toHaveCount(1);

    // One that never works is given up, and so is one that can't be read any more.
    foreach ([['until' => time() - 1], ['key' => 'nonsense']] as $values) {
        $fake = connected(property: null);
        $fake->service['disconnect'] = array_fill(0, 2, FakeGoogle::refuse('key', 401));
        google()->disconnect();
        $change($values);
        expect(google()->endLeft())->toBe(0)
            ->and(State::get(Google::ENDINGS))->toBeNull();
    }
});

it('leaves the live site connected when a copy of it disconnects', function() {
    $fake = connected(property: null);
    expect(google()->isCopy())->toBeFalse();
    // The control panel is open under the address of another site.
    changeConnection(['host' => 'uk.example.test']);
    expect(google()->isCopy())->toBeFalse();
    // The copy still has the live site's addresses, but knows that it's another environment.
    changeConnection(['environment' => 'live']);
    expect(google()->isCopy())->toBeTrue();
    changeConnection(['host' => 'www.example.com', 'environment' => Compat::environment()]);
    expect(google()->isCopy())->toBeTrue()
        ->and(google()->disconnect())->toBeTrue()
        ->and(google()->connection())->toBeNull()
        ->and($fake->ended)->toBe([]);

    $fake = connected(property: null);
    changeConnection(['host' => 'www.example.com']);
    google()->disconnect(true);
    expect($fake->ended)->toBe([true]);
});

it('connects only with a code that’s still good', function() {
    Compat::$httpHandler = new FakeGoogle();
    expect(fn() => google()->connect('old', PROOF, null))->toThrow(GoogleException::class, 'late')
        ->and(google()->connection())->toBeNull();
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
        ->and(google()->whyEnded())->toBe(GoogleException::ENDED)
        ->and(google()->connection()['key'])->toBeNull();
});

it('works on a server whose clock is wrong', function() {
    $fake = connected(property: null);
    $fake->isBehind = 4000;
    expect(searchConsole()->properties())->toHaveCount(3)
        ->and($fake->tokens)->toBe(1);
});

it('takes over what the service changes: the seal, and how many pages may be checked', function() {
    $fake = connected(property: null);
    $fake->hasNewSeal = true;
    $fake->inspections = 50;
    searchConsole()->properties();
    expect(google()->inspections())->toBe(50)
        ->and(Plugin::getInstance()->getIndexMonitor()->aDay())->toBe(50);
    Craft::$app->getCache()->flush();
    searchConsole()->properties();
    expect(end($fake->requests)['url'])->toEndWith('/v3/sites')
        ->and($fake->requests[count($fake->requests) - 2]['body']['key'])->toStartWith('sealed-2-');
    // It can't be raised above what Google allows.
    changeConnection(['inspections' => 5000]);
    expect(Plugin::getInstance()->getIndexMonitor()->aDay())->toBe(1800);
});

it('knows what the service’s errors mean, and only forgets the connection when it’s over', function(?Response $answer, string $reason, bool $isOver) {
    $fake = connected(property: null);
    $fake->service['access'] = [$answer ?? static fn(): never => throw new ConnectException('No route', new Request('POST', '/'))];
    try {
        searchConsole()->properties();
        $found = null;
    } catch (GoogleException $e) {
        $found = $e->reason;
    }
    expect($found)->toBe($reason)
        ->and(google()->isConnected())->toBe(!$isOver)
        ->and(google()->whyEnded())->toBe($isOver ? $reason : null)
        ->and(GoogleException::explain($reason))->not->toBe(GoogleException::explain('nope'));
    if (!$isOver) {
        expect(searchConsole()->properties())->toHaveCount(3);
    }
})->with([
    'Google ended it' => [FakeGoogle::refuse('ended', 403), GoogleException::ENDED, true],
    'somebody ended it' => [FakeGoogle::refuse('blocked', 403), GoogleException::BLOCKED, true],
    'the plugin is too old' => [FakeGoogle::refuse('version', 426), GoogleException::VERSION, false],
    'too much' => [FakeGoogle::refuse('limit', 429), GoogleException::BUSY, false],
    'Google is down' => [FakeGoogle::refuse('busy', 503), GoogleException::BUSY, false],
    // If the service made a mistake here, all sites would lose their connection.
    'a key it can’t open' => [FakeGoogle::refuse('key', 401), GoogleException::SERVICE, false],
    'a wrong signature' => [FakeGoogle::refuse('signature', 401), GoogleException::SERVICE, false],
    'somebody else’s page' => [new Response(200, [], '<html>'), GoogleException::SERVICE, false],
    'nobody there' => [null, GoogleException::SERVICE, false],
]);

it('doesn’t bring back a connection that somebody ended in the meantime', function() {
    $fake = connected(property: null);
    $fake->service['access'] = [static function(): Response {
        State::set(Google::STATE, null);

        return FakeGoogle::json(['access' => 'access-9', 'seconds' => 3599, 'inspections' => 7, 'key' => 'sealed-2-x']);
    }];
    searchConsole()->properties();
    expect(google()->connection())->toBeNull();

    // An old key's end isn't the end of a new one.
    $fake = connected(property: null);
    $fake->service['access'] = [static function(): Response {
        google()->connect('good', PROOF, null);

        return FakeGoogle::refuse('ended', 403);
    }];
    Craft::$app->getCache()->flush();
    expect(fn() => searchConsole()->properties())->toThrow(GoogleException::class, 'ended')
        ->and(google()->isConnected())->toBeTrue();
});

it('says that the connection ended when the site’s security key changed', function() {
    connected(property: null);
    changeConnection(['key' => 'not readable']);
    expect(google()->isConnected())->toBeFalse()
        ->and(google()->whyEnded())->toBe(GoogleException::ENDED)
        ->and(google()->disconnect())->toBeTrue();
});

it('spreads what sites do by themselves', function() {
    $delays = [];
    for ($i = 0; $i < 5; $i++) {
        connected(property: null);
        $delays[] = google()->delay();
    }
    expect(google()->delay())->toBe(end($delays))
        ->and(max($delays))->toBeLessThan(3000)
        ->and(count(array_unique($delays)))->toBeGreaterThan(1);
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
    'the API is off' => [403, 'PERMISSION_DENIED', 'accessNotConfigured', GoogleException::SERVICE],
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

it('asks for a page’s queries and what Google knows of the sitemap', function() {
    $fake = connected();
    $fake->history = 10;
    fetchFigures();
    expect(searchConsole()->queriesOf(SeedProject::element('about'), 7))->toHaveCount(2)
        ->and(end($fake->requests)['body']['dimensionFilterGroups'][0]['filters'][0]['expression'])->toBe('https://test.example.test/about');
    expect(searchConsole()->sitemapState(siteOf()))->toBe(['isPending' => false, 'errors' => 0, 'warnings' => 1, 'lastRead' => '2026-12-20T10:00:00.123Z'])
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
        changeConnection(['key' => null, 'ended' => GoogleException::ENDED]);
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
                ->and($page($name, 999999)->getStatusCode())->toBe(404);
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
        foreach (['&state=guess', '&state=', ''] as $state) {
            $answer = Web::cp($name, "quick-seo/settings/google/callback?code=good$state");
            // The code doesn't stay in the address bar.
            expect($answer->getStatusCode())->toBe(302)
                ->and($answer->getHeaderLine('Location'))->toContain('/quick-seo/settings/google')->not->toContain('code')
                ->and(google()->connection())->toBeNull();
        }
        foreach (['connect', 'disconnect', 'save', 'fetch'] as $action) {
            expect(Web::cp($name, "actions/quick-seo/google/$action")->getStatusCode())->toBeIn([400, 405]);
        }
    });
});

it('keeps the figures when the next account doesn’t have their property', function() {
    $this->withoutTransaction();
    $gone = 'https://before.example.test/';
    try {
        connected(property: $gone);
        Db::update(Table::GSC_SITES, ['lastDay' => FakeGoogle::day(9), 'newestDay' => FakeGoogle::day(9), 'oldestDay' => FakeGoogle::day(90)], ['siteId' => siteOf()->id]);
        asUser([Permissions::MANAGE_SETTINGS, Permissions::MANAGE_CONNECTIONS], function(string $name) use ($gone) {
            // It stays chosen, so that saving something else on this screen doesn't delete them.
            // Craft 6 sends the screen as JSON.
            $html = str_replace(['\\u003C', '\\u003E', '\\"', '\\/'], ['<', '>', '"', '/'], (string)Web::cp($name, 'quick-seo/settings/google')->getBody());
            expect($html)->toMatch('~<option value="' . preg_quote($gone, '~') . '" selected~')
                ->and(screenText($name, 'quick-seo/settings/google'))->toContain('have this property, so no new figures come in');

            expect(Web::cp($name, 'actions/quick-seo/google/save', ['properties' => ['default' => $gone]])->getStatusCode())->toBe(302)
                ->and(searchConsole()->stateOf(siteOf()->id))->toMatchArray(['property' => $gone, 'newestDay' => FakeGoogle::day(9)])
                ->and(Web::cp($name, 'actions/quick-seo/google/save', ['properties' => ['default' => 'https://foreign.example.test/']])->getStatusCode())->toBe(400);
        });
    } finally {
        searchConsole()->forget();
        State::set(Google::STATE, null);
    }
});

it('says when Google lists a site that nobody proved to be theirs, and finds it once somebody has', function() {
    $this->withoutTransaction();
    try {
        asUser([Permissions::MANAGE_SETTINGS, Permissions::MANAGE_CONNECTIONS], function(string $name) {
            $fake = new FakeGoogle();
            $fake->properties = ['http://other.example.test/'];
            $fake->unverified = ['https://nobody.example.test/', 'sc-domain:example.test'];
            connected($fake, null);
            FakeGoogle::share($fake);
            Craft::$app->getCache()->flush();
            expect(searchConsole()->listed())->toBe(['verified' => $fake->properties, 'unverified' => $fake->unverified]);
            $text = static fn(): string => screenText($name, 'quick-seo/settings/google');
            expect($text())->toContain('Google lists example.test in the connected account')
                ->not->toContain('has no property for https://test.example.test/')
                ->not->toContain('nobody.example.test');

            // It's there at once, and what was used so far can end the same way.
            $fake->properties = [FakeGoogle::PROPERTY];
            $fake->unverified = [];
            FakeGoogle::share($fake);
            expect($text())->not->toContain('Google lists')->toContain('test.example.test/</option>');
            searchConsole()->setProperty(siteOf(), FakeGoogle::PROPERTY);
            $fake->properties = [];
            $fake->unverified = [FakeGoogle::PROPERTY];
            FakeGoogle::share($fake);
            Craft::$app->getCache()->flush();
            expect($text())->toContain('Google lists ' . FakeGoogle::PROPERTY . ' in the connected account')
                ->not->toContain('have this property, so no new figures come in');
            searchConsole()->forget();
        });
    } finally {
        FakeGoogle::share(null);
        searchConsole()->forget();
        State::set(Google::STATE, null);
    }
});

it('connects and disconnects in the control panel', function() {
    $this->withoutTransaction();
    try {
        asUser([Permissions::MANAGE_SETTINGS, Permissions::MANAGE_CONNECTIONS], function(string $name) {
            // The session's cookies, which a browser would keep.
            $cookies = [];
            $open = static function(string $path, ?array $form = null) use ($name, &$cookies): ResponseInterface {
                $answer = Web::cp($name, $path, $form, headers: ['Cookie' => implode('; ', array_map(static fn(string $key, string $value): string => "$key=$value", array_keys($cookies), $cookies))]);
                foreach ($answer->getHeader('Set-Cookie') as $cookie) {
                    [$key, $value] = explode('=', explode(';', $cookie)[0], 2);
                    $cookies[$key] = $value;
                }

                return $answer;
            };
            $start = static function() use ($open): array {
                $url = $open('actions/quick-seo/google/connect', ['a' => 1])->getHeaderLine('Location');
                expect($url)->toStartWith(FakeGoogle::SERVICE . '/connect?');
                parse_str((string)parse_url($url, PHP_URL_QUERY), $query);

                return $query;
            };
            $callback = 'quick-seo/settings/google/callback?';
            $text = static fn(): string => screenText($name, 'quick-seo/settings/google');
            expect($text())->toContain('Connect with Google')->not->toContain('Google Cloud');

            $query = $start();
            expect($query['back'])->toBe(CALLBACK)
                ->and($query['state'])->toMatch('/^[\w-]{40}$/')
                // Somebody chose “Cancel”.
                ->and($open("{$callback}state={$query['state']}&error=denied")->getStatusCode())->toBe(302)
                ->and(google()->connection())->toBeNull()
                // Each trip is good for one time, and only with its own state.
                ->and($open("{$callback}state={$query['state']}&code=good")->getStatusCode())->toBe(302)
                ->and(google()->connection())->toBeNull()
                ->and(plainText((string)$open('quick-seo/settings/google')->getBody()))->toContain('doesn’t belong to a question of yours');
            $start();
            expect($open("{$callback}state={$query['state']}&code=good")->getStatusCode())->toBe(302)
                ->and(google()->connection())->toBeNull();

            $query = $start();
            expect($open("{$callback}state={$query['state']}&code=good")->getStatusCode())->toBe(302)
                ->and(google()->isConnected())->toBeTrue()
                ->and(searchConsole()->stateOf(siteOf()->id)['property'])->toBe(FakeGoogle::PROPERTY)
                ->and($text())->toContain('Quick SEO can only read Search Console')->toContain('Also end the access of all other sites');

            expect($open('actions/quick-seo/google/disconnect', ['forget' => 1])->getStatusCode())->toBe(302)
                ->and(google()->connection())->toBeNull()
                ->and(searchConsole()->stateOf(siteOf()->id))->toBeNull();
        });
    } finally {
        searchConsole()->forget();
        State::set(Google::STATE, null);
    }
});
