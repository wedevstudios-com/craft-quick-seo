<?php

use craft\helpers\Db;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\tests\Support\SeedProject;

it('is installed and enabled', function() {
    $plugins = Craft::$app->getPlugins();

    expect($plugins->getPlugin(Plugin::HANDLE))->toBeInstanceOf(Plugin::class)
        ->and($plugins->isPluginInstalled(Plugin::HANDLE))->toBeTrue()
        ->and($plugins->isPluginEnabled(Plugin::HANDLE))->toBeTrue();
});

it('registers its permissions', function() {
    $flat = [];
    $walk = function(array $permissions) use (&$walk, &$flat) {
        foreach ($permissions as $name => $definition) {
            $flat[] = strtolower($name);
            $walk($definition['nested'] ?? []);
        }
    };
    foreach (Craft::$app->getUserPermissions()->getAllPermissions() as $group) {
        $walk($group['permissions']);
    }

    expect($flat)->toContain(...Permissions::all());
});

it('takes the permissions a permission is nested under', function() {
    $orphaned = userWith(Permissions::MANAGE_REDIRECTS);
    $full = userWith(Permissions::MANAGE_REDIRECTS, Permissions::VIEW_REDIRECTS);

    expect(Permissions::parents(Permissions::MANAGE_REDIRECTS))->toBe([Permissions::VIEW_REDIRECTS])
        ->and(Permissions::can(Permissions::MANAGE_REDIRECTS, $orphaned))->toBeFalse()
        ->and(Permissions::can(Permissions::MANAGE_REDIRECTS, $full))->toBeTrue()
        ->and(Permissions::can(Permissions::VIEW_OVERVIEW))->toBeFalse();
});

it('has the seed project: three sites, nested entries with and without URLs', function() {
    $chapter = SeedProject::element('chapter1');

    expect(Craft::$app->getSites()->getAllSiteIds())->toHaveCount(3)
        ->and(SeedProject::element('home')->uri)->toBe('__home__')
        ->and(SeedProject::element('team')->uri)->toBe('about/team')
        ->and(SeedProject::element('team', SeedProject::SITE_DE)->uri)->toBe('ueber-uns/mannschaft')
        ->and(SeedProject::element('team', SeedProject::SITE_UK)->getUrl())->toBe('https://uk.example.test/about/team')
        ->and($chapter->uri)->toBe('about/getting-started')
        ->and($chapter->getOwner()->id)->toBe(SeedProject::element('about')->id)
        ->and(SeedProject::element('about')->getFieldValue('qsBlocks')->one()->uri)->toBeNull()
        ->and(SeedProject::element('image')->alt)->toBe('Four people around a table with a laptop')
        ->and(SeedProject::element('image', SeedProject::SITE_DE)->alt)->toBe('Vier Personen an einem Tisch mit einem Laptop');
});

it('uninstalls and reinstalls cleanly, keeping the data and then deleting it', function() {
    // Schema changes can't run inside the test transaction on MySQL.
    $this->withoutTransaction();
    $plugins = Craft::$app->getPlugins();
    $db = Craft::$app->getDb();
    $siteId = Craft::$app->getSites()->getPrimarySite()->id;
    Db::upsert(Table::SITES, ['siteId' => $siteId, 'description' => 'Kept']);
    $description = fn() => (new craft\db\Query())->select('description')->from(Table::SITES)->where(['siteId' => $siteId])->scalar();

    // By default the tables stay, and installing again carries on with them.
    expect($plugins->uninstallPlugin(Plugin::HANDLE))->toBeTrue()
        ->and($plugins->isPluginInstalled(Plugin::HANDLE))->toBeFalse()
        ->and($db->tableExists(Table::SITES, true))->toBeTrue()
        ->and($db->tableExists(Table::KEPT, true))->toBeTrue();
    expect($plugins->installPlugin(Plugin::HANDLE))->toBeTrue()
        ->and($db->tableExists(Table::KEPT, true))->toBeFalse()
        ->and($description())->toBe('Kept');

    // With the setting on, uninstalling deletes everything, and installing starts afresh.
    Plugin::getInstance()->getSettings()->deleteDataOnUninstall = true;
    expect($plugins->uninstallPlugin(Plugin::HANDLE))->toBeTrue();
    foreach (Table::data() as $table) {
        expect($db->tableExists($table, true))->toBeFalse();
    }
    expect($plugins->installPlugin(Plugin::HANDLE))->toBeTrue()
        ->and($plugins->getPlugin(Plugin::HANDLE))->toBeInstanceOf(Plugin::class)
        ->and($description())->toBeFalse();

    // The new instance replaced the old one's class-level handlers instead of adding to them.
    $headings = array_column(Craft::$app->getUserPermissions()->getAllPermissions(), 'heading');
    expect(array_count_values($headings)['Quick SEO'] ?? 0)->toBe(1);
});
