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
    /** Where people come back to, and what's remembered about them until then. The connection service only knows this path. */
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
        [$properties, $problem, $unverified] = $google->isConnected() ? $this->properties() : [[], null, []];
        $sites = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if ($site->hasUrls) {
                $state = $plugin->getSearchConsole()->stateOf((int)$site->id);
                $sites[] = [
                    'site' => $site,
                    'state' => $state,
                    'fits' => array_values(array_filter($properties, static fn(string $property): bool => $property === ($state['property'] ?? null) || $plugin->getSearchConsole()::covers($property, $site))),
                    // The figures stay when another account is connected that doesn't have their property.
                    'isLost' => $problem === null && $state !== null && !in_array($state['property'], $properties, true),
                    'unverified' => $state !== null
                        ? (in_array($state['property'], $unverified, true) ? $state['property'] : null)
                        : ($plugin->getSearchConsole()->bestFor($site, $properties) === null ? $plugin->getSearchConsole()->bestFor($site, $unverified) : null),
                ];
            }
        }

        return $this->screen('google', [
            'settings' => $plugin->getSettings(),
            'isConnected' => $google->isConnected(),
            'connection' => $connection,
            'ended' => $google->whyEnded(),
            'isCopy' => $google->isCopy(),
            'isSecure' => $google::takesBack(self::callback()),
            'account' => $google::ACCOUNT,
            'user' => isset($connection['userId']) ? Craft::$app->getUsers()->getUserById((int)$connection['userId']) : null,
            'problem' => $problem,
            'rows' => $sites,
            'explain' => array_map(GoogleException::explain(...), array_combine(GoogleException::REASONS, GoogleException::REASONS)),
            'isLive' => Indexing::isAllowed(),
        ]);
    }

    /**
     * Sends somebody to the connection service, and from there to Google, to let Quick SEO in.
     */
    public function actionConnect(): Response
    {
        $this->requirePostRequest();
        $google = Plugin::getInstance()->getGoogle();
        if (!$google::takesBack(self::callback())) {
            return $this->back(self::insecure());
        }
        $state = Craft::$app->getSecurity()->generateRandomString(40);
        $proof = bin2hex(random_bytes(32));
        Craft::$app->getSession()->set(self::SESSION, ['state' => $state, 'proof' => $proof, 'until' => time() + self::MINUTES * 60]);

        return $this->redirect($google->connectUrl(self::callback(), $state, $proof));
    }

    /**
     * Where people come back to. It's a plain link, so it only does something for the session that asked for it, and
     * one time. It always goes on to the settings, so that no code stays in the address bar.
     */
    public function actionCallback(): Response
    {
        $session = Craft::$app->getSession();
        $asked = $session->get(self::SESSION);
        $session->remove(self::SESSION);
        $state = $this->request->getQueryParam('state');
        if (!is_array($asked) || !is_string($state) || !hash_equals((string)($asked['state'] ?? ''), $state) || $asked['until'] < time()) {
            return $this->back(Craft::t('quick-seo', 'This answer from Google doesn’t belong to a question of yours, so nothing was changed. Start again from here.'));
        }
        $code = $this->request->getQueryParam('code');
        if (!is_string($code) || $code === '') {
            return $this->back(match ($this->request->getQueryParam('error')) {
                'scope' => GoogleException::explain(GoogleException::SCOPE),
                'busy' => Craft::t('quick-seo', 'Google or the connection service had a problem, so nothing was connected. Try again later.'),
                default => Craft::t('quick-seo', 'Access wasn’t given at Google, so nothing was connected.'),
            });
        }
        $plugin = Plugin::getInstance();
        try {
            $plugin->getGoogle()->connect($code, (string)$asked['proof'], (int)Craft::$app->getUser()->getId());
            $this->forgetProperties();
            ['verified' => $properties, 'unverified' => $unverified] = $plugin->getSearchConsole()->listed();
        } catch (GoogleException $e) {
            return $this->back(GoogleException::explain($e->reason));
        }
        $found = $lost = $waiting = 0;
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $state = $site->hasUrls ? $plugin->getSearchConsole()->stateOf((int)$site->id) : null;
            if ($state !== null && in_array($state['property'], $properties, true)) {
                $plugin->getSearchConsole()->queueSync((int)$site->id);
                $found++;
            } elseif ($site->hasUrls && $state === null && ($best = $plugin->getSearchConsole()->bestFor($site, $properties)) !== null) {
                $plugin->getSearchConsole()->setProperty($site, $best);
                $found++;
            } elseif ($state !== null) {
                $lost++;
            } elseif ($site->hasUrls && $plugin->getSearchConsole()->bestFor($site, $unverified) !== null) {
                $waiting++;
            }
        }
        $this->setSuccessFlash(match (true) {
            $lost > 0 => Craft::t('quick-seo', 'Connected, but this Google account doesn’t have a property used so far. Look at your sites below.'),
            $found > 0 => Craft::t('quick-seo', 'Connected. The figures are being fetched, which can take a while the first time.'),
            $waiting > 0 => Craft::t('quick-seo', 'Connected, but this Google account isn’t verified for your sites in Search Console.'),
            default => Craft::t('quick-seo', 'Connected, but this Google account has no property for your sites.'),
        });

        return $this->redirect(self::home());
    }

    /**
     * Ends the connection, of this site or of all that use the same Google account.
     */
    public function actionDisconnect(): Response
    {
        $this->requirePostRequest();
        $plugin = Plugin::getInstance();
        $isEverywhere = (bool)$this->request->getBodyParam('everywhere');
        $isDone = $plugin->getGoogle()->disconnect($isEverywhere);
        $this->forgetProperties();
        if ($this->request->getBodyParam('forget')) {
            $plugin->getSearchConsole()->forget();
        }
        if (!$isDone) {
            $this->setFailFlash($isEverywhere
                ? Craft::t('quick-seo', 'Disconnected here, but Google didn’t confirm it for the other sites. Remove Quick SEO in your Google account.')
                : Craft::t('quick-seo', 'Disconnected here, but the connection service didn’t confirm it yet. Quick SEO tries again by itself. If somebody could have got hold of the access, remove Quick SEO in your Google account now. That ends it for all your sites.'));
        } else {
            $this->setSuccessFlash($isEverywhere ? Craft::t('quick-seo', 'Disconnected, for all sites that use this Google account.') : Craft::t('quick-seo', 'Disconnected.'));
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
            $current = $site !== null ? $searchConsole->stateOf((int)$site->id)['property'] ?? null : null;
            if ($site === null || ($property !== null && $property !== $current && !in_array($property, $properties, true))) {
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
     * The properties of the connected account, or why there are none, and those that aren't verified. These are asked
     * for each time, so that somebody who comes back from verifying one finds it.
     *
     * @return array{string[], ?string, string[]}
     */
    private function properties(): array
    {
        $cache = Craft::$app->getCache();
        $cached = $cache->get(self::SESSION);
        if (is_array($cached)) {
            return [$cached, null, []];
        }
        try {
            ['verified' => $properties, 'unverified' => $unverified] = Plugin::getInstance()->getSearchConsole()->listed();
        } catch (GoogleException $e) {
            return [[], GoogleException::explain($e->reason), []];
        }
        if ($unverified === []) {
            $cache->set(self::SESSION, $properties, 600);
        }

        return [$properties, null, $unverified];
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

    private static function insecure(): string
    {
        return Craft::t('quick-seo', 'To connect, the control panel needs an address with https.');
    }

    private static function home(): string
    {
        return UrlHelper::cpUrl('quick-seo/settings/google');
    }

    /**
     * Without the site that Craft adds to addresses in the control panel: the service takes nothing but the path.
     */
    private static function callback(): string
    {
        return UrlHelper::removeParam(UrlHelper::cpUrl(self::CALLBACK), 'site');
    }
}
