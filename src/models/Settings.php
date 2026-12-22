<?php

namespace wedevstudios\quickseo\models;

use craft\base\Model;

/**
 * The plugin's general settings. They are in project config, and `config/quick-seo.php` can override them.
 * What pages get by default is in {@see \wedevstudios\quickseo\services\Defaults}.
 */
class Settings extends Model
{
    /** Whether the plugin adds its tags to every page's head by itself. */
    public bool $automaticHead = true;

    /**
     * @var string[] The environments search engines may index. When empty, the plugin tells by the environment's
     * name: everything except names such as `dev`, `staging` and `test`.
     */
    public array $productionEnvironments = [];

    /** Whether sites in different site groups are versions of each other for hreflang. */
    public bool $alternatesAcrossGroups = false;

    /** Whether front ends outside Craft can read pages' tags as JSON, without signing in. */
    public bool $jsonEndpoint = false;

    /** Whether uninstalling the plugin deletes its data. */
    public bool $deleteDataOnUninstall = false;

    /**
     * @param array<string, mixed> $values
     */
    public function setAttributes($values, $safeOnly = true): void
    {
        if (isset($values['productionEnvironments'])) {
            $environments = $values['productionEnvironments'];
            $environments = is_string($environments) ? (preg_split('/[\s,]+/', $environments) ?: []) : (array)$environments;
            $values['productionEnvironments'] = array_values(array_unique(array_filter(array_map(static fn(mixed $name): string => trim((string)$name), $environments))));
        }
        parent::setAttributes($values, $safeOnly);
    }

    /**
     * @return array<int, mixed>
     */
    protected function defineRules(): array
    {
        return [
            [['automaticHead', 'alternatesAcrossGroups', 'jsonEndpoint', 'deleteDataOnUninstall'], 'boolean'],
            [['productionEnvironments'], 'safe'],
        ];
    }
}
