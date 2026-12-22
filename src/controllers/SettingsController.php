<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\models\Site;
use DateTime;
use wedevstudios\quickseo\helpers\AiCrawlers;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Hosts;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\PublicApi;
use wedevstudios\quickseo\models\DefaultValues;
use wedevstudios\quickseo\models\Form;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\Plugin;
use yii\base\Action;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The plugin's settings screens. Settings live in project config, so they are read-only where admin
 * changes are off.
 */
class SettingsController extends BaseCpController
{
    /** The screens whose fields are all plugin settings, by their part of the address. */
    private const SECTIONS = ['general', 'sitemaps', 'redirects', 'indexnow'];

    /**
     * @param Action<static> $action
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Permissions::MANAGE_SETTINGS);

        return true;
    }

    /**
     * @param Settings|null $settings What was typed, when saving it failed
     */
    public function actionIndex(string $section = 'general', ?Settings $settings = null): Response
    {
        if (!in_array($section, self::SECTIONS, true)) {
            throw new NotFoundHttpException();
        }
        $plugin = Plugin::getInstance();
        $variables = match ($section) {
            'sitemaps' => ['hosts' => $this->sitemaps(), 'sites' => $this->siteOptions()],
            'indexnow' => ['log' => $plugin->getIndexNow()->log(), 'isLive' => Indexing::isAllowed(), 'keyUrls' => $this->keyUrls()],
            'redirects' => [],
            default => [
                'environment' => Compat::environment(),
                'isLive' => Indexing::isAllowed(),
                'lastRun' => $plugin->getScheduler()->lastRun(),
                'command' => 'php ' . Craft::getAlias('@root') . '/craft quick-seo/scheduler/run',
            ],
        };

        return $this->screen($section, ['settings' => $settings ?? $plugin->getSettings()] + $variables, 'quick-seo/settings/save');
    }

    public function actionSave(): ?Response
    {
        $this->requireChanges();
        $plugin = Plugin::getInstance();
        $section = (string)$this->request->getBodyParam('section', 'general');
        if (!$this->store((array)$this->request->getBodyParam('settings', []))) {
            return $this->asModelFailure($plugin->getSettings(), Craft::t('quick-seo', 'Couldn’t save the settings.'), 'settings', [], ['section' => $section]);
        }

        return $this->asModelSuccess($plugin->getSettings(), Craft::t('quick-seo', 'Settings saved.'), 'settings');
    }

    /**
     * robots.txt and the other files at the root of a host.
     *
     * @param Form|null $form What was typed, when saving it failed
     */
    public function actionFiles(?Form $form = null): Response
    {
        $files = Plugin::getInstance()->getRootFiles();
        $site = $this->host((string)$this->request->getParam('for', ''));
        $own = Plugin::getInstance()->getDefaults()->get('site', null, $site->uid);

        return $this->screen('files', [
            'form' => $form ?? Form::of($own),
            'settings' => Plugin::getInstance()->getSettings(),
            'site' => $site,
            'hosts' => Hosts::all(),
            'root' => Hosts::root($site),
            'defaultRules' => $files::DEFAULT_RULES,
            'served' => $files->robots($site),
            'isLive' => Indexing::isAllowed(),
            'onDisk' => array_values(array_filter(['robots.txt', 'ads.txt', '.well-known/security.txt', 'security.txt'], $files->isOnDisk(...))),
        ], 'quick-seo/settings/save-files', ['for' => $site->handle]);
    }

    public function actionSaveFiles(): ?Response
    {
        $this->requireChanges();
        $site = $this->host((string)$this->request->getBodyParam('for', ''));
        $typed = array_intersect_key((array)$this->request->getBodyParam('files', []), array_flip(DefaultValues::FILES));
        $problems = Plugin::getInstance()->getRootFiles()->problems($typed);
        if ($problems !== []) {
            return $this->asModelFailure(Form::of($typed, $problems), Craft::t('quick-seo', 'Couldn’t save the files.'), 'form');
        }
        $this->store((array)$this->request->getBodyParam('settings', []));
        $defaults = Plugin::getInstance()->getDefaults();
        $defaults->save('site', null, $site->uid, $typed + $defaults->get('site', null, $site->uid));

        return $this->asModelSuccess(Form::of([]), Craft::t('quick-seo', 'Files saved.'), 'form');
    }

    /**
     * What AI companies may do with a host's pages, and what's there for their tools.
     */
    public function actionAi(): Response
    {
        $plugin = Plugin::getInstance();
        $files = $plugin->getRootFiles();
        $site = $this->host((string)$this->request->getParam('for', ''));
        $crawlers = [];
        foreach (AiCrawlers::all() as $name => $crawler) {
            $crawlers[$crawler['kind']][$name] = $crawler['operator'];
        }

        return $this->screen('ai', [
            'settings' => $plugin->getSettings(),
            'site' => $site,
            'hosts' => Hosts::all(),
            'root' => Hosts::root($site),
            'crawlers' => $crawlers,
            'blocked' => $files->blockedAi($site),
            'typed' => $files->typedAi($site),
            'served' => $files->robots($site),
            'isLive' => Indexing::isAllowed(),
            'onDisk' => array_values(array_filter(['robots.txt', 'llms.txt', '.well-known/api-catalog'], $files->isOnDisk(...))),
            'api' => PublicApi::url($site),
        ], 'quick-seo/settings/save-ai', ['for' => $site->handle]);
    }

    public function actionSaveAi(): ?Response
    {
        $this->requireChanges();
        $plugin = Plugin::getInstance();
        $site = $this->host((string)$this->request->getBodyParam('for', ''));
        if (!$this->store((array)$this->request->getBodyParam('settings', []))) {
            return $this->asModelFailure($plugin->getSettings(), Craft::t('quick-seo', 'Couldn’t save the settings.'), 'settings');
        }
        $stored = $values = $plugin->getDefaults()->get('site', null, $site->uid);
        foreach (array_intersect_key((array)$this->request->getBodyParam('allowed', []), DefaultValues::AI) as $kind => $isAllowed) {
            $values[DefaultValues::AI[$kind]] = $isAllowed ? null : DefaultValues::BLOCK;
        }
        if (array_filter($values, static fn(mixed $value): bool => $value !== null) !== $stored) {
            $plugin->getDefaults()->save('site', null, $site->uid, $values);
        }

        return $this->asModelSuccess($plugin->getSettings(), Craft::t('quick-seo', 'Settings saved.'), 'settings');
    }

    /**
     * @param array<string, mixed> $variables
     * @param array<string, string> $params What the screen's address needs
     */
    private function screen(string $section, array $variables, string $action, array $params = []): Response
    {
        $sections = [
            'general' => Craft::t('quick-seo', 'General'),
            'sitemaps' => Craft::t('quick-seo', 'Sitemaps'),
            'redirects' => Craft::t('quick-seo', 'Redirects'),
            'files' => Craft::t('quick-seo', 'robots.txt and other files'),
            'ai' => Craft::t('quick-seo', 'AI search'),
            'indexnow' => Craft::t('quick-seo', 'IndexNow'),
        ];
        $readOnly = !$this->allowsAdminChanges();
        $path = $section === 'general' ? 'quick-seo/settings' : "quick-seo/settings/$section";
        $crumbs = [['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo']];
        if ($section !== 'general') {
            $crumbs[] = ['label' => Craft::t('quick-seo', 'Settings'), 'url' => 'quick-seo/settings'];
        }
        $screen = $this->asCpScreen()
            ->title($section === 'general' ? Craft::t('quick-seo', 'Settings') : $sections[$section])
            ->selectedSubnavItem('settings')
            ->crumbs($crumbs)
            ->pageSidebarTemplate('quick-seo/settings/_nav', ['sections' => $sections, 'section' => $section])
            ->contentTemplate("quick-seo/settings/$section", $variables + [
                'section' => $section,
                'readOnly' => $readOnly,
                'fromFile' => array_keys(Craft::$app->getConfig()->getConfigFromFile(Plugin::HANDLE)),
            ]);
        if (!$readOnly) {
            $screen->action($action)->redirectUrl($path . ($params !== [] ? '?' . http_build_query($params) : ''));
        }

        return $screen;
    }

    private function requireChanges(): void
    {
        $this->requirePostRequest();
        if (!$this->allowsAdminChanges()) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'Administrative changes are disallowed in this environment.'));
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    private function store(array $values): bool
    {
        $plugin = Plugin::getInstance();
        $values = array_intersect_key($values, $plugin->getSettings()->getAttributes());

        return $values === [] || Craft::$app->getPlugins()->savePluginSettings($plugin, $values);
    }

    /**
     * The site a host's files are set up on.
     */
    private function host(string $handle): Site
    {
        $site = $handle !== '' ? Craft::$app->getSites()->getSiteByHandle($handle) : Craft::$app->getSites()->getPrimarySite();
        if ($site === null) {
            throw new NotFoundHttpException(Craft::t('quick-seo', 'That site doesn’t exist.'));
        }

        return Hosts::main($site);
    }

    /**
     * The sitemaps there are now, by the address of their index.
     *
     * @return array<string, array<int, array{name: string, url: string, label: string, count: int, lastmod: ?DateTime, site: string}>>
     */
    private function sitemaps(): array
    {
        $sitemaps = Plugin::getInstance()->getSitemaps();
        $hosts = [];
        foreach (Hosts::all() as $main) {
            $hosts[$sitemaps->indexUrl($main)] = array_map(static fn(array $file): array => [
                'name' => "$file[name].xml",
                'url' => $file['url'],
                'label' => $file['label'],
                'count' => $file['count'],
                'lastmod' => $file['lastmod'] !== null ? new DateTime("$file[lastmod] UTC") : null,
                'site' => Craft::t('site', (string)Craft::$app->getSites()->getSiteById($file['siteId'])?->getName()),
            ], $sitemaps->files($main));
        }

        return $hosts;
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private function siteOptions(): array
    {
        $options = [['label' => Craft::t('quick-seo', 'All sites'), 'value' => '']];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $options[] = ['label' => Craft::t('site', $site->getName()), 'value' => (string)$site->uid];
        }

        return $options;
    }

    /**
     * @return string[]
     */
    private function keyUrls(): array
    {
        $key = Plugin::getInstance()->getIndexNow()->key();

        return array_map(static fn(Site $site): string => Hosts::root($site) . "$key.txt", Hosts::all());
    }
}
