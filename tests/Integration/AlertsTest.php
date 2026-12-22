<?php

use craft\db\Query;
use craft\helpers\Db;
use craft\mail\Mailer;
use GuzzleHttp\Psr7\Response;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\PublicHosts;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Alerts;
use wedevstudios\quickseo\services\SearchConsole;
use wedevstudios\quickseo\tests\Support\FakeWeb;
use wedevstudios\quickseo\tests\Support\SeedProject;

const HOOK = 'https://hooks.example/a-secret-path';

function alerts(): Alerts
{
    return Plugin::getInstance()->getAlerts();
}

/** Looks at everything as the scheduler would, some time after the last look. */
function look(string ...$only): int
{
    Plugin::getInstance()->getSettings()->mutedAlerts = array_values(array_diff(Alerts::KINDS, $only));
    foreach (Craft::$app->getSites()->getAllSites() as $site) {
        $strikes = State::get("alerts:$site->id");
        if (is_array($strikes)) {
            State::set("alerts:$site->id", ['date' => 0] + $strikes);
        }
    }

    return alerts()->check();
}

/** @return array<int, array{string, bool}> The alerts there were, and whether each is over */
function alertLog(): array
{
    return array_map(static fn(array $row): array => [(string)$row['kind'], $row['dateResolved'] !== null], (new Query())->select(['kind', 'dateResolved'])->from(Table::ALERTS)->where(['siteId' => SeedProject::siteId('default')])->orderBy(['id' => SORT_ASC])->all());
}

/** Fills Search Console's figures with the same number of clicks a day. */
function clicks(int $before, int $lastWeek): void
{
    $siteId = SeedProject::siteId('default');
    Db::delete(Table::GSC_DAYS);
    $last = '2026-12-18';
    for ($i = 0; $i < 35; $i++) {
        Craft::$app->getDb()->createCommand()->insert(Table::GSC_DAYS, ['siteId' => $siteId, 'kind' => SearchConsole::SITE, 'keyId' => 0, 'day' => SearchConsole::shift($last, -$i), 'clicks' => $i < 7 ? $lastWeek : $before, 'impressions' => 1000, 'position' => 5])->execute();
    }
    Db::upsert(Table::GSC_SITES, ['siteId' => $siteId, 'property' => 'https://test.example.test/', 'lastDay' => $last], ['lastDay' => $last]);
}

/** Has visitors ask for a missing page. */
function missed(string $path, int $times, int $daysAgo = 0): void
{
    $day = gmdate('Y-m-d', time() - $daysAgo * 86400);
    Db::upsert(Table::NOT_FOUND, ['siteId' => SeedProject::siteId('default'), 'path' => $path, 'pathHash' => Addresses::hash($path), 'hits' => $times, 'dayHits' => $times, 'day' => $day, 'lastHit' => Db::prepareDateForDb(new DateTime())], ['dayHits' => $times, 'day' => $day]);
}

beforeEach(function() {
    $settings = Plugin::getInstance()->getSettings();
    $settings->productionEnvironments = ['test'];
    $settings->alertEmails = 'editor@example.test, boss@example.test';
    $settings->auditSchedule = Settings::AUDIT_NEVER;
    indexAll();
    goodWeb();
});

afterEach(function() {
    PublicHosts::$resolver = null;
    putenv('QS_TEST_HOOK');
    unset($_SERVER['QS_TEST_HOOK'], $_ENV['QS_TEST_HOOK']);
});

it('tells once that the home page left search, and once that it’s back', function(array $page, string $text) {
    $web = Compat::$httpHandler;
    expect(look(Alerts::HOME))->toBe(0);
    foreach ($page as $url => $answer) {
        $web->answers["https://test.example.test$url"] = $answer;
    }
    // The first look may have caught a server that was being restarted.
    expect(look(Alerts::HOME))->toBe(0)
        ->and(look(Alerts::HOME))->toBe(1)
        ->and(look(Alerts::HOME))->toBe(0)
        ->and(alertLog())->toBe([[Alerts::HOME, false]]);
    $open = alerts()->open(SeedProject::siteId('default'))[0];
    expect(Alerts::describe($open['kind'], $open['data'], false)['text'])->toContain($text);

    $web->answers = [];
    expect(look(Alerts::HOME))->toBe(1)
        ->and(look(Alerts::HOME))->toBe(0)
        ->and(alertLog())->toBe([[Alerts::HOME, true]]);

    // The next time is news again.
    $web->answers['https://test.example.test/'] = new Response(500);
    look(Alerts::HOME);
    look(Alerts::HOME);
    expect(alertLog())->toBe([[Alerts::HOME, true], [Alerts::HOME, false]]);
})->with([
    'noindex in the page' => [['/' => new Response(200, ['Content-Type' => 'text/html'], '<html><head><meta name="robots" content="noindex, follow"></head></html>')], 'noindex'],
    'noindex in a header' => [['/' => new Response(200, ['Content-Type' => 'text/html', 'X-Robots-Tag' => 'none'], '<html></html>')], 'noindex'],
    'robots.txt' => [['/robots.txt' => new Response(200, [], "User-agent: *\nDisallow: /")], 'robots.txt'],
    'an error' => [['/' => new Response(503)], '503'],
]);

it('tells once that the sitemap is gone, and once that it’s back', function() {
    $web = Compat::$httpHandler;
    $web->answers['https://test.example.test/sitemap.xml'] = new Response(404);
    expect([look(Alerts::SITEMAP), look(Alerts::SITEMAP), look(Alerts::SITEMAP)])->toBe([0, 1, 0]);
    $web->answers = [];
    expect([look(Alerts::SITEMAP), look(Alerts::SITEMAP)])->toBe([1, 0])
        ->and(alertLog())->toBe([[Alerts::SITEMAP, true]]);
});

it('says nothing about a copy that isn’t the live site', function() {
    Plugin::getInstance()->getSettings()->productionEnvironments = ['production'];
    Compat::$httpHandler->answers = ['https://test.example.test/' => new Response(500), 'https://test.example.test/sitemap.xml' => new Response(500)];
    expect([look(Alerts::HOME, Alerts::SITEMAP), look(Alerts::HOME, Alerts::SITEMAP)])->toBe([0, 0]);
});

it('tells once that many more people than usual miss a page, and once that it’s over', function() {
    $siteId = SeedProject::siteId('default');
    $days = [];
    foreach ([5, 4, 3, 2, 1] as $i => $ago) {
        $days[gmdate('Y-m-d', time() - $ago * 86400)] = 20 + $i;
    }
    State::set("missing-days:$siteId", $days);
    missed('/usual', 22);
    expect(look(Alerts::MISSING))->toBe(0);
    missed('/shop', 100);
    expect(look(Alerts::MISSING))->toBe(1)
        ->and(look(Alerts::MISSING))->toBe(0);
    $open = alerts()->open($siteId)[0];
    expect($open['data'])->toMatchArray(['number' => 122, 'usual' => 22, 'limit' => 110, 'examples' => ['/shop', '/usual']]);

    // Two calm days later.
    $calm = [];
    foreach (State::get("missing-days:$siteId") as $day => $hits) {
        $calm[gmdate('Y-m-d', strtotime($day) - 2 * 86400)] = $hits;
    }
    State::set("missing-days:$siteId", $calm);
    Db::delete(Table::NOT_FOUND);
    expect(look(Alerts::MISSING))->toBe(1)
        ->and(look(Alerts::MISSING))->toBe(0)
        ->and(alertLog())->toBe([[Alerts::MISSING, true]]);
});

it('needs some days to know what’s usual', function() {
    missed('/shop', 5000);
    expect(look(Alerts::MISSING))->toBe(0);
});

it('tells once that fewer people come from Google, and once that they’re back', function() {
    clicks(20, 18);
    expect(look(Alerts::TRAFFIC))->toBe(0);
    clicks(20, 10);
    expect([look(Alerts::TRAFFIC), look(Alerts::TRAFFIC)])->toBe([1, 0]);
    $open = alerts()->open(SeedProject::siteId('default'))[0];
    expect($open['data'])->toBe(['now' => 70, 'usual' => 140, 'day' => '2026-12-18']);
    clicks(20, 13);
    expect(look(Alerts::TRAFFIC))->toBe(0);
    clicks(20, 16);
    expect([look(Alerts::TRAFFIC), look(Alerts::TRAFFIC)])->toBe([1, 0])
        ->and(alertLog())->toBe([[Alerts::TRAFFIC, true]]);
});

it('doesn’t take chance for a drop', function() {
    clicks(3, 0);
    expect(look(Alerts::TRAFFIC))->toBe(0);
});

it('tells once about links that are newly broken, and once that they’re fixed', function() {
    $web = Compat::$httpHandler;
    goodPage('Saddles', 'saddles');
    indexAll();
    linkAll($web);
    $web->pages['/saddles']['around'] = '<a href="/long-gone">Old</a>';
    audit();
    // What was broken before the first audit isn't news.
    expect(look(Alerts::LINKS))->toBe(0);
    audit();
    expect(look(Alerts::LINKS))->toBe(0);

    $web->pages['/saddles']['around'] .= '<a href="/new-a">A</a><a href="/new-b">B</a>';
    audit();
    expect([look(Alerts::LINKS), look(Alerts::LINKS)])->toBe([1, 0])
        ->and(alerts()->open(SeedProject::siteId('default'))[0]['data'])->toMatchArray(['number' => 2, 'examples' => ['https://test.example.test/new-a', 'https://test.example.test/new-b']]);
    audit();
    expect(look(Alerts::LINKS))->toBe(0);

    // One is fixed, then the other.
    $web->pages['/saddles']['around'] = '<a href="/long-gone">Old</a><a href="/new-b">B</a>';
    audit();
    expect(look(Alerts::LINKS))->toBe(0);
    $web->pages['/saddles']['around'] = '<a href="/long-gone">Old</a>';
    audit();
    expect([look(Alerts::LINKS), look(Alerts::LINKS)])->toBe([1, 0])
        ->and(alertLog())->toBe([[Alerts::LINKS, true]]);
});

it('looks at nothing when nobody wants to know', function() {
    Plugin::getInstance()->getSettings()->alertEmails = '';
    $web = Compat::$httpHandler;
    expect(look(...Alerts::KINDS))->toBe(0)
        ->and($web->log)->toBe([]);
    Plugin::getInstance()->getSettings()->alertEmails = 'editor@example.test';
    expect(look())->toBe(0)
        ->and($web->log)->toBe([]);
});

it('sends an e-mail to everybody in the settings', function() {
    $sent = [];
    $mailer = new class() extends Mailer {
        /** @var object[] */
        public array $sent = [];

        public function send($message): bool
        {
            $this->sent[] = $message;

            return true;
        }
    };
    $old = Craft::$app->getMailer();
    Craft::$app->set('mailer', $mailer);
    try {
        Compat::$httpHandler->answers['https://test.example.test/'] = new Response(500);
        look(Alerts::HOME);
        look(Alerts::HOME);
        $id = alerts()->open(SeedProject::siteId('default'))[0]['id'];
        alerts()->send($id, false, Alerts::EMAIL);
        alerts()->send($id, true, Alerts::EMAIL);
    } finally {
        Craft::$app->set('mailer', $old);
    }

    expect($mailer->sent)->toHaveCount(2)
        ->and(array_keys($mailer->sent[0]->getTo()))->toBe(['editor@example.test', 'boss@example.test'])
        ->and($mailer->sent[0]->getSubject())->toBe('Quick SEO Tests: The home page can’t be found in search')
        ->and($mailer->sent[1]->getSubject())->toBe('Quick SEO Tests: The home page is open to search again');
});

it('posts to a webhook in the form it expects', function(string $hook, callable $check) {
    putenv("QS_TEST_HOOK=$hook");
    $_SERVER['QS_TEST_HOOK'] = $_ENV['QS_TEST_HOOK'] = $hook;
    $settings = Plugin::getInstance()->getSettings();
    $settings->alertEmails = '';
    $settings->alertWebhook = '$QS_TEST_HOOK';
    expect(alerts()->channels())->toBe([Alerts::WEBHOOK]);
    $web = Compat::$httpHandler;
    $web->answers['https://test.example.test/'] = new Response(500);
    look(Alerts::HOME);
    look(Alerts::HOME);
    alerts()->send(alerts()->open(SeedProject::siteId('default'))[0]['id'], false, Alerts::WEBHOOK);
    $request = end($web->requests);

    expect($request['url'])->toBe($hook)
        ->and($request['method'])->toBe('POST')
        ->and($request['options']['allow_redirects'])->toBeFalse()
        ->and($request['options']['curl'][CURLOPT_RESOLVE][0])->toEndWith(':443:93.184.215.14');
    $check(json_decode($request['body'], true));
})->with([
    'Slack' => ['https://hooks.slack.com/services/a/b', static fn(array $body) => expect($body['text'])->toStartWith('The home page can’t be found in search (Quick SEO Tests)')->and(array_keys($body))->toBe(['text'])],
    'Discord' => ['https://discord.com/api/webhooks/1/x', static fn(array $body) => expect($body['content'])->toContain('status 500')->and($body['allowed_mentions'])->toBe(['parse' => []])],
    'anything else' => [HOOK, static fn(array $body) => expect($body)->toMatchArray(['event' => 'opened', 'kind' => 'home', 'site' => 'Quick SEO Tests', 'siteUrl' => 'https://test.example.test/'])->toHaveKeys(['title', 'text', 'url', 'date'])],
]);

it('doesn’t post to a private address, and never says where it posts', function(string $hook, ?Response $answer) {
    putenv("QS_TEST_HOOK=$hook");
    $_SERVER['QS_TEST_HOOK'] = $_ENV['QS_TEST_HOOK'] = $hook;
    Plugin::getInstance()->getSettings()->alertWebhook = '$QS_TEST_HOOK';
    $web = Compat::$httpHandler;
    $web->answers[$hook] = $answer;
    try {
        alerts()->test(Alerts::WEBHOOK);
        $message = null;
    } catch (Throwable $e) {
        $message = $e->getMessage();
    }

    expect($message)->toBeString()->not->toContain('secret')
        ->and(count($web->requests))->toBe($answer !== null ? 1 : 0);
})->with([
    'a private address' => ['https://10.0.0.5/secret', null],
    'no encryption' => ['http://hooks.example/secret', null],
    'an error' => ['https://hooks.example/secret', new Response(404)],
    'a redirect' => ['https://hooks.example/secret', FakeWeb::moved('http://169.254.169.254/')],
]);

it('queues a message for each way to send it', function() {
    putenv('QS_TEST_HOOK=' . HOOK);
    $_SERVER['QS_TEST_HOOK'] = $_ENV['QS_TEST_HOOK'] = HOOK;
    Plugin::getInstance()->getSettings()->alertWebhook = '$QS_TEST_HOOK';
    expect(alerts()->channels())->toBe([Alerts::EMAIL, Alerts::WEBHOOK]);
    Compat::$httpHandler->answers['https://test.example.test/'] = new Response(500);
    look(Alerts::HOME);
    $before = waitingJobs();
    look(Alerts::HOME);
    expect(waitingJobs())->toBe($before + 2);
});

it('takes only names of environment variables for secrets, and real addresses', function() {
    $settings = new Settings();
    $settings->setAttributes(['alertWebhook' => HOOK, 'pageSpeedKey' => 'abc', 'alertEmails' => 'a@example.test, nobody'], false);
    expect($settings->validate())->toBeFalse()
        ->and(array_keys($settings->getErrors()))->toEqualCanonicalizing(['alertWebhook', 'pageSpeedKey', 'alertEmails']);
    $settings->setAttributes(['alertWebhook' => '$HOOK', 'pageSpeedKey' => '$KEY', 'alertEmails' => '$EMAILS', 'mutedAlerts' => ['home', 'nonsense']], false);
    expect($settings->validate())->toBeTrue()
        ->and($settings->mutedAlerts)->toBe(['home']);
});
