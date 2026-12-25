<?php

use craft\helpers\StringHelper;
use wedevstudios\quickseo\controllers\BaseCpController;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\Web;

/** Anybody may ask for these: they answer with what's public anyway. */
const PUBLIC_ACTIONS = ['files/show', 'files/api-catalog', 'head/show'];

/** What somebody may do with these depends on the page they're about. */
const PAGE_ACTIONS = ['analysis/page', 'analysis/links'];

/**
 * Every other action, with the permissions it takes. One of several does where they're in a list of their own.
 *
 * A new action has to be added here, with its permission.
 */
const READS = [
    'activity/index' => [Permissions::VIEW_ACTIVITY],
    'ai-search/index' => [Permissions::VIEW_OVERVIEW],
    'audit/index' => [Permissions::VIEW_OVERVIEW],
    'audit/findings' => [Permissions::VIEW_OVERVIEW],
    'audit/progress' => [Permissions::VIEW_OVERVIEW],
    'audit/export' => [Permissions::VIEW_OVERVIEW],
    'audit/links' => [Permissions::VIEW_OVERVIEW],
    'audit/page-speed' => [Permissions::VIEW_OVERVIEW],
    'content/index' => [[Permissions::VIEW_OVERVIEW, Permissions::BULK_EDIT]],
    'content/export' => [[Permissions::VIEW_OVERVIEW, Permissions::BULK_EDIT]],
    'defaults/index' => [Permissions::MANAGE_SETTINGS],
    'defaults/example' => [Permissions::MANAGE_SETTINGS],
    'defaults/mapping' => [Permissions::MANAGE_SETTINGS],
    'google/index' => [Permissions::MANAGE_SETTINGS, Permissions::MANAGE_CONNECTIONS],
    'google/callback' => [Permissions::MANAGE_SETTINGS, Permissions::MANAGE_CONNECTIONS],
    'import/index' => [Permissions::MANAGE_SETTINGS, Permissions::IMPORT_DATA],
    'import/progress' => [Permissions::MANAGE_SETTINGS, Permissions::IMPORT_DATA],
    'identity/index' => [Permissions::EDIT_SITE_IDENTITY],
    'inspector/index' => [Permissions::VIEW_OVERVIEW],
    'page-files/index' => [Permissions::BULK_EDIT],
    'page-files/export' => [Permissions::BULK_EDIT],
    'page-files/progress' => [Permissions::BULK_EDIT],
    'overview/index' => [Permissions::VIEW_OVERVIEW],
    'redirects/index' => [Permissions::VIEW_REDIRECTS],
    'redirects/rows' => [Permissions::VIEW_REDIRECTS],
    'redirects/edit' => [Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS],
    'redirects/check' => [Permissions::VIEW_REDIRECTS],
    'redirects/test' => [Permissions::VIEW_REDIRECTS],
    'redirects/not-found' => [Permissions::VIEW_REDIRECTS],
    'redirects/not-found-rows' => [Permissions::VIEW_REDIRECTS],
    'redirects/files' => [Permissions::VIEW_REDIRECTS],
    'redirects/export' => [Permissions::VIEW_REDIRECTS],
    'search-console/index' => [Permissions::VIEW_SEARCH_CONSOLE],
    'search-console/page' => [Permissions::VIEW_SEARCH_CONSOLE],
    'settings/index' => [Permissions::MANAGE_SETTINGS],
    'settings/files' => [Permissions::MANAGE_SETTINGS],
    'settings/ai' => [Permissions::MANAGE_SETTINGS],
    'setup/index' => [Permissions::MANAGE_SETTINGS],
    'writer/index' => [Permissions::USE_AI, Permissions::BULK_EDIT],
    'writer/progress' => [Permissions::USE_AI, Permissions::BULK_EDIT],
];
const WRITES = [
    'audit/run' => [Permissions::VIEW_OVERVIEW, Permissions::RUN_AUDITS],
    'audit/stop' => [Permissions::VIEW_OVERVIEW, Permissions::RUN_AUDITS],
    'audit/ignore' => [Permissions::VIEW_OVERVIEW, Permissions::RUN_AUDITS],
    'audit/measure' => [Permissions::VIEW_OVERVIEW, Permissions::RUN_AUDITS],
    'content/save' => [Permissions::BULK_EDIT],
    'defaults/save' => [Permissions::MANAGE_SETTINGS],
    'google/connect' => [Permissions::MANAGE_SETTINGS, Permissions::MANAGE_CONNECTIONS],
    'google/disconnect' => [Permissions::MANAGE_SETTINGS, Permissions::MANAGE_CONNECTIONS],
    'google/save' => [Permissions::MANAGE_SETTINGS, Permissions::MANAGE_CONNECTIONS],
    'google/fetch' => [Permissions::MANAGE_SETTINGS, Permissions::MANAGE_CONNECTIONS],
    'identity/save' => [Permissions::EDIT_SITE_IDENTITY],
    'import/check' => [Permissions::MANAGE_SETTINGS, Permissions::IMPORT_DATA],
    'import/import' => [Permissions::MANAGE_SETTINGS, Permissions::IMPORT_DATA],
    'import/stop' => [Permissions::MANAGE_SETTINGS, Permissions::IMPORT_DATA],
    'import/add-field' => [Permissions::MANAGE_SETTINGS, Permissions::IMPORT_DATA],
    'page-files/check' => [Permissions::BULK_EDIT],
    'page-files/import' => [Permissions::BULK_EDIT],
    'page-files/stop' => [Permissions::BULK_EDIT],
    'overview/check' => [Permissions::VIEW_OVERVIEW],
    'overview/hide-setup' => [Permissions::VIEW_OVERVIEW],
    'redirects/save' => [Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS],
    'redirects/set-enabled' => [Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS],
    'redirects/delete' => [Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS],
    'redirects/ignore' => [Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS],
    'redirects/clear' => [Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS],
    'redirects/import' => [Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS],
    'search-console/inspect' => [Permissions::VIEW_SEARCH_CONSOLE],
    'search-console/submit-sitemap' => [Permissions::VIEW_SEARCH_CONSOLE, Permissions::MANAGE_CONNECTIONS],
    'settings/save' => [Permissions::MANAGE_SETTINGS],
    'settings/test-alert' => [Permissions::MANAGE_SETTINGS],
    'settings/pause' => [Permissions::MANAGE_SETTINGS],
    'settings/models' => [Permissions::MANAGE_SETTINGS],
    'settings/save-files' => [Permissions::MANAGE_SETTINGS],
    'settings/save-ai' => [Permissions::MANAGE_SETTINGS],
    'setup/save' => [Permissions::MANAGE_SETTINGS],
    'writer/options' => [Permissions::USE_AI],
    'writer/request' => [Permissions::USE_AI, Permissions::BULK_EDIT],
    'writer/accept' => [Permissions::USE_AI, Permissions::BULK_EDIT],
    'writer/dismiss' => [Permissions::USE_AI, Permissions::BULK_EDIT],
];

/**
 * @return array<string, class-string> The controllers of all actions there are
 */
function allActions(): array
{
    $actions = [];
    foreach (glob(dirname(__DIR__, 2) . '/src/controllers/*Controller.php') as $file) {
        $class = new ReflectionClass('wedevstudios\\quickseo\\controllers\\' . basename($file, '.php'));
        if ($class->isAbstract()) {
            continue;
        }
        $controller = StringHelper::toKebabCase(substr($class->getShortName(), 0, -strlen('Controller')));
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (preg_match('/^action([A-Z]\w*)$/', $method->getName(), $match) && str_starts_with($method->class, 'wedevstudios\\')) {
                $actions["$controller/" . StringHelper::toKebabCase($match[1])] = $class->getName();
            }
        }
    }

    return $actions;
}

it('knows who may use every action', function() {
    $actions = allActions();
    $known = [...PUBLIC_ACTIONS, ...PAGE_ACTIONS, ...array_keys(READS), ...array_keys(WRITES)];
    expect(array_diff(array_keys($actions), $known))->toBe([])
        ->and(array_diff($known, array_keys($actions)))->toBe([]);
    foreach (array_diff(array_keys($actions), PUBLIC_ACTIONS) as $action) {
        expect(is_subclass_of($actions[$action], BaseCpController::class))->toBeTrue($action);
    }
});

it('refuses every action without its permission', function() {
    $this->withoutTransaction();
    $missing = [];
    foreach (READS + WRITES as $action => $needs) {
        foreach ($needs as $permission) {
            $missing[implode(' ', (array)$permission)][] = $action;
        }
    }
    foreach ($missing as $names => $actions) {
        // Everything but this one.
        asUser([...array_diff(Permissions::all(), explode(' ', $names)), ...mayEditSection('qsNews')], function(string $name) use ($names, $actions) {
            $open = [];
            foreach ($actions as $action) {
                $status = Web::cp($name, "actions/quick-seo/$action", json: isset(WRITES[$action]) ? ['site' => 'default'] : null)->getStatusCode();
                if ($status !== 403) {
                    $open[$action] = $status;
                }
            }
            expect($open)->toBe([], "Without $names");
        });
    }
});

it('lets people in with the permission, and changes nothing by following a link', function() {
    $this->withoutTransaction();
    asUser(Permissions::all(), function(string $name) {
        $closed = [];
        foreach (array_keys(READS) as $action) {
            if (Web::cp($name, "actions/quick-seo/$action")->getStatusCode() === 403) {
                $closed[] = $action;
            }
        }
        expect($closed)->toBe([]);
        $followed = [];
        foreach (array_keys(WRITES) as $action) {
            $status = Web::cp($name, "actions/quick-seo/$action")->getStatusCode();
            if (!in_array($status, [400, 405], true)) {
                $followed[$action] = $status;
            }
        }
        expect($followed)->toBe([]);
    });
});

it('asks visitors to sign in', function() {
    $this->withoutTransaction();
    $open = [];
    foreach ([...PAGE_ACTIONS, ...array_keys(READS), ...array_keys(WRITES)] as $action) {
        $status = Web::get("https://test.example.test/admin/actions/quick-seo/$action", method: isset(WRITES[$action]) ? 'POST' : 'GET')->getStatusCode();
        $onSite = Web::get("https://test.example.test/index.php?action=quick-seo/$action", method: isset(WRITES[$action]) ? 'POST' : 'GET')->getStatusCode();
        if ($status < 300 || $status >= 500 || $onSite < 300 || $onSite >= 500) {
            $open[$action] = [$status, $onSite];
        }
    }
    expect($open)->toBe([]);
});

it('checks pages only for those who may see them', function() {
    $this->withoutTransaction();
    [$launch, $about] = [SeedProject::element('launch'), SeedProject::element('about')];
    asUser(mayEditSection('qsNews'), function(string $name) use ($launch, $about) {
        foreach (PAGE_ACTIONS as $action) {
            $ask = static fn($element): int => Web::cp($name, "actions/quick-seo/$action?elementId=$element->id&siteId=$element->siteId", json: [])->getStatusCode();
            expect([$ask($launch), $ask($about)])->toBe([200, 403], $action);
        }
    });
});
