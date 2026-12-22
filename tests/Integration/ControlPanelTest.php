<?php

use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\Web;

/**
 * Runs a test with a user the test server can see, and removes the user afterwards.
 *
 * @param string[] $permissions
 */
function asUser(array $permissions, callable $test): void
{
    $name = 'cp' . substr(md5(serialize($permissions) . microtime()), 0, 8);
    $sites = array_map(static fn($site): string => "editSite:$site->uid", Craft::$app->getSites()->getAllSites());
    $user = savedUserWith($name, 'accessCp', 'accessPlugin-quick-seo', ...$sites, ...$permissions);
    try {
        $test($name, $user);
    } finally {
        Craft::$app->getElements()->deleteElement($user, true);
    }
}

function mayEditSection(string $handle): array
{
    $uid = sectionUid($handle);

    return ["viewEntries:$uid", "saveEntries:$uid", "viewPeerEntries:$uid", "savePeerEntries:$uid"];
}

const SCREENS = ['quick-seo', 'quick-seo/content', 'quick-seo/audit/inspector', 'quick-seo/defaults', 'quick-seo/identity', 'quick-seo/settings', 'quick-seo/setup'];

it('opens each screen only with its permission', function(array $permissions, array $open) {
    $this->withoutTransaction();
    asUser($permissions, function(string $name) use ($open) {
        $status = [];
        foreach (SCREENS as $screen) {
            $status[$screen] = Web::cp($name, $screen)->getStatusCode();
        }
        expect(array_keys(array_filter($status, static fn(int $code): bool => $code === 200)))->toBe($open)
            ->and(array_values(array_unique(array_diff($status, [200]))))->toBe(count($open) === count(SCREENS) ? [] : [403]);
    });
})->with([
    'nothing' => [[], []],
    'overview' => [[Permissions::VIEW_OVERVIEW], ['quick-seo', 'quick-seo/content', 'quick-seo/audit/inspector']],
    'identity' => [[Permissions::EDIT_SITE_IDENTITY], ['quick-seo/identity']],
    'settings' => [[Permissions::MANAGE_SETTINGS], ['quick-seo/defaults', 'quick-seo/settings', 'quick-seo/setup']],
    'bulk editing' => [[Permissions::BULK_EDIT], ['quick-seo/content']],
]);

it('saves pages in bulk, each with the permissions for it', function() {
    $this->withoutTransaction();
    [$launch, $about] = [SeedProject::element('launch')->id, SeedProject::element('about')->id];
    asUser([Permissions::BULK_EDIT, ...mayEditSection('qsNews')], function(string $name) use ($launch, $about) {
        try {
            $save = static fn(array $changes): array => json_decode((string)Web::cp($name, 'actions/quick-seo/content/save', json: ['site' => 'default', 'changes' => $changes])->getBody(), true);
            $answer = $save([$launch => ['title' => 'Bulk title', 'noindex' => true, 'canonical' => 'https://evil.example.test/'], $about => ['title' => 'Not mine'], 999999 => ['title' => 'x']]);

            expect($answer['pages'][$launch]['error'] ?? null)->toBeNull()
                ->and($answer['pages'][$about]['error'])->not->toBeEmpty()
                ->and($answer['pages'][999999]['error'])->toBe('That page doesn’t exist.');
            $value = SeoField::valueOf(SeedProject::element('launch'));
            expect($value->title)->toBe('Bulk title')
                ->and($value->noindex)->toBeNull()
                ->and($value->canonical)->toBeNull()
                ->and(SeoField::valueOf(SeedProject::element('about'))->title)->toBeNull();
        } finally {
            setSeo('launch', ['title' => '']);
        }
    });
});

it('refuses to save without the permission', function() {
    $this->withoutTransaction();
    asUser([Permissions::VIEW_OVERVIEW, ...mayEditSection('qsNews')], function(string $name) {
        $id = SeedProject::element('launch')->id;
        expect(Web::cp($name, 'actions/quick-seo/content/save', json: ['site' => 'default', 'changes' => [$id => ['title' => 'x']]])->getStatusCode())->toBe(403)
            ->and(Web::cp($name, 'actions/quick-seo/defaults/save', ['scope' => 'site'])->getStatusCode())->toBe(403)
            ->and(Web::cp($name, 'actions/quick-seo/identity/save', ['site' => 'default'])->getStatusCode())->toBe(403)
            ->and(Web::cp($name, 'actions/quick-seo/settings/save', ['settings' => []])->getStatusCode())->toBe(403)
            ->and(Web::cp($name, 'actions/quick-seo/setup/save', ['step' => 'titles'])->getStatusCode())->toBe(403)
            // A change needs a POST.
            ->and(Web::cp($name, 'actions/quick-seo/overview/check')->getStatusCode())->toBeIn([400, 405]);
    });
});

it('exports the pages a user may see', function() {
    $this->withoutTransaction();
    indexAll();
    asUser([Permissions::VIEW_OVERVIEW, ...mayEditSection('qsNews')], function(string $name) {
        $response = Web::cp($name, 'actions/quick-seo/content/export?site=default');

        expect($response->getHeaderLine('Content-Type'))->toContain('text/csv')
            ->and((string)$response->getBody())->toContain('https://test.example.test/news/spring-launch')
            ->and((string)$response->getBody())->not->toContain('/about');
    });
});

it('changes settings and defaults only where admin changes are allowed', function() {
    $this->withoutTransaction();
    asUser([Permissions::MANAGE_SETTINGS], function(string $name) {
        expect(Web::cp($name, 'quick-seo/defaults', environment: 'locked')->getStatusCode())->toBe(200)
            ->and(Web::cp($name, 'quick-seo/settings', environment: 'locked')->getStatusCode())->toBe(200)
            ->and(Web::cp($name, 'quick-seo/setup/titles', environment: 'locked')->getStatusCode())->toBe(200)
            ->and(Web::cp($name, 'actions/quick-seo/defaults/save', ['scope' => 'site', 'defaults' => ['title' => 'x']], environment: 'locked')->getStatusCode())->toBe(403)
            ->and(Web::cp($name, 'actions/quick-seo/settings/save', ['settings' => ['jsonEndpoint' => '1']], environment: 'locked')->getStatusCode())->toBe(403)
            ->and(Web::cp($name, 'actions/quick-seo/setup/save', ['step' => 'titles', 'separator' => '|'], environment: 'locked')->getStatusCode())->toBe(403);
    });
    expect(Plugin::getInstance()->getDefaults()->get('site'))->toBe([]);
});

it('keeps what was typed when defaults or an identity can’t be saved', function() {
    $this->withoutTransaction();
    asUser([Permissions::MANAGE_SETTINGS, Permissions::EDIT_SITE_IDENTITY], function(string $name) {
        $defaults = (string)Web::cp($name, 'quick-seo/defaults', ['action' => 'quick-seo/defaults/save', 'scope' => 'site', 'defaults' => ['title' => 'Typed {nope}']])->getBody();
        $identity = (string)Web::cp($name, 'quick-seo/identity', ['action' => 'quick-seo/identity/save', 'site' => 'default', 'identity' => ['name' => 'Typed name', 'latitude' => '95', 'openingHours' => '', 'shipping' => '']])->getBody();

        expect($defaults)->toContain('Typed {nope}')->toContain('no placeholder {nope}')
            ->and($identity)->toContain('Typed name')->toContain('Enter a number between -90 and 90');
    });
});
