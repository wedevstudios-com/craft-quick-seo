<?php

use wedevstudios\quickseo\helpers\AiCrawlers;
use wedevstudios\quickseo\helpers\RobotsTxt;
use wedevstudios\quickseo\models\DefaultValues;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\RootFiles;
use wedevstudios\quickseo\tests\Support\SeedProject;

/**
 * robots.txt with some kinds of AI crawlers kept out.
 *
 * @param string[] $blocked
 */
function robotsWithout(array $blocked, string $typed = ''): string
{
    setDefaults('site', null, array_fill_keys(array_map(static fn(string $kind): string => DefaultValues::AI[$kind], $blocked), DefaultValues::BLOCK) + ['robotsTxt' => $typed], siteOf()->uid);

    return Plugin::getInstance()->getRootFiles()->robots(siteOf());
}

beforeEach(fn() => Plugin::getInstance()->getSettings()->productionEnvironments = ['test']);
afterEach(fn() => Plugin::getInstance()->getSettings()->productionEnvironments = []);

dataset('every choice', function() {
    foreach (range(0, 7) as $bits) {
        $blocked = array_values(array_filter(AiCrawlers::KINDS, static fn(string $kind): bool => (bool)($bits & (1 << (int)array_search($kind, AiCrawlers::KINDS, true)))));
        yield 'without ' . (implode(', ', $blocked) ?: 'nobody') => [$blocked];
    }
});

dataset('typed rules', [
    'nothing' => ['', []],
    'a folder closed to everyone' => ["User-agent: *\nDisallow: /private/", []],
    'the site closed to everyone' => ["User-agent: *\nDisallow: /", []],
    'only for one search engine' => ["User-agent: Bingbot\nDisallow: /private/", []],
    'a name without rules at the end' => ["User-agent: *\nDisallow:\n\nUser-agent: Bingbot", []],
    'an AI crawler let in' => ["User-agent: *\nDisallow: /private/\n\nUser-agent: gptbot/1.2\nUser-agent: OAI-SearchBot\nAllow: /", ['GPTBot', 'OAI-SearchBot']],
    'everyone twice' => ["User-agent: *\nDisallow: /a\n\nUser-agent: Bingbot\nDisallow: /b\n\nUser-agent: *\nDisallow: /private/", []],
]);

it('keeps out who it should and nobody else', function(array $blocked, string $typed, array $own) {
    $text = robotsWithout($blocked, $typed);
    $before = $typed !== '' ? $typed : RootFiles::DEFAULT_RULES;

    expect(RobotsTxt::problem($text))->toBeNull()
        ->and($text)->toEndWith("Sitemap: https://test.example.test/sitemap.xml\n");
    foreach (AiCrawlers::all() as $name => $crawler) {
        foreach (['/', '/about', '/private/a'] as $path) {
            $isOut = in_array($crawler['kind'], $blocked, true) && !in_array($name, $own, true);
            expect(RobotsTxt::allows($text, $name, $path))->toBe(!$isOut && RobotsTxt::allows($before, $name, $path), "$name at $path");
        }
    }
    foreach (['Googlebot', 'Bingbot', 'Applebot', 'DuckDuckBot', 'SomeBot'] as $name) {
        foreach (['/', '/about', '/private/a'] as $path) {
            expect(RobotsTxt::allows($text, $name, $path))->toBe(RobotsTxt::allows($before, $name, $path), "$name at $path");
        }
    }

    // One line for everyone, with exactly what was chosen.
    $signals = array_keys(array_filter(['ai-input=no' => in_array('search', $blocked, true), 'ai-train=no' => in_array('training', $blocked, true)]));
    preg_match_all('/^Content-Signal: (.*)$/m', $text, $match);
    expect($match[1])->toBe($signals !== [] ? [implode(', ', $signals)] : [])
        ->and(RobotsTxt::agents($text))->toContain(...RobotsTxt::agents($before));
})->with('every choice')->with('typed rules');

it('puts the line for everyone below their names', function() {
    expect(robotsWithout(['training']))->toContain("User-agent: *\nContent-Signal: ai-train=no\nDisallow:\n")
        ->toContain("User-agent: __usage_ai-training\n")
        ->and(robotsWithout(['training', 'search'], "User-agent: Foo\nUser-agent: * # all\nUser-agent: Bar\nDisallow: /a"))
        ->toContain("User-agent: * # all\nUser-agent: Bar\nContent-Signal: ai-input=no, ai-train=no\nDisallow: /a\n")
        ->and(robotsWithout([]))->toBe("User-agent: *\nDisallow:\n\nSitemap: https://test.example.test/sitemap.xml\n");
});

it('leaves what somebody typed about uses, and adds what’s missing', function(string $typed, string $line) {
    preg_match_all('/^Content-Signal: (.*)$/mi', robotsWithout(['training'], $typed), $match);
    expect($match[1])->toBe([$line]);
})->with([
    'the same' => ["User-agent: *\nContent-Signal: ai-train=no\nDisallow:", 'ai-train=no'],
    'the opposite' => ["User-agent: *\nContent-Signal: search=yes, ai-train=yes\nDisallow:", 'search=yes, ai-train=yes'],
    'something else' => ["User-agent: *\nDisallow:\nContent-Signal: search=yes # mine", 'search=yes, ai-train=no'],
]);

it('counts for all sites of the host, and only for them', function() {
    setDefaults('site', null, ['aiTraining' => 'block'], siteOf()->uid);
    $files = Plugin::getInstance()->getRootFiles();

    expect($files->blockedAi(siteOf(SeedProject::SITE_DE)))->toBe(['training'])
        ->and($files->robots(siteOf(SeedProject::SITE_DE)))->toContain('GPTBot')
        ->and($files->blockedAi(siteOf(SeedProject::SITE_UK)))->toBe([])
        ->and($files->robots(siteOf(SeedProject::SITE_UK)))->not->toContain('GPTBot');
});

it('stores nothing but the choice to keep them out', function() {
    expect(DefaultValues::sanitize(['aiTraining' => 'block', 'aiSearch' => 'allow', 'aiUser' => ['block']], true))->toBe(['aiTraining' => 'block'])
        ->and(DefaultValues::sanitize(['aiTraining' => 'block']))->toBe([]);
});

it('knows crawlers and assistants by what they say', function(?string $userAgent, ?string $crawler) {
    expect(AiCrawlers::crawler($userAgent))->toBe($crawler);
})->with([
    [null, null],
    ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15', null],
    ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', null],
    ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.3; +https://openai.com/gptbot)', 'GPTBot'],
    ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot', 'ChatGPT-User'],
    ['meta-externalagent/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)', 'meta-externalagent'],
    // Names that are only for robots.txt.
    ['Google-Extended', null],
]);

it('takes no crawler for another one', function() {
    foreach (AiCrawlers::all() as $name => $crawler) {
        expect(AiCrawlers::crawler("Mozilla/5.0 (compatible; $name/1.0; +https://example.test/bot)"))->toBe(isset($crawler['onlyRules']) ? null : $name)
            ->and(AiCrawlers::KINDS)->toContain($crawler['kind'])
            ->and(AiCrawlers::ofKind($crawler['kind']))->toContain($name);
    }
});

it('takes no assistant for another one', function() {
    $assistants = (require dirname(__DIR__, 2) . '/src/data/ai-crawlers.php')['assistants'];
    foreach ($assistants as $name => $hosts) {
        foreach ($hosts as $host) {
            expect(AiCrawlers::assistant("https://$host/some/page"))->toBe($name)
                ->and(AiCrawlers::assistant(null, $host))->toBe($name)
                ->and(AiCrawlers::assistant("https://$host.example.test/"))->toBeNull();
        }
    }
});

it('knows where a visitor came from', function(?string $referrer, string $source, ?string $assistant) {
    expect(AiCrawlers::assistant($referrer, $source))->toBe($assistant);
})->with([
    [null, '', null],
    ['https://www.google.com/', '', null],
    ['https://chatgpt.com/', '', 'ChatGPT'],
    ['https://www.perplexity.ai/search/abc', '', 'Perplexity'],
    [null, 'chatgpt.com', 'ChatGPT'],
    ['https://notchatgpt.com/', '', null],
    ['https://chatgpt.com.example.test/', 'newsletter', null],
    ['not an address', '', null],
]);
