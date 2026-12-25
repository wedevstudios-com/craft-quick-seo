<?php

use GuzzleHttp\Psr7\Response;
use wedevstudios\quickseo\console\controllers\SchedulerController;
use wedevstudios\quickseo\events\AlertEvent;
use wedevstudios\quickseo\events\AuditEvent;
use wedevstudios\quickseo\events\DefineFileEvent;
use wedevstudios\quickseo\events\DefinePageEvent;
use wedevstudios\quickseo\events\DefineRedirectEvent;
use wedevstudios\quickseo\events\RedirectsEvent;
use wedevstudios\quickseo\events\RegisterSitemapPagesEvent;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\PublicHosts;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Alerts;
use wedevstudios\quickseo\services\Audits;
use wedevstudios\quickseo\services\Pages;
use wedevstudios\quickseo\services\Redirects;
use wedevstudios\quickseo\services\RootFiles;
use wedevstudios\quickseo\services\Sitemaps;
use wedevstudios\quickseo\tests\Support\FakeWeb;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\variables\QuickSeoVariable;
use yii\base\Event;

/** Listens to an event as a module does, for one test. */
function listen(string $class, string $event, callable $handler): void
{
    Event::on($class, $event, $handler);
}

afterEach(function() {
    foreach ([Pages::class => Pages::EVENT_DEFINE_PAGE, Sitemaps::class => Sitemaps::EVENT_REGISTER_PAGES, RootFiles::class => RootFiles::EVENT_DEFINE_FILE, Audits::class => Audits::EVENT_AFTER_AUDIT, Alerts::class => Alerts::EVENT_AFTER_ALERT] as $class => $event) {
        Event::off($class, $event);
    }
    Event::off(Redirects::class, Redirects::EVENT_DEFINE_REDIRECT);
    Event::off(Redirects::class, Redirects::EVENT_AFTER_CHANGE);
    PublicHosts::$resolver = null;
});

it('lets a module change what a page says, everywhere at once', function() {
    $calls = 0;
    listen(Pages::class, Pages::EVENT_DEFINE_PAGE, function(DefinePageEvent $event) use (&$calls) {
        $calls++;
        if ($event->element->slug === 'about') {
            $event->page = $event->page->with(['title' => 'New title', 'description' => 'From a module', 'schema' => [...$event->page->schema, ['@type' => 'Thing', 'name' => 'Extra']]]);
        }
    });
    $site = 'sites.' . siteOf()->uid . ':read';
    expect(pageOf('about')->description)->toBe('From a module')
        ->and(pageOf('about')->schema)->toContain(['@type' => 'Thing', 'name' => 'Extra'])
        // The structured data says the same.
        ->and(array_column(pageOf('about')->schema, 'name', '@type')['WebPage'])->toBe('New title')
        // What it made is cached with the page.
        ->and($calls)->toBe(1)
        ->and(gql('{ quickSeo(uri: "about") { description } }', [$site, 'sections.' . sectionUid('qsPages') . ':read', 'quickSeo:read'])['data']['quickSeo']['description'])->toBe('From a module')
        ->and(pageOf('team')->description)->not->toBe('From a module');
});

it('lists the pages of a module in the sitemap', function() {
    indexAll();
    later();
    listen(Sitemaps::class, Sitemaps::EVENT_REGISTER_PAGES, function(RegisterSitemapPagesEvent $event) {
        if ($event->site->handle === 'default') {
            $event->pages[] = ['path' => '/tools/calculator', 'lastmod' => new DateTimeImmutable('2026-05-04 12:00', new DateTimeZone('Europe/Berlin'))];
            $event->pages[] = ['path' => 'tools/map & route'];
        }
    });
    $xml = (string)Plugin::getInstance()->getSitemaps()->file(siteOf(), 'sitemap-default-pages-1');
    expect($xml)->toContain('<loc>https://test.example.test/tools/calculator</loc><lastmod>2026-05-04T10:00:00+00:00</lastmod>')
        ->toContain('<loc>https://test.example.test/tools/map%20&amp;%20route</loc></url>')
        ->and((string)Plugin::getInstance()->getSitemaps()->file(siteOf('qsUk'), 'sitemap-qsUk-pages-1'))->not->toContain('calculator');
});

it('lets a module change the files of a host, for visitors and GraphQL', function() {
    listen(RootFiles::class, RootFiles::EVENT_DEFINE_FILE, function(DefineFileEvent $event) {
        if ($event->file === 'robots.txt') {
            $event->text .= "# For {$event->site->handle}\n";
        }
    });
    onLiveSite();
    $file = Plugin::getInstance()->getRootFiles()->get(siteOf(), 'robots.txt');
    $query = '{ quickSeoFile(name: "robots.txt") { contentType content } }';
    $site = 'sites.' . siteOf()->uid . ':read';
    expect($file['text'])->toEndWith("# For default\n")
        ->and(gql($query, [$site, 'quickSeo:read']))->toBe(['data' => ['quickSeoFile' => ['contentType' => 'text/plain; charset=utf-8', 'content' => $file['text']]]])
        // Only what the schema may read.
        ->and(gql($query, ['quickSeo:read']))->toBe(['data' => ['quickSeoFile' => null]])
        ->and(json_encode(gql($query, [$site])))->not->toContain('User-agent');
});

it('gives GraphQL every file a host has, and no other', function() {
    indexAll();
    later();
    $site = 'sites.' . siteOf()->uid . ':read';
    Plugin::getInstance()->getSettings()->llmsTxt = true;
    $file = static fn(string $name): ?array => gql("{ quickSeoFile(name: \"$name\") { contentType content } }", [$site, 'quickSeo:read'])['data']['quickSeoFile'];
    expect($file('sitemap.xml')['content'])->toContain('sitemap-default-pages-1.xml')
        ->and($file('sitemap-default-pages-1.xml')['contentType'])->toBe('application/xml; charset=utf-8')
        ->and($file('sitemap-default-entries-qsPages-1.xml')['content'])->toContain('/about</loc>')
        ->and($file('llms.txt')['content'])->toBe(Plugin::getInstance()->getLlmsTxt()->text(siteOf()))->toStartWith('# ')
        ->and($file('ads.txt'))->toBeNull()
        ->and($file('../../.env'))->toBeNull()
        ->and($file('composer.json'))->toBeNull()
        ->and($file('sitemap-default-nothing-1.xml'))->toBeNull();
});

it('says who a site belongs to, in templates and GraphQL', function() {
    $site = siteOf();
    $before = Plugin::getInstance()->getIdentities()->get((int)$site->id);
    $identity = wedevstudios\quickseo\models\SiteIdentity::from(['type' => 'localBusiness', 'telephone' => '+44 20 7946 0000', 'locality' => 'Oldtown', 'openingHours' => [['days' => ['Monday'], 'opens' => '09:00', 'closes' => '17:00']], 'profiles' => ['https://example.com/us'], 'logo' => SeedProject::element('image')->id, 'verification' => ['google' => 'secret-code']]);
    try {
        Plugin::getInstance()->getIdentities()->save((int)$site->id, $identity);
        $shown = (new QuickSeoVariable())->identity();
        expect($shown->name)->toBe('Quick SEO Tests')
            ->and($shown->telephone)->toBe('+44 20 7946 0000')
            ->and((new QuickSeoVariable())->identity('qsDe')->telephone)->toBe('')
            ->and((new QuickSeoVariable())->identity('nowhere'))->toBeNull();

        $query = '{ quickSeoIdentity { type name telephone locality latitude openingHours { days opens closes } profiles logo { url alt } } }';
        $result = gql($query, ["sites.$site->uid:read", 'quickSeo:read'])['data']['quickSeoIdentity'];
        expect($result)->toMatchArray(['type' => 'localBusiness', 'name' => 'Quick SEO Tests', 'telephone' => '+44 20 7946 0000', 'locality' => 'Oldtown', 'latitude' => null, 'openingHours' => [['days' => ['Monday'], 'opens' => '09:00', 'closes' => '17:00']], 'profiles' => ['https://example.com/us']])
            ->and($result['logo']['url'])->toStartWith('http')
            ->and(gql($query, ['quickSeo:read']))->toBe(['data' => ['quickSeoIdentity' => null]]);
    } finally {
        Plugin::getInstance()->getIdentities()->save((int)$site->id, $before);
    }
});

it('lets a module decide where a missing address leads', function() {
    savedRule('/old', '/about');
    savedRule('/keep', '/team');
    $asked = [];
    listen(Redirects::class, Redirects::EVENT_DEFINE_REDIRECT, function(DefineRedirectEvent $event) use (&$asked) {
        $asked[] = [$event->path, $event->query, $event->statusCode];
        match ($event->path) {
            '/old' => $event->url = 'https://elsewhere.example.net/',
            '/legacy/7' => [$event->statusCode, $event->url] = [302, '/news'],
            '/gone' => $event->statusCode = 410,
            '/keep' => $event->statusCode = null,
            '/wrong' => [$event->statusCode, $event->url] = [200, '/news'],
            '/nowhere' => $event->statusCode = 301,
            default => null,
        };
    });
    expect(answerFor('/old'))->toBe([301, 'https://elsewhere.example.net/'])
        ->and(answerFor('/legacy/7', 'a=1'))->toBe([302, 'https://test.example.test/news'])
        ->and(answerFor('/gone'))->toBe([410, null])
        ->and(answerFor('/keep'))->toBeNull()
        ->and(answerFor('/wrong'))->toBeNull()
        ->and(answerFor('/nowhere'))->toBeNull()
        ->and(answerFor('/other'))->toBeNull()
        ->and($asked[1])->toBe(['/legacy/7', 'a=1', null]);
});

it('says when redirects changed', function() {
    $changes = [];
    listen(Redirects::class, Redirects::EVENT_AFTER_CHANGE, function(RedirectsEvent $event) use (&$changes) {
        $changes[] = array_map(static fn($redirect): string => "$redirect->source > $redirect->target", $event->redirects);
    });
    $rule = savedRule('/first', '/about');
    $rule->target = '/team';
    redirects()->save($rule);
    redirects()->setEnabled([$rule->id], false);
    redirects()->delete([$rule->id]);
    expect($changes)->toBe([['/first > /about'], ['/first > /about', '/first > /team'], ['/first > /team'], ['/first > /team']]);
});

it('says when an audit is done, and when something goes wrong', function() {
    onLiveSite();
    indexAll();
    PublicHosts::$resolver = static fn(string $host): array => ['93.184.215.14'];
    $done = $alerts = [];
    listen(Audits::class, Audits::EVENT_AFTER_AUDIT, function(AuditEvent $event) use (&$done) {
        $done[] = [$event->site->handle, $event->score, $event->auditId > 0];
    });
    listen(Alerts::class, Alerts::EVENT_AFTER_ALERT, function(AlertEvent $event) use (&$alerts) {
        $alerts[] = [$event->site->handle, $event->kind, $event->isOver, $event->title !== '' && $event->text !== '', str_contains($event->url, 'quick-seo')];
    });
    $web = Compat::$httpHandler = new FakeWeb();
    audits()->runNow(siteOf(), static fn() => null);
    expect($done)->toBe([['default', audits()->last(SeedProject::siteId('default'))['score'], true]])
        ->and($done[0][1])->toBeInt();

    // Without an address to send messages to, modules still hear of it.
    Plugin::getInstance()->getSettings()->alertEmails = '';
    look(Alerts::HOME);
    $web->answers['https://test.example.test/'] = new Response(500);
    look(Alerts::HOME);
    look(Alerts::HOME);
    unset($web->answers['https://test.example.test/']);
    look(Alerts::HOME);
    expect($alerts)->toBe([['default', 'home', false, true, true], ['default', 'home', true, true, true]]);
});

it('does single steps of the scheduled work from the console', function() {
    $steps = array_keys(Plugin::getInstance()->getScheduler()->steps());
    expect(array_keys(SchedulerController::ABOUT))->toBe($steps);
    $last = Plugin::getInstance()->getScheduler()->lastRun();
    [$code, $output] = command(SchedulerController::class, 'Run', ['notFound, activity']);
    expect($code)->toBe(0)->and($output)->toBe("notFound: 0\nactivity: 0\n")
        // The control panel still catches up with the rest.
        ->and(Plugin::getInstance()->getScheduler()->lastRun())->toBe($last)
        ->and(command(SchedulerController::class, 'Run', ['nothing'])[0])->not->toBe(0)
        ->and(command(SchedulerController::class, 'Steps')[1])->toContain('alerts');
});

it('works out a page in its site’s language, whatever the user’s is', function() {
    $words = [];
    listen(Pages::class, Pages::EVENT_DEFINE_PAGE, function(DefinePageEvent $event) use (&$words) {
        $words[$event->page->siteId] = Craft::t('quick-seo', 'Title');
    });
    Compat::withLanguage('nl', function() {
        pageOf('about');
        pageOf('about', SeedProject::SITE_DE);
    });

    expect($words)->toBe([SeedProject::siteId('default') => 'Title', SeedProject::siteId(SeedProject::SITE_DE) => 'Titel']);
});
