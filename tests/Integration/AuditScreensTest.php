<?php

use craft\db\Query;
use craft\helpers\Db;
use GuzzleHttp\Psr7\Response;
use wedevstudios\quickseo\audit\Finding;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\PublicHosts;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Alerts;
use wedevstudios\quickseo\tests\Support\FakeWeb;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\Web;

const AUDIT = 'actions/quick-seo/audit/';

/** Audits the seeded site as it is, with a broken link on a page and one on a news article. */
function auditedSite(): void
{
    indexAll();
    Plugin::getInstance()->getSettings()->productionEnvironments = ['test'];
    PublicHosts::$resolver = static fn(string $host): array => ['93.184.215.14'];
    $web = Compat::$httpHandler = new FakeWeb();
    $web->pages['/about']['around'] = '<a href="/gone-from-about">Gone</a> <a href="https://shop.example.net/closed">Shop</a>';
    $web->pages['/news/spring-launch']['around'] = '<a href="/gone-from-news">Gone</a> <a href="https://shop.example.net/closed">Shop</a>';
    $web->answers['https://shop.example.net/closed'] = new Response(404);
    audits()->runNow(siteOf('default'), static fn() => null);
}

/** @return array<int, array{id: int, kind: string, elementId: ?int}> */
function openFindings(string $kind): array
{
    return auditIssues()->rows(SeedProject::siteId('default'), $kind, limit: 100);
}

function forgetAudits(): void
{
    Db::delete(Table::ISSUES);
    Db::delete(Table::AUDITS);
    Db::delete(Table::ALERTS);
    Db::delete(Table::LINKS, ['inContent' => false]);
    foreach (Craft::$app->getSites()->getAllSites() as $site) {
        State::set("audit-problem:$site->id", null);
    }
}

beforeEach(function() {
    $this->withoutTransaction();
});

afterEach(function() {
    PublicHosts::$resolver = null;
    forgetAudits();
});

it('shows what an audit found, and only the pages of sections the user sees', function() {
    auditedSite();
    asUser([Permissions::VIEW_OVERVIEW, ...mayEditSection('qsPages')], function(string $name) {
        $findings = screenText($name, 'quick-seo/audit');
        expect($findings)->toContain('Links lead to pages that don’t exist')
            ->toContain('/gone-from-about')
            ->not->toContain('/gone-from-news')
            // Starting and ignoring take another permission.
            ->not->toContain('quick-seo/audit/run')
            ->not->toContain('data-ignore');

        $links = screenText($name, 'quick-seo/audit/links?state=broken');
        expect($links)->toContain('shop.example.net/closed')->toContain('About us')->not->toContain('Spring launch');

        expect(screenText($name, 'quick-seo/audit/pagespeed'))->not->toContain('quick-seo/audit/measure')
            ->and(screenText($name, 'quick-seo'))->toContain('important finding');

        $csv = Web::cp($name, AUDIT . 'export?site=default');
        expect($csv->getHeaderLine('Content-Type'))->toContain('text/csv')
            ->and((string)$csv->getBody())->toContain('/gone-from-about')->not->toContain('/gone-from-news');
    });
});

it('ignores a finding and takes that back', function() {
    auditedSite();
    $about = (int)SeedProject::element('about')->id;
    $of = static fn(int $element): int => (int)array_column(openFindings('broken-link'), 'id', 'elementId')[$element];
    $ids = [$of($about), $of((int)SeedProject::element('launch')->id)];
    asUser([Permissions::VIEW_OVERVIEW, Permissions::RUN_AUDITS, ...mayEditSection('qsPages')], function(string $name) use ($about, $ids) {
        $ignore = static fn(int $id, int $ignored = 1, string $site = 'default') => Web::cp($name, AUDIT . 'ignore', json: ['id' => $id, 'ignored' => $ignored, 'site' => $site]);
        expect(answered($ignore($ids[0]))['message'])->toContain('Ignored')
            ->and(array_column(openFindings('broken-link'), 'elementId'))->not->toContain($about);

        $list = static fn(array $params): string => stripslashes((string)answered(Web::cp($name, AUDIT . 'findings', json: ['site' => 'default', 'open' => ['broken-link']] + $params))['html']);
        expect($list([]))->not->toContain('/gone-from-about')
            ->and($list(['ignored' => 1]))->toContain('/gone-from-about');

        expect($ignore($ids[0], 0)->getStatusCode())->toBe(200)
            ->and(array_column(openFindings('broken-link'), 'elementId'))->toContain($about)
            // One in a section they can't see, one that belongs to another site, one that's gone.
            ->and($ignore($ids[1])->getStatusCode())->toBe(403)
            ->and($ignore($ids[0], 1, 'qsDe')->getStatusCode())->toBe(403)
            ->and($ignore(999999)->getStatusCode())->toBe(404);
    });
    expect(openFindings('broken-link'))->toHaveCount(3);
});

it('starts and stops audits for those who may', function() {
    asUser([Permissions::VIEW_OVERVIEW, Permissions::RUN_AUDITS], function(string $name) {
        $jobs = waitingJobs();
        expect(answered(Web::cp($name, AUDIT . 'run', json: ['site' => 'default']))['message'])->toBe('The audit has started.')
            ->and(waitingJobs())->toBe($jobs + 1)
            ->and(answered(Web::cp($name, AUDIT . 'run', json: ['site' => 'default']))['message'])->toBe('An audit is already running.')
            ->and(answered(Web::cp($name, AUDIT . 'progress?site=default', json: []))['isRunning'])->toBeTrue();
        Web::cp($name, AUDIT . 'stop', json: ['site' => 'default']);
        expect(answered(Web::cp($name, AUDIT . 'progress?site=default', json: []))['isRunning'])->toBeFalse();

        // Without a key there's nothing to measure with.
        expect(Web::cp($name, AUDIT . 'measure', json: ['site' => 'default'])->getStatusCode())->toBe(400);
        foreach (['run', 'stop', 'ignore', 'measure'] as $action) {
            expect(Web::cp($name, AUDIT . $action)->getStatusCode())->toBeIn([400, 405]);
        }
    });
    asUser([Permissions::VIEW_OVERVIEW], function(string $name) {
        foreach (['run', 'stop', 'ignore', 'measure'] as $action) {
            expect(Web::cp($name, AUDIT . $action, json: ['site' => 'default', 'id' => 1])->getStatusCode())->toBe(403, $action);
        }
    });
    asUser([Permissions::VIEW_REDIRECTS], function(string $name) {
        expect(Web::cp($name, AUDIT . 'export')->getStatusCode())->toBe(403)
            ->and(Web::cp($name, AUDIT . 'progress', json: [])->getStatusCode())->toBe(403);
    });
});

it('shows a page’s links in the SEO field, without pages the user can’t see', function() {
    auditedSite();
    $about = SeedProject::element('about');
    $launch = SeedProject::element('launch');
    Plugin::getInstance()->getLinks()->index($launch, ['https://test.example.test/about']);
    $links = static fn(string $name, int $id): array => answered(Web::cp($name, 'actions/quick-seo/analysis/links', json: ['elementId' => $id, 'siteId' => (int)$about->siteId]));
    asUser([...mayEditSection('qsPages'), ...mayEditSection('qsNews')], function(string $name) use ($about, $links) {
        $html = (string)$links($name, (int)$about->id)['html'];
        expect(html_entity_decode($html))->toContain('/gone-from-about')->toContain('404')->toContain('Spring launch')
            ->and(screenText($name, "content/entries/qsPages/$about->id"))->toContain('quick-seo/analysis/links');
    });
    asUser(mayEditSection('qsPages'), function(string $name) use ($about, $launch, $links) {
        expect($links($name, (int)$about->id)['html'])->not->toContain('Spring launch')
            ->and(Web::cp($name, 'actions/quick-seo/analysis/links', json: ['elementId' => (int)$launch->id, 'siteId' => (int)$about->siteId])->getStatusCode())->toBe(403);
    });
    Plugin::getInstance()->getLinks()->index($launch, []);
});

it('saves who gets alerts and about what', function() {
    asUser([Permissions::MANAGE_SETTINGS], fn(string $name) => lettingTheServerSave(function() use ($name) {
        $save = static fn(array $form): int => Web::cp($name, 'actions/quick-seo/settings/save', $form)->getStatusCode();
        $kinds = static fn(array $on): array => array_replace(array_fill_keys(Alerts::KINDS, ''), array_fill_keys($on, '1'));
        $row = static fn(string $path): mixed => ($value = (new Query())->select(['value'])->from('{{%projectconfig}}')->where(['path' => "plugins.quick-seo.settings.$path"])->scalar()) ? json_decode((string)$value, true) : null;
        try {
            expect(screenText($name, 'quick-seo/settings/alerts'))->toContain('Who gets alerts')->toContain('name="alertKinds[home]"');

            expect($save(['section' => 'alerts', 'settings' => ['alertEmails' => 'seo@example.test, web@example.test'], 'alertKinds' => $kinds([Alerts::HOME, Alerts::LINKS])]))->toBe(302)
                ->and($row('alertEmails'))->toBe('seo@example.test, web@example.test')
                ->and(array_map($row, ['mutedAlerts.0', 'mutedAlerts.1', 'mutedAlerts.2', 'mutedAlerts.3']))->toBe([Alerts::SITEMAP, Alerts::MISSING, Alerts::TRAFFIC, null]);
            // Another screen's settings don't change what's muted, and all can be on again.
            $save(['section' => 'audit', 'settings' => ['auditSchedule' => 'monthly']]);
            expect($row('mutedAlerts.0'))->toBe(Alerts::SITEMAP)->and($row('auditSchedule'))->toBe('monthly');
            $save(['section' => 'alerts', 'settings' => ['alertEmails' => ''], 'alertKinds' => $kinds(Alerts::KINDS)]);
            expect($row('mutedAlerts.0'))->toBeNull();

            $failed = screenText($name, 'quick-seo/settings/alerts', ['action' => 'quick-seo/settings/save', 'section' => 'alerts', 'settings' => ['alertEmails' => 'nobody', 'alertWebhook' => 'https://hooks.example.test/secret']]);
            expect($failed)->toContain('isn’t an email address')->toContain('Enter the name of an environment variable')
                ->and($row('alertEmails'))->toBe('');
        } finally {
            $save(['section' => 'audit', 'settings' => ['auditSchedule' => 'weekly', 'alertEmails' => '', 'alertWebhook' => '']]);
        }
    }));
});

it('sends a test alert only to what’s set up, and only for those who manage settings', function() {
    asUser([Permissions::MANAGE_SETTINGS], function(string $name) {
        $test = static fn(string $channel) => Web::cp($name, 'actions/quick-seo/settings/test-alert', json: ['channel' => $channel]);
        foreach (['email', 'webhook', 'nonsense'] as $channel) {
            expect($test($channel)->getStatusCode())->toBe(400)->and(answered($test($channel))['message'])->toBe('Nothing is set up to send it to.');
        }
        expect(Web::cp($name, 'actions/quick-seo/settings/test-alert?channel=email')->getStatusCode())->toBeIn([400, 405]);
    });
    asUser([Permissions::VIEW_OVERVIEW], function(string $name) {
        expect(Web::cp($name, 'actions/quick-seo/settings/test-alert', json: ['channel' => 'email'])->getStatusCode())->toBe(403);
    });
});

it('puts alerts and important findings first on the overview', function() {
    $site = SeedProject::siteId('default');
    Craft::$app->getUser()->setIdentity(savedUserWith('looker' . random_int(1000, 9999), 'accessCp', Permissions::VIEW_OVERVIEW));
    try {
        auditIssues()->replace($site, 1, ['broken-link'], [new Finding('broken-link', 'a', ['url' => 'https://test.example.test/x', 'status' => 404])]);
        foreach ([Alerts::HOME => ['by' => 'robots'], Alerts::MISSING => ['number' => 90, 'usual' => 3]] as $kind => $data) {
            Db::insert(Table::ALERTS, ['siteId' => $site, 'kind' => $kind, 'data' => json_encode($data)]);
        }
        $steps = array_column(overviewOf('steps'), null, 'title');
        expect($steps)->toHaveKey('The home page can’t be found in search')
            // They may not see the missing addresses.
            ->not->toHaveKey('Many people don’t find a page')
            ->and($steps['The audit has an important finding']['state'])->toBe('bad')
            ->and($steps['The audit has an important finding']['text'])->toBe('Links lead to pages that don’t exist');
    } finally {
        Craft::$app->getElements()->deleteElement(Craft::$app->getUser()->getIdentity(), true);
    }
});
