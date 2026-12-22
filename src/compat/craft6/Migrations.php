<?php

namespace wedevstudios\quickseo\compat\craft6;

use CraftCms\Cms\Database\Migrator;

/**
 * Craft 6 only: a plugin's migrations run through Laravel's migrator, which records them by file name.
 */
final class Migrations
{
    /**
     * @return string[]
     */
    public static function applied(object $migrator): array
    {
        return $migrator instanceof Migrator ? array_values(array_filter(
            $migrator->getRepository()->getRan(),
            static fn(string $name) => $name !== 'Install',
        )) : [];
    }

    /**
     * Runs the plugin's migrations that aren't in `$had`, and records the ones that are as run.
     *
     * @param string[] $had
     */
    public static function runExcept(object $migrator, array $had): void
    {
        if (!$migrator instanceof Migrator) {
            return;
        }
        $repository = $migrator->getRepository();
        // The install migration itself is recorded by Craft once it finishes; mark it now so it isn't run
        // again here, and take the mark away afterwards.
        $repository->log('Install', 1);
        foreach ($migrator->getPendingMigrations() as $file) {
            $name = $migrator->getMigrationName($file);
            if (in_array($name, $had, true)) {
                $repository->log($name, 1);
            }
        }
        $migrator->run();
        $repository->delete((object)['migration' => 'Install']);
    }
}
