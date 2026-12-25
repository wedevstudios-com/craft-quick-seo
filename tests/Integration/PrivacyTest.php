<?php

use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use wedevstudios\quickseo\console\controllers\PrivacyController;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Assistants;
use wedevstudios\quickseo\services\Google;
use wedevstudios\quickseo\tests\Support\SeedProject;

/** The tables that say which user something was. */
const TABLES_WITH_USERS = [Table::ACTIVITY, Table::AI_USAGE, Table::SUGGESTIONS, Table::IMPORTS];

/** Something in every place that says which user it was. */
function leaveTraces(User $user): void
{
    $siteId = SeedProject::siteId('default');
    $page = SeedProject::element('about')->id;
    Db::insert(Table::ACTIVITY, ['siteId' => $siteId, 'elementId' => $page, 'userId' => $user->id, 'source' => 'user', 'kind' => 'page', 'action' => 'changed', 'subject' => 'About us', 'data' => '{"title":["Old","New"]}']);
    Db::insert(Table::AI_USAGE, ['day' => date('Y-m-d'), 'siteId' => $siteId, 'userId' => $user->id, 'requests' => 3, 'inputTokens' => 100, 'outputTokens' => 20]);
    Db::insert(Table::SUGGESTIONS, ['siteId' => $siteId, 'elementId' => $page, 'userId' => $user->id, 'property' => 'title', 'state' => 'ready', 'text' => 'A suggestion']);
    Db::insert(Table::IMPORTS, ['kind' => 'retour', 'state' => 'done', 'userId' => $user->id, 'report' => '{}']);
    State::set(Google::STATE, ['userId' => (int)$user->id, 'date' => '2026-12-01 10:00:00', 'key' => null, 'secret' => null, 'ended' => null]);
    State::set(Assistants::STATE, ['userId' => (int)$user->id, 'date' => time()]);
}

function privacy(string $action, string $who): array
{
    $console = new class('privacy', Plugin::getInstance()) extends PrivacyController {
        use KeepsOutput;
    };
    $console->interactive = false;

    return [$console->{"action$action"}($who), $console->output];
}

it('gives people everything that’s stored about them, and nobody else’s', function() {
    leaveTraces(savedUserWith('ada'));
    $other = savedUserWith('grace');
    Db::insert(Table::ACTIVITY, ['userId' => $other->id, 'source' => 'user', 'kind' => 'settings', 'action' => 'changed', 'subject' => 'Somebody else’s']);
    Plugin::getInstance()->getSettings()->alertEmails = 'team@example.test, ADA@example.test';

    [$code, $json] = privacy('Export', 'ada');
    $told = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    expect($code)->toBe(0)
        ->and($told)->toMatchArray(['email' => 'ada@example.test', 'getsAlerts' => true, 'connectedGoogle' => true, 'pausedAssistants' => true])
        ->and($told['activity'])->toHaveCount(1)
        ->and($told['activity'][0])->toMatchArray(['site' => 'default', 'subject' => 'About us', 'data' => ['title' => ['Old', 'New']]])
        ->and($told['textsByAi'][0]['requests'])->toEqual(3)
        ->and($told['suggestions'][0]['text'])->toBe('A suggestion')
        ->and($told['imports'][0]['kind'])->toBe('retour')
        ->and($json)->not->toContain('Somebody else');

    // Somebody who isn't a user can still be who alerts go to.
    expect(privacy('Export', 'team@example.test')[1])->toContain('"getsAlerts": true', '"activity": []', 'no user');
});

it('takes people out of everything, and keeps what they did', function() {
    $ada = savedUserWith('ada');
    leaveTraces($ada);
    Db::insert(Table::ACTIVITY, ['userId' => savedUserWith('grace')->id, 'source' => 'user', 'kind' => 'settings', 'action' => 'changed', 'subject' => 'Settings']);
    $counts = static fn(): array => array_map(static fn(string $table): int => (int)(new Query())->from($table)->count(), TABLES_WITH_USERS);
    $before = $counts();

    expect(privacy('Forget', 'ada@example.test'))->toBe([0, "Taken out of 6 entries.\n"])
        ->and($counts())->toBe($before)
        ->and(State::get(Google::STATE))->toMatchArray(['userId' => null, 'date' => '2026-12-01 10:00:00'])
        ->and(State::get(Assistants::STATE)['userId'])->toBeNull()
        ->and((new Query())->from(Table::ACTIVITY)->where(['not', ['userId' => null]])->andWhere(['subject' => 'Settings'])->count())->toEqual(1);
    foreach (TABLES_WITH_USERS as $table) {
        expect((new Query())->from($table)->where(['userId' => $ada->id])->exists())->toBeFalse();
    }
    expect(privacy('Forget', 'ada@example.test')[1])->toBe("Taken out of 0 entries.\n");
});

it('stops alerts to an address, or says that it can’t', function() {
    Plugin::getInstance()->getSettings()->alertEmails = 'team@example.test, ada@example.test';
    expect(privacy('Forget', 'Ada@example.test')[0])->toBe(0)
        ->and(Plugin::getInstance()->getSettings()->alertEmails)->toBe('team@example.test');

    putenv('QS_TEST_ALERTS=ada@example.test');
    $_SERVER['QS_TEST_ALERTS'] = 'ada@example.test';
    Plugin::getInstance()->getSettings()->alertEmails = '$QS_TEST_ALERTS';
    [$code, $text] = privacy('Forget', 'ada@example.test');
    expect($code)->toBe(1)->and($text)->toContain('Alerts still go there');
});

it('leaves nothing behind when a user is deleted for good', function() {
    // Every column that says who has to be on this list, so that a new table isn't forgotten.
    $found = [];
    $keys = [];
    foreach ((new ReflectionClass(Table::class))->getConstants() as $table) {
        $schema = Craft::$app->getDb()->getTableSchema($table);
        foreach ($schema->columns ?? [] as $name => $column) {
            if (preg_match('/user|author|email/i', $name)) {
                $found[] = "$table $name";
            }
        }
        foreach ($schema->foreignKeys ?? [] as $key) {
            if (str_ends_with($key[0], 'users')) {
                $keys[] = "$table " . array_keys($key)[1];
            }
        }
    }
    sort($found);
    sort($keys);
    $expected = array_map(static fn(string $table): string => "$table userId", TABLES_WITH_USERS);
    sort($expected);
    expect($found)->toBe($expected)->and($keys)->toBe($expected);
});
