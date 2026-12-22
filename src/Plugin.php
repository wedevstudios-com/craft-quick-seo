<?php

namespace wedevstudios\quickseo;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\console\Application as ConsoleApplication;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\UrlHelper;
use craft\services\UserPermissions;
use craft\web\UrlManager;
use wedevstudios\quickseo\helpers\ClassEvents;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\models\Settings;

/**
 * Quick SEO plugin.
 *
 * Meta tags, structured data, sitemaps, redirects, content analysis, Search Console, site audits and
 * AI-search controls for Craft CMS.
 *
 * @method static Plugin getInstance()
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const HANDLE = 'quick-seo';

    /** Where the plugin keeps its structure in project config. */
    public const PROJECT_CONFIG_PATH = 'quickSeo';

    public string $schemaVersion = '1.0.0';
    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;

    /**
     * @return array<string, mixed>
     */
    public static function config(): array
    {
        return [
            'components' => [
            ],
        ];
    }

    public function init(): void
    {
        parent::init();
        // A reinstall in the same process makes a new instance; its predecessor's handlers must go first.
        ClassEvents::detachAll();

        if (Craft::$app instanceof ConsoleApplication) {
            $this->controllerNamespace = 'wedevstudios\\quickseo\\console\\controllers';
        }

        $this->registerPermissions();
        $this->registerCpRoutes();
    }

    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();
        if ($item === null) {
            return null;
        }
        $subnav = $this->cpSubnav();
        if ($subnav === []) {
            return null;
        }

        $item['label'] = Craft::t(self::HANDLE, 'SEO');
        $item['url'] = reset($subnav)['url'];
        $item['subnav'] = $subnav;

        return $item;
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('quick-seo/settings'));
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    /**
     * Subnav items the current user may see.
     *
     * @return array<string, array{label: string, url: string}>
     */
    private function cpSubnav(): array
    {
        $items = [];
        if (Permissions::can(Permissions::VIEW_OVERVIEW)) {
            $items['overview'] = ['label' => Craft::t(self::HANDLE, 'Overview'), 'url' => 'quick-seo'];
        }
        if (Permissions::can(Permissions::MANAGE_SETTINGS)) {
            $items['settings'] = ['label' => Craft::t(self::HANDLE, 'Settings'), 'url' => 'quick-seo/settings'];
        }

        return $items;
    }

    private function registerPermissions(): void
    {
        ClassEvents::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            static function(RegisterUserPermissionsEvent $event): void {
                $event->permissions[] = [
                    'heading' => Craft::t(self::HANDLE, 'Quick SEO'),
                    'permissions' => Permissions::definitions(),
                ];
            }
        );
    }

    private function registerCpRoutes(): void
    {
        ClassEvents::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            static function(RegisterUrlRulesEvent $event): void {
                $event->rules['quick-seo'] = 'quick-seo/overview/index';
                $event->rules['quick-seo/settings'] = 'quick-seo/settings/index';
            }
        );
    }
}
