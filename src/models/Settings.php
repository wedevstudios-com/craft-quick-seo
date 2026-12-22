<?php

namespace wedevstudios\quickseo\models;

use craft\base\Model;

/**
 * The plugin's settings, kept in project config (`plugins.quick-seo.settings`) and overridable per
 * environment in `config/quick-seo.php`.
 */
class Settings extends Model
{
    /**
     * Whether uninstalling the plugin deletes its tables and project config. Off by default, so
     * redirects and site identity survive a reinstall.
     */
    public bool $deleteDataOnUninstall = false;

    /**
     * @return array<int, mixed>
     */
    protected function defineRules(): array
    {
        return [
            [['deleteDataOnUninstall'], 'boolean'],
        ];
    }
}
