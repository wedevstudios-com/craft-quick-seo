<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\elements\User;
use craft\helpers\Cp;
use craft\models\Site;
use craft\web\Controller;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Permissions;
use yii\base\Action;
use yii\web\ForbiddenHttpException;

/**
 * Base class for every control-panel controller in the plugin.
 *
 * It refuses anonymous access and non-CP requests before any action runs. Each action must still
 * call `requirePermission()` for the specific permission it needs.
 */
abstract class BaseCpController extends Controller
{
    protected array|int|bool $allowAnonymous = self::ALLOW_ANONYMOUS_NEVER;

    /**
     * @param Action<static> $action
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();

        return true;
    }

    /**
     * The plugin's permissions also take the permissions they're nested under.
     */
    public function requirePermission(string $permissionName): void
    {
        if (str_starts_with($permissionName, 'quick-seo:') && !Permissions::can($permissionName)) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'User is not authorized to perform this action.'));
        }
        parent::requirePermission($permissionName);
    }

    /**
     * Whether what lives in project config can be changed in this environment.
     */
    protected function allowsAdminChanges(): bool
    {
        return (bool)Craft::$app->getConfig()->getGeneral()->allowAdminChanges;
    }

    /**
     * The sites the user can edit.
     *
     * @return Site[]
     */
    protected function editableSites(): array
    {
        return array_values(Craft::$app->getSites()->getEditableSites());
    }

    /**
     * The site a screen is about: the `site` parameter's, or the one the control panel is on.
     */
    protected function requestedSite(): Site
    {
        $sites = [];
        foreach ($this->editableSites() as $site) {
            $sites[$site->handle] = $site;
        }
        $handle = $this->request->getParam('site');
        if (!is_string($handle) || $handle === '') {
            $handle = Cp::requestedSite()->handle ?? '';
            $handle = isset($sites[$handle]) ? $handle : (string)array_key_first($sites);
        }

        return $sites[$handle] ?? throw new ForbiddenHttpException(Craft::t('quick-seo', 'User is not authorized to perform this action.'));
    }

    protected function user(): User
    {
        return Craft::$app->getUser()->getIdentity() ?? throw new ForbiddenHttpException();
    }

    /**
     * A model's errors as one sentence list for a notice.
     */
    protected static function errorSummary(object $model): string
    {
        $messages = [];
        foreach (Compat::errors($model) as $errors) {
            foreach ((array)$errors as $error) {
                $messages[] = (string)$error;
            }
        }

        return implode(' ', array_unique($messages));
    }
}
