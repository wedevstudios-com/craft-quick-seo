<?php

use craft\db\Query;
use craft\helpers\Db;
use Psr\Http\Message\ResponseInterface;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\Web;

const REDIRECTS = 'actions/quick-seo/redirects/';

/** @return array<string, mixed> */
function answered(ResponseInterface $response): array
{
    return (array)json_decode((string)$response->getBody(), true);
}

/** @param array<string, mixed> $config */
function ruleInPlace(array $config): int
{
    $redirect = new Redirect($config + ['target' => '/about']);
    expect(Plugin::getInstance()->getRedirects()->save($redirect))->toBeTrue();

    return (int)$redirect->id;
}

/** Somebody who may change redirects on the German site only. */
function asGermanEditor(callable $test): void
{
    $name = 'de' . substr(md5(microtime()), 0, 8);
    $german = Craft::$app->getSites()->getSiteByHandle('qsDe');
    $user = savedUserWith($name, 'accessCp', 'accessPlugin-quick-seo', "editSite:$german->uid", Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS);
    try {
        $test($name, (int)$german->id);
    } finally {
        Craft::$app->getElements()->deleteElement($user, true);
    }
}

beforeEach(function() {
    $this->withoutTransaction();
    $this->lastRule = (int)(new Query())->from(Table::REDIRECTS)->max('[[id]]');
});

afterEach(function() {
    Db::delete(Table::REDIRECTS, ['>', 'id', $this->lastRule]);
    Db::delete(Table::NOT_FOUND);
});

it('makes and changes a redirect in the control panel', function() {
    asUser([Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS], function(string $name) {
        $new = answered(Web::cp($name, REDIRECTS . 'save', json: ['rule' => ['source' => '/from-the-form', 'target' => '/about', 'statusCode' => '302', 'siteId' => '', 'keepQuery' => '']]));
        $rule = Plugin::getInstance()->getRedirects()->list(['search' => 'from-the-form'])['rows'][0];
        expect($new['message'])->toBe('Redirect saved.')
            ->and([$rule->statusCode, $rule->siteId, $rule->keepQuery, $rule->origin])->toBe([302, null, false, 'manual']);

        $failed = Web::cp($name, REDIRECTS . 'save', json: ['rule' => ['source' => '/from-the-form', 'target' => 'javascript:alert(1)']]);
        expect($failed->getStatusCode())->toBe(400)
            ->and(answered($failed)['errors'])->toHaveKey('target');

        // What the plugin made is the user's own once it's changed.
        Db::update(Table::REDIRECTS, ['origin' => 'changed'], ['id' => $rule->id]);
        Web::cp($name, REDIRECTS . 'save', json: ['id' => $rule->id, 'rule' => ['source' => '/from-the-form', 'target' => '/about/team']]);
        expect(Plugin::getInstance()->getRedirects()->get($rule->id)->origin)->toBe('manual');

        $list = (string)Web::cp($name, 'quick-seo/redirects?search=from-the-form')->getBody();
        expect($list)->toContain('from-the-form')->toContain('Added by hand');
        expect((string)Web::cp($name, "quick-seo/redirects/$rule->id")->getBody())->toContain('from-the-form');
    });
});

it('switches and deletes several redirects', function() {
    asUser([Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS], function(string $name) {
        $ids = [ruleInPlace(['source' => '/s1']), ruleInPlace(['source' => '/s2'])];
        $state = static fn(): array => array_map(static fn(int $id): ?bool => Plugin::getInstance()->getRedirects()->get($id)?->enabled, $ids);
        expect(answered(Web::cp($name, REDIRECTS . 'set-enabled', json: ['ids' => $ids, 'enabled' => 0]))['message'])->toBe('2 redirects switched off.')
            ->and($state())->toBe([false, false]);
        Web::cp($name, REDIRECTS . 'set-enabled', json: ['ids' => [$ids[0]], 'enabled' => 1]);
        expect($state())->toBe([true, false]);
        Web::cp($name, REDIRECTS . 'delete', json: ['ids' => [$ids[0]]]);
        expect($state())->toBe([null, false])
            ->and(Web::cp($name, REDIRECTS . 'delete', json: ['ids' => [$ids[0]]])->getStatusCode())->toBe(404);
    });
});

it('changes nothing for people who may only look, or with a link', function() {
    $id = ruleInPlace(['source' => '/safe']);
    asUser([Permissions::VIEW_REDIRECTS], function(string $name) use ($id) {
        foreach (['save' => ['rule' => ['source' => '/x', 'target' => '/y']], 'delete' => ['ids' => [$id]], 'set-enabled' => ['ids' => [$id], 'enabled' => 0], 'ignore' => ['ids' => [1]], 'clear' => ['site' => '']] as $action => $data) {
            expect(Web::cp($name, REDIRECTS . $action, json: $data)->getStatusCode())->toBe(403, $action);
        }
        expect(Web::cp($name, "quick-seo/redirects/$id")->getStatusCode())->toBe(403)
            ->and((string)Web::cp($name, 'quick-seo/redirects')->getBody())->not->toContain('New redirect');
    });
    asUser([Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS], function(string $name) use ($id) {
        expect(Web::cp($name, REDIRECTS . "delete?ids[]=$id")->getStatusCode())->toBeIn([400, 405]);
    });
    expect(Plugin::getInstance()->getRedirects()->get($id)?->enabled)->toBeTrue();
});

it('keeps people to the sites they may edit', function() {
    $default = ruleInPlace(['source' => '/only-default', 'siteId' => SeedProject::siteId('default')]);
    $all = ruleInPlace(['source' => '/for-all', 'siteId' => null]);
    $german = ruleInPlace(['source' => '/nur-deutsch', 'siteId' => SeedProject::siteId('qsDe')]);
    $now = Db::prepareDateForDb(new DateTime());
    foreach (['default' => '/missing-default', 'qsDe' => '/fehlt'] as $site => $path) {
        Db::insert(Table::NOT_FOUND, ['siteId' => SeedProject::siteId($site), 'path' => $path, 'pathHash' => Addresses::hash($path), 'hits' => 1, 'lastHit' => $now, 'day' => gmdate('Y-m-d')]);
    }
    asGermanEditor(function(string $name, int $siteId) use ($default, $all, $german) {
        $list = (string)Web::cp($name, 'quick-seo/redirects')->getBody();
        $csv = (string)Web::cp($name, REDIRECTS . 'export?format=csv')->getBody();
        foreach ([$list, $csv] as $output) {
            expect($output)->toContain('nur-deutsch')->toContain('for-all')->not->toContain('only-default');
        }
        expect(Web::cp($name, "quick-seo/redirects/$default")->getStatusCode())->toBe(403)
            ->and(Web::cp($name, "quick-seo/redirects/$all")->getStatusCode())->toBe(403)
            ->and(Web::cp($name, "quick-seo/redirects/$german")->getStatusCode())->toBe(200);

        // Of what's sent, only the rules for their site change.
        Web::cp($name, REDIRECTS . 'delete', json: ['ids' => [$default, $all, $german]]);
        expect(Plugin::getInstance()->getRedirects()->several([$default, $all, $german]))->toHaveCount(2);

        // Another site can't be chosen, neither in the form nor with a full address.
        $save = static fn(array $rule): int => Web::cp($name, REDIRECTS . 'save', json: compact('rule'))->getStatusCode();
        expect($save(['source' => '/a', 'target' => '/b', 'siteId' => SeedProject::siteId('default')]))->toBe(400)
            ->and($save(['source' => '/a', 'target' => '/b', 'siteId' => '']))->toBe(400)
            ->and($save(['source' => 'https://uk.example.test/a', 'target' => '/b', 'siteId' => $siteId]))->toBe(400)
            ->and($save(['source' => '/a', 'target' => '/b', 'siteId' => $siteId]))->toBe(200);

        $missing = (string)Web::cp($name, 'quick-seo/redirects/not-found')->getBody();
        expect($missing)->toContain('fehlt')->not->toContain('missing-default');
        Web::cp($name, REDIRECTS . 'clear', json: ['site' => '']);
        expect((new Query())->select(['path'])->from(Table::NOT_FOUND)->column())->toBe(['/missing-default']);
    });
});

it('says what an address does, and what’s at a target', function() {
    ruleInPlace(['source' => '/t1', 'target' => '/t2']);
    ruleInPlace(['source' => '/t2', 'target' => '/about']);
    ruleInPlace(['source' => '/t3', 'statusCode' => 410]);
    asUser([Permissions::VIEW_REDIRECTS], function(string $name) {
        $test = static fn(string $address): array => answered(Web::cp($name, REDIRECTS . 'test?' . http_build_query(['address' => $address, 'site' => 'default', 'accept' => 'json']), json: []));
        $check = static fn(string $target): array => answered(Web::cp($name, REDIRECTS . 'check?' . http_build_query(['target' => $target]), json: []));
        $chain = $test('https://test.example.test/t1');
        expect($chain['text'])->toBe('Visitors go to https://test.example.test/about (301, for good).')
            ->and($chain['steps'])->toBe(['/t1 → /t2', '/t2 → /about'])
            ->and($test('/t3')['text'])->toContain('410')
            ->and($test('/about')['state'])->toBe('good')
            ->and($test('/nothing')['state'])->toBe('warn')
            ->and($test('https://elsewhere.example/')['state'])->toBe('info')
            ->and($check('/about'))->toBe(['state' => 'good', 'text' => '“About us” is live'])
            ->and($check('/t1')['text'])->toContain('https://test.example.test/about')
            ->and($check('/nothing')['state'])->toBe('warn')
            ->and($check('https://example.com/')['state'])->toBe('info')
            ->and($check('/news/*')['state'])->toBe('info');
    });
});

it('imports an uploaded file', function() {
    asUser([Permissions::VIEW_REDIRECTS, Permissions::MANAGE_REDIRECTS], function(string $name) {
        $upload = static function(string $content, array $fields = []) use ($name): array {
            $parts = [['name' => 'file', 'contents' => $content, 'filename' => 'redirects.csv']];
            foreach ($fields as $key => $value) {
                $parts[] = ['name' => $key, 'contents' => $value];
            }

            return answered(Web::upload($name, REDIRECTS . 'import', $parts));
        };
        $result = $upload("from,to\n/up-1,/about\n/up-2,javascript:alert(1)\n<script>,//x y\n", ['site' => 'qsDe']);
        expect($result['html'])->toContain('1 redirect added')->toContain('2 rows couldn’t be used')->not->toContain('<script>')
            ->and(Plugin::getInstance()->getRedirects()->list(['search' => 'up-1'])['rows'][0]->siteId)->toBe(SeedProject::siteId('qsDe'));
        expect(answered(Web::cp($name, REDIRECTS . 'import', json: []))['message'])->toBe('Choose a file first.');
    });
});

it('answers GraphQL for addresses without a page', function() {
    ruleInPlace(['source' => '/g1', 'target' => '/about', 'statusCode' => 308]);
    ruleInPlace(['source' => '/g2', 'statusCode' => 410]);
    $site = 'sites.' . Craft::$app->getSites()->getPrimarySite()->uid . ':read';
    $ask = static fn(string $uri, array $scope): array => gql("{ quickSeoRedirect(uri: \"$uri\") { statusCode url } }", $scope);
    expect($ask('g1?a=1', [$site, 'quickSeo:read']))->toBe(['data' => ['quickSeoRedirect' => ['statusCode' => 308, 'url' => 'https://test.example.test/about?a=1']]])
        ->and($ask('/g2', [$site, 'quickSeo:read']))->toBe(['data' => ['quickSeoRedirect' => ['statusCode' => 410, 'url' => null]]])
        ->and($ask('/g3', [$site, 'quickSeo:read']))->toBe(['data' => ['quickSeoRedirect' => null]])
        // Without the site, or the component, there's nothing to see.
        ->and($ask('/g1', ['quickSeo:read']))->toBe(['data' => ['quickSeoRedirect' => null]])
        ->and(json_encode($ask('/g1', [$site])))->not->toContain('308');
});
