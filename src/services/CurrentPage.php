<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use wedevstudios\quickseo\elements\Asset;
use wedevstudios\quickseo\helpers\Requests;
use wedevstudios\quickseo\helpers\Text;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\models\PageSeo;
use wedevstudios\quickseo\Plugin;

/**
 * The page this request shows, with what its template changed.
 */
class CurrentPage extends Component
{
    /** When the page's tags are about to be printed. */
    public const EVENT_OUTPUT = 'output';

    /** What `craft.quickSeo.set()` takes. */
    public const OVERRIDES = ['title', 'description', 'canonical', 'noindex', 'nofollow', 'socialTitle', 'socialDescription', 'socialImage', 'element', 'breadcrumbs', 'schema'];

    /** @var array<string, mixed> */
    private array $overrides = [];
    private bool $printed = false;

    /**
     * Changes what the plugin says about this page, from its template.
     *
     * @param array<string, mixed> $values Null takes a change back
     */
    public function set(array $values): void
    {
        foreach ($values as $name => $value) {
            if (!in_array($name, self::OVERRIDES, true)) {
                Craft::warning("craft.quickSeo.set() doesn’t know “{$name}”.", __METHOD__);
            } elseif ($value === null) {
                unset($this->overrides[$name]);
            } else {
                $this->overrides[$name] = $value;
            }
        }
    }

    public function hasOverride(string $name): bool
    {
        return isset($this->overrides[$name]);
    }

    /**
     * The element whose page this is, if any.
     */
    public function element(): ?ElementInterface
    {
        $element = $this->overrides['element'] ?? null;
        if ($element instanceof ElementInterface) {
            return $element;
        }

        return Requests::element();
    }

    /**
     * What to say about the page now.
     *
     * @param string|null $title The title a template printed, for pages that aren't an element's
     */
    public function seo(?string $title = null): PageSeo
    {
        return Plugin::getInstance()->getHead()->forOutput($this->page($title));
    }

    /**
     * The same without what comes from where the site runs: on a copy of the site, every page says noindex.
     */
    public function page(?string $title = null): PageSeo
    {
        $number = Requests::pageNumber();
        $element = $this->element();
        if ($element !== null) {
            $page = Plugin::getInstance()->getPages()->forElement($element, $number);
        } else {
            $siteId = Craft::$app->getSites()->getCurrentSite()->id;
            $url = Urls::page((string)Requests::web()?->getPathInfo(), $siteId);
            $pages = Plugin::getInstance()->getPages();
            $page = $pages->forSite($siteId, $pages->pageUrl($url, $number), (string)$title, $number);
        }

        return $this->overridden($page);
    }

    /**
     * The page as it's about to be printed.
     */
    public function output(?string $title = null): PageSeo
    {
        if ($this->hasEventHandlers(self::EVENT_OUTPUT)) {
            $this->trigger(self::EVENT_OUTPUT);
        }
        $page = $this->seo($title);

        return Plugin::getInstance()->getMarkdownViews()->isOffered() ? $page->with(['markdown' => $page->url]) : $page;
    }

    /**
     * Remembers that a template printed the tags itself, so they aren't added again.
     */
    public function markPrinted(): void
    {
        $this->printed = true;
    }

    public function isPrinted(): bool
    {
        return $this->printed;
    }

    /**
     * Remembers that a template has a title of its own, which the plugin replaces, so the control panel can say
     * where. Written once a day for each template.
     */
    public function noteOwnTitle(string $title): void
    {
        $element = $this->element();
        $template = $element !== null ? self::templateOf($element) : '';
        $cache = Craft::$app->getCache();
        $key = 'quick-seo:own-titles';
        $templates = $cache->get($key);
        $templates = is_array($templates) ? $templates : [];
        if (!isset($templates[$template]) && count($templates) < 50) {
            $templates[$template] = Text::truncate(Text::plain($title), 100);
            $cache->set($key, $templates, 86400);
        }
    }

    /**
     * Forgets it, before the page is opened to see whether it's still so.
     */
    public function forgetOwnTitle(string $template): void
    {
        $templates = $this->ownTitles();
        if (isset($templates[$template])) {
            Craft::$app->getCache()->set('quick-seo:own-titles', array_diff_key($templates, [$template => true]), 86400);
        }
    }

    /**
     * Templates with a title of their own, with the last title seen.
     *
     * @return array<string, string>
     */
    public function ownTitles(): array
    {
        $templates = Craft::$app->getCache()->get('quick-seo:own-titles');

        return is_array($templates) ? $templates : [];
    }

    /**
     * The template of an element's page. It can extend others.
     */
    public static function templateOf(ElementInterface $element): string
    {
        return (string)($element->getRoute()[1]['template'] ?? '');
    }

    private function overridden(PageSeo $page): PageSeo
    {
        $text = fn(string $name): ?string => isset($this->overrides[$name]) ? Text::plain((string)$this->overrides[$name]) : null;
        $changes = [];
        $social = $page->social;
        foreach (['title', 'description'] as $name) {
            $value = $text($name);
            if ($value !== null) {
                $changes[$name] = $value;
                $social[$name] = $value;
            }
            $value = $text('social' . ucfirst($name));
            if ($value !== null) {
                $social[$name] = $value;
            }
        }
        if (isset($this->overrides['canonical'])) {
            $changes['canonical'] = Urls::absolute((string)$this->overrides['canonical'], $page->siteId);
            if (!Urls::same($changes['canonical'], $page->url)) {
                $changes['alternates'] = [];
            }
        }
        foreach (['noindex', 'nofollow'] as $name) {
            if (isset($this->overrides[$name])) {
                $changes[$name] = (bool)$this->overrides[$name];
            }
        }
        $image = $this->overrides['socialImage'] ?? null;
        if ($image instanceof Asset) {
            $social['image'] = Plugin::getInstance()->getPages()->picture($image, $page->siteId);
        } elseif (is_string($image) && $image !== '') {
            $social['image'] = ['url' => Urls::absolute($image, $page->siteId), 'width' => null, 'height' => null, 'alt' => '', 'id' => 0];
        }

        if (is_iterable($this->overrides['breadcrumbs'] ?? null)) {
            $changes['breadcrumbs'] = $this->breadcrumbs($this->overrides['breadcrumbs'], $page->siteId);
        }

        $page = $page->with($changes + ['social' => $social]);
        $schema = $this->overrides['schema'] ?? null;

        return $changes === [] && !is_array($schema) ? $page : $page->with(['schema' => Plugin::getInstance()->getSchemas()->adapt($page, is_array($schema) ? $schema : null)]);
    }

    /**
     * Breadcrumbs from a template: a list of titles and URLs, or a list of elements.
     *
     * @param iterable<mixed> $items
     * @return array<int, array{id: ?int, title: string, url: string}>
     */
    private function breadcrumbs(iterable $items, int $siteId): array
    {
        $breadcrumbs = [];
        foreach ($items as $item) {
            [$id, $title, $url] = match (true) {
                $item instanceof ElementInterface => [$item->id, (string)$item->title, (string)$item->getUrl()],
                is_array($item) => [null, (string)($item['title'] ?? ''), (string)($item['url'] ?? '')],
                default => [null, '', ''],
            };
            if ($title !== '') {
                $breadcrumbs[] = ['id' => $id, 'title' => Text::plain($title), 'url' => $url !== '' ? Urls::absolute($url, $siteId) : ''];
            }
        }

        return $breadcrumbs;
    }
}
