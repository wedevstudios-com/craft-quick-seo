<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\helpers\UrlHelper;
use wedevstudios\quickseo\errors\GoogleException;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\Plugin;
use yii\base\Action;
use yii\web\BadRequestHttpException;
use yii\web\Response;

/**
 * The connection with Google Search Console. It isn't project config: each environment has its own, and it can be made
 * where admin changes are off.
 */
class GoogleController extends BaseSettingsController
{
    /** Where Google sends people back to, and what's remembered about them until then. */
    private const CALLBACK = 'quick-seo/settings/google/callback';
    private const SESSION = 'quick-seo:google';

    /** Minutes somebody has to answer Google's questions. */
    private const MINUTES = 30;

    /**
     * @param Action<static> $action
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Permissions::MANAGE_CONNECTIONS);

        return true;
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $google = $plugin->getGoogle();
        $connection = $google->connection();
        [$properties, $problem] = $google->isConnected() ? $this->properties() : [[], null];
        $sites = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if ($site->hasUrls) {
                $sites[] = [
                    'site' => $site,
                    'state' => $state = $plugin->getSearchConsole()->stateOf((int)$site->id),
                    'fits' => array_values(array_filter($properties, static fn(string $property): bool => $property === ($state['property'] ?? null) || $plugin->getSearchConsole()::covers($property, $site))),
                ];
            }
        }
        $settings = $plugin->getSettings();

        return $this->screen('google', [
            'names' => ['id' => ltrim($settings->googleClientId, '$'), 'secret' => ltrim($settings->googleClientSecret, '$')],
            'isSet' => $google->whatIsSet(),
            'settings' => $settings,
            'callback' => self::callback(),
            'isConnected' => $google->isConnected(),
            'canWrite' => $google->canWrite(),
            'connection' => $connection,
            'user' => isset($connection['userId']) ? Craft::$app->getUsers()->getUserById((int)$connection['userId']) : null,
            'problem' => $problem,
            'rows' => $sites,
            'explain' => array_map(GoogleException::explain(...), array_combine(GoogleException::REASONS, GoogleException::REASONS)),
            'isLive' => Indexing::isAllowed(),
        ]);
    }

    /**
     * Sends somebody to Google to let Quick SEO in.
     */
    public function actionConnect(): Response
    {
        $this->requirePostRequest();
        $google = Plugin::getInstance()->getGoogle();
        if (!$google->isConfigured()) {
            return $this->back(Craft::t('quick-seo', 'The client ID or secret is missing.'));
        }
        $canWrite = (bool)$this->request->getBodyParam('canWrite');
        $proof = Craft::$app->getSecurity()->generateRandomString(40);
        Craft::$app->getSession()->set(self::SESSION, ['proof' => $proof, 'until' => time() + self::MINUTES * 60]);

        return $this->redirect($google->authUrl(self::callback(), $proof, $canWrite));
    }

    /**
     * Where Google sends people back to. It's a plain link, so what it does depends on the proof that this
     * session asked for it, which is good for one time.
     */
    public function actionCallback(): Response
    {
        $session = Craft::$app->getSession();
        $asked = $session->get(self::SESSION);
        $session->remove(self::SESSION);
        $proof = (string)$this->request->getQueryParam('state', '');
        if (!is_array($asked) || $proof === '' || !hash_equals((string)$asked['proof'], $proof) || $asked['until'] < time()) {
            throw new BadRequestHttpException(Craft::t('quick-seo', 'This answer from Google doesn’t belong to a question of yours. Start again from the settings.'));
        }
        $code = (string)$this->request->getQueryParam('code', '');
        if ($code === '') {
            return $this->back(Craft::t('quick-seo', 'Access wasn’t given at Google, so nothing was connected.'));
        }
        $plugin = Plugin::getInstance();
        try {
            $plugin->getGoogle()->connect($code, self::callback(), (int)Craft::$app->getUser()->getId());
            $this->forgetProperties();
            $properties = $plugin->getSearchConsole()->properties();
        } catch (GoogleException $e) {
            return $this->back(GoogleException::explain($e->reason));
        }
        $found = 0;
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $state = $site->hasUrls ? $plugin->getSearchConsole()->stateOf((int)$site->id) : null;
            if ($state !== null && in_array($state['property'], $properties, true)) {
                $plugin->getSearchConsole()->queueSync((int)$site->id);
                $found++;
            } elseif ($site->hasUrls && $state === null && ($best = $plugin->getSearchConsole()->bestFor($site, $properties)) !== null) {
                $plugin->getSearchConsole()->setProperty($site, $best);
                $found++;
            }
        }
        $this->setSuccessFlash($found > 0
            ? Craft::t('quick-seo', 'Connected. The figures are being fetched, which can take a while the first time.')
            : Craft::t('quick-seo', 'Connected, but this Google account has no property for your sites.'));

        return $this->redirect(self::home());
    }

    /**
     * Gives the access back to Google.
     */
    public function actionDisconnect(): Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        $isRevoked = $plugin->getGoogle()->disconnect();
        $this->forgetProperties();
        if ($this->request->getBodyParam('forget')) {
            $plugin->getSearchConsole()->forget();
        }
        if ($isRevoked) {
            $this->setSuccessFlash(Craft::t('quick-seo', 'Disconnected.'));
        } else {
            $this->setFailFlash(Craft::t('quick-seo', 'Disconnected here, but Google didn’t confirm it. Remove the app in your Google account too.'));
        }

        return $this->redirect(self::home());
    }

    /**
     * Which property each site has.
     */
    public function actionSave(): Response
    {
        $this->requirePostRequest();
        $searchConsole = Plugin::getInstance()->getSearchConsole();
        [$properties, $problem] = $this->properties();
        if ($problem !== null) {
            return $this->back($problem);
        }
        foreach ((array)$this->request->getBodyParam('properties', []) as $handle => $property) {
            $site = Craft::$app->getSites()->getSiteByHandle((string)$handle);
            $property = is_string($property) && $property !== '' ? $property : null;
            if ($site === null || ($property !== null && !in_array($property, $properties, true))) {
                throw new BadRequestHttpException('Unknown site or property.');
            }
            $searchConsole->setProperty($site, $property);
        }
        if ($this->allowsAdminChanges()) {
            $this->store(array_intersect_key((array)$this->request->getBodyParam('settings', []), ['indexMonitor' => true]));
        }
        $this->setSuccessFlash(Craft::t('quick-seo', 'Settings saved.'));

        return $this->redirect(self::home());
    }

    /**
     * Fetches new figures without waiting for tomorrow.
     */
    public function actionFetch(): Response
    {
        $this->requirePostRequest();
        $searchConsole = Plugin::getInstance()->getSearchConsole();
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if ($searchConsole->stateOf((int)$site->id) !== null) {
                $searchConsole->queueSync((int)$site->id);
            }
        }
        $this->setSuccessFlash(Craft::t('quick-seo', 'The figures are being fetched.'));

        return $this->redirect(self::home());
    }

    /**
     * The properties of the connected account, or why there are none.
     *
     * @return array{string[], ?string}
     */
    private function properties(): array
    {
        $cache = Craft::$app->getCache();
        $cached = $cache->get(self::SESSION);
        if (is_array($cached)) {
            return [$cached, null];
        }
        try {
            $properties = Plugin::getInstance()->getSearchConsole()->properties();
        } catch (GoogleException $e) {
            return [[], GoogleException::explain($e->reason)];
        }
        $cache->set(self::SESSION, $properties, 600);

        return [$properties, null];
    }

    private function forgetProperties(): void
    {
        Craft::$app->getCache()->delete(self::SESSION);
    }

    private function back(string $problem): Response
    {
        $this->setFailFlash($problem);

        return $this->redirect(self::home());
    }

    private static function home(): string
    {
        return UrlHelper::cpUrl('quick-seo/settings/google');
    }

    /**
     * It has to be the same each time, so without the site that Craft adds to addresses in the control panel.
     */
    private static function callback(): string
    {
        return UrlHelper::removeParam(UrlHelper::cpUrl(self::CALLBACK), 'site');
    }
}
