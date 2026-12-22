<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\helpers\ProjectConfig;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Activity;
use yii\base\Action;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * What the settings screens share: the list of screens beside them, and saving to project config only where that's
 * allowed.
 */
abstract class BaseSettingsController extends BaseCpController
{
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
     * @param array<string, mixed> $variables
     * @param string|null $action What saving the screen does; without it, the screen has its own forms
     * @param array<string, string> $params What the screen's address needs
     */
    protected function screen(string $section, array $variables, ?string $action = null, array $params = []): Response
    {
        $sections = [
            'general' => Craft::t('quick-seo', 'General'),
            'sitemaps' => Craft::t('quick-seo', 'Sitemaps'),
            'redirects' => Craft::t('quick-seo', 'Redirects'),
            'audit' => Craft::t('quick-seo', 'Audit'),
            'alerts' => Craft::t('quick-seo', 'Alerts'),
            'files' => Craft::t('quick-seo', 'robots.txt and other files'),
            'ai' => Craft::t('quick-seo', 'AI search'),
            'assistants' => Craft::t('quick-seo', 'AI writing and assistants'),
            'indexnow' => Craft::t('quick-seo', 'IndexNow'),
        ];
        if (Permissions::can(Permissions::MANAGE_CONNECTIONS)) {
            $sections['google'] = Craft::t('quick-seo', 'Search Console');
        }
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
        if (!$readOnly && $action !== null) {
            $screen->action($action)->redirectUrl($path . ($params !== [] ? '?' . http_build_query($params) : ''));
        }

        return $screen;
    }

    protected function requireChanges(): void
    {
        $this->requirePostRequest();
        if (!$this->allowsAdminChanges()) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'Administrative changes are disallowed in this environment.'));
        }
    }

    /**
     * Saves some of the plugin's settings and leaves the others as they are.
     *
     * @param array<string, mixed> $values
     */
    protected function store(array $values): bool
    {
        $plugin = Plugin::getInstance();
        $names = $plugin->getSettings()->getAttributes();
        $values = array_intersect_key($values, $names);
        if ($values === []) {
            return true;
        }
        // Craft keeps nothing but what it's given, so what other screens saved comes along. That's what project config
        // has, not the settings as they are now: config/quick-seo.php can have others for this environment only.
        $stored = ProjectConfig::unpackAssociativeArrays((array)Craft::$app->getProjectConfig()->get('plugins.' . Plugin::HANDLE . '.settings'));
        $before = new Settings();
        $before->setAttributes($stored);
        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, $values + array_intersect_key($stored, $names))) {
            return false;
        }
        $after = clone $before;
        $after->setAttributes($values);
        $plugin->getActivity()->logDifference(Activity::SETTINGS, Craft::t('quick-seo', 'Settings'), $before->getAttributes(), $after->getAttributes());

        return true;
    }
}
