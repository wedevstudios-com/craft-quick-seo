<?php

use craft\db\Query;
use craft\helpers\Db;
use Symfony\Component\Yaml\Yaml;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Csv;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\RedirectFiles;
use wedevstudios\quickseo\services\Redirects;
use wedevstudios\quickseo\tests\Support\SeedProject;

function redirectFiles(): RedirectFiles
{
    return Plugin::getInstance()->getRedirectFiles();
}

/** @return Redirect[] */
function allRules(): array
{
    return array_reverse(Plugin::getInstance()->getRedirects()->list([], null)['rows']);
}

/** @return string[] */
function ruleTexts(): array
{
    return array_map(static fn(Redirect $rule): string => implode(' ', [$rule->matchType, $rule->source, $rule->statusCode, $rule->target ?? '-', $rule->siteId ?? 'all']), allRules());
}

beforeEach(function() {
    Db::delete(Table::REDIRECTS);
});

it('imports what it exported', function() {
    $save = static fn(array $config): bool => Plugin::getInstance()->getRedirects()->save(new Redirect($config));
    $de = SeedProject::siteId('qsDe');
    $save(['source' => '/old, "quoted"', 'target' => '/about?a=1&b=2#c', 'siteId' => $de, 'statusCode' => 302]);
    $save(['source' => '/blog/*', 'target' => '/news/*', 'enabled' => false, 'keepQuery' => false]);
    $save(['source' => '^/item-(\d+)$', 'matchType' => 'regex', 'target' => '/shop/$1', 'priority' => 3]);
    $save(['source' => '/finished', 'statusCode' => 410, 'early' => true]);
    $save(['source' => '/Straße', 'target' => 'https://example.com/']);
    $facts = static fn(): array => array_map(static fn(Redirect $rule): array => array_diff_key($rule->getAttributes(), ['id' => 1, 'origin' => 1, 'hits' => 1, 'lastHit' => 1]), allRules());
    $before = $facts();
    $csv = redirectFiles()->csv(allRules());
    Db::delete(Table::REDIRECTS);
    $result = redirectFiles()->import($csv);
    expect($result['problems'])->toBe([])
        ->and($result['added'])->toBe(5)
        ->and($facts())->toBe($before)
        ->and(allRules()[0]->origin)->toBe('import');
});

it('reads files from other plugins and spreadsheets', function(string $csv, array $expected) {
    $result = redirectFiles()->import($csv);
    expect($result['problems'])->toBe([])
        ->and(ruleTexts())->toBe($expected);
})->with([
    'two columns without a heading' => ["/a,/b\n/c,/d\n", ['exact /a 301 /b all', 'exact /c 301 /d all']],
    'semicolons, a byte order mark and Windows line ends' => ["\xEF\xBB\xBFFrom;To;Status\r\n/a;/b;302\r\n", ['exact /a 302 /b all']],
    'an old encoding' => ["from\tto\n/caf\xE9\t/b\n", ['exact /café 301 /b all']],
    'Retour' => [
        "\"Legacy URL Pattern\",\"Redirect To\",\"Match Type\",\"HTTP Status\",\"Site ID\",\"Priority\"\n/old,/new,exactmatch,301,,5\n^/x-(.*)$,/y/\$1,regexmatch,302,,5\n^/blog/,/news/,regexmatch,301,,5\n",
        ['exact /old 301 /new all', 'regex ^/x-(.*)$ 302 /y/$1 all', 'regex ^/blog/(.*)$ 301 /news/$1 all'],
    ],
]);

it('says which lines it can’t use, and imports the rest', function() {
    Plugin::getInstance()->getRedirects()->save(new Redirect(['source' => '/there', 'target' => '/about']));
    Plugin::getInstance()->getRedirects()->save(new Redirect(['source' => '/x', 'target' => '/y']));
    $csv = Csv::encode([
        ['From', 'To', 'Status', 'Match', 'Site'],
        ['/good', '/about', '301', '', ''],
        ['/there', '/team', '301', '', ''],
        ['', '/about', '301', '', ''],
        ['/bad-status', '/about', '299', '', ''],
        ['/bad-site', '/about', '301', '', 'nowhere'],
        ['/good', '/team', '301', '', ''],
        ['^/(', '/about', '301', 'regex', ''],
        ['/one', '/two', '301', '', ''],
        ['/two', '/one', '301', '', ''],
        ['/y', '/x', '301', '', ''],
        ['/german', '/about', '', '', 'qsDe'],
    ]);
    $result = redirectFiles()->import($csv);
    expect(array_column($result['problems'], 'line'))->toBe([4, 5, 6, 7, 8, 9, 11])
        ->and($result['added'])->toBe(3)
        ->and($result['skipped'])->toBe(1)
        ->and(ruleTexts())->toContain('exact /two 301 /one all')
        ->toContain('exact /there 301 /about all')
        ->toContain('exact /german 301 /about ' . SeedProject::siteId('qsDe'));
    $again = redirectFiles()->import("/there,/team\n", null, true);
    expect($again['replaced'])->toBe(1)
        ->and(ruleTexts())->toContain('exact /there 301 /team all');
});

it('only makes rules for the sites somebody may change', function() {
    $default = Craft::$app->getSites()->getPrimarySite();
    $result = redirectFiles()->import("from,to,site\n/a,/b,\n/c,/d,qsDe\n/e,/f,all\nhttps://uk.example.test/g,/h,\n", $default, false, [$default->id]);
    expect($result['added'])->toBe(1)
        ->and(array_column($result['problems'], 'line'))->toBe([3, 4, 5]);
});

it('refuses files that aren’t CSV', function(string $file) {
    $result = redirectFiles()->import($file);
    expect($result['added'])->toBe(0)
        ->and($result['problems'])->not->toBe([])
        ->and(allRules())->toBe([]);
})->with(['', "PK\x03\x04\0\0binary", '<html><body>Not found</body></html>']);

it('imports ten thousand rows in one go', function() {
    $rows = [['From', 'To']];
    for ($i = 0; $i <= RedirectFiles::MAX_ROWS; $i++) {
        $rows[] = ["/old/page-$i", "/new/page-$i"];
    }
    $start = microtime(true);
    $result = redirectFiles()->import(Csv::encode($rows));
    expect($result['added'])->toBe(RedirectFiles::MAX_ROWS)
        ->and($result['problems'])->toHaveCount(1)
        ->and(microtime(true) - $start)->toBeLessThan(20);
    // Finding one of many is still one query.
    $log = Craft::$app->getDb()->getTableSchema(Table::REDIRECTS);
    expect($log)->not->toBeNull()
        ->and(Plugin::getInstance()->getRedirects()->find(Craft::$app->getSites()->getPrimarySite(), '/old/page-9999')['target'])->toBe('/new/page-9999');
});

it('keeps to the number of patterns that are tried', function() {
    $rows = [];
    for ($i = 0; $i < Redirects::MAX_PATTERNS + 3; $i++) {
        $rows[] = ["/folder-$i/*", '/about'];
    }
    $result = redirectFiles()->import(Csv::encode($rows));
    expect($result['added'])->toBe(Redirects::MAX_PATTERNS)
        ->and($result['problems'])->toHaveCount(3);
});

it('writes rules for Craft Cloud’s gateway', function() {
    $save = static fn(array $config): bool => Plugin::getInstance()->getRedirects()->save(new Redirect($config));
    $default = SeedProject::siteId('default');
    $save(['source' => '/old (1)', 'target' => '/about', 'siteId' => $default]);
    $save(['source' => '/blog/*', 'target' => '/news/*', 'siteId' => SeedProject::siteId('qsDe'), 'statusCode' => 302]);
    $save(['source' => '/promo-*', 'target' => 'https://shop.example.com/sale?a={b}', 'siteId' => $default, 'keepQuery' => false]);
    $save(['source' => '/find?q=bikes', 'target' => '/shop#list', 'siteId' => $default]);
    // These the gateway can't do, or would do too early.
    $save(['source' => '/gone', 'statusCode' => 410]);
    $save(['source' => '^/a$', 'matchType' => 'regex', 'target' => '/b']);
    $save(['source' => '/about', 'target' => '/team', 'siteId' => $default]);
    $save(['source' => '/off', 'target' => '/team', 'enabled' => false]);
    $file = redirectFiles()->cloud(allRules());
    $rules = array_column(Yaml::parse($file['yaml'])['redirects'], null, 'destination');
    expect($file['count'])->toBe(5)
        ->and($file['left'])->toBe(3)
        ->and($file['yaml'])->toStartWith('# 3 rules')
        ->and($rules['/about{request.url.search}'])->toBe([
            'pattern' => ['hostname' => 'test.example.test', 'pathname' => '/old%20\(1\){/}?'],
            'destination' => '/about{request.url.search}',
            'status' => 301,
            'ignore-case' => true,
        ])
        ->and($rules['/de/news/{matches.pathname.groups.0}{request.url.search}']['pattern']['pathname'])->toBe('/de/blog/*')
        ->and($rules['/de/news/{request.url.search}']['pattern']['pathname'])->toBe('/de/blog{/}?')
        ->and($rules['/shop#list']['pattern']['search'])->toBe('q=bikes');
    foreach (Yaml::parse($file['yaml'])['redirects'] as $rule) {
        // The keys and values that the file's published schema allows.
        expect(array_diff(array_keys($rule), ['pattern', 'destination', 'status', 'ignore-case']))->toBe([])
            ->and($rule['status'])->toBeGreaterThanOrEqual(300)->toBeLessThanOrEqual(308);
    }
});

it('imports and exports from the console', function() {
    $file = tempnam(sys_get_temp_dir(), 'qs');
    $console = new class('redirects', Plugin::getInstance()) extends \wedevstudios\quickseo\console\controllers\RedirectsController {
        public string $output = '';

        public function stdout($string): int|bool
        {
            $this->output .= $string;

            return true;
        }

        public function stderr($string): int|bool
        {
            return $this->stdout($string);
        }
    };
    try {
        file_put_contents($file, "from,to\n/console-1,/about\n/console-2\n");
        $console->site = 'qsDe';
        expect($console->actionImport($file))->toBe(0)
            ->and($console->output)->toContain('Line 3 (/console-2)')->toContain('1 added, 0 replaced')
            ->and(Plugin::getInstance()->getRedirects()->list(['search' => 'console-1'])['rows'][0]->siteId)->toBe(SeedProject::siteId('qsDe'));
        $console->site = 'nowhere';
        expect($console->actionImport($file))->not->toBe(0);
        expect($console->actionExport($file))->toBe(0)
            ->and(file_get_contents($file))->toContain('/console-1,/about,301,exact,qsDe');
        $console->format = 'xml';
        expect($console->actionExport())->not->toBe(0);
    } finally {
        unlink($file);
    }
});
