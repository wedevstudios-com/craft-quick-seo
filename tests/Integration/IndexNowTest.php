<?php

use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\Json;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\jobs\Tasks;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\IndexNow;
use wedevstudios\quickseo\services\Scheduler;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\Web;

function indexNow(): IndexNow
{
    return Plugin::getInstance()->getIndexNow();
}

/** @return array<int, array<string, mixed>> */
function submissions(): array
{
    return (new Query())->from(Table::INDEX_NOW)->orderBy(['id' => SORT_ASC])->all();
}

/** @return string[] What waits to be sent, for all hosts */
function announced(): array
{
    return array_merge([], ...array_map(static fn(array $row): array => Json::decode($row['urls']), submissions()));
}

/** What the queue does after an entry was saved. */
function afterSaving(Entry $entry): void
{
    Tasks::run('indexPages', ['type' => Entry::class, 'ids' => (string)$entry->id]);
}

/** Forgets what was announced, as if it was long ago. */
function longAgo(): void
{
    Db::update(Table::INDEX_NOW, ['dateCreated' => Db::prepareDateForDb(new DateTime('-1 day'))], [], [], false);
}

beforeEach(function() {
    $settings = Plugin::getInstance()->getSettings();
    $settings->productionEnvironments = ['test'];
    $settings->indexNow = true;
    indexAll();
});

afterEach(function() {
    $settings = Plugin::getInstance()->getSettings();
    $settings->productionEnvironments = [];
    $settings->indexNow = false;
});

it('sends nothing unless it’s on, on the live site', function() {
    $entry = SeedProject::element('team');
    $change = static function() use ($entry): void {
        $entry->dateUpdated = null;
        setSeo('team', ['noindex' => true]);
        afterSaving($entry);
        setSeo('team', []);
        afterSaving($entry);
    };
    Plugin::getInstance()->getSettings()->indexNow = false;
    $change();
    Plugin::getInstance()->getSettings()->indexNow = true;
    Plugin::getInstance()->getSettings()->productionEnvironments = ['live'];
    $change();
    expect(submissions())->toBe([])
        ->and((new wedevstudios\quickseo\models\Settings())->indexNow)->toBeFalse();
});

it('announces pages that are new, moved, hidden or gone, once for each host', function() {
    $entry = SeedProject::newEntry('qsNews', 'qsArticle', 'Fresh', 'fresh');
    SeedProject::save($entry);
    afterSaving($entry);
    expect(announced())->toEqualCanonicalizing(['https://test.example.test/news/fresh', 'https://test.example.test/de/news/fresh', 'https://uk.example.test/news/fresh'])
        ->and(array_column(submissions(), 'host'))->toEqualCanonicalizing(['test.example.test', 'uk.example.test']);

    // Nothing changed, so there's nothing to say; and within minutes, a page isn't announced twice.
    afterSaving($entry);
    setSeo('launch', ['title' => 'x']);
    expect(submissions())->toHaveCount(2);

    longAgo();
    $entry->slug = 'fresher';
    SeedProject::save($entry);
    afterSaving($entry);
    expect(array_slice(announced(), 3))->toContain('https://test.example.test/news/fresh', 'https://test.example.test/news/fresher');

    longAgo();
    $before = count(announced());
    $entry->setFieldValue('qsSeo', ['noindex' => true]);
    SeedProject::save($entry);
    afterSaving($entry);
    expect(array_slice(announced(), $before))->toContain('https://test.example.test/news/fresher');

    // It's hidden, so nobody has to know that it's gone.
    longAgo();
    $before = count(announced());
    Craft::$app->getElements()->deleteElement($entry);
    afterSaving($entry);
    expect(array_slice(announced(), $before))->not->toContain('https://test.example.test/news/fresher');

    longAgo();
    $before = count(announced());
    $launch = SeedProject::element('launch');
    Craft::$app->getElements()->deleteElement($launch);
    afterSaving($launch);
    expect(array_slice(announced(), $before))->toContain('https://test.example.test/news/spring-launch');
});

it('never announces a draft or a page that waits for its day', function() {
    $draft = Craft::$app->getDrafts()->createDraft(SeedProject::element('about'));
    SeedProject::save($draft);
    afterSaving($draft);
    $entry = SeedProject::newEntry('qsNews', 'qsArticle', 'Later', 'later');
    $entry->postDate = new DateTime('+1 day');
    SeedProject::save($entry);
    afterSaving($entry);
    expect(submissions())->toBe([]);

    // The day comes.
    expect(indexNow()->announceDue())->toBe(0);
    // The seed's pages went live just now, too.
    Db::update(Table::PAGES, ['liveFrom' => Db::prepareDateForDb(new DateTime('-1 day'))]);
    State::set('indexnow-due', Db::prepareDateForDb(new DateTime('-10 minutes')));
    Db::update(Table::PAGES, ['liveFrom' => Db::prepareDateForDb(new DateTime('-5 minutes'))], ['elementId' => $entry->id]);
    expect(indexNow()->announceDue())->toBe(3)
        ->and(announced())->toContain('https://test.example.test/news/later')
        ->and(indexNow()->announceDue())->toBe(0);
});

it('sends what the protocol asks for', function() {
    indexNow()->announce(['https://test.example.test/größe?a=1&b=2', 'https://test.example.test/about']);
    Compat::$httpHandler = $handler = new MockHandler([new Response(202)]);
    indexNow()->send((int)submissions()[0]['id']);
    $request = $handler->getLastRequest();
    $key = indexNow()->key();

    expect((string)$request->getUri())->toBe('https://api.indexnow.org/indexnow')
        ->and($request->getMethod())->toBe('POST')
        ->and($request->getHeaderLine('Content-Type'))->toContain('application/json')
        ->and(Json::decode((string)$request->getBody()))->toBe([
            'host' => 'test.example.test',
            'key' => $key,
            'keyLocation' => "https://test.example.test/$key.txt",
            'urlList' => ['https://test.example.test/gr%C3%B6%C3%9Fe?a=1&b=2', 'https://test.example.test/about'],
        ])
        ->and($key)->toMatch('/^[a-f0-9]{32}$/')
        ->and(indexNow()->log()[0])->toMatchArray(['state' => 'good', 'host' => 'test.example.test'])
        // It has been received, so a job that runs twice sends nothing.
        ->and(indexNow()->send((int)submissions()[0]['id']))->toBeNull()
        ->and($handler->count())->toBe(0);
});

it('tries again when the service is busy, but not for ever', function() {
    indexNow()->announce(['https://test.example.test/about']);
    $id = (int)submissions()[0]['id'];
    Compat::$httpHandler = new MockHandler([new Response(429), new Response(503), new ConnectException('No route', new Request('POST', 'x'))]);
    indexNow()->send($id);
    expect(submissions()[0]['attempts'])->toEqual(2)
        ->and(indexNow()->log()[0]['state'])->toBe('info');
    indexNow()->send($id);
    indexNow()->send($id);
    expect(indexNow()->log()[0])->toMatchArray(['state' => 'bad', 'answer' => 'The service couldn’t be reached'])
        ->and(submissions()[0]['error'])->toContain('No route');
});

it('says why something was refused', function(int $status, string $answer) {
    indexNow()->announce(['https://test.example.test/about']);
    Compat::$httpHandler = new MockHandler([new Response($status)]);
    indexNow()->send((int)submissions()[0]['id']);

    expect(indexNow()->log()[0])->toMatchArray(['state' => 'bad', 'answer' => $answer]);
})->with([[403, 'The key file couldn’t be read'], [422, 'The addresses don’t belong to the host'], [400, 'Refused, with status 400']]);

it('forgets old submissions', function() {
    indexNow()->announce(['https://test.example.test/about']);
    Db::update(Table::INDEX_NOW, ['dateCreated' => Db::prepareDateForDb(new DateTime('-40 days'))], [], [], false);
    indexNow()->announce(['https://test.example.test/news']);

    expect(announced())->toBe(['https://test.example.test/news']);
});

it('serves the key', function() {
    $this->withoutTransaction();
    $settings = Plugin::getInstance()->getSettings();
    $key = indexNow()->key();
    expect(Web::get("https://test.example.test/$key.txt")->getStatusCode())->toBe(404);
    Craft::$app->getPlugins()->savePluginSettings(Plugin::getInstance(), ['indexNow' => true, 'productionEnvironments' => '']);
    try {
        expect((string)Web::get("https://test.example.test/$key.txt")->getBody())->toBe($key)
            ->and((string)Web::get("https://uk.example.test/$key.txt")->getBody())->toBe($key);
    } finally {
        Craft::$app->getPlugins()->savePluginSettings(Plugin::getInstance(), ['indexNow' => false]);
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    }
});

it('does scheduled work once at a time, and goes on when a step fails', function() {
    $scheduler = Plugin::getInstance()->getScheduler();
    expect($scheduler->lastRun())->toBeNull()
        ->and($scheduler->run())->toBe(['indexNow' => 0, 'notFound' => 0, 'searchConsole' => 0, 'searchConsoleDays' => 0, 'searchConsoleEndings' => 0, 'indexMonitor' => 0, 'audits' => 0, 'alerts' => 0, 'aiTraffic' => 0, 'activity' => 0, 'suggestions' => 0])
        ->and($scheduler->lastRun())->toBeGreaterThan(time() - 10);

    Plugin::getInstance()->set('indexNow', new class() extends IndexNow {
        public function announceDue(): int
        {
            throw new RuntimeException('Broken');
        }
    });
    expect($scheduler->run())->toBe(['indexNow' => 'Broken', 'notFound' => 0, 'searchConsole' => 0, 'searchConsoleDays' => 0, 'searchConsoleEndings' => 0, 'indexMonitor' => 0, 'audits' => 0, 'alerts' => 0, 'aiTraffic' => 0, 'activity' => 0, 'suggestions' => 0]);
});

it('catches up while somebody uses the control panel', function() {
    $waiting = static fn(): int => (int)(new Query())->from(Compat::isCraft6() ? '{{%jobs}}' : '{{%queue}}')->count();
    $before = $waiting();
    $scheduler = new Scheduler();
    $scheduler->catchUp();
    $scheduler->catchUp();
    expect($waiting())->toBeLessThanOrEqual($before + 1);
});

it('tells the control panel what a job in the queue does', function() {
    if (!Compat::isCraft6()) {
        expect(new wedevstudios\quickseo\compat\craft5\QueueJob(['task' => 'scheduler', 'description' => 'Doing work']))->getDescription()->toBe('Doing work');

        return;
    }
    Compat::queue('scheduler', [], 'Doing work');
    expect(app(CraftCms\Cms\Queue\JobProgress::class)->getAll()->pluck('description')->all())->toContain('Doing work');
});
