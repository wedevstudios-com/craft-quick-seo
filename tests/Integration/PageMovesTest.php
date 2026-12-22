<?php

use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\Db;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\tests\Support\CraftApp;
use wedevstudios\quickseo\tests\Support\SeedProject;

/** @return string[] The rules there are, as text */
function rules(?string $origin = null): array
{
    $rows = (new Query())->from(Table::REDIRECTS)->filterWhere(['origin' => $origin])->orderBy(['source' => SORT_ASC, 'siteId' => SORT_ASC])->all();

    return array_map(static fn(array $row): string => implode(' ', [
        Craft::$app->getSites()->getSiteById((int)$row['siteId'])->handle,
        $row['source'],
        $row['statusCode'],
        $row['target'] ?? '-',
        $row['origin'],
    ]), $rows);
}

/** Runs what waits in Craft's queue: moves in a structure update the pages below in the background. */
function runQueue(): void
{
    if (!CraftApp::isCraft6()) {
        Craft::$app->getQueue()->run();

        return;
    }
    // A worker would commit, and what this test does with it.
    while ($row = (new Query())->from('{{%jobs}}')->orderBy(['id' => SORT_ASC])->one()) {
        Craft::$app->getDb()->createCommand()->delete('{{%jobs}}', ['id' => $row['id']])->execute();
        app()->call([unserialize(craft\helpers\Json::decode($row['payload'])['data']['command']), 'handle']);
    }
}

/** A seed element, also after its slug changed. */
function currentPage(string $key, string $site = 'default'): ElementInterface
{
    static $ids = [];
    $ids[$key] ??= SeedProject::element($key)->id;

    return Entry::find()->id($ids[$key])->site($site)->status(null)->one();
}

function renamePage(string $key, string $slug, string $site = 'default'): ElementInterface
{
    $element = currentPage($key, $site);
    $element->slug = $slug;

    return SeedProject::save($element);
}

beforeEach(function() {
    Db::delete(Table::REDIRECTS);
});

afterEach(function() {
    Plugin::getInstance()->getSettings()->deletedPages = Settings::DELETED_GONE;
});

it('redirects the old address when a page’s slug changes, on its own site only', function() {
    renamePage('launch', 'summer-launch');
    expect(rules())->toBe(['default /news/spring-launch 301 /news/summer-launch changed']);
    renamePage('launch', 'sommerstart', 'qsDe');
    expect(rules())->toBe([
        'qsDe /news/fruehling 301 /news/sommerstart changed',
        'default /news/spring-launch 301 /news/summer-launch changed',
    ]);
});

it('says nothing when nothing changed', function() {
    $entry = currentPage('launch');
    $entry->title = 'Another title';
    SeedProject::save($entry);
    renamePage('launch', 'spring-launch');
    expect(rules())->toBe([]);
});

it('leads old addresses straight to the newest one', function() {
    renamePage('launch', 'second');
    renamePage('launch', 'third');
    renamePage('launch', 'fourth');
    expect(rules())->toBe([
        'default /news/second 301 /news/fourth changed',
        'default /news/spring-launch 301 /news/fourth changed',
        'default /news/third 301 /news/fourth changed',
    ]);
    // Back to the first name: its own rule has to go, or it would lead away from the page.
    renamePage('launch', 'spring-launch');
    expect(rules())->toBe([
        'default /news/fourth 301 /news/spring-launch changed',
        'default /news/second 301 /news/spring-launch changed',
        'default /news/third 301 /news/spring-launch changed',
    ]);
});

it('follows pages below a page that’s renamed', function() {
    renamePage('about', 'company');
    runQueue();
    expect(rules())->toContain('default /about 301 /company changed')
        ->toContain('default /about/team 301 /company/team moved')
        ->toContain('default /about/history 301 /company/history moved')
        ->and(currentPage('team')->uri)->toBe('company/team');
});

it('follows pages with URLs that are nested in another page', function() {
    $getNested = static fn(): array => array_values(array_filter(rules(), static fn(string $rule): bool => str_starts_with($rule, 'default') && str_contains($rule, 'getting-started')));
    renamePage('about', 'company');
    runQueue();
    // Craft leaves nested entries where they are until they're saved again.
    expect(currentPage('chapter1')->uri)->toBe('about/getting-started')
        ->and($getNested())->toBe([]);
    SeedProject::save(currentPage('chapter1'));
    expect($getNested())->toBe(['default /about/getting-started 301 /company/getting-started moved']);
    renamePage('chapter1', 'first-steps');
    expect(rules())->toContain('default /company/getting-started 301 /company/first-steps changed')
        ->toContain('default /about/getting-started 301 /company/first-steps moved');
});

it('follows a page and those below it when they move in a structure', function() {
    $parent = SeedProject::newEntry('qsPages', 'qsPage', 'People', 'people');
    SeedProject::newEntry('qsPages', 'qsPage', 'Drivers', 'drivers', [], currentPage('team'));
    $structures = Craft::$app->getStructures();
    $team = currentPage('team');
    $structures->append($team->structureId, $team, $parent);
    runQueue();
    expect(rules('moved'))->toContain('default /about/team 301 /people/team moved')
        ->toContain('default /about/team/drivers 301 /people/team/drivers moved');
    // And back again: no rule may lead away from the pages.
    $structures->append($team->structureId, currentPage('team'), currentPage('about'));
    runQueue();
    expect(rules('moved'))->toContain('default /people/team 301 /about/team moved')
        ->toContain('default /people/team/drivers 301 /about/team/drivers moved')
        ->not->toContain('default /about/team 301 /people/team moved');
});

it('leaves out pages that visitors couldn’t open', function() {
    $entry = currentPage('launch');
    $entry->enabled = false;
    SeedProject::save($entry);
    renamePage('launch', 'hidden-launch');
    $scheduled = SeedProject::newEntry('qsNews', 'qsArticle', 'Next year', 'next-year');
    $scheduled->postDate = new DateTime('+1 year');
    SeedProject::save($scheduled);
    $scheduled->slug = 'in-two-years';
    SeedProject::save($scheduled);
    Craft::$app->getElements()->deleteElement($scheduled);
    expect(rules())->toBe([]);
});

it('leaves drafts alone until they’re applied', function() {
    $entry = currentPage('launch');
    $draft = Craft::$app->getDrafts()->createDraft($entry, (int)Entry::find()->one()->authorId ?: null);
    $draft->slug = 'draft-launch';
    SeedProject::save($draft);
    expect(rules())->toBe([]);
    Craft::$app->getDrafts()->applyDraft($draft);
    expect(rules())->toBe(['default /news/spring-launch 301 /news/draft-launch changed']);
});

it('leaves rules that people made alone', function() {
    $mine = new Redirect(['source' => '/news/spring-launch', 'target' => '/about', 'siteId' => null]);
    Plugin::getInstance()->getRedirects()->save($mine);
    renamePage('launch', 'summer-launch');
    expect((new Query())->from(Table::REDIRECTS)->count())->toEqual(1);
    // One that somebody switched off stays off.
    renamePage('event', 'open-days');
    $ids = (new Query())->select(['id'])->from(Table::REDIRECTS)->where(['origin' => 'changed'])->column();
    Plugin::getInstance()->getRedirects()->setEnabled(array_map(intval(...), $ids), false);
    renamePage('event', 'open-day');
    expect(rules('changed'))->toContain('default /news/open-days 301 /news/open-day changed');
});

it('can be switched off for a section', function() {
    $section = Craft::$app->getEntries()->getSectionByHandle('qsNews');
    Plugin::getInstance()->getDefaults()->save('section', $section->uid, null, ['redirects' => false]);
    renamePage('launch', 'summer-launch');
    Craft::$app->getElements()->deleteElement(currentPage('launch'));
    expect(rules())->toBe([]);
});

it('says that deleted pages are gone, on every site they were on', function() {
    $launch = currentPage('launch');
    Craft::$app->getElements()->deleteElement($launch);
    expect(rules())->toHaveCount(3)
        ->toContain('default /news/spring-launch 410 - deleted')
        ->toContain('qsDe /news/fruehling 410 - deleted');
    // Back from the trash, they're pages again.
    Craft::$app->getElements()->restoreElement($launch);
    expect(rules())->toBe([]);
});

it('can lead visitors of a deleted page to the page above', function() {
    Plugin::getInstance()->getSettings()->deletedPages = Settings::DELETED_PARENT;
    Craft::$app->getElements()->deleteElement(currentPage('team'));
    // There's nothing at `/news`, or it's another page: then it's gone, and never the home page.
    Craft::$app->getElements()->deleteElement(currentPage('about'));
    expect(rules())->toContain('default /about/team 301 /about deleted')
        ->toContain('default /about 410 - deleted');
});

it('can leave deleted pages alone', function() {
    Plugin::getInstance()->getSettings()->deletedPages = Settings::DELETED_NOTHING;
    Craft::$app->getElements()->deleteElement(currentPage('launch'));
    expect(rules())->toBe([]);
});

it('leads to nothing once the page it led to is deleted', function() {
    renamePage('launch', 'summer-launch');
    Craft::$app->getElements()->deleteElement(currentPage('launch'));
    $answer = Plugin::getInstance()->getRedirects()->resolve(Craft::$app->getSites()->getPrimarySite(), '/news/spring-launch');
    expect($answer['status'])->toBe(410);
});
