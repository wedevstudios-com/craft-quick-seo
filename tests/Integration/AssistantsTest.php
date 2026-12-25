<?php

use craft\db\Query;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Actor;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\mcp\Tools;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Activity;
use wedevstudios\quickseo\tests\Support\SeedProject;

/** The permission each tool needs, and something to call it with. */
const TOOLS = [
    'quick_seo_page_audit' => [Permissions::VIEW_OVERVIEW, 'auditPage', ['elementId' => 1]],
    'quick_seo_pages_list' => [Permissions::VIEW_OVERVIEW, 'listPages', []],
    'quick_seo_issues_list' => [Permissions::VIEW_OVERVIEW, 'listIssues', []],
    'quick_seo_sitemap_status' => [Permissions::VIEW_OVERVIEW, 'sitemapStatus', []],
    'quick_seo_not_found_list' => [Permissions::VIEW_REDIRECTS, 'listNotFound', []],
    'quick_seo_redirects_search' => [Permissions::VIEW_REDIRECTS, 'searchRedirects', []],
    'quick_seo_search_figures' => [Permissions::VIEW_SEARCH_CONSOLE, 'searchFigures', []],
    'quick_seo_page_update' => [Permissions::BULK_EDIT, 'updatePage', ['elementId' => 1, 'values' => ['title' => 'x']]],
    'quick_seo_redirect_create' => [Permissions::MANAGE_REDIRECTS, 'createRedirect', ['from' => '/a', 'to' => '/about']],
];

/** Signs in a user who may edit some sites, all of them unless it says so. */
function actAs(array $permissions, ?array $sites = null): craft\elements\User
{
    static $number = 0;
    $sites ??= array_map(static fn($site): string => (string)$site->handle, Craft::$app->getSites()->getAllSites());
    $user = savedUserWith('acting' . ++$number, 'accessCp', 'accessPlugin-quick-seo', ...$permissions, ...array_map(static fn(string $handle): string => 'editSite:' . siteOf($handle)->uid, $sites));
    Craft::$app->getUser()->setIdentity($user);
    // Craft remembers which sites the user before could edit.
    Craft::$app->getSites()->refreshSites();

    return $user;
}

/** Everything the activity log has, newest first. */
function logged(array $criteria = []): array
{
    return Plugin::getInstance()->getActivity()->list($criteria)['rows'];
}

/** Saves a page the way Craft's own tools for assistants do: without the form. */
function saveAsAssistant(string $key, array $values): array
{
    return Actor::as(Actor::ASSISTANT, static function() use ($key, $values): array {
        $element = SeedProject::element($key);
        $element->setFieldValues(['qsSeo' => $values]);
        $isSaved = Craft::$app->getElements()->saveElement($element);

        return [$isSaved, implode(' ', array_merge([], ...array_values(Compat::errors($element))))];
    });
}

beforeEach(function() {
    // The seed's own pages.
    Craft::$app->getDb()->createCommand()->delete(Table::ACTIVITY)->execute();
});

it('refuses every tool without its permission', function() {
    $tools = [];
    foreach ((new ReflectionClass(Tools::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        // The list of tools for the settings screen is none itself.
        if ($method->isStatic()) {
            continue;
        }
        $tool = $method->getAttributes(McpTool::class)[0]->newInstance();
        $permissions = [];
        foreach ($method->getAttributes() as $attribute) {
            if (str_ends_with($attribute->getName(), '\RequiresPermission')) {
                $permissions[$attribute->getName()] = $attribute->getArguments()[0];
            }
        }
        $tools[$tool->name] = $method->getName();
        // Craft hides the tool, on both versions, with the permission that the tool asks for too.
        expect(array_values($permissions))->toBe([TOOLS[$tool->name][0], TOOLS[$tool->name][0]])
            ->and($tool->annotations->readOnlyHint)->toBe(!in_array($tool->name, ['quick_seo_page_update', 'quick_seo_redirect_create'], true));
    }
    expect($tools)->toBe(array_map(static fn(array $tool): string => $tool[1], TOOLS));

    // Nobody, somebody who may do everything but this, and somebody who may do it.
    foreach (TOOLS as [$permission, $method, $arguments]) {
        Craft::$app->getUser()->setIdentity(null);
        expect(fn() => (new Tools())->$method(...$arguments))->toThrow(ToolCallException::class, 'Sign in');
        actAs(array_diff(Permissions::all(), [$permission]));
        expect(fn() => (new Tools())->$method(...$arguments))->toThrow(ToolCallException::class, 'don’t have permission for this');
    }
});

it('is in the list of Craft’s MCP server', function() {
    if (Compat::isCraft6()) {
        $registry = app(CraftCms\Cms\Mcp\CapabilityRegistry::class);
        $types = method_exists($registry, 'types') ? $registry->types() : [];
        expect($types)->toContain(Tools::class);

        return;
    }
    $event = new craft\events\RegisterComponentTypesEvent(['types' => []]);
    yii\base\Event::trigger(craft\services\Mcp::class, craft\services\Mcp::EVENT_REGISTER_CAPABILITY_TYPES, $event);
    expect($event->types)->toContain(Tools::class);
    // Craft can read all of them.
    $definitions = (new craft\mcp\CapabilityRegistry($event->types))->definitions();
    expect(array_intersect(array_keys(TOOLS), array_map(static fn($tool): string => $tool->tool->name, array_values($definitions->getTools()))))->toHaveCount(count(TOOLS));
});

it('tells an assistant about pages it may see', function() {
    indexAll();
    $launch = SeedProject::element('launch');
    actAs([Permissions::VIEW_OVERVIEW, ...mayEditSection('qsNews')]);
    $tools = new Tools();

    $list = $tools->listPages(search: 'launch');
    expect($list['site'])->toBe('default')
        ->and(array_column($list['pages'], 'elementId'))->toBe([$launch->id])
        ->and($list['pages'][0]['url'])->toBe('https://test.example.test/news/spring-launch')
        // Pages of other sections aren't counted either.
        ->and($tools->listPages(search: 'about')['total'])->toBe(0);

    $page = $tools->auditPage($launch->id);
    expect($page['title'])->toBe('Spring launch – Quick SEO Tests')
        ->and($page['score'])->toBeInt()
        ->and($page['toFix'][0])->toHaveKeys(['importance', 'title', 'detail'])
        ->and(json_encode($page['values']))->toBe('{}')
        ->and(fn() => $tools->auditPage(SeedProject::element('about')->id))->toThrow(ToolCallException::class, 'no page with ID')
        ->and($tools->sitemapStatus()['url'])->toBe('https://test.example.test/sitemap.xml')
        ->and($tools->sitemapStatus()['files'][0])->toHaveKeys(['url', 'about', 'pages', 'lastChange'])
        ->and($tools->listIssues()['issues'])->toBeArray()
        ->and(fn() => $tools->listIssues('nonsense'))->toThrow(ToolCallException::class, 'no such kind');
});

it('stays on the sites the user may edit', function() {
    indexAll();
    actAs([Permissions::VIEW_OVERVIEW, Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS, ...mayEditSection('qsPages')], ['qsDe']);
    $tools = new Tools();

    expect($tools->listPages()['site'])->toBe('qsDe')
        ->and(fn() => $tools->listPages(site: 'default'))->toThrow(ToolCallException::class, 'Use one of these sites: qsDe')
        ->and(fn() => $tools->listNotFound(site: 'qsUk'))->toThrow(ToolCallException::class)
        ->and(fn() => $tools->auditPage(SeedProject::element('about')->id, 'default'))->toThrow(ToolCallException::class)
        ->and($tools->createRedirect('/alt', '/ueber-uns')['redirect']['site'])->toBe('qsDe')
        // A full address of another site would make it that site's rule.
        ->and(fn() => $tools->createRedirect('https://uk.example.test/old', '/about'))->toThrow(ToolCallException::class, 'can’t make redirects for this site');
});

it('lets an assistant change values the user may change', function() {
    indexAll();
    $id = SeedProject::element('launch')->id;
    $user = actAs([Permissions::BULK_EDIT, ...mayEditSection('qsNews')]);
    $tools = new Tools();

    $page = $tools->updatePage($id, ['title' => 'Better title', 'keywords' => ['launch']]);
    expect($page['title'])->toBe('Better title')
        ->and(SeoField::valueOf(SeedProject::element('launch'))->keywords)->toBe(['launch'])
        ->and(fn() => $tools->updatePage($id, ['noindex' => true]))->toThrow(ToolCallException::class, 'don’t have permission to change: noindex')
        ->and(fn() => $tools->updatePage($id, ['customSchema' => '{}']))->toThrow(ToolCallException::class, 'Use one or more')
        ->and(fn() => $tools->updatePage($id, ['title' => '{nope}']))->toThrow(ToolCallException::class, 'no placeholder')
        ->and(fn() => $tools->updatePage(SeedProject::element('about')->id, ['title' => 'x']))->toThrow(ToolCallException::class);
    $tools->updatePage($id, ['title' => '']);
    expect(SeoField::valueOf(SeedProject::element('launch'))->title)->toBeNull();

    [$last, $first] = logged();
    expect([$first['source'], $first['userId'], $first['kind'], $first['subject'], $first['elementId']])->toBe([Actor::ASSISTANT, $user->id, Activity::PAGE, 'Spring launch', $id])
        ->and($first['changes'])->toBe(['title' => [null, 'Better title'], 'keywords' => [null, 'launch']])
        ->and($last['changes'])->toBe(['title' => ['Better title', null]]);
});

it('lets an assistant find missing addresses and make redirects', function() {
    actAs([Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS]);
    missed('/old-about', 5);
    $tools = new Tools();
    expect($tools->listNotFound()['addresses'][0])->toMatchArray(['path' => '/old-about', 'visits' => 5]);

    $answer = $tools->createRedirect('/old-about', '/about');
    expect($answer['redirect'])->toMatchArray(['from' => '/old-about', 'to' => '/about', 'statusCode' => 301, 'match' => Redirect::EXACT, 'site' => 'default'])
        ->and(array_column($tools->searchRedirects('old-about')['redirects'], 'id'))->toBe([$answer['redirect']['id']])
        ->and($tools->listNotFound()['total'])->toBe(0)
        ->and(fn() => $tools->createRedirect('/about-us', ''))->toThrow(ToolCallException::class);
    $entry = logged(['kind' => Activity::REDIRECT])[0];
    expect([$entry['source'], $entry['action'], $entry['subject']])->toBe([Actor::ASSISTANT, Activity::CREATED, '/old-about']);
});

it('guards the SEO field where Craft’s own tools write it', function() {
    actAs([...mayEditSection('qsNews')]);
    [$isSaved] = saveAsAssistant('launch', ['title' => 'From an assistant']);
    expect($isSaved)->toBeTrue()
        ->and(SeoField::valueOf(SeedProject::element('launch'))->title)->toBe('From an assistant');

    [$isSaved, $message] = saveAsAssistant('launch', ['title' => 'From an assistant', 'noindex' => true]);
    expect($isSaved)->toBeFalse()
        ->and($message)->toContain('noindex')
        ->and(SeoField::valueOf(SeedProject::element('launch'))->noindex)->toBeNull();

    // What's there already may stay, whoever set it.
    Craft::$app->getUser()->setIdentity(null);
    setSeo('launch', ['title' => 'From an assistant', 'noindex' => true, 'customSchema' => '{"@type": "Thing"}']);
    actAs([...mayEditSection('qsNews')]);
    [$isSaved] = saveAsAssistant('launch', ['title' => 'Again', 'noindex' => true, 'customSchema' => '{"@type": "Thing"}']);
    expect($isSaved)->toBeTrue();
    [$isSaved, $message] = saveAsAssistant('launch', ['title' => 'Again', 'noindex' => true, 'customSchema' => '{"@type": "Person"}']);
    expect($isSaved)->toBeFalse()
        ->and($message)->toContain('customSchema');

    actAs([Permissions::EDIT_ADVANCED, ...mayEditSection('qsNews')]);
    [$isSaved] = saveAsAssistant('launch', ['title' => 'Again', 'customSchema' => '{"@type": "Thing"}']);
    expect($isSaved)->toBeTrue();
});

it('names its own things in the language of whoever reads the log', function() {
    $assistants = Plugin::getInstance()->getAssistants();
    Compat::withLanguage('de', static fn() => $assistants->setPaused(true));
    Actor::as(Actor::IMPORT, static fn() => Plugin::getInstance()->getActivity()->log(Activity::IMPORTS, Activity::IMPORTED, 'A CSV file'), 'A CSV file');

    $named = static fn(string $language): array => Compat::withLanguage($language, static fn(): array => array_map(static fn(array $row): array => [$row['subject'], $row['agent']], array_slice(logged(), 0, 2)));
    expect($named('en'))->toBe([['A CSV file', 'A CSV file'], ['Everything AI does', null]])
        ->and($named('de')[0])->toBe([translations('de')['A CSV file'], translations('de')['A CSV file']])
        ->and($named('fr')[1][0])->toBe(translations('fr')['Everything AI does']);
});

it('stops everything AI does while it’s paused', function() {
    $id = SeedProject::element('launch')->id;
    $user = actAs([...Permissions::all(), ...mayEditSection('qsNews')]);
    $assistants = Plugin::getInstance()->getAssistants();
    expect($assistants->isPaused())->toBeFalse();
    $assistants->setPaused(true);
    expect($assistants->pause()['userId'])->toBe($user->id);

    foreach (TOOLS as [, $method, $arguments]) {
        expect(fn() => (new Tools())->$method(...array_replace($arguments, isset($arguments['elementId']) ? ['elementId' => $id] : [])))->toThrow(ToolCallException::class, 'AI is paused');
    }
    [$isSaved, $message] = saveAsAssistant('launch', ['title' => 'No']);
    expect($isSaved)->toBeFalse()->and($message)->toContain('AI is paused');
    // The rest of an entry is none of our business, and people go on.
    $isSaved = Actor::as(Actor::ASSISTANT, static function(): bool {
        $element = SeedProject::element('launch');
        $element->title = 'Spring launch 2';

        return Craft::$app->getElements()->saveElement($element);
    });
    expect($isSaved)->toBeTrue();
    setSeo('launch', ['title' => 'By hand']);
    expect(SeoField::valueOf(SeedProject::element('launch'))->title)->toBe('By hand');

    $assistants->setPaused(false);
    [$isSaved] = saveAsAssistant('launch', ['title' => 'Yes']);
    expect($isSaved)->toBeTrue()
        ->and(array_column(logged(['kind' => Activity::ASSISTANTS]), 'action'))->toBe([Activity::ENABLED, Activity::DISABLED]);
});

it('writes down who changed what', function() {
    $user = actAs([...Permissions::all(), ...mayEditSection('qsNews')]);
    setSeo('launch', ['title' => 'One', 'socialImage' => null]);
    setSeo('launch', ['title' => 'Two', 'noindex' => true]);
    // Nothing about SEO changed.
    $element = SeedProject::element('launch');
    $element->setFieldValue('qsSummary', 'Another summary.');
    SeedProject::save($element);
    $rows = logged(['kind' => Activity::PAGE]);
    expect($rows)->toHaveCount(2)
        ->and($rows[0]['changes'])->toBe(['title' => ['One', 'Two'], 'noindex' => [null, true]])
        ->and($rows[0]['userId'])->toBe($user->id)
        ->and($rows[0]['siteId'])->toBe(SeedProject::siteId('default'));

    Plugin::getInstance()->getDefaults()->save('site', null, null, ['separator' => '|']);
    Plugin::getInstance()->getDefaults()->save('site', null, null, ['separator' => '|', 'robotsTxt' => "User-agent: *\nDisallow: /x"]);
    $redirect = new Redirect(['source' => '/one', 'target' => '/about', 'siteId' => SeedProject::siteId('default')]);
    Plugin::getInstance()->getRedirects()->save($redirect);
    $redirect->target = '/news';
    Plugin::getInstance()->getRedirects()->save($redirect);
    Plugin::getInstance()->getRedirects()->setEnabled([$redirect->id], false);
    Plugin::getInstance()->getRedirects()->delete([$redirect->id]);
    $rows = array_map(static fn(array $row): array => [$row['kind'], $row['action'], array_keys($row['changes'])], array_slice(logged(), 0, 6));
    expect($rows)->toBe([
        [Activity::REDIRECT, Activity::DELETED, []],
        [Activity::REDIRECT, Activity::DISABLED, []],
        [Activity::REDIRECT, Activity::CHANGED, ['target']],
        [Activity::REDIRECT, Activity::CREATED, ['target', 'statusCode']],
        [Activity::FILES, Activity::CHANGED, ['robotsTxt']],
        [Activity::DEFAULTS, Activity::CHANGED, ['separator']],
    ]);
});

it('keeps personal details and secrets out of the log', function() {
    $identities = Plugin::getInstance()->getIdentities();
    $siteId = SeedProject::siteId('default');
    $identities->save($siteId, wedevstudios\quickseo\models\SiteIdentity::from(['name' => 'Northwind', 'email' => 'someone@example.test', 'telephone' => '+44 1234']));
    $entry = logged(['kind' => Activity::IDENTITY])[0];
    expect($entry['changes']['name'][1])->toBe('Northwind')
        ->and($entry['changes'])->toHaveKeys(['email', 'telephone'])
        ->and($entry['changes']['email'])->toBeNull()
        ->and(json_encode((new Query())->from(Table::ACTIVITY)->all()))->not->toContain('someone@example.test');
});

it('shows only what a user may see, and forgets old entries', function() {
    indexAll();
    setSeo('launch', ['title' => 'News title']);
    setSeo('about', ['title' => 'About title']);
    setSeo('about', ['title' => 'Über uns'], 'qsDe');
    $user = actAs([Permissions::VIEW_OVERVIEW, Permissions::VIEW_ACTIVITY, ...mayEditSection('qsNews')]);
    $sources = Plugin::getInstance()->getPageIndex()->sourcesFor($user);
    expect(array_column(logged(['sources' => $sources]), 'subject'))->toBe(['Spring launch'])
        ->and(logged(['siteId' => SeedProject::siteId('qsDe')]))->toHaveCount(1)
        ->and(logged(['siteIds' => [SeedProject::siteId('qsUk')]]))->toHaveCount(0)
        ->and(Plugin::getInstance()->getActivity()->list([], 1, 1)['total'])->toBe(3);

    Craft::$app->getDb()->createCommand()->update(Table::ACTIVITY, ['dateCreated' => '2025-01-01 00:00:00'], ['subject' => 'Spring launch'])->execute();
    expect(Plugin::getInstance()->getActivity()->purge())->toBe(1)
        ->and(logged())->toHaveCount(2);
});
