<?php

namespace wedevstudios\quickseo\widgets;

use Craft;
use craft\base\Widget;
use craft\models\Site;
use craft\web\View;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Permissions;

/**
 * Base for the plugin's dashboard widgets. They show one site, which the user picks in the widget's settings.
 */
abstract class BaseWidget extends Widget
{
    public ?int $siteId = null;

    /**
     * The widget's template under `quick-seo/_widgets`, and its variables.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    abstract protected function body(Site $site): array;

    public static function isSelectable(): bool
    {
        return Permissions::can(Permissions::VIEW_OVERVIEW) && parent::isSelectable();
    }

    public static function icon(): ?string
    {
        return 'magnifying-glass-chart';
    }

    /**
     * @return array<int, mixed>
     */
    protected function defineRules(): array
    {
        return [...parent::defineRules(), [['siteId'], 'number', 'integerOnly' => true]];
    }

    public function getSubtitle(): ?string
    {
        $site = $this->site();

        return $site !== null && Craft::$app->getIsMultiSite() ? Craft::t('site', $site->name) : null;
    }

    public function getSettingsHtml(): ?string
    {
        $sites = array_values(Craft::$app->getSites()->getEditableSites());

        return count($sites) < 2 ? null : Compat::view()->renderTemplate('quick-seo/_widgets/settings', ['widget' => $this, 'sites' => $sites], View::TEMPLATE_MODE_CP);
    }

    public function getBodyHtml(): ?string
    {
        $site = $this->site();
        if ($site === null || !Permissions::can(Permissions::VIEW_OVERVIEW)) {
            return '<p class="light">' . Craft::t('quick-seo', 'You don’t have permission to see this.') . '</p>';
        }
        [$template, $variables] = $this->body($site);

        return Compat::view()->renderTemplate("quick-seo/_widgets/$template", ['site' => $site] + $variables, View::TEMPLATE_MODE_CP);
    }

    private function site(): ?Site
    {
        $sites = Craft::$app->getSites()->getEditableSites();
        foreach ($sites as $site) {
            if ($site->id === $this->siteId) {
                return $site;
            }
        }

        return reset($sites) ?: null;
    }
}
