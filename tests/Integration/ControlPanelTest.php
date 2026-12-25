<?php

use craft\db\Query;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\AiCrawlers;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\AiTraffic;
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

const SCREENS = ['quick-seo', 'quick-seo/content', 'quick-seo/content/suggestions', 'quick-seo/content/files', 'quick-seo/activity', 'quick-seo/audit', 'quick-seo/audit/links', 'quick-seo/audit/pagespeed', 'quick-seo/audit/inspector', 'quick-seo/ai-search', 'quick-seo/search-console', 'quick-seo/redirects', 'quick-seo/redirects/not-found', 'quick-seo/redirects/files', 'quick-seo/redirects/new', 'quick-seo/defaults', 'quick-seo/identity', 'quick-seo/settings', 'quick-seo/settings/sitemaps', 'quick-seo/settings/redirects', 'quick-seo/settings/audit', 'quick-seo/settings/alerts', 'quick-seo/settings/assistants', 'quick-seo/settings/files', 'quick-seo/settings/ai', 'quick-seo/settings/indexnow', 'quick-seo/settings/google', 'quick-seo/settings/import', 'quick-seo/setup'];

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
    'overview' => [[Permissions::VIEW_OVERVIEW], ['quick-seo', 'quick-seo/content', 'quick-seo/audit', 'quick-seo/audit/links', 'quick-seo/audit/pagespeed', 'quick-seo/audit/inspector', 'quick-seo/ai-search']],
    'Search Console' => [[Permissions::VIEW_OVERVIEW, Permissions::VIEW_SEARCH_CONSOLE], ['quick-seo', 'quick-seo/content', 'quick-seo/audit', 'quick-seo/audit/links', 'quick-seo/audit/pagespeed', 'quick-seo/audit/inspector', 'quick-seo/ai-search', 'quick-seo/search-console']],
    'Search Console without the overview' => [[Permissions::VIEW_SEARCH_CONSOLE], []],
    'identity' => [[Permissions::EDIT_SITE_IDENTITY], ['quick-seo/identity']],
    'settings' => [[Permissions::MANAGE_SETTINGS], ['quick-seo/defaults', 'quick-seo/settings', 'quick-seo/settings/sitemaps', 'quick-seo/settings/redirects', 'quick-seo/settings/audit', 'quick-seo/settings/alerts', 'quick-seo/settings/assistants', 'quick-seo/settings/files', 'quick-seo/settings/ai', 'quick-seo/settings/indexnow', 'quick-seo/setup']],
    'connections' => [[Permissions::MANAGE_SETTINGS, Permissions::MANAGE_CONNECTIONS], ['quick-seo/defaults', 'quick-seo/settings', 'quick-seo/settings/sitemaps', 'quick-seo/settings/redirects', 'quick-seo/settings/audit', 'quick-seo/settings/alerts', 'quick-seo/settings/assistants', 'quick-seo/settings/files', 'quick-seo/settings/ai', 'quick-seo/settings/indexnow', 'quick-seo/settings/google', 'quick-seo/setup']],
    'connections without the settings' => [[Permissions::MANAGE_CONNECTIONS], []],
    'importing' => [[Permissions::MANAGE_SETTINGS, Permissions::IMPORT_DATA], ['quick-seo/defaults', 'quick-seo/settings', 'quick-seo/settings/sitemaps', 'quick-seo/settings/redirects', 'quick-seo/settings/audit', 'quick-seo/settings/alerts', 'quick-seo/settings/assistants', 'quick-seo/settings/files', 'quick-seo/settings/ai', 'quick-seo/settings/indexnow', 'quick-seo/settings/import', 'quick-seo/setup']],
    'importing without the settings' => [[Permissions::IMPORT_DATA], []],
    'bulk editing' => [[Permissions::BULK_EDIT], ['quick-seo/content', 'quick-seo/content/files']],
    'writing with AI' => [[Permissions::USE_AI], []],
    'writing with AI in bulk' => [[Permissions::USE_AI, Permissions::BULK_EDIT], ['quick-seo/content', 'quick-seo/content/suggestions', 'quick-seo/content/files']],
    'activity' => [[Permissions::VIEW_OVERVIEW, Permissions::VIEW_ACTIVITY], ['quick-seo', 'quick-seo/content', 'quick-seo/activity', 'quick-seo/audit', 'quick-seo/audit/links', 'quick-seo/audit/pagespeed', 'quick-seo/audit/inspector', 'quick-seo/ai-search']],
    'activity without the overview' => [[Permissions::VIEW_ACTIVITY], []],
    'seeing redirects' => [[Permissions::VIEW_REDIRECTS], ['quick-seo/redirects', 'quick-seo/redirects/not-found', 'quick-seo/redirects/files']],
    'changing redirects' => [[Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS], ['quick-seo/redirects', 'quick-seo/redirects/not-found', 'quick-seo/redirects/files', 'quick-seo/redirects/new']],
    'changing redirects without seeing them' => [[Permissions::MANAGE_REDIRECTS], []],
]);

// Browsers don't run modules from another address, so everything of the plugin would stand still.
it('loads its scripts from the address that the control panel is open at', function(string $host, string $start) {
    $this->withoutTransaction();
    asUser([Permissions::MANAGE_SETTINGS], function(string $name) use ($host, $start) {
        $screen = (string)Web::cp($name, 'quick-seo/settings', environment: 'main', headers: ['Host' => $host])->getBody();
        preg_match_all('~src="([^"]*/cpresources/[^"/]+/(?:field|chart|redirects)\.js[^"]*)"~', $screen, $found);
        $files = array_values(array_unique($found[1]));
        expect($files)->toHaveCount(3)->each->toStartWith($start)
            ->and(Web::get("https://$host" . parse_url($files[0], PHP_URL_PATH), environment: 'main')->getStatusCode())->toBe(200);
    });
})->with([
    'the one in @web' => ['main.example.test', 'https://main.example.test/cpresources/'],
    'another one' => ['test.example.test', '/cpresources/'],
]);

// Craft shows a plugin's template to anyone who may open the plugin, unless its name starts with an underscore.
it('shows no template without its controller', function() {
    $open = array_filter(scandir(Plugin::getInstance()->getBasePath() . '/templates'), static fn(string $name): bool => !str_starts_with($name, '_') && !str_starts_with($name, '.'));

    expect($open)->toBe([]);
});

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
            ->and(Web::cp($name, 'actions/quick-seo/settings/save-files', ['files' => []])->getStatusCode())->toBe(403)
            ->and(Web::cp($name, 'actions/quick-seo/settings/save-ai', ['allowed' => ['training' => '']])->getStatusCode())->toBe(403)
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
            ->and(Web::cp($name, 'quick-seo/settings/files', environment: 'locked')->getStatusCode())->toBe(200)
            ->and(Web::cp($name, 'actions/quick-seo/settings/save-files', ['files' => ['adsTxt' => 'a.test, 1, DIRECT']], environment: 'locked')->getStatusCode())->toBe(403)
            ->and(Web::cp($name, 'quick-seo/settings/ai', environment: 'locked')->getStatusCode())->toBe(200)
            ->and(Web::cp($name, 'actions/quick-seo/settings/save-ai', ['allowed' => ['training' => '']], environment: 'locked')->getStatusCode())->toBe(403)
            ->and(Web::cp($name, 'actions/quick-seo/setup/save', ['step' => 'titles', 'separator' => '|'], environment: 'locked')->getStatusCode())->toBe(403);
    });
    expect(Plugin::getInstance()->getDefaults()->get('site'))->toBe([]);
});

it('names the file that a setting comes from, and leaves it alone', function() {
    $this->withoutTransaction();
    // Only the file that this version of Craft reads has any effect.
    $file = getenv('QS_TEST_RUN') . '/' . Compat::configFile();
    $screens = [
        'settings' => ['automaticHead' => false, 'productionEnvironments' => ['live']],
        'settings/sitemaps' => ['sitemapPages' => [], 'sitemapImages' => false],
        'settings/redirects' => ['deletedPages' => 'gone', 'notFoundDays' => 7],
        'settings/audit' => ['auditSchedule' => 'monthly'],
        'settings/alerts' => ['alertEmails' => 'file@example.test', 'alertWebhook' => ''],
        'settings/assistants' => ['aiText' => true, 'aiNotes' => 'From the file'],
    ];
    file_put_contents($file, '<?php return ' . var_export(array_merge(...array_values($screens)), true) . ';');
    try {
        asUser([Permissions::MANAGE_SETTINGS], function(string $name) use ($screens) {
            foreach ($screens as $path => $settings) {
                $html = stripslashes((string)Web::cp($name, "quick-seo/$path")->getBody());
                expect([$path, substr_count($html, 'This is set in ' . Compat::configFile() . '.')])->toBe([$path, count($settings)]);
            }
        });
    } finally {
        unlink($file);
    }
    asUser([Permissions::MANAGE_SETTINGS], function(string $name) {
        expect((string)Web::cp($name, 'quick-seo/settings')->getBody())->not->toContain('This is set in');
    });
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

/**
 * Lets the test server change project config, which this process has loaded already. The test has to put
 * everything back the same way; then what's loaded here is right again.
 */
function lettingTheServerSave(callable $test): void
{
    $version = (new Query())->select(['configVersion'])->from('{{%info}}')->scalar();
    try {
        $test();
    } finally {
        Craft::$app->getDb()->createCommand()->update('{{%info}}', ['configVersion' => $version])->execute();
        Craft::$app->getCache()->flush();
    }
}

it('saves the files of a host, and keeps what was typed when one is wrong', function() {
    $this->withoutTransaction();
    asUser([Permissions::MANAGE_SETTINGS], fn(string $name) => lettingTheServerSave(function() use ($name) {
        $robots = static fn(): string => (string)Web::get('https://test.example.test/robots.txt')->getBody();
        $save = static fn(array $files, string $for = 'default'): int => Web::cp($name, 'actions/quick-seo/settings/save-files', ['for' => $for, 'files' => $files])->getStatusCode();
        try {
            $wrong = (string)Web::cp($name, 'quick-seo/settings/files', ['action' => 'quick-seo/settings/save-files', 'for' => 'default', 'files' => ['robotsTxt' => "User-agent: *\nDisalow: /typed", 'adsTxt' => '']])->getBody();
            expect(stripslashes($wrong))->toContain('Disalow: /typed')->toContain('Line 2')
                ->and($robots())->not->toContain('typed');

            // The German site is in a folder of the same host, so its files are that host's.
            expect($save(['robotsTxt' => "User-agent: *\nDisallow: /search", 'title' => 'Not a file'], 'qsDe'))->toBe(302)
                ->and($robots())->toContain('Disallow: /search')
                ->and((string)Web::get('https://test.example.test/')->getBody())->not->toContain('Not a file');

            // Saving the site's defaults leaves them alone.
            Web::cp($name, 'actions/quick-seo/defaults/save', ['scope' => 'site', 'for' => 'default', 'defaults' => ['separator' => '|', 'robotsTxt' => 'x']]);
            expect($robots())->toContain('Disallow: /search')
                ->and((string)Web::get('https://test.example.test/about')->getBody())->toMatch('#<title>[^<]* \| #');
        } finally {
            $save(['robotsTxt' => '']);
            Web::cp($name, 'actions/quick-seo/defaults/save', ['scope' => 'site', 'for' => 'default', 'defaults' => ['separator' => '']]);
        }
        expect($robots())->not->toContain('/search');
    }));
});

it('saves which AI crawlers a host lets in, and what there is for AI tools', function() {
    $this->withoutTransaction();
    asUser([Permissions::MANAGE_SETTINGS], fn(string $name) => lettingTheServerSave(function() use ($name) {
        $robots = static fn(string $host = 'test'): string => (string)Web::get("https://$host.example.test/robots.txt")->getBody();
        $save = static fn(array $allowed, array $settings = []): int => Web::cp($name, 'actions/quick-seo/settings/save-ai', ['for' => 'qsDe', 'allowed' => $allowed, 'settings' => $settings])->getStatusCode();
        try {
            Web::cp($name, 'actions/quick-seo/settings/save-files', ['for' => 'default', 'files' => ['robotsTxt' => "User-agent: *\nDisallow: /search"]]);
            expect($save(['training' => '', 'search' => '1', 'user' => '1', 'other' => ''], ['llmsTxt' => '1']))->toBe(302)
                ->and($robots())->toContain('User-agent: GPTBot')->toContain('ai-train=no')->toContain('Disallow: /search')
                ->not->toContain('OAI-SearchBot')->not->toContain('ai-input')
                ->and($robots('uk'))->not->toContain('GPTBot')
                ->and(Web::get('https://test.example.test/llms.txt')->getStatusCode())->toBe(200);
            $screen = (string)Web::cp($name, 'quick-seo/settings/ai?for=default')->getBody();
            expect(html_entity_decode(stripslashes($screen)))->toContain('User-agent: GPTBot')->toContain('Open llms.txt');

            // Saving the host's files leaves them alone.
            Web::cp($name, 'actions/quick-seo/settings/save-files', ['for' => 'default', 'files' => ['robotsTxt' => '']]);
            expect($robots())->toContain('GPTBot')->not->toContain('/search');
        } finally {
            Web::cp($name, 'actions/quick-seo/settings/save-files', ['for' => 'default', 'files' => ['robotsTxt' => '']]);
            $save(['training' => '1', 'search' => '1', 'user' => '1'], ['llmsTxt' => '']);
        }
        expect($robots())->not->toContain('GPTBot')
            ->and(Web::get('https://test.example.test/llms.txt')->getStatusCode())->toBe(404);
    }));
});

it('shows what AI assistants and crawlers did, for the sites a user may see', function() {
    $this->withoutTransaction();
    $traffic = Plugin::getInstance()->getAiTraffic();
    $site = SeedProject::element('about')->getSite();
    try {
        $traffic->note($site, '/about', AiTraffic::VISIT, 'ChatGPT');
        $traffic->note($site, '/about', AiCrawlers::TRAINING, 'GPTBot');
        $traffic->note($site, '/<b>nowhere</b>', AiCrawlers::SEARCH, 'OAI-SearchBot');
        asUser([Permissions::VIEW_OVERVIEW], function(string $name) {
            $screen = (string)Web::cp($name, 'quick-seo/ai-search?site=default&days=7')->getBody();
            expect(html_entity_decode(stripslashes($screen)))->toContain('ChatGPT')->toContain('GPTBot')->toContain('About us')->toContain('Trains models')
                ->and(stripslashes($screen))->not->toContain('<b>nowhere')
                // Who may not change it isn't sent there.
                ->not->toContain('quick-seo/settings/ai')
                ->and(Web::cp($name, 'quick-seo/ai-search?site=default&days=100000')->getStatusCode())->toBe(200)
                ->and(Web::cp($name, 'quick-seo/ai-search?site=nope')->getStatusCode())->toBe(403);
        });
    } finally {
        Craft::$app->getDb()->createCommand()->delete(Table::AI_TRAFFIC)->execute();
    }
});

it('saves the pages somebody adds to the sitemap', function() {
    $this->withoutTransaction();
    asUser([Permissions::MANAGE_SETTINGS], fn(string $name) => lettingTheServerSave(function() use ($name) {
        $file = static fn(): string => (string)Web::get('https://test.example.test/sitemap-default-pages-1.xml')->getBody();
        $save = static fn(mixed $rows): int => Web::cp($name, 'actions/quick-seo/settings/save', ['section' => 'sitemaps', 'settings' => ['sitemap' => '1', 'sitemapPages' => $rows]])->getStatusCode();
        try {
            expect($save([['site' => '', 'path' => '/news/archive/'], ['site' => '', 'path' => '']]))->toBe(302)
                ->and($file())->toContain('<loc>https://test.example.test/news/archive</loc>');
        } finally {
            expect($save(''))->toBe(302)
                ->and($file())->not->toContain('archive');
        }
    }));
});
