<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\elements\User;
use craft\models\Site;
use DateTime;
use Throwable;
use wedevstudios\quickseo\ai\HttpGenerator;
use wedevstudios\quickseo\errors\AiException;
use wedevstudios\quickseo\errors\AlertException;
use wedevstudios\quickseo\helpers\AiCrawlers;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Hosts;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\PublicApi;
use wedevstudios\quickseo\mcp\Tools;
use wedevstudios\quickseo\models\DefaultValues;
use wedevstudios\quickseo\models\Form;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Alerts;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The plugin's settings screens. Settings live in project config, so they are read-only where admin
 * changes are off.
 */
class SettingsController extends BaseSettingsController
{
    /** The screens whose fields are all plugin settings, by their part of the address. */
    private const SECTIONS = ['general', 'sitemaps', 'redirects', 'audit', 'alerts', 'assistants', 'indexnow'];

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
            'audit' => ['isConnected' => $plugin->getGoogle()->isConnected(), 'canConnect' => Permissions::can(Permissions::MANAGE_CONNECTIONS)],
            'assistants' => $this->assistants(),
            'alerts' => ['kinds' => Alerts::kinds(), 'channels' => $plugin->getAlerts()->channels(), 'lastRun' => $plugin->getScheduler()->lastRun()],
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
        $values = (array)$this->request->getBodyParam('settings', []);
        $wanted = $this->request->getBodyParam('alertKinds');
        if (is_array($wanted)) {
            // The form has what somebody wants to know, the setting what they don't: a new kind is on.
            $values['mutedAlerts'] = array_values(array_filter(Alerts::KINDS, static fn(string $kind): bool => !($wanted[$kind] ?? false)));
        }
        if (!$this->store($values)) {
            return $this->asModelFailure($plugin->getSettings(), Craft::t('quick-seo', 'Couldn’t save the settings.'), 'settings', [], ['section' => $section]);
        }

        return $this->asModelSuccess($plugin->getSettings(), Craft::t('quick-seo', 'Settings saved.'), 'settings');
    }

    /**
     * Sends a message that only shows whether it arrives. That changes nothing, so it's also there on the live site.
     */
    public function actionTestAlert(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $alerts = Plugin::getInstance()->getAlerts();
        $channel = (string)$this->request->getRequiredBodyParam('channel');
        if (!in_array($channel, $alerts->channels(), true)) {
            return $this->asFailure(Craft::t('quick-seo', 'Nothing is set up to send it to.'));
        }
        try {
            $alerts->test($channel);
        } catch (Throwable $e) {
            // The message can have the webhook's address, which is a secret.
            Craft::warning('A test alert didn’t go out: ' . $e::class, 'quick-seo');

            return $this->asFailure($e instanceof AlertException ? $e->getMessage() : ($channel === Alerts::EMAIL
                ? Craft::t('quick-seo', 'It couldn’t be sent. Check Craft’s email settings.')
                : Craft::t('quick-seo', 'There was no answer from the webhook.')));
        }

        return $this->asSuccess($channel === Alerts::EMAIL ? Craft::t('quick-seo', 'Sent. Look in the inbox.') : Craft::t('quick-seo', 'Sent. The webhook accepted it.'));
    }

    /**
     * Stops everything AI does for SEO, or lets it go on. It's no setting, so it's also there on the live site.
     */
    public function actionPause(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $isPaused = (bool)$this->request->getRequiredBodyParam('paused');
        Plugin::getInstance()->getAssistants()->setPaused($isPaused);

        return $this->asSuccess(
            $isPaused ? Craft::t('quick-seo', 'AI is paused.') : Craft::t('quick-seo', 'AI can go on.'),
            ['text' => $this->pauseText()],
        );
    }

    /**
     * Asks an AI provider which models it has for the key, which also shows whether the key works.
     */
    public function actionModels(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        if (Compat::isCraft6()) {
            throw new NotFoundHttpException();
        }
        $settings = clone Plugin::getInstance()->getSettings();
        if ($this->allowsAdminChanges()) {
            $typed = array_intersect_key((array)$this->request->getBodyParam('settings', []), array_flip(['aiProvider', 'aiUrl', 'aiKey']));
            $settings->setAttributes(array_diff_key($typed, Craft::$app->getConfig()->getConfigFromFile(Plugin::HANDLE)));
        }
        if (!$settings->validate(['aiProvider', 'aiUrl', 'aiKey'])) {
            return $this->asFailure(implode(' ', $settings->getFirstErrors()));
        }
        try {
            $models = (new HttpGenerator($settings))->models();
        } catch (AiException $e) {
            return $this->asFailure(AiException::explain($e->reason));
        }

        return $this->asSuccess(
            Craft::t('quick-seo', 'The key works. {number, plural, =0{The provider names no models.} one{There’s one model.} other{There are # models to choose from.}}', ['number' => count($models)]),
            ['models' => $models],
        );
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
     * What AI assistants and AI writing can do here, and how much was written.
     *
     * @return array<string, mixed>
     */
    private function assistants(): array
    {
        $plugin = Plugin::getInstance();
        $writer = $plugin->getWriter();
        $usage = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $usage[Craft::t('site', $site->getName())] = $writer->usage((int)$site->id);
        }

        $user = Craft::$app->getUser()->getIdentity();

        return [
            'isPaused' => $plugin->getAssistants()->isPaused(),
            'pauseText' => $this->pauseText(),
            'tools' => array_map(static fn(array $tool): array => ['permission' => Permissions::label($tool['permission'])] + $tool, Tools::list()),
            'serverUrl' => Compat::mcpUrl(),
            'isAdmin' => $user instanceof User && $user->admin,
            'hasOwnSettings' => !Compat::isCraft6(),
            'providers' => HttpGenerator::names(),
            'providerName' => $writer->generator()->name(),
            'problem' => $writer->generator()->problem(),
            'usage' => $usage,
        ];
    }

    private function pauseText(): string
    {
        $pause = Plugin::getInstance()->getAssistants()->pause();
        if ($pause === null) {
            return '';
        }
        $user = $pause['userId'] !== null ? Craft::$app->getUsers()->getUserById($pause['userId']) : null;
        $date = Craft::$app->getFormatter()->asDatetime($pause['date'], 'short');

        return $user !== null
            ? Craft::t('quick-seo', 'Paused by {name} on {date}.', ['name' => $user->getName(), 'date' => $date])
            : Craft::t('quick-seo', 'Paused on {date}.', ['date' => $date]);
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
