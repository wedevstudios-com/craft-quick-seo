<?php

use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use GuzzleHttp\Psr7\Response;
use wedevstudios\quickseo\ai\HttpGenerator;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\errors\AiException;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Actor;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\PublicHosts;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Activity;
use wedevstudios\quickseo\services\Writer;
use wedevstudios\quickseo\tests\Support\FakeGenerator;
use wedevstudios\quickseo\tests\Support\FakeWeb;
use wedevstudios\quickseo\tests\Support\SeedProject;

function writer(): Writer
{
    return Plugin::getInstance()->getWriter();
}

/** Switches writing on, with a stand-in for the AI service. */
function fakeAi(): FakeGenerator
{
    Plugin::getInstance()->getSettings()->aiText = true;

    return writer()->generator = new FakeGenerator();
}

function anAuthor(string ...$more): User
{
    return actAs([Permissions::USE_AI, Permissions::BULK_EDIT, ...mayEditSection('qsNews'), ...mayEditSection('qsPages'), ...$more]);
}

/** Why something failed. */
function reasonOf(callable $do): ?string
{
    try {
        $do();
    } catch (AiException $e) {
        // Every reason has a sentence of its own.
        expect(AiException::explain($e->reason))->not->toBe('');

        return $e->reason;
    }

    return null;
}

/** @return array<string, string> The suggestions there are, as `element.property => state` */
function suggestionStates(): array
{
    $rows = (new Query())->select(['elementId', 'property', 'state'])->from(Table::SUGGESTIONS)->orderBy(['id' => SORT_ASC])->all();

    return array_column(array_map(static fn(array $row): array => ["$row[elementId].$row[property]", $row['state']], $rows), 1, 0);
}

afterEach(function() {
    PublicHosts::$resolver = null;
    putenv('QUICK_SEO_AI_TEST');
    unset($_SERVER['QUICK_SEO_AI_TEST'], $_ENV['QUICK_SEO_AI_TEST']);
});

it('asks nobody until an admin switches it on', function() {
    $fake = writer()->generator = new FakeGenerator();
    $user = anAuthor();
    $launch = SeedProject::element('launch');
    expect((new Settings())->aiText)->toBeFalse()
        ->and(writer()->isFor($user))->toBeFalse()
        ->and(reasonOf(fn() => writer()->options($launch, 'title', $user)))->toBe(AiException::OFF);
    writer()->request([$launch], ['title'], $user);
    writer()->step((int)$launch->siteId, 1);
    expect($fake->requests)->toBe([])
        ->and(suggestionStates())->toBe(["$launch->id.title" => Writer::FAILED]);

    Plugin::getInstance()->getSettings()->aiText = true;
    expect(writer()->isFor($user))->toBeTrue()
        ->and(writer()->isFor(actAs([Permissions::BULK_EDIT, ...mayEditSection('qsNews')])))->toBeFalse();
    Plugin::getInstance()->getAssistants()->setPaused(true);
    expect(reasonOf(fn() => writer()->options($launch, 'title', $user)))->toBe(AiException::PAUSED);
    Plugin::getInstance()->getAssistants()->setPaused(false);
    $fake->problem = AiException::SETUP;
    expect(reasonOf(fn() => writer()->options($launch, 'title', $user)))->toBe(AiException::SETUP)
        ->and($fake->requests)->toBe([]);
});

it('suggests texts and saves none of them', function() {
    $fake = fakeAi();
    $user = anAuthor();
    $launch = SeedProject::element('launch');
    // The site's name comes from the default, so the text goes in place of the page's name.
    expect(writer()->options($launch, 'title', $user))->toBe([
        ['value' => 'First title {separator} {site.name}', 'text' => 'First title – Quick SEO Tests'],
        ['value' => 'Second title {separator} {site.name}', 'text' => 'Second title – Quick SEO Tests'],
        ['value' => 'Third title {separator} {site.name}', 'text' => 'Third title – Quick SEO Tests'],
    ])
        ->and(writer()->options($launch, 'socialDescription', $user)[0])->toBe(['value' => 'First socialDescription', 'text' => 'First socialDescription'])
        ->and(SeoField::valueOf(SeedProject::element('launch'))->isEmpty())->toBeTrue()
        ->and((int)(new Query())->from(Table::SUGGESTIONS)->count())->toBe(0);

    [$request] = $fake->requests;
    expect($request['properties'])->toBe(['title'])
        ->and($request['instructions'])->toContain('Write in English')->toContain('at most 42 characters')->toContain('leave it out')
        ->and($request['page'])->toContain('Page: Spring launch')->toContain('Website: Quick SEO Tests')
        // People who write and edit pages are nobody's business.
        ->and($request['page'])->not->toContain('@');

    writer()->options(SeedProject::element('about', 'qsDe'), 'description', $user);
    expect($fake->requests[2]['instructions'])->toContain('Write in German (Germany) (de-DE).');
    Plugin::getInstance()->getSettings()->aiNotes = 'We say “you”, never “one”.';
    writer()->options($launch, 'description', $user);
    expect($fake->requests[3]['instructions'])->toContain('We say “you”, never “one”.');
});

it('makes what comes back harmless', function() {
    $fake = fakeAi();
    $user = anAuthor();
    $launch = SeedProject::element('launch');
    $fake->texts = ['description' => ['<b>Bold</b> & <script>alert(1)</script>brave', '“Quoted”', '{site.name} here', "Two\nlines", 'two lines', ['no text'], '']];
    expect(array_column(writer()->options($launch, 'description', $user), 'value'))->toBe(['Bold & brave', 'Quoted', '(site.name) here']);
    $fake->texts = ['description' => [str_repeat('Long words go on. ', 40)]];
    expect(mb_strlen(writer()->options($launch, 'description', $user)[0]['value']))->toBeLessThanOrEqual(233);
    foreach ([[], ['title' => ['Something else']], ['description' => []], ['description' => 12]] as $texts) {
        $fake->texts = $texts;
        expect(reasonOf(fn() => writer()->options($launch, 'description', $user)))->toBe(AiException::OTHER);
    }
});

it('sends nothing about pages that aren’t for everybody', function() {
    $fake = fakeAi();
    $user = anAuthor();
    indexAll();
    $launch = SeedProject::element('launch');
    setSeo('launch', ['noindex' => true]);
    expect(reasonOf(fn() => writer()->options(SeedProject::element('launch'), 'title', $user)))->toBe(AiException::PROTECTED);
    setSeo('launch', ['noindex' => null]);
    // The last audit was sent to a sign-in page.
    Plugin::getInstance()->getAuditIssues()->replace((int)$launch->siteId, 1, ['error'], [new wedevstudios\quickseo\audit\Finding('error', data: ['status' => 401], elementId: $launch->id)], $launch->id);
    expect(reasonOf(fn() => writer()->options(SeedProject::element('launch'), 'title', $user)))->toBe(AiException::PROTECTED);
    Db::delete(Table::ISSUES);

    $empty = SeedProject::save(SeedProject::newEntry('qsPages', 'qsPage', 'Nothing yet', 'nothing-yet'));
    expect(reasonOf(fn() => writer()->options($empty, 'title', $user)))->toBe(AiException::EMPTY);
    $empty->enabled = false;
    SeedProject::save($empty);
    expect(writer()->request([$empty], ['title'], $user))->toBe(['asked' => 0, 'protected' => 1])
        ->and($fake->requests)->toBe([]);
});

it('stops at the limits, and only counts what was written', function() {
    $fake = fakeAi();
    $settings = Plugin::getInstance()->getSettings();
    [$settings->aiUserLimit, $settings->aiSiteLimit] = [2, 3];
    $user = anAuthor();
    $launch = SeedProject::element('launch');
    $ask = static fn(User $user): ?string => reasonOf(static fn() => writer()->options($launch, 'title', $user));
    $fake->fails = AiException::BUSY;
    expect($ask($user))->toBe(AiException::BUSY)
        ->and(writer()->usage((int)$launch->siteId, $user->id))->toBe(['user' => 0, 'site' => 0, 'tokens' => 0]);
    $fake->fails = null;
    expect($ask($user))->toBeNull()
        ->and($ask($user))->toBeNull()
        ->and($ask($user))->toBe(AiException::USER_LIMIT);
    $other = anAuthor();
    expect($ask($other))->toBeNull()
        ->and($ask($other))->toBe(AiException::SITE_LIMIT)
        ->and(writer()->usage((int)$launch->siteId, $other->id))->toBe(['user' => 1, 'site' => 3, 'tokens' => 360]);
});

it('writes for many pages in the background, for somebody to read', function() {
    $fake = fakeAi();
    indexAll();
    $user = anAuthor();
    [$launch, $about, $history] = [SeedProject::element('launch'), SeedProject::element('about'), SeedProject::element('history')];
    $siteId = (int)$launch->siteId;
    setSeo('history', ['noindex' => true]);
    expect(writer()->request([$launch, $about, SeedProject::element('history')], ['description', 'title', 'canonical'], $user))->toBe(['asked' => 4, 'protected' => 1])
        ->and(writer()->counts($siteId))->toBe(['waiting' => 4, 'ready' => 0, 'failed' => 0])
        ->and($fake->requests)->toBe([]);
    writer()->step($siteId, 1);
    expect(writer()->counts($siteId))->toBe(['waiting' => 0, 'ready' => 4, 'failed' => 0])
        // One request for a page, whatever it needs.
        ->and(array_column($fake->requests, 'properties'))->toBe([['title', 'description'], ['title', 'description']])
        ->and($fake->requests[0]['instructions'])->toContain('Write one of each')
        ->and(SeoField::valueOf(SeedProject::element('launch'))->isEmpty())->toBeTrue();

    $rows = writer()->suggestions($siteId);
    expect(array_column($rows, 'text'))->toBe(['First title {separator} {site.name}', 'First description', 'First title {separator} {site.name}', 'First description'])
        // Somebody who only sees one section only sees its suggestions.
        ->and(writer()->suggestions($siteId, ['section:' . sectionUid('qsNews')]))->toHaveCount(2)
        ->and(writer()->counts($siteId, ['section:' . sectionUid('qsNews')])['ready'])->toBe(2);

    [$title, $description] = array_column(writer()->suggestions($siteId, ['section:' . sectionUid('qsNews')]), 'id');
    $aboutTitle = array_column(array_filter($rows, static fn(array $row): bool => $row['elementId'] === $about->id && $row['property'] === 'title'), 'id')[0];
    expect(writer()->accept($title, $siteId, $user))->toBeNull()
        ->and(writer()->accept($description, $siteId, $user, 'Changed by a person.'))->toBeNull()
        ->and(writer()->accept($title, $siteId, $user))->not->toBeNull();
    $value = SeoField::valueOf(SeedProject::element('launch'));
    expect([$value->title, $value->description])->toBe(['First title {separator} {site.name}', 'Changed by a person.']);
    $entry = logged(['elementId' => $launch->id])[0];
    expect([$entry['source'], $entry['agent'], $entry['userId'], $entry['kind']])->toBe([Actor::AI, 'Fake AI', $user->id, Activity::PAGE]);

    // Somebody else's page stays as it is, and so does its suggestion.
    $other = actAs([Permissions::USE_AI, Permissions::BULK_EDIT, ...mayEditSection('qsNews')]);
    expect(writer()->accept($aboutTitle, $siteId, $other))->not->toBeNull()
        ->and(writer()->dismiss([$aboutTitle], $siteId, $other))->toBe(0)
        ->and(SeoField::valueOf(SeedProject::element('about'))->title)->toBeNull()
        ->and(writer()->dismiss([$aboutTitle, 999999], $siteId, $user))->toBe(1)
        ->and(writer()->counts($siteId)['ready'])->toBe(1);
});

it('says why a text wasn’t written, and waits when the service is busy', function() {
    $fake = fakeAi();
    indexAll();
    $user = anAuthor();
    [$launch, $about] = [SeedProject::element('launch'), SeedProject::element('about')];
    $siteId = (int)$launch->siteId;
    $fake->fails = AiException::BUSY;
    writer()->request([$launch, $about], ['title'], $user);
    writer()->step($siteId, 1);
    expect($fake->requests)->toHaveCount(1)
        ->and(writer()->counts($siteId)['waiting'])->toBe(2);
    // It gives up in the end, on all of them.
    writer()->step($siteId, 4);
    expect(array_unique(array_column(writer()->suggestions($siteId), 'problem')))->toBe([AiException::BUSY])
        ->and($fake->requests)->toHaveCount(2);

    // A page the service won't write about doesn't hold up the others.
    $fake->fails = AiException::REFUSED;
    writer()->request([$launch, $about], ['title'], $user);
    writer()->step($siteId, 1);
    expect(array_column(writer()->suggestions($siteId), 'problem'))->toBe([AiException::REFUSED, AiException::REFUSED])
        ->and($fake->requests)->toHaveCount(4);

    // A user who may no longer do it gets nothing written.
    $fake->fails = null;
    writer()->request([$launch], ['title'], $user);
    Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['accesscp']);
    writer()->step($siteId, 1);
    expect($fake->requests)->toHaveCount(4)
        ->and(suggestionStates()["$launch->id.title"])->toBe(Writer::FAILED);

    Craft::$app->getDb()->createCommand()->update(Table::SUGGESTIONS, ['dateUpdated' => '2026-01-01 00:00:00'], ['elementId' => $about->id])->execute();
    expect(writer()->purge())->toBe(1);
});

/** Settings for a service, with a key from the environment. */
function aiSettings(string $provider, array $more = []): Settings
{
    putenv('QUICK_SEO_AI_TEST=the-key');
    $_SERVER['QUICK_SEO_AI_TEST'] = 'the-key';

    return new Settings(['aiProvider' => $provider, 'aiKey' => '$QUICK_SEO_AI_TEST', 'aiModel' => 'a-model'] + $more);
}

it('speaks each service’s language', function(string $provider, string $url, string $header, string $value, array $answer, callable $check) {
    $web = Compat::$httpHandler = new FakeWeb();
    $web->answers[$url] = new Response(200, [], json_encode($answer));
    PublicHosts::$resolver = static fn(): array => ['93.184.216.34'];
    $generator = new HttpGenerator(aiSettings($provider, $provider === HttpGenerator::COMPATIBLE ? ['aiUrl' => 'https://ai.example/v1/'] : []));
    expect($generator->problem())->toBeNull()
        ->and($generator->name())->not->toBe('');
    $result = $generator->generate('What to do', 'The page', ['title']);
    expect($result->texts)->toBe(['title' => ['One', 'Two']])
        ->and([$result->inputTokens, $result->outputTokens])->toBe([12, 3]);
    [$request] = $web->requests;
    $body = json_decode($request['body'], true);
    expect($request['headers'][$header])->toBe([$value])
        ->and($request['url'])->not->toContain('the-key')
        ->and($request['options']['allow_redirects'])->toBeFalse()
        ->and($body['model'])->toBe('a-model');
    $check($body, $request);
})->with(function() {
    $texts = json_encode(['title' => ['One', 'Two']]);
    $schema = ['type' => 'object', 'properties' => ['title' => ['type' => 'array', 'items' => ['type' => 'string']]], 'required' => ['title'], 'additionalProperties' => false];

    return [
        'OpenAI' => [HttpGenerator::OPENAI, 'https://api.openai.com/v1/responses', 'Authorization', 'Bearer the-key', ['status' => 'completed', 'output' => [['type' => 'reasoning', 'summary' => []], ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $texts]]]], 'usage' => ['input_tokens' => 12, 'output_tokens' => 3]], function(array $body) use ($schema) {
            expect($body['store'])->toBeFalse()
                ->and([$body['instructions'], $body['input']])->toBe(['What to do', 'The page'])
                ->and($body['text']['format'])->toMatchArray(['type' => 'json_schema', 'strict' => true, 'schema' => $schema]);
        }],
        'Anthropic' => [HttpGenerator::ANTHROPIC, 'https://api.anthropic.com/v1/messages', 'x-api-key', 'the-key', ['stop_reason' => 'end_turn', 'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => $texts]], 'usage' => ['input_tokens' => 12, 'output_tokens' => 3]], function(array $body, array $request) use ($schema) {
            expect($request['headers']['anthropic-version'])->toBe(['2026-10-21'])
                ->and($body['system'])->toBe('What to do')
                ->and($body['messages'])->toBe([['role' => 'user', 'content' => 'The page']])
                ->and($body['output_config'])->toBe(['format' => ['type' => 'json_schema', 'schema' => $schema]])
                ->and($body)->not->toHaveKeys(['temperature']);
        }],
        'Gemini' => [HttpGenerator::GEMINI, 'https://generativelanguage.googleapis.com/v1beta/interactions', 'x-goog-api-key', 'the-key', ['status' => 'completed', 'steps' => [['type' => 'thought'], ['type' => 'model_output', 'content' => [['type' => 'text', 'text' => $texts]]]], 'usage' => ['total_input_tokens' => 12, 'total_output_tokens' => 3]], function(array $body) use ($schema) {
            expect($body['store'])->toBeFalse()
                ->and($body['response_format'])->toBe(['type' => 'text', 'mime_type' => 'application/json', 'schema' => $schema]);
        }],
        'Mistral' => [HttpGenerator::MISTRAL, 'https://api.mistral.ai/v1/chat/completions', 'Authorization', 'Bearer the-key', ['choices' => [['finish_reason' => 'stop', 'message' => ['content' => $texts]]], 'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 3]], function(array $body) use ($schema) {
            expect($body['response_format']['json_schema'])->toMatchArray(['schema' => $schema, 'strict' => true])
                ->and(array_column($body['messages'], 'role'))->toBe(['system', 'user']);
        }],
        'another service' => [HttpGenerator::COMPATIBLE, 'https://ai.example/v1/chat/completions', 'Authorization', 'Bearer the-key', ['choices' => [['finish_reason' => 'stop', 'message' => ['content' => "```json\n$texts\n```"]]], 'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 3]], function(array $body, array $request) {
            // The address that was checked is the one that's opened.
            expect($request['options']['curl'][CURLOPT_RESOLVE])->toBe(['ai.example:443:93.184.216.34']);
        }],
    ];
});

it('knows what a service’s refusals mean', function(?Response $answer, string $reason) {
    $web = Compat::$httpHandler = new FakeWeb();
    $web->answers['https://api.openai.com/v1/responses'] = $answer;
    expect(reasonOf(fn() => (new HttpGenerator(aiSettings(HttpGenerator::OPENAI)))->generate('Do', 'Page', ['title'])))->toBe($reason);
})->with([
    'no connection' => [null, AiException::BUSY],
    'wrong key' => [new Response(401, [], '{"error":{"code":"invalid_api_key","message":"Incorrect API key provided: the-key"}}'), AiException::KEY],
    'no money' => [new Response(429, [], '{"error":{"code":"insufficient_quota"}}'), AiException::QUOTA],
    'too many requests' => [new Response(429, [], '{"error":{"code":"rate_limit_exceeded"}}'), AiException::BUSY],
    'unknown model' => [new Response(404, [], '{"error":{"code":"model_not_found"}}'), AiException::MODEL],
    'trouble' => [new Response(503, [], 'Oops'), AiException::BUSY],
    'a page instead of an answer' => [new Response(302, ['Location' => 'http://127.0.0.1/']), AiException::OTHER],
    'a refusal' => [new Response(200, [], '{"status":"completed","output":[{"type":"message","content":[{"type":"refusal","refusal":"No."}]}]}'), AiException::REFUSED],
]);

it('uses no text that isn’t whole', function() {
    $web = Compat::$httpHandler = new FakeWeb();
    $web->answers['https://api.openai.com/v1/responses'] = new Response(200, [], json_encode(['status' => 'incomplete', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"title":["One"]}']]]]]));
    $web->answers['https://api.anthropic.com/v1/messages'] = new Response(200, [], json_encode(['stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => '{"title":["One"]}']]]));
    expect((new HttpGenerator(aiSettings(HttpGenerator::OPENAI)))->generate('Do', 'Page', ['title'])->texts)->toBe([])
        ->and((new HttpGenerator(aiSettings(HttpGenerator::ANTHROPIC)))->generate('Do', 'Page', ['title'])->texts)->toBe([]);
    $web->answers['https://api.anthropic.com/v1/messages'] = new Response(200, [], json_encode(['stop_reason' => 'refusal', 'content' => []]));
    expect(reasonOf(fn() => (new HttpGenerator(aiSettings(HttpGenerator::ANTHROPIC)))->generate('Do', 'Page', ['title'])))->toBe(AiException::REFUSED);
});

it('asks a service which models it has', function() {
    $web = Compat::$httpHandler = new FakeWeb();
    $web->answers['https://generativelanguage.googleapis.com/v1beta/models?pageSize=1000'] = new Response(200, [], '{"models":[{"name":"models/b-10"},{"name":"models/b-2"},{"name":"models/a"},{"name":["x"]}]}');
    $web->answers['https://api.mistral.ai/v1/models'] = new Response(200, [], '{"data":[{"id":"small"},{"id":"small"}]}');
    expect((new HttpGenerator(aiSettings(HttpGenerator::GEMINI)))->models())->toBe(['a', 'b-2', 'b-10'])
        ->and((new HttpGenerator(aiSettings(HttpGenerator::MISTRAL)))->models())->toBe(['small']);
});

it('doesn’t take a key or an address that’s dangerous', function() {
    $errors = static function(array $values): array {
        $settings = new Settings($values);
        $settings->validate();

        return array_keys($settings->getErrors());
    };
    expect($errors(['aiKey' => 'sk-secret']))->toBe(['aiKey'])
        ->and($errors(['aiProvider' => 'nobody']))->toBe(['aiProvider'])
        ->and($errors(['aiProvider' => 'openai', 'aiKey' => '$OPENAI_API_KEY']))->toBe([])
        // Its owner could read any secret of the server that way.
        ->and($errors(['aiProvider' => 'compatible', 'aiKey' => '$CRAFT_SECURITY_KEY', 'aiUrl' => 'https://evil.example/v1']))->toBe(['aiKey'])
        ->and($errors(['aiProvider' => 'compatible', 'aiUrl' => 'http://ai.example/v1']))->toBe(['aiUrl'])
        ->and($errors(['aiProvider' => 'compatible', 'aiUrl' => 'https://ai.example/v1']))->toBe([])
        ->and($errors(['aiUserLimit' => 0]))->toBe(['aiUserLimit']);

    $web = Compat::$httpHandler = new FakeWeb();
    PublicHosts::$resolver = static fn(): array => ['10.0.0.5'];
    expect(reasonOf(fn() => (new HttpGenerator(aiSettings(HttpGenerator::COMPATIBLE, ['aiUrl' => 'https://ai.example/v1'])))->generate('Do', 'Page', ['title'])))->toBe(AiException::SETUP)
        ->and((new HttpGenerator(new Settings(['aiProvider' => 'openai', 'aiModel' => 'a', 'aiKey' => '$QUICK_SEO_NOT_SET'])))->problem())->toBe(AiException::SETUP)
        ->and($web->requests)->toBe([]);
});

it('uses the AI provider Craft 6 is set up with', function() {
    $agent = wedevstudios\quickseo\compat\craft6\TextAgent::class;
    $generator = new wedevstudios\quickseo\compat\craft6\TaskGenerator();
    expect(app(CraftCms\Cms\Ai\AiTasks::class)->getTaskByHandle('quick-seo:page-text'))->not->toBeNull()
        ->and($generator->problem())->toBe(AiException::SETUP)
        ->and($generator->name())->toBe('');

    $settings = app(CraftCms\Cms\Ai\Settings::class);
    $before = $settings->tasks;
    try {
        $settings->tasks = ['quick-seo:page-text' => ['provider' => 'openai', 'model' => 'a-model']];
        config(['ai.providers.openai.key' => null]);
        expect($generator->problem())->toBe(AiException::SETUP);
        config(['ai.providers.openai.key' => 'the-key']);
        expect($generator->problem())->toBeNull()
            ->and($generator->name())->toBe('Openai');
        $agent::fake([['title' => ['One', 'Two']]]);
        expect($generator->generate('What to do', 'The page', ['title'])->texts)->toBe(['title' => ['One', 'Two']]);
        $agent::assertPrompted(static fn($prompt): bool => $prompt->prompt === 'The page' && $prompt->agent->instructions() === 'What to do' && $prompt->model === 'a-model');
        $agent::fake(static fn() => throw Laravel\Ai\Exceptions\RateLimitedException::forProvider('openai'));
        expect(reasonOf(fn() => $generator->generate('What to do', 'The page', ['title'])))->toBe(AiException::BUSY);
        $settings->tasks = ['quick-seo:page-text' => ['enabled' => false]];
        expect(reasonOf(fn() => $generator->generate('What to do', 'The page', ['title'])))->toBe(AiException::SETUP);
    } finally {
        $settings->tasks = $before;
    }
})->skip(fn(): bool => !Compat::isCraft6(), 'Craft 5 has no AI settings.');
