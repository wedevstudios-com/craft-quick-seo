<?php

use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\models\GqlSchema;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\AiTraffic;
use wedevstudios\quickseo\services\LlmsTxt;
use wedevstudios\quickseo\tests\Support\CraftApp;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\Web;

const GPT_BOT = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.3; +https://openai.com/gptbot)';

function llms(string $site = 'default'): ?string
{
    return Plugin::getInstance()->getLlmsTxt()->text(siteOf($site));
}

function aiTraffic(): AiTraffic
{
    return Plugin::getInstance()->getAiTraffic();
}

/** @return array<int, array<string, mixed>> */
function aiRows(): array
{
    return (new Query())->from(Table::AI_TRAFFIC)->orderBy(['id' => SORT_ASC])->all();
}

/**
 * Runs something while the test web server has other settings of the plugin.
 *
 * @param array<string, mixed> $settings
 */
function withSettings(array $settings, callable $test): void
{
    $config = Craft::$app->getProjectConfig();
    foreach ($settings as $name => $value) {
        $config->set("plugins.quick-seo.settings.$name", $value);
    }
    try {
        $test();
    } finally {
        foreach (array_keys($settings) as $name) {
            $config->remove("plugins.quick-seo.settings.$name");
        }
        $config->saveModifiedConfigData();
    }
}

function markdownOf(string $path, array $headers = []): Psr\Http\Message\ResponseInterface
{
    return Web::get("https://test.example.test/$path", $headers + ['Accept' => 'text/markdown']);
}

afterEach(function() {
    $fresh = new Settings();
    foreach (['llmsTxt', 'markdownViews', 'apiCatalog', 'aiTraffic', 'sitemap'] as $name) {
        Plugin::getInstance()->getSettings()->$name = $fresh->$name;
    }
});

describe('llms.txt', function() {
    beforeEach(function() {
        Plugin::getInstance()->getSettings()->llmsTxt = true;
        indexAll();
    });

    it('lists a site’s pages by section', function() {
        $text = llms();

        expect($text)->toStartWith("# Quick SEO Tests\n")
            ->toContain("\n## Pages\n\n- [")
            ->toContain('](https://test.example.test/about/team)')
            ->toContain('](https://test.example.test/news/spring-launch)')
            ->toContain("\n## Optional\n\n- [All pages](https://test.example.test/sitemap.xml)\n")
            ->toContain('](https://test.example.test/de/llms.txt)')
            ->not->toContain('uk.example.test')
            ->and(strpos($text, '](https://test.example.test/)'))->toBeLessThan(strpos($text, '](https://test.example.test/about'))
            ->and(llms('qsDe'))->toContain('](https://test.example.test/de/ueber-uns')->toContain('](https://test.example.test/llms.txt)')
            ->and(llms('qsUk'))->not->toContain('llms.txt');
    });

    it('has the same pages as the sitemap, and no others', function() {
        foreach (['default', 'qsUk'] as $site) {
            preg_match_all('/^- \[.*?\]\((.*?)\)(:|$)/m', llms($site), $match);
            $listed = array_filter($match[1], static fn(string $url): bool => !preg_match('/(llms\.txt|\.xml)$/', $url));
            $expected = array_filter(listedUrls($site), static fn(string $url): bool => !str_contains($url, '/de/'));
            expect(array_diff($listed, $expected))->toBe([])->and($listed)->not->toBe([]);
        }
    });

    it('leaves out what isn’t for everyone', function(callable $change) {
        $entry = SeedProject::save(SeedProject::newEntry('qsNews', 'qsArticle', 'Secret plans', 'secret-plans'));
        indexAll();
        expect(llms())->toContain('Secret plans');
        $change($entry);
        later();
        // Even when the index hasn't caught up.
        expect(llms())->not->toContain('Secret plans');
        indexAll();
        expect(llms())->not->toContain('Secret plans');
    })->with([
        'disabled' => [function(Entry $entry) {
            $entry->enabled = false;
            SeedProject::save($entry);
        }],
        'disabled on this site' => [function(Entry $entry) {
            $entry->setEnabledForSite(false);
            SeedProject::save($entry, false);
        }],
        'not yet live' => [function(Entry $entry) {
            $entry->postDate = new DateTime('+1 day');
            SeedProject::save($entry);
        }],
        'expired' => [function(Entry $entry) {
            $entry->expiryDate = new DateTime('-1 day');
            SeedProject::save($entry);
        }],
        'deleted' => [fn(Entry $entry) => Craft::$app->getElements()->deleteElement($entry)],
        'kept out of search' => [function(Entry $entry) {
            $entry->setFieldValue('qsSeo', ['noindex' => true]);
            SeedProject::save($entry);
        }],
        'a copy of another page' => [function(Entry $entry) {
            $entry->setFieldValue('qsSeo', ['canonical' => 'https://elsewhere.test/']);
            SeedProject::save($entry);
        }],
    ]);

    it('never lists a draft', function() {
        $entry = SeedProject::element('team');
        Craft::$app->getDrafts()->createDraft($entry, null, 'Draft', null, ['title' => 'Draft team']);
        SeedProject::save(SeedProject::newEntry('qsNews', 'qsArticle', 'Unsaved', 'unsaved'));
        indexAll();
        expect(llms())->not->toContain('Draft team');
    });

    it('changes when a page does', function() {
        expect(llms())->not->toContain('Fresh news');
        $entry = SeedProject::save(SeedProject::newEntry('qsNews', 'qsArticle', 'Fresh news [now]', 'fresh-news'));
        afterSaving($entry);
        later();
        expect(llms())->toContain('- [Fresh news \\[now\\]](https://test.example.test/news/fresh-news)');
    });

    it('stays within its size', function() {
        $site = SeedProject::siteId('default');
        $source = (string)(new Query())->select(['source'])->from(Table::PAGES)->where(['siteId' => $site, 'uri' => 'news/spring-launch'])->scalar();
        Db::update(Table::PAGES, ['description' => str_repeat('Long words here. ', 50), 'descriptionSource' => 'field'], ['source' => $source], [], false);
        later();

        expect(strlen(llms()))->toBeLessThanOrEqual(LlmsTxt::MAX_BYTES)
            ->and(llms())->toMatch('/: Long words.{100,190}\.\n/')
            ->and(array_sum(array_map(count(...), sitemaps()->newest(siteOf(), 1, 500))))->toBeLessThanOrEqual(8)
            ->and(array_sum(array_map(count(...), sitemaps()->newest(siteOf(), 100, 3))))->toBe(3);
    });

    it('isn’t there unless somebody wants it', function() {
        Plugin::getInstance()->getSettings()->llmsTxt = false;
        expect(llms())->toBeNull();
    });
});

it('serves llms.txt for people who look for it, not for search results', function() {
    $this->withoutTransaction();
    indexAll();
    expect(Web::get('https://test.example.test/llms.txt')->getStatusCode())->toBe(404);
    withSettings(['llmsTxt' => true], function() {
        $response = Web::get('https://test.example.test/llms.txt');
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getHeaderLine('X-Robots-Tag'))->toBe('noindex')
            ->and($response->getHeaderLine('Content-Type'))->toBe('text/markdown; charset=utf-8')
            ->and((string)$response->getBody())->toStartWith('# Quick SEO Tests')
            ->and((string)Web::get('https://test.example.test/de/llms.txt')->getBody())->toContain('/de/ueber-uns');
    });
});

it('gives a page as Markdown to whoever asks for it that way', function() {
    $this->withoutTransaction();
    $html = Web::get('https://test.example.test/about', ['Accept' => 'text/markdown']);
    expect($html->getHeaderLine('Content-Type'))->toContain('text/html')
        ->and($html->getHeaderLine('Vary'))->not->toContain('Accept')
        ->and((string)$html->getBody())->not->toContain('text/markdown');

    withSettings(['markdownViews' => true], function() {
        $response = markdownOf('about');
        $text = (string)$response->getBody();
        expect($response->getStatusCode())->toBe(200)
            ->and($response->getHeaderLine('Content-Type'))->toBe('text/markdown; charset=utf-8')
            ->and($response->getHeaderLine('Vary'))->toContain('Accept')
            ->and($response->getHeaderLine('Cache-Control'))->toContain('private')->toContain('no-store')
            ->and($response->getHeaderLine('Link'))->toContain('<https://test.example.test/about>; rel="canonical"')
            ->and($text)->toStartWith("---\ntitle: \"About us – Quick SEO Tests\"\n")
            ->toContain("url: \"https://test.example.test/about\"\nlanguage: \"en-US\"\n---\n\n# About us\n")
            ->not->toContain('<');

        // Everyone else gets the page, which says that there's another version.
        foreach (['text/html,*/*;q=0.8', '*/*'] as $accept) {
            $response = Web::get('https://test.example.test/about', ['Accept' => $accept]);
            expect($response->getHeaderLine('Content-Type'))->toContain('text/html')
                ->and($response->getHeaderLine('Vary'))->toContain('Accept')
                ->and((string)$response->getBody())->toContain('<link rel="alternate" type="text/markdown" href="https://test.example.test/about">');
        }
        expect((string)markdownOf('de/ueber-uns')->getBody())->toContain('language: "de-DE"');
    });
});

it('never gives away more as Markdown than the page does', function() {
    $this->withoutTransaction();
    $entries = [];
    try {
        withSettings(['markdownViews' => true], function() use (&$entries) {
            $isMarkdown = static fn(string $path, array $headers = []): bool => str_contains(markdownOf($path, $headers)->getHeaderLine('Content-Type'), 'markdown');
            $make = static function(string $slug, array $seo = []) use (&$entries): Entry {
                $entry = SeedProject::newEntry('qsNews', 'qsArticle', "Test $slug", $slug, $seo !== [] ? ['qsSeo' => $seo] : []);

                return $entries[] = SeedProject::save($entry);
            };
            $entry = $make('open');
            expect($isMarkdown('news/open'))->toBeTrue();

            // In a preview, and with any token.
            $draft = Craft::$app->getDrafts()->createDraft($entry, null, 'Draft', null, ['title' => 'Draft words']);
            $route = [CraftApp::isCraft6() ? \CraftCms\Cms\Http\Routing\ActionRoute::uriForSegments(['preview', 'preview'], false) : 'preview/preview', ['elementType' => Entry::class, 'canonicalId' => $entry->id, 'siteId' => $entry->siteId, 'draftId' => $draft->draftId, 'revisionId' => null, 'userId' => null]];
            $token = Craft::$app->getTokens()->createToken($route);
            $param = Craft::$app->getConfig()->getGeneral()->tokenParam;
            expect((string)markdownOf("news/open?$param=$token")->getBody())->toContain('Draft words')
                ->and($isMarkdown("news/open?$param=$token"))->toBeFalse()
                ->and($isMarkdown('news/open'))->toBeTrue()
                ->and((string)markdownOf('news/open')->getBody())->not->toContain('Draft words');

            // Where the template wants a password, it's asked for.
            $make('members-only');
            $response = markdownOf('news/members-only');
            expect($response->getStatusCode())->toBeIn([302, 303, 401, 403])
                ->and((string)$response->getBody())->not->toContain('Test members-only');

            $make('hidden', ['noindex' => true]);
            $response = markdownOf('news/hidden');
            expect($response->getStatusCode())->toBe(200)
                ->and($response->getHeaderLine('Content-Type'))->toContain('text/html')
                ->and((string)$response->getBody())->not->toContain('text/markdown');
            $make('copy', ['canonical' => 'https://elsewhere.test/']);
            expect($isMarkdown('news/copy'))->toBeFalse();

            foreach (['disabled' => ['enabled' => false], 'later' => ['postDate' => new DateTime('+1 day')], 'expired' => ['expiryDate' => new DateTime('-1 day')]] as $slug => $values) {
                $entry = $make($slug);
                Craft::configure($entry, $values);
                SeedProject::save($entry);
                $response = markdownOf("news/$slug");
                expect($response->getStatusCode())->toBe(404)
                    ->and($response->getHeaderLine('Content-Type'))->not->toContain('markdown');
            }
        });
    } finally {
        foreach ($entries as $entry) {
            Craft::$app->getElements()->deleteElement($entry, true);
        }
    }
});

it('lists the public API, when there is one', function() {
    $this->withoutTransaction();
    $url = 'https://test.example.test/.well-known/api-catalog';
    $config = Craft::$app->getProjectConfig();
    $before = array_column(Craft::$app->getGql()->getSchemas(), 'uid');
    expect(Web::get($url)->getStatusCode())->toBe(404);
    if (CraftApp::isCraft6()) {
        $config->set('graphql.enabled', true);
    }
    try {
        withSettings(['apiCatalog' => true], function() use ($url, $config) {
            // Without a public schema there's nothing to list, and asking doesn't make one.
            expect(Web::get($url)->getStatusCode())->toBe(404)
                ->and((new Query())->from('{{%gqlschemas}}')->where(['isPublic' => true])->count())->toEqual(0);

            $schema = new GqlSchema(['name' => 'Public Schema', 'isPublic' => true, 'scope' => []]);
            Craft::$app->getGql()->saveSchema($schema, false);
            $config->set('graphql.publicToken', ['enabled' => true, 'expiryDate' => null]);
            expect(Web::get($url)->getStatusCode())->toBe(404);

            $schema->scope = ['sites.' . siteOf()->uid . ':read'];
            Craft::$app->getGql()->saveSchema($schema, false);
            $response = Web::get($url);
            $link = json_decode((string)$response->getBody(), true)['linkset'][0];
            expect($response->getStatusCode())->toBe(200)
                ->and($response->getHeaderLine('Content-Type'))->toStartWith('application/linkset+json')
                ->and($response->getHeaderLine('Link'))->toBe("<$url>; rel=\"api-catalog\"")
                ->and($link['anchor'])->toBe($url)
                ->and($link['item'][0]['href'])->toMatch(CraftApp::isCraft6() ? '#^https?://.+/graphql$#' : '#^https://test\.example\.test/actions/graphql/api$#');

            $config->set('graphql.publicToken', ['enabled' => false, 'expiryDate' => null]);
            expect(Web::get($url)->getStatusCode())->toBe(404);
        });
    } finally {
        foreach (Craft::$app->getGql()->getSchemas() as $schema) {
            if (!in_array($schema->uid, $before, true)) {
                Craft::$app->getGql()->deleteSchema($schema);
            }
        }
        $config->remove('graphql.publicToken');
        if (CraftApp::isCraft6()) {
            $config->remove('graphql.enabled');
        }
        $config->saveModifiedConfigData();
    }
});

describe('AI traffic', function() {
    it('counts each page once for a day and an assistant or crawler, without a trace of the visitor', function() {
        aiTraffic()->note(siteOf(), '/about', 'training', 'GPTBot');
        aiTraffic()->note(siteOf(), '/About/', 'training', 'GPTBot');
        aiTraffic()->note(siteOf(), '/about', 'visit', 'ChatGPT');
        aiTraffic()->note(siteOf('qsDe'), '/about', 'visit', 'ChatGPT');
        $rows = aiRows();

        expect(array_map(intval(...), array_column($rows, 'hits')))->toBe([2, 1, 1])
            ->and($rows[0]['path'])->toBe('/about')
            ->and(array_keys($rows[0]))->toEqualCanonicalizing(['id', 'day', 'siteId', 'kind', 'source', 'path', 'pathHash', 'hits', 'dateCreated', 'dateUpdated', 'uid']);
    });

    it('stays within its rows, and still counts everything', function() {
        for ($i = 0; $i < AiTraffic::MAX_ROWS + 20; $i++) {
            aiTraffic()->note(siteOf(), "/page-$i", 'training', 'GPTBot');
        }
        aiTraffic()->note(siteOf(), '/page-1', 'training', 'GPTBot');
        aiTraffic()->note(siteOf(), '/another', 'search', 'OAI-SearchBot');
        aiTraffic()->note(siteOf(), '/' . str_repeat('long', 200), 'search', 'OAI-SearchBot');
        $rows = aiRows();
        $others = array_values(array_filter($rows, static fn(array $row): bool => $row['path'] === ''));

        expect($rows)->toHaveCount(AiTraffic::MAX_ROWS + 2)
            ->and(array_map(intval(...), array_column($others, 'hits', 'source')))->toBe(['GPTBot' => 20, 'OAI-SearchBot' => 2])
            ->and(aiTraffic()->report((int)siteOf()->id, 7)['fetches'])->toBe(AiTraffic::MAX_ROWS + 23);
    });

    it('adds the days up', function() {
        $add = static function(string $day, string $path, string $kind, string $source, int $hits): void {
            Db::insert(Table::AI_TRAFFIC, ['day' => (new DateTime($day, new DateTimeZone(Craft::$app->getTimeZone())))->format('Y-m-d'), 'siteId' => siteOf()->id, 'kind' => $kind, 'source' => $source, 'path' => $path, 'pathHash' => sha1($path), 'hits' => $hits]);
        };
        $add('today', '/about/team', 'visit', 'ChatGPT', 3);
        $add('today', '/', 'training', 'GPTBot', 10);
        $add('-6 days', '/', 'search', 'OAI-SearchBot', 4);
        $add('-6 days', '', 'training', 'GPTBot', 30);
        $add('-7 days', '/', 'visit', 'Perplexity', 5);
        $add('-14 days', '/', 'visit', 'Perplexity', 100);
        $add('-95 days', '/', 'visit', 'Perplexity', 1000);
        $report = aiTraffic()->report((int)siteOf()->id, 7);
        $pages = aiTraffic()->pages((int)siteOf()->id, 7);

        expect([$report['visits'], $report['fetches'], $report['before']])->toBe([3, 44, ['visits' => 5, 'fetches' => 0]])
            ->and($report['days'])->toHaveCount(7)
            ->and(array_sum(array_column($report['days'], 'visits')))->toBe(3)
            ->and(array_column($report['sources'], 'hits', 'name'))->toBe(['GPTBot' => 40, 'OAI-SearchBot' => 4, 'ChatGPT' => 3])
            ->and(array_column($pages, 'fetches', 'path'))->toBe(['/about/team' => 0, '' => 30, '/' => 14])
            ->and($pages[0]['title'])->toBe('Team')
            ->and($pages[1]['title'])->toBeNull()
            ->and(aiTraffic()->report((int)siteOf()->id, 90)['before'])->toBeNull()
            ->and(aiTraffic()->report((int)siteOf('qsUk')->id, 28))->toMatchArray(['visits' => 0, 'fetches' => 0, 'before' => null, 'sources' => []])
            ->and(aiTraffic()->purge())->toBe(1);
    });

    it('tells crawlers and visitors apart', function(?string $userAgent, ?string $referrer, mixed $source, ?array $found) {
        expect(aiTraffic()->recognize($userAgent, $referrer, $source))->toBe($found);
    })->with([
        [GPT_BOT, null, null, ['training', 'GPTBot']],
        ['Mozilla/5.0; compatible; ChatGPT-User/1.0; +https://openai.com/bot', 'https://chatgpt.com/', null, ['user', 'ChatGPT-User']],
        [BROWSER, 'https://chatgpt.com/', null, ['visit', 'ChatGPT']],
        [BROWSER, null, 'chatgpt.com', ['visit', 'ChatGPT']],
        [BROWSER, null, ['chatgpt.com'], null],
        [BROWSER, 'https://www.google.com/', null, null],
        ['curl/8.7.1', 'https://chatgpt.com/', null, null],
        [null, null, null, null],
    ]);
});

it('counts what’s asked for on the site', function() {
    $this->withoutTransaction();
    Db::delete(Table::AI_TRAFFIC);
    try {
        Web::get('https://test.example.test/about', ['User-Agent' => GPT_BOT]);
        Web::get('https://test.example.test/about', ['User-Agent' => GPT_BOT]);
        Web::get('https://test.example.test/de/ueber-uns?utm_source=chatgpt.com', ['User-Agent' => BROWSER]);
        // None of these are pages somebody opened.
        Web::get('https://test.example.test/nope', ['User-Agent' => GPT_BOT]);
        Web::get('https://test.example.test/about', ['User-Agent' => GPT_BOT], method: 'HEAD');
        Web::get('https://test.example.test/robots.txt', ['User-Agent' => GPT_BOT]);
        Web::get('https://test.example.test/about', ['User-Agent' => BROWSER]);
        $rows = array_map(static fn(array $row): array => [(int)$row['siteId'], $row['kind'], $row['source'], $row['path'], (int)$row['hits']], aiRows());
        expect($rows)->toBe([
            [(int)siteOf()->id, 'training', 'GPTBot', '/about', 2],
            [(int)siteOf('qsDe')->id, 'visit', 'ChatGPT', '/ueber-uns', 1],
        ]);

        withSettings(['aiTraffic' => false], fn() => Web::get('https://test.example.test/about/team', ['User-Agent' => GPT_BOT]));
        expect(aiRows())->toHaveCount(2);
    } finally {
        Db::delete(Table::AI_TRAFFIC);
    }
});
