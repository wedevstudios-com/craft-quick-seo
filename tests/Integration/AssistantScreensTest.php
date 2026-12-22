<?php

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Actor;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Activity;
use wedevstudios\quickseo\tests\Support\FakeGenerator;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\Web;

/** What an action answers to a script, as `[status, body]`. */
function told(string $name, string $action, array $data, string $environment = 'production'): array
{
    $response = Web::cp($name, "actions/quick-seo/$action", json: $data, environment: $environment);

    return [$response->getStatusCode(), Json::decodeIfJson((string)$response->getBody())];
}

/** A screen as somebody reads it, without the JSON that Craft 6 wraps it in. */
function readScreen(string $name, string $path): string
{
    return html_entity_decode(stripslashes((string)Web::cp($name, $path)->getBody()));
}

/** Runs a test while the test server writes with a stand-in for the AI service. */
function whileAiWrites(array $permissions, callable $test): void
{
    asUser([Permissions::MANAGE_SETTINGS, ...$permissions], fn(string $name) => lettingTheServerSave(function() use ($name, $test) {
        $save = static fn(string $isOn): int => Web::cp($name, 'actions/quick-seo/settings/save', ['section' => 'assistants', 'settings' => ['aiText' => $isOn]])->getStatusCode();
        try {
            expect($save('1'))->toBe(302);
            indexAll();
            $test($name);
        } finally {
            expect($save(''))->toBe(302);
            Db::delete(Table::SUGGESTIONS);
            Db::delete(Table::AI_USAGE);
            Db::delete(Table::ACTIVITY);
        }
    }));
}

it('pauses everything AI does, on the live site too', function() {
    $this->withoutTransaction();
    whileAiWrites([Permissions::USE_AI, ...mayEditSection('qsNews')], function(string $name) {
        $launch = SeedProject::element('launch');
        $ask = static fn(): array => told($name, 'writer/options', ['elementId' => $launch->id, 'siteId' => $launch->siteId, 'property' => 'title']);
        try {
            expect($ask()[0])->toBe(200);
            [$status, $answer] = told($name, 'settings/pause', ['paused' => 1], 'locked');
            expect($status)->toBe(200)
                ->and($answer['text'])->toContain($name)
                ->and($ask()[0])->toBe(400)
                ->and(readScreen($name, 'quick-seo/settings/assistants'))->toContain('data-paused="1"');
        } finally {
            expect(told($name, 'settings/pause', ['paused' => 0])[0])->toBe(200);
        }
        expect($ask()[0])->toBe(200);
        $logged = (new Query())->select(['action'])->from(Table::ACTIVITY)->where(['kind' => Activity::ASSISTANTS])->orderBy(['id' => SORT_ASC])->column();
        expect($logged)->toBe([Activity::DISABLED, Activity::ENABLED]);
    });
});

it('suggests texts for a page only to somebody who may change it', function() {
    $this->withoutTransaction();
    whileAiWrites([Permissions::USE_AI, ...mayEditSection('qsNews')], function(string $name) {
        [$launch, $about] = [SeedProject::element('launch'), SeedProject::element('about')];
        $ask = static fn($element, string $property): array => told($name, 'writer/options', ['elementId' => $element->id, 'siteId' => $element->siteId, 'property' => $property]);
        [$status, $answer] = $ask($launch, 'description');
        expect($status)->toBe(200)
            ->and(array_column($answer['options'], 'text'))->toBe(['First description', 'Second description', 'Third description'])
            ->and($ask($about, 'description')[0])->toBe(403)
            ->and($ask($launch, 'canonical')[0])->toBe(400)
            ->and(told($name, 'writer/options', ['elementId' => 999999, 'siteId' => $launch->siteId, 'property' => 'title'])[0])->toBe(404);

        // The buttons are only there for those who may use them.
        $edit = 'content/entries/qsNews/' . $launch->id . '-' . $launch->slug;
        expect(readScreen($name, $edit))->toContain('data-suggest="title"');
        asUser(mayEditSection('qsNews'), function(string $other) use ($edit) {
            expect(readScreen($other, $edit))->toContain('data-seo="title"')->not->toContain('data-suggest=');
        });
    });
});

it('writes texts for many pages, which somebody reads before they’re used', function() {
    $this->withoutTransaction();
    whileAiWrites([Permissions::USE_AI, Permissions::BULK_EDIT, ...mayEditSection('qsNews')], function(string $name) {
        [$launch, $about] = [SeedProject::element('launch'), SeedProject::element('about')];
        $siteId = (int)$launch->siteId;
        $page = static fn(): string => (string)Web::get($launch->getUrl())->getBody();
        expect(told($name, 'writer/request', ['site' => 'default', 'ids' => range(1, 101), 'properties' => ['title']])[0])->toBe(400)
            ->and(told($name, 'writer/request', ['site' => 'default', 'ids' => [$launch->id], 'properties' => ['canonical']])[0])->toBe(400)
            // Somebody else's page.
            ->and(told($name, 'writer/request', ['site' => 'default', 'ids' => [$about->id], 'properties' => ['title']])[0])->toBe(400);

        [$status, $answer] = told($name, 'writer/request', ['site' => 'default', 'ids' => [$launch->id, $about->id], 'properties' => ['title', 'description']]);
        expect($status)->toBe(200)->and($answer['waiting'])->toBe(2);
        Plugin::getInstance()->getSettings()->aiText = true;
        Plugin::getInstance()->getWriter()->generator = new FakeGenerator();
        Plugin::getInstance()->getWriter()->step($siteId, 1);
        Plugin::getInstance()->getSettings()->aiText = false;

        $progress = Json::decode((string)Web::cp($name, 'actions/quick-seo/writer/progress?site=default', json: [])->getBody());
        expect([$progress['waiting'], $progress['ready']])->toBe([0, 2])
            ->and(readScreen($name, 'quick-seo/content/suggestions'))->toContain('First title')->toContain('First description')
            ->and($page())->not->toContain('First title');

        $ids = (new Query())->select(['id', 'property'])->from(Table::SUGGESTIONS)->pairs();
        $ids = array_flip($ids);
        try {
            [$status, $answer] = told($name, 'writer/accept', ['site' => 'default', 'id' => $ids['title'], 'text' => 'A title somebody read']);
            expect($status)->toBe(200)->and($answer['ready'])->toBe(1)
                ->and($page())->toContain('<title>A title somebody read')
                // It's gone, so it can't be used twice.
                ->and(told($name, 'writer/accept', ['site' => 'default', 'id' => $ids['title'], 'text' => 'Again'])[0])->toBe(400)
                ->and(told($name, 'writer/dismiss', ['site' => 'default', 'ids' => [$ids['description']]])[0])->toBe(200)
                ->and(readScreen($name, 'quick-seo/content/suggestions'))->not->toContain('First description')
                ->and($page())->not->toContain('First description');
        } finally {
            Web::cp($name, 'actions/quick-seo/content/save', json: ['site' => 'default', 'changes' => [$launch->id => ['title' => '', 'description' => '']]]);
        }
        expect($page())->not->toContain('A title somebody read');
    });
});

it('checks a key before it’s saved, on Craft 5', function() {
    $this->withoutTransaction();
    asUser([Permissions::MANAGE_SETTINGS], function(string $name) {
        $check = static fn(array $settings, string $environment = 'production'): array => told($name, 'settings/models', ['settings' => $settings], $environment);
        if (Compat::isCraft6()) {
            expect($check(['aiProvider' => 'openai'])[0])->toBe(404);

            return;
        }
        [$status, $answer] = $check(['aiProvider' => 'openai', 'aiKey' => '$QUICK_SEO_NOT_SET']);
        expect($status)->toBe(400)->and($answer['message'])->not->toBe('');
        [$status, $answer] = $check(['aiProvider' => 'compatible', 'aiUrl' => 'https://ai.example.test/v1', 'aiKey' => '$CRAFT_SECURITY_KEY']);
        expect($status)->toBe(400)->and($answer['message'])->toContain('QUICK_SEO_AI_');
        // Where settings can't be changed, what's typed doesn't count either.
        [, $answer] = $check(['aiProvider' => 'compatible', 'aiUrl' => 'https://ai.example.test/v1', 'aiKey' => '$CRAFT_SECURITY_KEY'], 'locked');
        expect($answer['message'])->not->toContain('QUICK_SEO_AI_');
    });
});

it('lists what was changed, to those who may see the pages', function() {
    $this->withoutTransaction();
    indexAll();
    Db::delete(Table::ACTIVITY);
    [$launch, $about] = [SeedProject::element('launch'), SeedProject::element('about')];
    $activity = Plugin::getInstance()->getActivity();
    Actor::as(Actor::ASSISTANT, fn() => $activity->log(Activity::PAGE, Activity::CHANGED, 'Spring launch', ['title' => ['Old <b>title</b>', 'New title']], (int)$launch->siteId, (int)$launch->id), 'Example assistant');
    $activity->log(Activity::PAGE, Activity::CHANGED, 'About us', ['title' => [null, 'About title']], (int)$about->siteId, (int)$about->id);
    try {
        asUser([Permissions::VIEW_OVERVIEW, Permissions::VIEW_ACTIVITY, ...mayEditSection('qsNews')], function(string $name) {
            expect(readScreen($name, 'quick-seo/activity'))->toContain('Spring launch')->toContain('Example assistant')->toContain('New title')
                ->not->toContain('About title')
                // As text, not as a tag.
                ->and((string)Web::cp($name, 'quick-seo/activity')->getBody())->not->toContain('Old <b>')->not->toContain('Old \\u003Cb')
                ->and(readScreen($name, 'quick-seo/activity?source=' . Actor::ASSISTANT))->toContain('New title')
                ->and(readScreen($name, 'quick-seo/activity?source=import'))->not->toContain('New title')
                ->and(readScreen($name, 'quick-seo/activity?kind=' . Activity::REDIRECT))->not->toContain('New title')
                ->and(readScreen($name, 'quick-seo/activity?for=qsDe'))->not->toContain('New title')
                ->and(Web::cp($name, 'quick-seo/activity?kind[]=x&source[]=y&page=-4')->getStatusCode())->toBe(200);
        });
    } finally {
        Db::delete(Table::ACTIVITY);
    }
});
