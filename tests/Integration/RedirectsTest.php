<?php

use craft\db\Query;
use craft\helpers\Db;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Redirects;
use wedevstudios\quickseo\tests\Support\CraftApp;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\Web;

function redirects(): Redirects
{
    return Plugin::getInstance()->getRedirects();
}

/** @param array<string, mixed> $config */
function newRule(string $source, ?string $target, array $config = []): Redirect
{
    $redirect = new Redirect($config + ['source' => $source, 'target' => $target, 'siteId' => SeedProject::siteId('default')]);
    if ($target === null && !isset($config['statusCode'])) {
        $redirect->statusCode = 410;
    }

    return $redirect;
}

/** @param array<string, mixed> $config */
function savedRule(string $source, ?string $target, array $config = []): Redirect
{
    $redirect = newRule($source, $target, $config);
    expect(redirects()->save($redirect))->toBeTrue(json_encode($redirect->getErrors()));

    return $redirect;
}

/** @return array{int, ?string}|null What a visitor of an address gets */
function answerFor(string $path, string $query = '', string $site = 'default'): ?array
{
    $answer = redirects()->resolve(Craft::$app->getSites()->getSiteByHandle($site), $path, $query);

    return $answer !== null ? [$answer['status'], $answer['url']] : null;
}

/** @return array<string, string[]> What's wrong with a rule */
function problemsOf(Redirect $redirect): array
{
    expect(redirects()->save($redirect))->toBeFalse();

    return $redirect->getErrors();
}

beforeEach(function() {
    // What the seed project left when it renamed pages.
    Db::delete(Table::REDIRECTS);
});

it('follows a rule for one address on its own site', function(string $site, string $base) {
    savedRule('/old', '/about', ['siteId' => SeedProject::siteId($site)]);
    expect(answerFor('/old', '', $site))->toBe([301, "{$base}about"])
        // However it's written.
        ->and(answerFor('/OLD/', '', $site))->toBe([301, "{$base}about"])
        ->and(answerFor('/older', '', $site))->toBeNull()
        ->and(answerFor('/old/page', '', $site))->toBeNull();
    foreach (array_diff(['default', 'qsDe', 'qsUk'], [$site]) as $other) {
        expect(answerFor('/old', '', $other))->toBeNull();
    }
})->with([
    ['default', 'https://test.example.test/'],
    ['qsDe', 'https://test.example.test/de/'],
    ['qsUk', 'https://uk.example.test/'],
]);

it('answers with every status, on one site or all of them', function(int $status) {
    $isGone = in_array($status, Redirect::GONE, true);
    foreach (['exact' => '/old', 'prefix' => '/shop/*', 'regex' => '^/item-(\d+)$'] as $type => $source) {
        savedRule($source, $isGone ? null : '/about', ['matchType' => $type, 'statusCode' => $status, 'siteId' => null]);
    }
    foreach (['default' => 'https://test.example.test/about', 'qsDe' => 'https://test.example.test/de/about', 'qsUk' => 'https://uk.example.test/about'] as $site => $url) {
        foreach (['/old', '/shop/bikes', '/item-12'] as $path) {
            expect(answerFor($path, '', $site))->toBe([$status, $isGone ? null : $url]);
        }
    }
})->with(Redirect::STATUSES);

it('matches prefixes, and carries over the rest', function() {
    savedRule('/blog/*', '/news/*');
    savedRule('/blog/tech/*', '/about');
    savedRule('/promo-*', 'https://shop.example.com/sale?from=*');
    expect(answerFor('/blog/2024/first ride'))->toBe([301, 'https://test.example.test/news/2024/first%20ride'])
        ->and(answerFor('/blog'))->toBe([301, 'https://test.example.test/news'])
        ->and(answerFor('/Blog/A'))->toBe([301, 'https://test.example.test/news/A'])
        ->and(answerFor('/blogs'))->toBeNull()
        // The longer one is more specific.
        ->and(answerFor('/blog/tech/gears'))->toBe([301, 'https://test.example.test/about'])
        ->and(answerFor('/promo-a&b=c'))->toBe([301, 'https://shop.example.com/sale?from=a%26b%3Dc'])
        ->and(answerFor('/promo'))->toBeNull();
});

it('takes an address with and without a slash at the end for the same in patterns too', function() {
    savedRule('^/blog/(.*)$', '/news/$1', ['matchType' => 'regex']);
    savedRule('^/shop/$', '/products', ['matchType' => 'regex']);
    savedRule('^/tag/(\w+)/\?page=(\d)$', '/topics/$1?p=$2', ['matchType' => 'regex']);
    expect(answerFor('/blog/'))->toBe([301, 'https://test.example.test/news'])
        ->and(answerFor('/blog'))->toBe([301, 'https://test.example.test/news'])
        ->and(answerFor('/blog/spring/'))->toBe([301, 'https://test.example.test/news/spring'])
        ->and(answerFor('/shop'))->toBe([301, 'https://test.example.test/products'])
        ->and(answerFor('/shop/bells'))->toBeNull()
        ->and(answerFor('/tag/bells/', 'page=2'))->toBe([301, 'https://test.example.test/topics/bells?p=2']);
});

it('matches patterns, and puts their groups into the target', function() {
    savedRule('^/(\d{4})/(\d{2})/(.+)$', '/news/$3?year=$1', ['matchType' => 'regex']);
    savedRule('^/index\.php\?page=(\w+)$', '/$1', ['matchType' => 'regex']);
    expect(answerFor('/2024/05/spring-launch'))->toBe([301, 'https://test.example.test/news/spring-launch?year=2024'])
        ->and(answerFor('/2024/5/spring-launch'))->toBeNull()
        ->and(answerFor('/index.php', 'page=about'))->toBe([301, 'https://test.example.test/about'])
        ->and(answerFor('/index.php'))->toBeNull();
});

it('never leads to a host from the visitor’s address', function(string $path) {
    savedRule('/out/*', '/*');
    savedRule('^/go(.*)$', '/$1', ['matchType' => 'regex']);
    expect((string)answerFor($path)[1])->toStartWith('https://test.example.test/')
        ->not->toContain("\r")->not->toContain("\n");
})->with(['/out//evil.example', '/out/\\evil.example', '/go//evil.example', '/out/https://evil.example', "/go/a\r\nSet-Cookie: a=b"]);

it('tries the most specific rule first', function() {
    savedRule('/old/*', '/prefix', ['siteId' => null]);
    savedRule('^/old/', '/pattern', ['matchType' => 'regex', 'siteId' => null, 'priority' => 5]);
    expect(answerFor('/old/page')[1])->toEndWith('/pattern');
    savedRule('/old/page', '/all', ['siteId' => null]);
    expect(answerFor('/old/page')[1])->toEndWith('/all');
    savedRule('/old/page', '/own');
    expect(answerFor('/old/page')[1])->toEndWith('/own')
        ->and(answerFor('/old/page', '', 'qsDe')[1])->toEndWith('/all');
    savedRule('/old/page?id=7', '/seven');
    expect(answerFor('/old/page', 'id=7')[1])->toEndWith('/seven')
        ->and(answerFor('/old/page', 'id=8')[1])->toEndWith('/own?id=8');
});

it('passes the query string on, unless the rule says otherwise', function() {
    savedRule('/a', '/about?tab=1#people');
    savedRule('/b', '/about', ['keepQuery' => false]);
    savedRule('/c?id=1', '/about');
    expect(answerFor('/a', 'utm_source=mail&x=1')[1])->toBe('https://test.example.test/about?tab=1&utm_source=mail&x=1#people')
        ->and(answerFor('/b', 'x=1')[1])->toBe('https://test.example.test/about')
        ->and(answerFor('/c', 'id=1')[1])->toBe('https://test.example.test/about')
        // Tracking parameters don't get in the way.
        ->and(answerFor('/c', 'utm_source=mail&id=1')[1])->toBe('https://test.example.test/about');
});

it('sends visitors through a chain in one step', function() {
    savedRule('/one', '/two');
    savedRule('/two', '/three');
    savedRule('/three', '/about');
    expect(answerFor('/one'))->toBe([301, 'https://test.example.test/about']);
    // For good only when every step is.
    savedRule('/zero', '/temporary');
    savedRule('/temporary', '/one', ['statusCode' => 302]);
    expect(answerFor('/zero'))->toBe([302, 'https://test.example.test/about']);
    savedRule('/first', '/last');
    savedRule('/last', null);
    expect(answerFor('/first'))->toBe([410, null]);
});

it('follows chains across sites, and stops where a page is', function() {
    savedRule('/uk', 'https://uk.example.test/old');
    savedRule('/old', '/about', ['siteId' => SeedProject::siteId('qsUk')]);
    expect(answerFor('/uk')[1])->toBe('https://uk.example.test/about');
    // The page is there, so a rule for its address doesn't count.
    savedRule('/about', '/elsewhere');
    savedRule('/people', '/about');
    expect(answerFor('/people')[1])->toBe('https://test.example.test/about');
});

it('gives no answer when rules go round in circles', function() {
    $insert = static fn(string $source, string $target, string $type = 'exact') => Db::insert(Table::REDIRECTS, Redirects::columns(newRule($source, $target, ['matchType' => $type])));
    $insert('/a', '/b');
    $insert('/b', '/c');
    $insert('/c', '/a');
    $insert('/loop/*', '/loop/more/*', 'prefix');
    $insert('/x/*', '/y/*', 'prefix');
    $insert('/y/*', '/x/*', 'prefix');
    expect(answerFor('/a'))->toBeNull()
        ->and(answerFor('/b'))->toBeNull()
        ->and(answerFor('/loop/a'))->toBeNull()
        ->and(answerFor('/x/page'))->toBeNull();
    for ($i = 0; $i < 12; $i++) {
        $insert("/step-$i", '/step-' . ($i + 1));
    }
    expect(answerFor('/step-0'))->toBeNull()
        ->and(answerFor('/step-4')[1])->toEndWith('/step-12');
});

it('lets a rule for a folder lead into the folder', function() {
    savedRule('/docs/*', '/docs/start');
    expect(answerFor('/docs/old/page')[1])->toBe('https://test.example.test/docs/start')
        ->and(answerFor('/docs/start'))->toBeNull();
});

it('refuses rules that can’t work', function() {
    savedRule('/a', '/b');
    savedRule('/b', '/c');
    expect(problemsOf(newRule('/a', '/other')))->toHaveKey('source')
        ->and(problemsOf(newRule('/A/', '/other')))->toHaveKey('source')
        ->and(problemsOf(newRule('/c', '/a'))['target'][0])->toContain('/c → /a → /b → /c')
        ->and(problemsOf(newRule('/d', '/D/')))->toHaveKey('target')
        ->and(problemsOf(newRule('/x/*', '/x/y/*')))->toHaveKey('target')
        ->and(problemsOf(newRule('', '/b')))->toHaveKey('source')
        ->and(problemsOf(newRule('/e', '', ['statusCode' => 301])))->toHaveKey('target')
        ->and(problemsOf(newRule('https://elsewhere.example/a', '/b')))->toHaveKey('source')
        ->and(problemsOf(newRule('/f', 'javascript:alert(1)')))->toHaveKey('target')
        ->and(problemsOf(newRule('/g/*', 'https://*')))->toHaveKey('target')
        ->and(problemsOf(newRule('^/(.*)$', 'https://$1/', ['matchType' => 'regex'])))->toHaveKey('target')
        ->and(problemsOf(newRule('^/(', '/b', ['matchType' => 'regex'])))->toHaveKey('source')
        ->and(problemsOf(newRule('^/(a+)+$', '/b', ['matchType' => 'regex'])))->toHaveKey('source')
        ->and(problemsOf(newRule('/h', '/b', ['statusCode' => 418])))->toHaveKey('statusCode');
});

it('understands addresses however they’re typed', function() {
    $uk = savedRule('https://uk.example.test/Old Page/?b=2&a=1&utm_source=x', 'https://uk.example.test/about');
    expect($uk->siteId)->toBe(SeedProject::siteId('qsUk'))
        ->and($uk->source)->toBe('/Old Page?a=1&b=2')
        ->and($uk->target)->toBe('/about')
        ->and(savedRule('/other-site', '//example.com/a')->target)->toBe('https://example.com/a')
        ->and(savedRule('gone-page/', null)->source)->toBe('/gone-page')
        ->and(savedRule('/shop/*', 'about')->matchType)->toBe('prefix')
        ->and(savedRule('/Straße/ü', '/about')->source)->toBe('/Straße/ü')
        ->and(answerFor('/straße/Ü')[1])->toBe('https://test.example.test/about');
});

it('lists, switches and deletes rules', function() {
    $a = savedRule('/a-shop', '/about');
    $b = savedRule('/b', '/shop', ['statusCode' => 302, 'siteId' => null]);
    $c = savedRule('/c', null, ['siteId' => SeedProject::siteId('qsUk')]);
    $found = static fn(array $criteria): array => array_column(redirects()->list($criteria)['rows'], 'id');
    expect($found([]))->toBe([$c->id, $b->id, $a->id])
        ->and($found(['search' => 'SHOP']))->toBe([$b->id, $a->id])
        ->and($found(['status' => 410]))->toBe([$c->id])
        ->and($found(['siteId' => SeedProject::siteId('default')]))->toBe([$b->id, $a->id])
        ->and($found(['siteIds' => [SeedProject::siteId('qsUk')]]))->toBe([$c->id, $b->id])
        ->and($found(['origin' => 'changed']))->toBe([]);
    redirects()->setEnabled([$a->id], false);
    expect(answerFor('/a-shop'))->toBeNull();
    redirects()->setEnabled([$a->id], true);
    expect(answerFor('/a-shop'))->not->toBeNull();
    redirects()->delete([$a->id, $b->id]);
    expect($found([]))->toBe([$c->id]);
});

it('forgets cached patterns when they change', function() {
    $rule = savedRule('/shop/*', '/about');
    expect(answerFor('/shop/a'))->not->toBeNull();
    $rule->target = '/team';
    redirects()->save($rule);
    expect(answerFor('/shop/a')[1])->toEndWith('/team');
    redirects()->delete([$rule->id]);
    expect(answerFor('/shop/a'))->toBeNull();
});

it('answers requests over HTTP and counts them', function() {
    $this->withoutTransaction();
    $ids = [];
    try {
        $ids[] = savedRule('/old-shop', '/about')->id;
        $ids[] = savedRule('/old/*', 'https://shop.example.com/*', ['statusCode' => 307])->id;
        $ids[] = savedRule('/finished', null)->id;
        $ids[] = savedRule('/forbidden', null, ['statusCode' => 451, 'siteId' => null])->id;
        $ids[] = savedRule('/alt', '/ueber-uns', ['siteId' => SeedProject::siteId('qsDe')])->id;

        $shop = Web::get('https://test.example.test/old-shop?ref=a');
        expect($shop->getStatusCode())->toBe(301)
            ->and($shop->getHeaderLine('Location'))->toBe('https://test.example.test/about?ref=a')
            ->and($shop->getHeaderLine('Cache-Control'))->toContain('no-cache')
            ->and($shop->hasHeader('Set-Cookie'))->toBeFalse();
        $old = Web::get('https://test.example.test/old/bikes/a%20b');
        expect([$old->getStatusCode(), $old->getHeaderLine('Location')])->toBe([307, 'https://shop.example.com/bikes/a%20b'])
            ->and(Web::get('https://test.example.test/old-shop', method: 'HEAD')->getStatusCode())->toBe(301)
            // Forms aren't sent on.
            ->and(Web::get('https://test.example.test/old-shop', method: 'POST')->getStatusCode())->toBe(404);
        $gone = Web::get('https://test.example.test/finished');
        expect($gone->getStatusCode())->toBe(410)
            ->and((string)$gone->getBody())->not->toBe('')
            ->and($gone->getHeaderLine('Content-Type'))->toContain('text/html')
            ->and(Web::get('https://uk.example.test/forbidden')->getStatusCode())->toBe(451)
            ->and(Web::get('https://test.example.test/de/alt')->getHeaderLine('Location'))->toBe('https://test.example.test/de/ueber-uns')
            ->and(Web::get('https://test.example.test/alt')->getStatusCode())->toBe(404)
            ->and(Web::get('https://test.example.test/about')->getStatusCode())->toBe(200);

        $hits = (new Query())->select(['hits'])->from(Table::REDIRECTS)->where(['id' => $ids])->orderBy(['id' => SORT_ASC])->column();
        expect(array_map(intval(...), $hits))->toBe([2, 1, 1, 1, 1])
            ->and(redirects()->get($ids[0])->lastHit->getTimestamp())->toBeGreaterThan(time() - 60);
    } finally {
        redirects()->delete($ids);
        Db::delete(Table::NOT_FOUND);
    }
});

it('replaces a page only when the rule says so', function() {
    $this->withoutTransaction();
    $ids = [];
    try {
        $rule = savedRule('/about/team', '/about');
        $ids[] = $rule->id;
        expect(Web::get('https://test.example.test/about/team')->getStatusCode())->toBe(200);
        $rule->early = true;
        redirects()->save($rule);
        $team = Web::get('https://test.example.test/about/team');
        expect([$team->getStatusCode(), $team->getHeaderLine('Location')])->toBe([301, 'https://test.example.test/about'])
            ->and(Web::get('https://test.example.test/de/about/team')->getStatusCode())->not->toBe(301)
            ->and(Web::get('https://test.example.test/robots.txt')->getStatusCode())->toBe(200);
        // Nobody can lock themselves out of the control panel.
        $ids[] = savedRule('/admin/*', '/about', ['early' => true, 'siteId' => null])->id;
        expect(Web::get('https://test.example.test/admin/login')->getStatusCode())->toBe(200);
        $rule->target = null;
        $rule->statusCode = 410;
        redirects()->save($rule);
        expect(Web::get('https://test.example.test/about/team')->getStatusCode())->toBe(410);
    } finally {
        redirects()->delete($ids);
    }
    expect(Web::get('https://test.example.test/about/team')->getStatusCode())->toBe(200);
});

it('costs a page that’s there no query', function() {
    $this->withoutTransaction();
    $about = 'https://test.example.test/about/team';
    $browser = ['User-Agent' => 'Mozilla/5.0 (Macintosh) Safari/605'];
    $ours = static fn(array $queries): array => array_values(array_filter($queries, static fn(string $sql): bool => (bool)preg_match('/quickseo_(redirects|notfound)/', $sql)));
    $ids = [];
    try {
        for ($i = 0; $i < 20; $i++) {
            $ids[] = savedRule("/folder-$i/*", '/about', ['early' => $i < 5])->id;
            $ids[] = savedRule("/old-$i", '/about')->id;
        }
        // The first request after a change reads the short list of rules that replace pages.
        Web::get($about, environment: 'visitors');
        $queries = Web::queries($about, $browser);
        expect($queries)->not->toBe([])
            ->and($ours($queries))->toBe([]);
        // An address without a page: one query to find the rule, one to see whether it goes on from there, and one to
        // count the visit.
        Web::get('https://test.example.test/old-2', $browser, 'visitors');
        expect($ours(Web::queries('https://test.example.test/old-3', $browser)))->toHaveCount(3);
        // Without a rule, a few to note it.
        Web::get('https://test.example.test/nothing', $browser, 'visitors');
        expect($ours(Web::queries('https://test.example.test/nothing-here', $browser)))->toHaveCount(4);
    } finally {
        redirects()->delete($ids);
        Db::delete(Table::NOT_FOUND);
    }
});

it('shows gone pages with the site’s own template', function() {
    $this->withoutTransaction();
    $folder = CraftApp::isCraft6() ? Craft::$app->getPath()->getSiteTemplatesPath() . '/errors' : Craft::$app->getPath()->getSiteTemplatesPath();
    $made = !is_dir($folder) && mkdir($folder);
    $ids = [savedRule('/finished', null)->id];
    $body = static function(): array {
        $response = Web::get('https://test.example.test/finished', environment: 'visitors');

        return [$response->getStatusCode(), trim((string)$response->getBody())];
    };
    try {
        file_put_contents("$folder/404.twig", 'Not here. {{ siteName }}');
        expect($body())->toBe([410, 'Not here. ' . Craft::$app->getSites()->getPrimarySite()->name])
            ->and(Web::get('https://test.example.test/nothing', environment: 'visitors')->getStatusCode())->toBe(404);
        file_put_contents("$folder/410.twig", 'Gone for good.');
        expect($body())->toBe([410, 'Gone for good.']);
    } finally {
        redirects()->delete($ids);
        foreach (['404', '410'] as $name) {
            is_file("$folder/$name.twig") && unlink("$folder/$name.twig");
        }
        $made && rmdir($folder);
        Db::delete(Table::NOT_FOUND);
    }
});
