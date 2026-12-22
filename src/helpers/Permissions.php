<?php

namespace wedevstudios\quickseo\helpers;

use Craft;
use craft\elements\User;

/**
 * Permission names used by Quick SEO, and their control-panel definitions.
 *
 * Craft stores permission names in lowercase, so every constant is lowercase.
 */
final class Permissions
{
    public const VIEW_OVERVIEW = 'quick-seo:viewoverview';
    public const RUN_AUDITS = 'quick-seo:runaudits';
    public const VIEW_SEARCH_CONSOLE = 'quick-seo:viewsearchconsole';
    public const VIEW_ACTIVITY = 'quick-seo:viewactivity';

    public const EDIT_ADVANCED = 'quick-seo:editadvanced';
    public const EDIT_CUSTOM_SCHEMA = 'quick-seo:editcustomschema';
    public const BULK_EDIT = 'quick-seo:bulkedit';
    public const USE_AI = 'quick-seo:useai';

    public const EDIT_SITE_IDENTITY = 'quick-seo:editsiteidentity';

    public const VIEW_REDIRECTS = 'quick-seo:viewredirects';
    public const MANAGE_REDIRECTS = 'quick-seo:manageredirects';

    public const MANAGE_SETTINGS = 'quick-seo:managesettings';
    public const MANAGE_CONNECTIONS = 'quick-seo:manageconnections';
    public const IMPORT_DATA = 'quick-seo:importdata';

    /** @var array<string, string>|null Each nested permission's parent. */
    private static ?array $parents = null;

    /**
     * Permission tree for the control panel's user-permission screens.
     *
     * @return array<string, array{label: string, info?: string, nested?: array<string, mixed>}>
     */
    public static function definitions(): array
    {
        $t = static fn(string $message): string => Craft::t('quick-seo', $message);

        return [
            self::VIEW_OVERVIEW => [
                'label' => $t('View the SEO overview, scores and site audits'),
                'nested' => [
                    self::RUN_AUDITS => ['label' => $t('Run site audits and ignore findings')],
                    self::VIEW_SEARCH_CONSOLE => ['label' => $t('View Search Console data')],
                    self::VIEW_ACTIVITY => ['label' => $t('View the activity log')],
                ],
            ],
            self::EDIT_ADVANCED => [
                'label' => $t('Change advanced SEO settings on content'),
                'info' => $t('Robots, canonical URL, structured data type and sitemap options in the SEO field.'),
                'nested' => [
                    self::EDIT_CUSTOM_SCHEMA => ['label' => $t('Add custom JSON-LD to content')],
                ],
            ],
            self::BULK_EDIT => [
                'label' => $t('Use the bulk SEO editor'),
                'info' => $t('Only for content the user may already edit.'),
            ],
            self::USE_AI => ['label' => $t('Generate titles, descriptions and social text with AI')],
            self::EDIT_SITE_IDENTITY => ['label' => $t('Edit site identity and default social images')],
            self::VIEW_REDIRECTS => [
                'label' => $t('View redirects and the 404 log'),
                'nested' => [
                    self::MANAGE_REDIRECTS => ['label' => $t('Create, edit, import and delete redirects')],
                ],
            ],
            self::MANAGE_SETTINGS => [
                'label' => $t('Manage SEO settings'),
                'info' => $t('Defaults, structured data, sitemaps, robots.txt, AI search and alerts.'),
                'nested' => [
                    self::MANAGE_CONNECTIONS => ['label' => $t('Connect and disconnect Search Console')],
                    self::IMPORT_DATA => ['label' => $t('Import SEO data from other plugins and CSV files')],
                ],
            ],
        ];
    }

    /**
     * Every permission of the plugin, flat.
     *
     * @return string[]
     */
    public static function all(): array
    {
        $names = [];
        $walk = static function(array $tree) use (&$walk, &$names): void {
            foreach ($tree as $name => $definition) {
                $names[] = $name;
                $walk($definition['nested'] ?? []);
            }
        };
        $walk(self::definitions());

        return $names;
    }

    /**
     * What a permission is called where admins grant it.
     */
    public static function label(string $permission): string
    {
        $find = static function(array $tree) use (&$find, $permission): ?string {
            foreach ($tree as $name => $definition) {
                $label = $name === $permission ? $definition['label'] : $find($definition['nested'] ?? []);
                if ($label !== null) {
                    return $label;
                }
            }

            return null;
        };

        return $find(self::definitions()) ?? $permission;
    }

    /**
     * Whether the user (the signed-in one by default) has the permission and every permission it's nested
     * under. Craft checks only the permission itself, and a nested one can outlive its parent, for example in
     * a user group's project config.
     */
    public static function can(string $permission, ?User $user = null): bool
    {
        $user ??= Craft::$app->getUser()->getIdentity();
        if ($user === null) {
            return false;
        }
        foreach ([$permission, ...self::parents($permission)] as $required) {
            if (!$user->can($required)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The permissions a permission is nested under, nearest first.
     *
     * @return string[]
     */
    public static function parents(string $permission): array
    {
        if (self::$parents === null) {
            self::$parents = [];
            $walk = function(array $tree, ?string $parent) use (&$walk): void {
                foreach ($tree as $name => $definition) {
                    if ($parent !== null) {
                        self::$parents[$name] = $parent;
                    }
                    $walk($definition['nested'] ?? [], $name);
                }
            };
            $walk(self::definitions(), null);
        }
        $parents = [];
        while (isset(self::$parents[$permission])) {
            $permission = self::$parents[$permission];
            $parents[] = $permission;
        }

        return $parents;
    }
}
