<?php

namespace wedevstudios\quickseo\variables;

use Craft;
use craft\base\ElementInterface;
use craft\helpers\Template;
use Twig\Markup;
use wedevstudios\quickseo\models\PageSeo;
use wedevstudios\quickseo\models\SiteIdentity;
use wedevstudios\quickseo\Plugin;

/**
 * `craft.quickSeo` in templates.
 */
class QuickSeoVariable
{
    /**
     * Prints the page's tags here, instead of leaving it to the plugin to add them.
     */
    public function head(): Markup
    {
        $plugin = Plugin::getInstance();
        $plugin->getCurrentPage()->markPrinted();

        return Template::raw($plugin->getHead()->html($plugin->getCurrentPage()->output()));
    }

    /**
     * Changes what the plugin says about this page, such as `{% do craft.quickSeo.set({title: 'Search'}) %}`.
     *
     * @param array<string, mixed> $values
     */
    public function set(array $values): void
    {
        Plugin::getInstance()->getCurrentPage()->set($values);
    }

    /**
     * The way from the home page to this page, or to an element's, for showing breadcrumbs. The structured data
     * says the same.
     *
     * @return array<int, array{title: string, url: string}>
     */
    public function breadcrumbs(?ElementInterface $element = null): array
    {
        return Plugin::getInstance()->getHead()->breadcrumbs($this->page($element));
    }

    /**
     * What the plugin says about this page, or about an element, for templates that print it themselves.
     */
    public function page(?ElementInterface $element = null): PageSeo
    {
        $plugin = Plugin::getInstance();

        return $element !== null
            ? $plugin->getHead()->forOutput($plugin->getPages()->forElement($element))
            : $plugin->getCurrentPage()->seo();
    }

    /**
     * Who the site belongs to: name, address, opening hours, profiles and so on, as set in the control panel. So a
     * footer and the structured data say the same.
     *
     * @param string|null $site A site's handle; this site when it's left out
     */
    public function identity(?string $site = null): ?SiteIdentity
    {
        $sites = Craft::$app->getSites();
        $found = $site !== null ? $sites->getSiteByHandle($site) : $sites->getCurrentSite();

        return $found !== null ? Plugin::getInstance()->getIdentities()->shown((int)$found->id) : null;
    }
}
