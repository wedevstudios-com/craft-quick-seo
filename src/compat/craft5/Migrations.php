<?php

namespace wedevstudios\quickseo\compat\craft5;

use craft\db\MigrationManager;
use craft\db\Query;
use craft\db\Table;

/**
 * Craft 5 only: a plugin's migrations run through its MigrationManager, recorded by name and track.
 */
final class Migrations
{
    /**
     * @return string[]
     */
    public static function applied(object $migrator): array
    {
        return $migrator instanceof MigrationManager
            ? (new Query())->select(['name'])->from(Table::MIGRATIONS)->where(['track' => $migrator->track])->column()
            : [];
    }

    /**
     * Runs the plugin's migrations that aren't in `$had`, and records the ones that are as run.
     *
     * @param string[] $had
     */
    public static function runExcept(object $migrator, array $had): void
    {
        if (!$migrator instanceof MigrationManager) {
            return;
        }
        foreach ($migrator->getNewMigrations() as $name) {
            if (in_array($name, $had, true)) {
                $migrator->addMigrationHistory($name);
            } else {
                $migrator->migrateUp($name);
            }
        }
    }
}
