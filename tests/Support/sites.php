<?php

use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use wedevstudios\quickseo\tests\Support\CraftApp;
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
