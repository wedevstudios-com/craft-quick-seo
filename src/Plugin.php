<?php

namespace wedevstudios\quickseo;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\commerce\queue\jobs\CatalogPricing;
use craft\console\Application as ConsoleApplication;
use craft\events\CategoryGroupEvent;
use craft\events\ConfigEvent;
use craft\events\DeleteSiteEvent;
use craft\events\ElementEvent;
use craft\events\EntryTypeEvent;
use craft\events\MoveElementEvent;
use craft\events\RebuildConfigEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\SectionEvent;
use craft\events\TemplateEvent;
use craft\helpers\UrlHelper;
use craft\queue\Queue;
use craft\services\Categories;
use craft\services\Elements;
use craft\services\Entries;
use craft\services\Fields;
use craft\services\ProjectConfig;
use craft\services\Sites;
use craft\services\Structures;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use wedevstudios\quickseo\elements\Asset;
use wedevstudios\quickseo\fields\FieldInterface;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\gql\Schema as GqlSchema;
use wedevstudios\quickseo\helpers\ClassEvents;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\Requests;
use wedevstudios\quickseo\integrations\Blitz;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\schema\ProductItem;
use wedevstudios\quickseo\services\Alternates;
use wedevstudios\quickseo\services\Breadcrumbs;
use wedevstudios\quickseo\services\Caches;
use wedevstudios\quickseo\services\Content;
use wedevstudios\quickseo\services\CurrentPage;
use wedevstudios\quickseo\services\Defaults;
use wedevstudios\quickseo\services\Head;
use wedevstudios\quickseo\services\Identities;
use wedevstudios\quickseo\services\Inspector;
use wedevstudios\quickseo\services\Pages;
use wedevstudios\quickseo\services\Placeholders;
use wedevstudios\quickseo\services\Schemas;
use wedevstudios\quickseo\variables\QuickSeoVariable;
use yii\base\Event;
use yii\queue\ExecEvent;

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
                'alternates' => Alternates::class,
                'breadcrumbs' => Breadcrumbs::class,
                'caches' => Caches::class,
                'content' => Content::class,
                'currentPage' => CurrentPage::class,
                'defaults' => Defaults::class,
                'head' => Head::class,
                'identities' => Identities::class,
                'inspector' => Inspector::class,
                'pages' => Pages::class,
                'placeholders' => Placeholders::class,
                'schemas' => Schemas::class,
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

        // An alias has to be loaded before `instanceof` and type declarations know it.
        class_exists(Asset::class);
        interface_exists(FieldInterface::class);

        $this->registerFieldType();
        $this->registerProjectConfigHandlers();
        $this->registerHeadOutput();
        $this->registerContentHandlers();
        GqlSchema::register();
        Blitz::register();
        $this->registerPermissions();
        $this->registerCpRoutes();
    }

    public function getAlternates(): Alternates
    {
        return $this->get('alternates');
    }

    public function getBreadcrumbs(): Breadcrumbs
    {
        return $this->get('breadcrumbs');
    }

    public function getCaches(): Caches
    {
        return $this->get('caches');
    }

    public function getContent(): Content
    {
        return $this->get('content');
    }

    public function getDefaults(): Defaults
    {
        return $this->get('defaults');
    }

    public function getCurrentPage(): CurrentPage
    {
        return $this->get('currentPage');
    }

    public function getHead(): Head
    {
        return $this->get('head');
    }

    public function getIdentities(): Identities
    {
        return $this->get('identities');
    }

    public function getInspector(): Inspector
    {
        return $this->get('inspector');
    }

    public function getPages(): Pages
    {
        return $this->get('pages');
    }

    public function getPlaceholders(): Placeholders
    {
        return $this->get('placeholders');
    }

    public function getSchemas(): Schemas
    {
        return $this->get('schemas');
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
            $items['inspector'] = ['label' => Craft::t(self::HANDLE, 'Page inspector'), 'url' => 'quick-seo/inspector'];
        }
        if (Permissions::can(Permissions::MANAGE_SETTINGS)) {
            $items['settings'] = ['label' => Craft::t(self::HANDLE, 'Settings'), 'url' => 'quick-seo/settings'];
        }

        return $items;
    }

    private function registerFieldType(): void
    {
        ClassEvents::on(Fields::class, Fields::EVENT_REGISTER_FIELD_TYPES, static function(RegisterComponentTypesEvent $event): void {
            $event->types[] = SeoField::class;
        });
    }

    private function registerHeadOutput(): void
    {
        ClassEvents::on(CraftVariable::class, CraftVariable::EVENT_INIT, static function(Event $event): void {
            /** @var CraftVariable $variable */
            $variable = $event->sender;
            $variable->set('quickSeo', QuickSeoVariable::class);
        });
        ClassEvents::on(View::class, View::EVENT_AFTER_RENDER_PAGE_TEMPLATE, static function(TemplateEvent $event): void {
            if ($event->templateMode !== View::TEMPLATE_MODE_SITE || !Requests::isSite()) {
                return;
            }
            $plugin = self::getInstance();
            if (!$plugin->getHead()->isIndexable()) {
                Compat::setHeader('X-Robots-Tag', 'noindex, nofollow');
            }
            if ($plugin->getSettings()->automaticHead) {
                $event->output = $plugin->getHead()->inject($event->output, Craft::$app->getResponse()->getStatusCode());
            }
        });
    }

    /**
     * Keeps what the plugin cached about pages up to date where Craft's own cache tags don't.
     */
    private function registerContentHandlers(): void
    {
        $changed = static fn(ElementEvent $event) => self::getInstance()->getBreadcrumbs()->handleChange($event->element);
        foreach ([Elements::EVENT_AFTER_SAVE_ELEMENT, Elements::EVENT_AFTER_UPDATE_SLUG_AND_URI, Elements::EVENT_AFTER_DELETE_ELEMENT, Elements::EVENT_AFTER_RESTORE_ELEMENT] as $name) {
            ClassEvents::on(Elements::class, $name, $changed);
        }
        ClassEvents::on(Structures::class, Structures::EVENT_AFTER_MOVE_ELEMENT, static fn(MoveElementEvent $event) => self::getInstance()->getBreadcrumbs()->handleMove((int)$event->structureId));
        // Commerce's catalog prices change in a queue job, without any product being saved.
        if (class_exists(CatalogPricing::class)) {
            ClassEvents::on(Queue::class, Queue::EVENT_AFTER_EXEC, static function(ExecEvent $event): void {
                if ($event->job instanceof CatalogPricing) {
                    Compat::invalidateTags([ProductItem::PRICES_TAG]);
                }
            });
        }
    }

    private function registerProjectConfigHandlers(): void
    {
        // Resolve services when an event fires, not now, so handlers never hold a replaced instance.
        $changed = static fn(ConfigEvent $event) => self::getInstance()->getDefaults()->handleChange($event);
        Craft::$app->getProjectConfig()
            ->onAdd(self::PROJECT_CONFIG_PATH, $changed)
            ->onUpdate(self::PROJECT_CONFIG_PATH, $changed)
            ->onRemove(self::PROJECT_CONFIG_PATH, $changed);

        // The defaults are only in project config, so a rebuild carries them over as they are.
        ClassEvents::on(ProjectConfig::class, ProjectConfig::EVENT_REBUILD, static function(RebuildConfigEvent $event): void {
            $config = Craft::$app->getProjectConfig()->get(self::PROJECT_CONFIG_PATH);
            if (is_array($config) && $config !== []) {
                $event->config[self::PROJECT_CONFIG_PATH] = $config;
            }
        });

        ClassEvents::on(Sites::class, Sites::EVENT_AFTER_DELETE_SITE, static fn(DeleteSiteEvent $event) => self::getInstance()->getDefaults()->forget('site', $event->site->uid));
        ClassEvents::on(Entries::class, Entries::EVENT_AFTER_DELETE_SECTION, static fn(SectionEvent $event) => self::getInstance()->getDefaults()->forget('section', $event->section->uid));
        ClassEvents::on(Entries::class, Entries::EVENT_AFTER_DELETE_ENTRY_TYPE, static fn(EntryTypeEvent $event) => self::getInstance()->getDefaults()->forget('entryType', $event->entryType->uid));
        ClassEvents::on(Categories::class, Categories::EVENT_AFTER_DELETE_GROUP, static fn(CategoryGroupEvent $event) => self::getInstance()->getDefaults()->forget('categoryGroup', $event->categoryGroup->uid));
        // Project config changes to a site don't always clear Craft's caches; the plugin's hold its name and language.
        ClassEvents::on(Sites::class, Sites::EVENT_AFTER_SAVE_SITE, static fn() => self::getInstance()->getCaches()->invalidateAll());
    }

    protected function afterUninstall(): void
    {
        parent::afterUninstall();
        $this->getCaches()->invalidateAll();
    }

    /**
     * Changed settings change pages.
     */
    public function afterSaveSettings(): void
    {
        parent::afterSaveSettings();
        $this->getCaches()->invalidateAll();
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
                $event->rules['quick-seo/inspector'] = 'quick-seo/inspector/index';
                $event->rules['quick-seo/settings'] = 'quick-seo/settings/index';
            }
        );
    }
}
