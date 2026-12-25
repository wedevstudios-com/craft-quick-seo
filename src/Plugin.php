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
use craft\services\Dashboard;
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
use wedevstudios\quickseo\helpers\IndexColumns;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\Requests;
use wedevstudios\quickseo\integrations\Blitz;
use wedevstudios\quickseo\mcp\Tools;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\schema\ProductItem;
use wedevstudios\quickseo\services\Activity;
use wedevstudios\quickseo\services\AiTraffic;
use wedevstudios\quickseo\services\Alerts;
use wedevstudios\quickseo\services\Alternates;
use wedevstudios\quickseo\services\Analysis;
use wedevstudios\quickseo\services\Assistants;
use wedevstudios\quickseo\services\AuditIssues;
use wedevstudios\quickseo\services\Audits;
use wedevstudios\quickseo\services\Breadcrumbs;
use wedevstudios\quickseo\services\Caches;
use wedevstudios\quickseo\services\Content;
use wedevstudios\quickseo\services\CurrentPage;
use wedevstudios\quickseo\services\Defaults;
use wedevstudios\quickseo\services\FieldSetup;
use wedevstudios\quickseo\services\Google;
use wedevstudios\quickseo\services\Head;
use wedevstudios\quickseo\services\Identities;
use wedevstudios\quickseo\services\Imports;
use wedevstudios\quickseo\services\IndexMonitor;
use wedevstudios\quickseo\services\IndexNow;
use wedevstudios\quickseo\services\Inspector;
use wedevstudios\quickseo\services\LinkChecks;
use wedevstudios\quickseo\services\Links;
use wedevstudios\quickseo\services\LlmsTxt;
use wedevstudios\quickseo\services\MarkdownViews;
use wedevstudios\quickseo\services\NotFound;
use wedevstudios\quickseo\services\Overview;
use wedevstudios\quickseo\services\PageEditor;
use wedevstudios\quickseo\services\PageFiles;
use wedevstudios\quickseo\services\PageIndex;
use wedevstudios\quickseo\services\PageMoves;
use wedevstudios\quickseo\services\Pages;
use wedevstudios\quickseo\services\PageSpeed;
use wedevstudios\quickseo\services\PersonalData;
use wedevstudios\quickseo\services\Placeholders;
use wedevstudios\quickseo\services\Previews;
use wedevstudios\quickseo\services\RedirectFiles;
use wedevstudios\quickseo\services\Redirects;
use wedevstudios\quickseo\services\RootFiles;
use wedevstudios\quickseo\services\Scheduler;
use wedevstudios\quickseo\services\Schemas;
use wedevstudios\quickseo\services\SearchConsole;
use wedevstudios\quickseo\services\SearchReports;
use wedevstudios\quickseo\services\Sitemaps;
use wedevstudios\quickseo\services\Writer;
use wedevstudios\quickseo\variables\QuickSeoVariable;
use wedevstudios\quickseo\widgets\Overview as OverviewWidget;
use wedevstudios\quickseo\widgets\Pages as PagesWidget;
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
                'activity' => Activity::class,
                'aiTraffic' => AiTraffic::class,
                'alerts' => Alerts::class,
                'alternates' => Alternates::class,
                'analysis' => Analysis::class,
                'assistants' => Assistants::class,
                'auditIssues' => AuditIssues::class,
                'audits' => Audits::class,
                'imports' => Imports::class,
                'pageFiles' => PageFiles::class,
                'personalData' => PersonalData::class,
                'breadcrumbs' => Breadcrumbs::class,
                'caches' => Caches::class,
                'content' => Content::class,
                'currentPage' => CurrentPage::class,
                'defaults' => Defaults::class,
                'fieldSetup' => FieldSetup::class,
                'google' => Google::class,
                'head' => Head::class,
                'identities' => Identities::class,
                'indexMonitor' => IndexMonitor::class,
                'indexNow' => IndexNow::class,
                'inspector' => Inspector::class,
                'linkChecks' => LinkChecks::class,
                'links' => Links::class,
                'llmsTxt' => LlmsTxt::class,
                'markdownViews' => MarkdownViews::class,
                'notFound' => NotFound::class,
                'overview' => Overview::class,
                'pageEditor' => PageEditor::class,
                'pageIndex' => PageIndex::class,
                'pageMoves' => PageMoves::class,
                'pages' => Pages::class,
                'pageSpeed' => PageSpeed::class,
                'placeholders' => Placeholders::class,
                'previews' => Previews::class,
                'redirectFiles' => RedirectFiles::class,
                'redirects' => Redirects::class,
                'rootFiles' => RootFiles::class,
                'scheduler' => Scheduler::class,
                'schemas' => Schemas::class,
                'searchConsole' => SearchConsole::class,
                'searchReports' => SearchReports::class,
                'sitemaps' => Sitemaps::class,
                'writer' => Writer::class,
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
        $this->registerSiteRoutes();
        $this->registerRedirects();
        $this->registerCpRoutes();
        $this->registerCpAdditions();
        Compat::registerAiTask();
        Compat::registerMcpCapability(Tools::class);
        // All scheduled work runs from one command, or on Craft 6 from Laravel's scheduler too.
        Compat::scheduleEveryFiveMinutes('quick-seo:scheduler', static fn() => self::getInstance()->getScheduler()->run());
    }

    public function getActivity(): Activity
    {
        return $this->get('activity');
    }

    public function getAssistants(): Assistants
    {
        return $this->get('assistants');
    }

    public function getAiTraffic(): AiTraffic
    {
        return $this->get('aiTraffic');
    }

    public function getAlternates(): Alternates
    {
        return $this->get('alternates');
    }

    public function getAnalysis(): Analysis
    {
        return $this->get('analysis');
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

    public function getFieldSetup(): FieldSetup
    {
        return $this->get('fieldSetup');
    }

    public function getGoogle(): Google
    {
        return $this->get('google');
    }

    public function getHead(): Head
    {
        return $this->get('head');
    }

    public function getIdentities(): Identities
    {
        return $this->get('identities');
    }

    public function getIndexMonitor(): IndexMonitor
    {
        return $this->get('indexMonitor');
    }

    public function getIndexNow(): IndexNow
    {
        return $this->get('indexNow');
    }

    public function getInspector(): Inspector
    {
        return $this->get('inspector');
    }

    public function getLlmsTxt(): LlmsTxt
    {
        return $this->get('llmsTxt');
    }

    public function getMarkdownViews(): MarkdownViews
    {
        return $this->get('markdownViews');
    }

    public function getNotFound(): NotFound
    {
        return $this->get('notFound');
    }

    public function getOverview(): Overview
    {
        return $this->get('overview');
    }

    public function getPageEditor(): PageEditor
    {
        return $this->get('pageEditor');
    }

    public function getPageIndex(): PageIndex
    {
        return $this->get('pageIndex');
    }

    public function getPageMoves(): PageMoves
    {
        return $this->get('pageMoves');
    }

    public function getPages(): Pages
    {
        return $this->get('pages');
    }

    public function getPlaceholders(): Placeholders
    {
        return $this->get('placeholders');
    }

    public function getPreviews(): Previews
    {
        return $this->get('previews');
    }

    public function getRedirectFiles(): RedirectFiles
    {
        return $this->get('redirectFiles');
    }

    public function getRedirects(): Redirects
    {
        return $this->get('redirects');
    }

    public function getRootFiles(): RootFiles
    {
        return $this->get('rootFiles');
    }

    public function getScheduler(): Scheduler
    {
        return $this->get('scheduler');
    }

    public function getSchemas(): Schemas
    {
        return $this->get('schemas');
    }

    public function getSearchConsole(): SearchConsole
    {
        return $this->get('searchConsole');
    }

    public function getSearchReports(): SearchReports
    {
        return $this->get('searchReports');
    }

    public function getSitemaps(): Sitemaps
    {
        return $this->get('sitemaps');
    }

    public function getImports(): Imports
    {
        return $this->get('imports');
    }

    public function getPageFiles(): PageFiles
    {
        return $this->get('pageFiles');
    }

    public function getPersonalData(): PersonalData
    {
        return $this->get('personalData');
    }

    public function getWriter(): Writer
    {
        return $this->get('writer');
    }

    public function getAlerts(): Alerts
    {
        return $this->get('alerts');
    }

    public function getAudits(): Audits
    {
        return $this->get('audits');
    }

    public function getAuditIssues(): AuditIssues
    {
        return $this->get('auditIssues');
    }

    public function getLinkChecks(): LinkChecks
    {
        return $this->get('linkChecks');
    }

    public function getLinks(): Links
    {
        return $this->get('links');
    }

    public function getPageSpeed(): PageSpeed
    {
        return $this->get('pageSpeed');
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

        // Somebody is using the control panel, so what's overdue gets done.
        $this->getScheduler()->catchUp();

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
        if (Permissions::can(Permissions::VIEW_OVERVIEW) || Permissions::can(Permissions::BULK_EDIT)) {
            $items['content'] = ['label' => Craft::t(self::HANDLE, 'Content'), 'url' => 'quick-seo/content'];
        }
        if (Permissions::can(Permissions::VIEW_OVERVIEW)) {
            $items['audit'] = ['label' => Craft::t(self::HANDLE, 'Audit'), 'url' => 'quick-seo/audit'];
        }
        if (Permissions::can(Permissions::VIEW_REDIRECTS)) {
            $items['redirects'] = ['label' => Craft::t(self::HANDLE, 'Redirects'), 'url' => 'quick-seo/redirects'];
        }
        if (Permissions::can(Permissions::VIEW_SEARCH_CONSOLE)) {
            $items['search-console'] = ['label' => Craft::t(self::HANDLE, 'Search Console'), 'url' => 'quick-seo/search-console'];
        }
        if (Permissions::can(Permissions::VIEW_OVERVIEW)) {
            $items['ai-search'] = ['label' => Craft::t(self::HANDLE, 'AI search'), 'url' => 'quick-seo/ai-search'];
        }
        if (Permissions::can(Permissions::MANAGE_SETTINGS)) {
            $items['defaults'] = ['label' => Craft::t(self::HANDLE, 'Defaults'), 'url' => 'quick-seo/defaults'];
        }
        if (Permissions::can(Permissions::EDIT_SITE_IDENTITY)) {
            $items['identity'] = ['label' => Craft::t(self::HANDLE, 'Site identity'), 'url' => 'quick-seo/identity'];
        }
        if (Permissions::can(Permissions::VIEW_ACTIVITY)) {
            $items['activity'] = ['label' => Craft::t(self::HANDLE, 'Activity'), 'url' => 'quick-seo/activity'];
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
            $status = Craft::$app->getResponse()->getStatusCode();
            if ($plugin->getSettings()->automaticHead) {
                $event->output = $plugin->getHead()->inject($event->output, $status);
            }
            $event->output = $plugin->getMarkdownViews()->answer($event->output, $status);
            $plugin->getAiTraffic()->noteRequest($status);
        });
    }

    /**
     * Keeps what the plugin cached about pages up to date where Craft's own cache tags don't.
     */
    private function registerContentHandlers(): void
    {
        $changed = static function(ElementEvent $event): void {
            self::getInstance()->getBreadcrumbs()->handleChange($event->element);
            self::getInstance()->getPageIndex()->noteChange($event->element);
            self::getInstance()->getPageIndex()->noteAsset($event->element, true);
            self::getInstance()->getSitemaps()->noteAsset($event->element, true);
        };
        ClassEvents::on(Elements::class, Elements::EVENT_BEFORE_SAVE_ELEMENT, static function(ElementEvent $event): void {
            self::getInstance()->getPageIndex()->noteAsset($event->element, false);
            self::getInstance()->getSitemaps()->noteAsset($event->element, false);
        });
        // When it's deleted for good, its rows in the index go with it.
        ClassEvents::on(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT, static fn(ElementEvent $event) => self::getInstance()->getPageIndex()->handleDelete($event->element));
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

    /**
     * Answers for addresses without a page, and rules for pages that move.
     */
    private function registerRedirects(): void
    {
        Compat::onMissingPage(static fn(): ?array => self::getInstance()->getRedirects()->answerMissing());
        Compat::beforePages(static fn(): bool => self::getInstance()->getRedirects()->isReplaced());

        foreach ([Elements::EVENT_BEFORE_SAVE_ELEMENT, Elements::EVENT_BEFORE_UPDATE_SLUG_AND_URI] as $name) {
            ClassEvents::on(Elements::class, $name, static fn(ElementEvent $event) => self::getInstance()->getPageMoves()->noteBefore($event->element));
        }
        foreach ([Elements::EVENT_AFTER_SAVE_ELEMENT, Elements::EVENT_AFTER_UPDATE_SLUG_AND_URI] as $name) {
            ClassEvents::on(Elements::class, $name, static fn(ElementEvent $event) => self::getInstance()->getPageMoves()->noteAfter($event->element));
        }
        ClassEvents::on(Elements::class, Elements::EVENT_BEFORE_DELETE_ELEMENT, static fn(ElementEvent $event) => self::getInstance()->getPageMoves()->noteDeletion($event->element));
        ClassEvents::on(Elements::class, Elements::EVENT_BEFORE_DELETE_FOR_SITE, static fn(ElementEvent $event) => self::getInstance()->getPageMoves()->noteDeletion($event->element, false));
        foreach ([Elements::EVENT_AFTER_DELETE_ELEMENT, Elements::EVENT_AFTER_DELETE_FOR_SITE] as $name) {
            ClassEvents::on(Elements::class, $name, static fn(ElementEvent $event) => self::getInstance()->getPageMoves()->handleDeletion($event->element));
        }
        ClassEvents::on(Elements::class, Elements::EVENT_AFTER_RESTORE_ELEMENT, static fn(ElementEvent $event) => self::getInstance()->getPageMoves()->handleRestore($event->element));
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
        ClassEvents::on(Sites::class, Sites::EVENT_AFTER_SAVE_SITE, static function(): void {
            self::getInstance()->getCaches()->invalidateAll();
            self::getInstance()->getAnalysis()->forgetSites();
            self::getInstance()->getAudits()->forgetSites();
            self::getInstance()->getLinks()->forgetSites();
            self::getInstance()->getPageIndex()->rebuild();
        });
    }

    protected function afterInstall(): void
    {
        parent::afterInstall();
        $this->getPageIndex()->rebuild();
        // The queue may not run for a while, and a sitemap shouldn't be empty until then.
        Craft::$app->onAfterRequest(static fn() => self::getInstance()?->getPageIndex()->headStart());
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

    /**
     * What the plugin adds to Craft's own screens.
     */
    private function registerCpAdditions(): void
    {
        IndexColumns::register();
        ClassEvents::on(Dashboard::class, Dashboard::EVENT_REGISTER_WIDGET_TYPES, static function(RegisterComponentTypesEvent $event): void {
            array_push($event->types, OverviewWidget::class, PagesWidget::class);
        });
    }

    /**
     * The files at the root of a host. A route of the site's own for the same address comes first.
     */
    private function registerSiteRoutes(): void
    {
        ClassEvents::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, static function(RegisterUrlRulesEvent $event): void {
            $event->rules += self::getInstance()->siteRules();
        });
    }

    /**
     * @return array<string, string>
     */
    private function siteRules(): array
    {
        $settings = $this->getSettings();
        $rules = $files = [];
        if ($settings->sitemap) {
            $files[] = 'sitemap\.(?:xml|css)';
            $files[] = Sitemaps::NAME . '\.xml';
        }
        if ($settings->robotsTxt) {
            $files[] = 'robots\.txt';
        }
        if ($settings->llmsTxt) {
            $files[] = 'llms\.txt';
        }
        if ($settings->apiCatalog) {
            $rules['.well-known/api-catalog'] = 'quick-seo/files/api-catalog';
        }
        if ($settings->indexNow) {
            $files[] = $this->getIndexNow()->key() . '\.txt';
        }
        $site = Craft::$app->getSites()->getCurrentSite();
        if ($this->getRootFiles()->text($site, 'adsTxt') !== null) {
            $files[] = 'ads\.txt';
        }
        if ($this->getRootFiles()->text($site, 'securityTxt') !== null) {
            $files[] = 'security\.txt';
            $rules['.well-known/<name:security\.txt>'] = 'quick-seo/files/show';
        }

        return $rules + array_fill_keys(array_map(static fn(string $file): string => "<name:$file>", $files), 'quick-seo/files/show');
    }

    private function registerCpRoutes(): void
    {
        ClassEvents::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            static function(RegisterUrlRulesEvent $event): void {
                $event->rules['quick-seo'] = 'quick-seo/overview/index';
                $event->rules['quick-seo/content'] = 'quick-seo/content/index';
                $event->rules['quick-seo/content/suggestions'] = 'quick-seo/writer/index';
                $event->rules['quick-seo/content/files'] = 'quick-seo/page-files/index';
                $event->rules['quick-seo/activity'] = 'quick-seo/activity/index';
                $event->rules['quick-seo/ai-search'] = 'quick-seo/ai-search/index';
                $event->rules['quick-seo/search-console'] = 'quick-seo/search-console/index';
                $event->rules['quick-seo/audit'] = 'quick-seo/audit/index';
                $event->rules['quick-seo/audit/links'] = 'quick-seo/audit/links';
                $event->rules['quick-seo/audit/pagespeed'] = 'quick-seo/audit/page-speed';
                $event->rules['quick-seo/audit/inspector'] = 'quick-seo/inspector/index';
                $event->rules['quick-seo/defaults'] = 'quick-seo/defaults/index';
                $event->rules['quick-seo/defaults/<scope:(section|entryType|categoryGroup|productType)>/<uid:[a-f0-9\-]{36}>'] = 'quick-seo/defaults/index';
                $event->rules['quick-seo/identity'] = 'quick-seo/identity/index';
                $event->rules['quick-seo/redirects'] = 'quick-seo/redirects/index';
                $event->rules['quick-seo/redirects/not-found'] = 'quick-seo/redirects/not-found';
                $event->rules['quick-seo/redirects/files'] = 'quick-seo/redirects/files';
                $event->rules['quick-seo/redirects/new'] = 'quick-seo/redirects/edit';
                $event->rules['quick-seo/redirects/<id:\d+>'] = 'quick-seo/redirects/edit';
                $event->rules['quick-seo/setup'] = 'quick-seo/setup/index';
                $event->rules['quick-seo/setup/<step:(plugins|field|identity|titles|check)>'] = 'quick-seo/setup/index';
                $event->rules['quick-seo/settings'] = 'quick-seo/settings/index';
                $event->rules['quick-seo/settings/files'] = 'quick-seo/settings/files';
                $event->rules['quick-seo/settings/ai'] = 'quick-seo/settings/ai';
                $event->rules['quick-seo/settings/google'] = 'quick-seo/google/index';
                $event->rules['quick-seo/settings/import'] = 'quick-seo/import/index';
                $event->rules['quick-seo/settings/google/callback'] = 'quick-seo/google/callback';
                $event->rules['quick-seo/settings/<section:sitemaps|redirects|indexnow|audit|alerts|assistants>'] = 'quick-seo/settings/index';
            }
        );
    }
}
