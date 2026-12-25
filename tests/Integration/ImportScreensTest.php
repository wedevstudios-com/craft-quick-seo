<?php

use craft\db\Query;
use craft\helpers\Db;
use wedevstudios\quickseo\console\controllers\ImportController;
use wedevstudios\quickseo\console\controllers\PagesController;
use wedevstudios\quickseo\console\controllers\SchedulerController;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\jobs\Tasks;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Imports;
use wedevstudios\quickseo\tests\Support\OtherPluginData;
use wedevstudios\quickseo\tests\Support\SeedProject;
use wedevstudios\quickseo\tests\Support\Web;

const IMPORT = 'actions/quick-seo/import/';
const PAGE_FILES = 'actions/quick-seo/page-files/';

/** What an action of an import says: its status, and how far the import is. */
function importState(string $name, string $action, array $input = []): array
{
    $response = Web::cp($name, $action, json: $input);

    return ['status' => $response->getStatusCode()] + (array)json_decode((string)$response->getBody(), true);
}

function uploadPages(string $name, string $csv): array
{
    $response = Web::upload($name, PAGE_FILES . 'check', [['name' => 'file', 'contents' => $csv, 'filename' => 'pages.csv']]);

    return ['status' => $response->getStatusCode()] + (array)json_decode((string)$response->getBody(), true);
}

/** Does the steps of imports that wait, and nothing else: these tests really save, and the screens queue other work too. */
function runImports(): void
{
    while ($id = (new Query())->select(['id'])->from(Table::IMPORTS)->where(['state' => Imports::RUNNING])->scalar()) {
        Tasks::run('import', ['id' => (int)$id]);
    }
}

function runToOffer(string $html): ?int
{
    return preg_match('/data-import-run="(\d+)"/', $html, $match) === 1 ? (int)$match[1] : null;
}

/** Runs a command, and gives its exit code and what it wrote. */
function command(string $class, string $action, array $arguments = [], array $options = []): array
{
    $console = match ($class) {
        ImportController::class => new class('import', Plugin::getInstance()) extends ImportController {
            use KeepsOutput;
        },
        PagesController::class => new class('pages', Plugin::getInstance()) extends PagesController {
            use KeepsOutput;
        },
        SchedulerController::class => new class('scheduler', Plugin::getInstance()) extends SchedulerController {
            use KeepsOutput;
        },
    };
    foreach ($options as $name => $value) {
        expect($console->options(strtolower($action)))->toContain($name);
        $console->$name = $value;
    }

    return [$console->{"action$action"}(...$arguments), $console->output];
}

trait KeepsOutput
{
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
}

function importedRules(): int
{
    return (int)(new Query())->from(Table::REDIRECTS)->where(['origin' => 'import'])->count();
}

function forgetImports(): void
{
    Db::delete(Table::IMPORTS);
    Db::delete(Table::REDIRECTS, ['origin' => 'import']);
    Db::delete(Table::NOT_FOUND);
    OtherPluginData::forget();
}

it('takes over what Retour has, after showing what would happen', function() {
    $this->withoutTransaction();
    OtherPluginData::retour();
    try {
        asUser([Permissions::MANAGE_SETTINGS, Permissions::IMPORT_DATA], function(string $name) {
            expect(screenText($name, 'quick-seo/settings/import'))->toContain('Retour')->not->toContain('SEOmatic adds tags')
                ->and(importState($name, IMPORT . 'check', ['kind' => 'seomatic'])['status'])->toBe(400)
                ->and(importState($name, IMPORT . 'check', ['kind' => 'pages'])['status'])->toBe(400);

            $check = importState($name, IMPORT . 'check', ['kind' => 'retour']);
            expect($check)->toMatchArray(['status' => 200, 'isRunning' => true, 'html' => ''])
                // One at a time.
                ->and(importState($name, IMPORT . 'check', ['kind' => 'retour']))->toMatchArray(['status' => 400, 'message' => 'An import is already running.']);
            runImports();
            $result = importState($name, IMPORT . 'progress', ['kind' => 'retour']);
            $offer = runToOffer($result['html']);
            expect($result['isRunning'])->toBeFalse()
                ->and($result['html'])->toContain('Nothing has changed yet.')
                ->and($offer)->toBeInt()
                ->and(importedRules())->toBe(0);

            expect(importState($name, IMPORT . 'import', ['kind' => 'retour', 'id' => $offer + 1])['status'])->toBe(400)
                ->and(importState($name, IMPORT . 'import', ['kind' => 'retour', 'id' => $offer]))->toMatchArray(['status' => 200, 'isRunning' => true]);
            runImports();
            $done = importState($name, IMPORT . 'progress', ['kind' => 'retour'])['html'];
            expect($done)->toContain('The import is done.')
                ->and(runToOffer($done))->toBeNull()
                ->and(importedRules())->toBe(10)
                // What a check has offered is done once.
                ->and(importState($name, IMPORT . 'import', ['kind' => 'retour', 'id' => $offer])['status'])->toBe(400)
                ->and(screenText($name, 'quick-seo/settings/import'))->toContain('The import is done.');

            importState($name, IMPORT . 'check', ['kind' => 'retour']);
            $stopped = importState($name, IMPORT . 'stop', ['kind' => 'retour']);
            expect($stopped)->toMatchArray(['isRunning' => false, 'text' => 'Retour: stopped.'])->and($stopped['html'])->toContain('You stopped the check.');
            runImports();
            expect(importState($name, IMPORT . 'progress', ['kind' => 'retour'])['html'])->toContain('You stopped the check.');
        });
    } finally {
        forgetImports();
    }
});

it('offers the data of other plugins while setting up', function() {
    $this->withoutTransaction();
    asUser([Permissions::MANAGE_SETTINGS, Permissions::IMPORT_DATA], function(string $name) {
        expect(screenText($name, 'quick-seo/setup'))->not->toContain('quick-seo/setup/plugins');
        OtherPluginData::retour();
        try {
            expect(screenText($name, 'quick-seo/setup'))->toContain('quick-seo/setup/plugins')
                ->and(screenText($name, 'quick-seo/setup/plugins'))->toContain('quick-seo/settings/import')->toContain('Retour')->not->toContain('has been imported');

            // Once it's done the step says so, however many checks come after it.
            $imports = Plugin::getInstance()->getImports();
            $imports->run('retour', false);
            foreach (range(1, 8) as $_) {
                $imports->run('retour', true);
            }
            expect(screenText($name, 'quick-seo/setup/plugins'))->toContain('has been imported: Retour')->not->toContain('can take over the data');
        } finally {
            forgetImports();
        }
    });
});

it('says where the SEO field is missing for what editors typed into SEOmatic’s', function() {
    $this->withoutTransaction();
    try {
        OtherPluginData::seomatic();
        $places = array_column(wedevstudios\quickseo\import\Seomatic::placesWithoutField(), 'label');
        expect($places)->toBe([]);
        asUser([Permissions::MANAGE_SETTINGS, Permissions::IMPORT_DATA], function(string $name) {
            expect(screenText($name, 'quick-seo/settings/import'))->toContain('SEOmatic')->not->toContain('quick-seo/import/add-field');
        });
    } finally {
        forgetImports();
    }
});

it('exports and imports SEO fields, each only what somebody may edit and has uploaded', function() {
    $this->withoutTransaction();
    indexAll();
    $about = SeedProject::element('about');
    $before = SeoField::valueOf($about)->toArray();
    try {
        asUser([Permissions::BULK_EDIT, ...mayEditSection('qsPages')], function(string $name) use ($about) {
            $export = Web::cp($name, PAGE_FILES . 'export?site=default');
            $csv = (string)$export->getBody();
            expect($export->getHeaderLine('Content-Disposition'))->toContain('seo-fields-default-')
                ->and($export->getHeaderLine('Content-Type'))->toContain('text/csv')
                ->and($csv)->toContain('About us')->not->toContain('Spring launch');

            expect(importState($name, PAGE_FILES . 'check'))->toMatchArray(['status' => 400, 'message' => 'Choose a file first.']);
            uploadPages($name, $csv);
            runImports();
            expect(importState($name, PAGE_FILES . 'progress')['html'])->toContain('There’s nothing to change.');

            uploadPages($name, "id,noindex\n$about->id,maybe\n");
            runImports();
            expect(importState($name, PAGE_FILES . 'progress')['html'])->toContain('Nothing of it can be used.')->not->toContain('data-import-run');

            uploadPages($name, "id,description\n$about->id,\"</title><script>alert(1)</script> From a file\"\n");
            runImports();
            $offer = runToOffer(importState($name, PAGE_FILES . 'progress')['html']);
            asUser([Permissions::BULK_EDIT, ...mayEditSection('qsPages')], function(string $other) use ($offer) {
                expect(importState($other, PAGE_FILES . 'progress'))->toMatchArray(['isRunning' => false, 'html' => ''])
                    ->and(importState($other, PAGE_FILES . 'import', ['id' => $offer])['status'])->toBe(400);
            });
            importState($name, PAGE_FILES . 'import', ['id' => $offer]);
            runImports();
            expect(importState($name, PAGE_FILES . 'progress')['html'])->toContain('The import is done.')
                ->and(SeoField::valueOf(SeedProject::element('about'))->description)->toEndWith('From a file')
                ->and((string)Web::get('https://test.example.test/about')->getBody())->toContain('From a file')->not->toContain('<script>alert');
        });
    } finally {
        forgetImports();
        setSeo('about', $before);
    }
});

it('imports from the console', function() {
    [$code, $output] = command(ImportController::class, 'Retour');
    expect($code)->not->toBe(0)->and($output)->toContain('no data of Retour');

    OtherPluginData::retour();
    [$code, $output] = command(ImportController::class, 'Retour', options: ['dryRun' => true]);
    expect($code)->toBe(0)->and($output)->toContain('Redirects: 10 new')->toContain('Run it without --dry-run')
        ->and(importedRules())->toBe(0);
    [$code, $output] = command(ImportController::class, 'Retour');
    expect($code)->toBe(0)->and($output)->toContain('The import is done.');
    expect(command(ImportController::class, 'Retour')[1])->toContain('There’s nothing to change.');
});

it('exports and imports SEO fields from the console', function() {
    $file = tempnam(sys_get_temp_dir(), 'qs');
    try {
        setSeo('about', ['title' => 'Before', 'canonical' => '/team']);
        indexAll();
        expect(command(PagesController::class, 'Export', [$file])[0])->toBe(0)
            ->and(file_get_contents($file))->toContain('Before')
            ->and(command(PagesController::class, 'Export')[1])->toBe(file_get_contents($file))
            ->and(command(PagesController::class, 'Export', options: ['site' => 'nowhere'])[0])->not->toBe(0);
        // Whoever has the console may do everything.
        file_put_contents($file, str_replace(['Before', '/team'], ['After', '/history'], file_get_contents($file)));
        expect(command(PagesController::class, 'Import', [$file], ['dryRun' => true])[1])->toContain('1 to replace')
            ->and(SeoField::valueOf(SeedProject::element('about'))->title)->toBe('Before')
            ->and(command(PagesController::class, 'Import', [$file])[1])->toContain('1 replaced')
            ->and(SeoField::valueOf(SeedProject::element('about'))->toArray())->toBe(['title' => 'After', 'canonical' => '/history'])
            ->and(command(PagesController::class, 'Import', ["$file.missing"])[0])->not->toBe(0);
    } finally {
        unlink($file);
    }
});
