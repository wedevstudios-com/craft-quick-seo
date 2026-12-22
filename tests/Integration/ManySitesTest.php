<?php

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\tests\Support\CraftApp;
use wedevstudios\quickseo\tests\Support\IntegrationTestCase;
use wedevstudios\quickseo\tests\Support\SeedProject;

/**
 * Adds sites to the main site's group until there are this many, each with the “About us” page.
 */
function growTo(int $count): void
{
    $about = SeedProject::element('about');
    $copy = static function(string $table, array $where, array $changes): void {
        $row = (new Query())->from($table)->where($where)->one();
        unset($row['id']);
        Db::insert($table, ['uid' => StringHelper::UUID()] + $changes + $row);
    };
    $languages = ['fr', 'es', 'it', 'nl', 'pt', 'da', 'sv', 'nb', 'fi', 'pl', 'cs', 'hu'];
    for ($i = count(Craft::$app->getSites()->getAllSites()); $i < $count; $i++) {
        $language = $languages[$i % 12] . '-' . chr(65 + intdiv($i, 12)) . 'X';
        $copy('{{%sites}}', ['id' => SeedProject::siteId('default')], [
            'handle' => "many$i", 'name' => "Many $i", 'primary' => false, 'language' => $language, 'baseUrl' => "https://many$i.example.test/", 'sortOrder' => $i + 1,
        ]);
        $siteId = (int)(new Query())->select('id')->from('{{%sites}}')->where(['handle' => "many$i"])->scalar();
        $copy('{{%sections_sites}}', ['sectionId' => $about->sectionId, 'siteId' => $about->siteId], ['siteId' => $siteId]);
        $copy('{{%elements_sites}}', ['elementId' => $about->id, 'siteId' => $about->siteId], ['siteId' => $siteId]);
    }
    forgetSites();
}

function forgetSites(): void
{
    Craft::$app->getSites()->refreshSites();
    Craft::$app->getIsMultiSite(true);
    Craft::$app->getIsMultiSite(true, true);
    if (CraftApp::isCraft6()) {
        app(\CraftCms\Cms\Section\Sections::class)->refreshSections();
    } else {
        Craft::$app->set('entries', craft\services\Entries::class);
    }
}

function outputAbout(): string
{
    $element = SeedProject::element('about');
    Plugin::getInstance()->getCurrentPage()->set(['element' => $element]);

    return Plugin::getInstance()->getHead()->inject('<head><title>x</title></head>');
}

afterEach(function() {
    // The sites are rolled back with the transaction, so forget them after it.
    $this->withoutTransaction();
    forgetSites();
    Plugin::getInstance()->getSettings()->productionEnvironments = [];
});

it('costs no more with fifty sites, and nothing once cached', function() {
    Plugin::getInstance()->getSettings()->productionEnvironments = ['test'];
    $element = SeedProject::element('about');
    $measure = static function() use ($element): array {
        Craft::$app->getCache()->flush();
        $pages = Plugin::getInstance()->getPages();
        $start = hrtime(true);
        $miss = queriesDuring(fn() => $pages->forElement($element));
        $milliseconds = (hrtime(true) - $start) / 1e6;
        IntegrationTestCase::resetPluginServices();
        $hit = queriesDuring(static function() use ($element) {
            Plugin::getInstance()->getCurrentPage()->set(['element' => $element]);
            Plugin::getInstance()->getHead()->inject('<head><title>x</title></head>');
        });

        return ['miss' => $miss, 'hit' => $hit, 'ms' => round($milliseconds, 1)];
    };

    $measure();
    $few = $measure();
    growTo(50);
    $measure();
    $many = $measure();

    expect(count(Craft::$app->getSites()->getAllSites()))->toBe(50)
        ->and(substr_count(outputAbout(), 'rel="alternate"'))->toBe(51)
        ->and($many['miss'])->toBeLessThanOrEqual($few['miss'])
        ->and($many['miss'])->toBeLessThanOrEqual(12)
        ->and($few['hit'])->toBe(0)
        ->and($many['hit'])->toBe(0);
});
