<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\helpers\UrlHelper;
use Throwable;
use wedevstudios\quickseo\elements\Asset;
use wedevstudios\quickseo\events\DefinePageEvent;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Text;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\models\DefaultValues;
use wedevstudios\quickseo\models\PageSeo;
use wedevstudios\quickseo\models\SeoValue;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\schema\CustomSchema;
use wedevstudios\quickseo\schema\ProductItem;
use wedevstudios\quickseo\schema\Subject;

/**
 * Works out what the plugin says about a page. Each value comes from the first of these that has it: what the
 * editor set in the SEO field, the defaults (see {@see Defaults}), and the page's own content.
 */
class Pages extends Component
{
    /** When it's worked out what an element's page says, for modules that want to change it. */
    public const EVENT_DEFINE_PAGE = 'definePage';

    public const DESCRIPTION_LENGTH = 160;

    /** Later pages of a list are worked out each time, so made-up page numbers can't fill the cache. */
    private const MAX_CACHED_PAGE = 50;

    private const SOCIAL_WIDTH = 1200;
    private const SOCIAL_HEIGHT = 630;

    /**
     * @param int $page The page of a paginated list
     */
    public function forElement(ElementInterface $element, int $page = 1): PageSeo
    {
        $isCanonical = $element->id !== null && !$element->getIsDraft() && !$element->getIsRevision() && !$element->previewing;
        if (!$isCanonical || $page > self::MAX_CACHED_PAGE || ProductItem::isPersonal($element)) {
            return $this->build($element, $page);
        }

        return PageSeo::from(Plugin::getInstance()->getCaches()->remember(
            "page:$element->siteId:$element->id:$page",
            function() use ($element, $page): array {
                Craft::$app->getElements()->collectCacheInfoForElement($element);

                return $this->build($element, $page)->toArray();
            },
        ));
    }

    /**
     * A page that isn't an element's, such as a search results page: the site's defaults.
     */
    public function forSite(int $siteId, string $url = '', string $title = '', int $page = 1): PageSeo
    {
        $site = Craft::$app->getSites()->getSiteById($siteId);
        $defaults = Plugin::getInstance()->getDefaults()->forSite($siteId);
        $context = ['siteId' => $siteId, 'separator' => $defaults->text('separator'), 'page' => $page, 'title' => $title];
        $placeholders = Plugin::getInstance()->getPlaceholders();
        $fullTitle = $title === '' ? $placeholders->siteName($siteId) : $placeholders->render($defaults->text('title'), $context);
        $description = $placeholders->render($defaults->text('description') ?: '{site.description}', $context);

        $page = new PageSeo(
            siteId: $siteId,
            language: (string)$site->language,
            url: $url,
            title: $fullTitle,
            description: $description,
            noindex: $defaults->flag('noindex'),
            nofollow: $defaults->flag('nofollow'),
            robots: $this->robots(new SeoValue(), $defaults),
            canonical: $url !== '' ? $url : null,
            social: $this->social($siteId, $defaults, $title !== '' ? $title : $fullTitle, $description, null),
            verification: Plugin::getInstance()->getIdentities()->get($siteId)->verification,
            breadcrumbs: Plugin::getInstance()->getBreadcrumbs()->forSite($siteId, $url, $title),
        );

        return $page->with(['schema' => $url !== '' ? Plugin::getInstance()->getSchemas()->forSite($page) : []]);
    }

    /**
     * What's wrong with a value an editor typed, if anything.
     *
     * @return array<string, string> Messages by the property they're about
     */
    public function problems(SeoValue $value): array
    {
        $problems = [];
        foreach (['title', 'description', 'socialTitle', 'socialDescription'] as $name) {
            // They would vanish from the page without a word.
            $unknown = $value->$name !== null ? Plugin::getInstance()->getPlaceholders()->unknown($value->$name) : [];
            if ($unknown !== []) {
                $problems[$name] = Craft::t('quick-seo', 'There’s no placeholder {names}.', ['names' => implode(', ', array_map(static fn(string $unknown): string => '{' . $unknown . '}', $unknown))]);
            }
        }
        if ($value->canonical !== null && !preg_match('#^(https?://[^\s/]+|/)\S*$#i', $value->canonical)) {
            $problems['canonical'] = Craft::t('quick-seo', 'The canonical URL must be a full URL, or a path that starts with a slash.');
        }

        $schema = $value->customSchema !== null ? CustomSchema::problems($value->customSchema) : [];

        return $problems + ($schema !== [] ? ['customSchema' => implode(' ', $schema)] : []);
    }

    /**
     * In the site's language, whoever asks: what an editor's preview works out is kept for visitors.
     */
    private function build(ElementInterface $element, int $page): PageSeo
    {
        return Compat::withLanguage((string)$element->getSite()->language, fn(): PageSeo => $this->make($element, $page));
    }

    private function make(ElementInterface $element, int $page): PageSeo
    {
        $subject = $this->subject($element, $page);
        if ($subject->page->url === '') {
            return $subject->page;
        }
        $schemas = Plugin::getInstance()->getSchemas();
        $nodes = $schemas->forElement($subject);

        $page = $subject->page->with(['schema' => $nodes, 'social' => $schemas->articleDates($nodes) + $subject->page->social]);
        if (!$this->hasEventHandlers(self::EVENT_DEFINE_PAGE)) {
            return $page;
        }
        $event = new DefinePageEvent(['element' => $element, 'page' => $page]);
        $this->trigger(self::EVENT_DEFINE_PAGE, $event);
        $changed = $event->page;
        if ([$changed->title, $changed->description, $changed->breadcrumbs] === [$page->title, $page->description, $page->breadcrumbs]) {
            return $changed;
        }

        // The structured data says these too.
        return $changed->with(['schema' => $schemas->adapt($changed, null)]);
    }

    /**
     * An element with what its page says, without the structured data that's made from it.
     */
    public function subject(ElementInterface $element, int $page = 1): Subject
    {
        $plugin = Plugin::getInstance();
        $siteId = (int)$element->siteId;
        $value = SeoField::valueOf($element);
        $defaults = $plugin->getDefaults()->forElement($element);
        $context = ['element' => $element, 'siteId' => $siteId, 'separator' => $defaults->text('separator'), 'page' => $page];

        $title = $this->title($value, $defaults, $context);
        $description = $this->description($element, $value, $defaults, $context);
        $url = $element->uri !== null ? $this->pageUrl(Urls::absolute((string)$element->getUrl(), $siteId), $page) : '';
        $canonical = match (true) {
            $value->canonical !== null => Urls::absolute($value->canonical, $siteId),
            $url !== '' => $url,
            default => null,
        };
        $noindex = $value->noindex ?? $defaults->flag('noindex');
        // Versions in other languages belong to the first page of a list; a copy or a noindex page has none.
        $hasAlternates = $page === 1 && !$noindex && $url !== '' && Urls::same((string)$canonical, $url);
        $image = $this->socialImage($element, $value, $defaults);

        return new Subject(new PageSeo(
            siteId: $siteId,
            elementId: $element->id,
            language: (string)$element->getSite()->language,
            url: $url,
            title: $title,
            description: $description,
            noindex: $noindex,
            nofollow: $value->nofollow ?? $defaults->flag('nofollow'),
            robots: $this->robots($value, $defaults),
            canonical: $canonical,
            alternates: $hasAlternates ? $plugin->getAlternates()->forElement($element) : [],
            social: $this->social(
                $siteId,
                $defaults,
                $this->render($value->socialTitle ?? $defaults->text('socialTitle'), $context) ?: ($value->title !== null ? $title : (string)$element->title),
                $this->render($value->socialDescription ?? $defaults->text('socialDescription'), $context) ?: $description,
                $image,
            ),
            verification: $plugin->getIdentities()->get($siteId)->verification,
            breadcrumbs: $url !== '' ? $plugin->getBreadcrumbs()->forElement($element) : [],
        ), $element, $value, $defaults, $context, $image);
    }

    /**
     * The parts of a page that lists of pages show, without the work for the rest.
     *
     * @return array{title: string, titleSource: string, description: string, descriptionSource: string, noindex: bool, isCopy: bool, inSitemap: bool}
     */
    public function summary(ElementInterface $element): array
    {
        $siteId = (int)$element->siteId;
        $value = SeoField::valueOf($element);
        $defaults = Plugin::getInstance()->getDefaults()->forElement($element);
        $context = ['element' => $element, 'siteId' => $siteId, 'separator' => $defaults->text('separator'), 'page' => 1];
        $written = $this->render($value->description ?? $defaults->text('description'), $context);
        $description = $written !== '' ? $written : $this->contentDescription($element);

        return self::visibility($element, $value, $defaults) + [
            'title' => $this->title($value, $defaults, $context),
            'titleSource' => $value->title !== null ? 'own' : 'default',
            'description' => $description,
            'descriptionSource' => match (true) {
                $written !== '' => $value->description !== null ? 'own' : 'default',
                default => $this->contentSource($element, $description),
            },
        ];
    }

    /**
     * Whether search engines are asked to leave an element's page out, send people to another one, or find it in
     * the sitemap.
     *
     * @return array{noindex: bool, isCopy: bool, inSitemap: bool}
     */
    public static function visibility(ElementInterface $element, ?SeoValue $value = null, ?DefaultValues $defaults = null): array
    {
        $value ??= SeoField::valueOf($element);
        $defaults ??= Plugin::getInstance()->getDefaults()->forElement($element);
        $siteId = (int)$element->siteId;
        $noindex = $value->noindex ?? $defaults->flag('noindex');
        $isCopy = $value->canonical !== null && !Urls::same(Urls::absolute($value->canonical, $siteId), Urls::absolute((string)$element->getUrl(), $siteId));

        return [
            'noindex' => $noindex,
            'isCopy' => $isCopy,
            // A sitemap lists what search engines should show.
            'inSitemap' => !$noindex && !$isCopy && ($value->sitemap ?? $defaults->flag('sitemap')),
        ];
    }

    /**
     * The title an element's page gets when nobody wrote one.
     */
    public function titleTemplate(ElementInterface $element, DefaultValues $defaults): string
    {
        // Nobody searches for “Home”: until someone writes a title, the home page has the site's name.
        if ($defaults->source('title') === 'builtIn' && $element->uri === Element::HOMEPAGE_URI) {
            return '{site.name}';
        }

        return $defaults->text('title');
    }

    /**
     * @param array{element: ElementInterface, siteId: int, separator: string, page: int} $context
     */
    private function title(SeoValue $value, DefaultValues $defaults, array $context): string
    {
        $placeholders = Plugin::getInstance()->getPlaceholders();
        $template = $value->title ?? $this->titleTemplate($context['element'], $defaults);
        $title = $placeholders->render($template, $context);
        if ($title === '') {
            $title = $placeholders->siteName($context['siteId']);
        }
        if ($context['page'] > 1 && !str_contains($template, '{page')) {
            $title = $placeholders->render('{title} {separator} {page}', ['title' => $title] + $context);
        }

        return $title;
    }

    /**
     * @param array{element: ElementInterface, siteId: int, separator: string, page: int} $context
     */
    private function description(ElementInterface $element, SeoValue $value, DefaultValues $defaults, array $context): string
    {
        $written = $this->render($value->description ?? $defaults->text('description'), $context);
        if ($written !== '') {
            return $written;
        }

        return $this->contentDescription($element);
    }

    /**
     * The description that's made from an element's own content.
     */
    public function contentDescription(ElementInterface $element): string
    {
        $text = Plugin::getInstance()->getContent()->firstText($element);
        if ($text === '' && $element->uri === Element::HOMEPAGE_URI) {
            $text = Plugin::getInstance()->getIdentities()->get((int)$element->siteId)->description;
        }

        return Text::truncate($text, self::DESCRIPTION_LENGTH);
    }

    /**
     * Where {@see contentDescription()} found its text: a `summary` was written to describe the page, other
     * `content` wasn't.
     *
     * @return 'summary'|'content'|'none'
     */
    public function contentSource(ElementInterface $element, string $description): string
    {
        return match (true) {
            $description === '' => 'none',
            Plugin::getInstance()->getContent()->summary($element) !== '' => 'summary',
            default => 'content',
        };
    }

    /**
     * @param array{element: ElementInterface, siteId: int, separator: string, page: int} $context
     */
    private function render(string $template, array $context): string
    {
        return $template === '' ? '' : Plugin::getInstance()->getPlaceholders()->render($template, $context);
    }

    /**
     * @return string[]
     */
    private function robots(SeoValue $value, DefaultValues $defaults): array
    {
        $noSnippet = $value->nosnippet ?? $defaults->flag('nosnippet');

        return [
            ...($value->noimageindex ?? $defaults->flag('noimageindex') ? ['noimageindex'] : []),
            $noSnippet ? 'nosnippet' : 'max-snippet:' . $defaults->get('maxSnippet'),
            'max-image-preview:' . $defaults->get('maxImagePreview'),
            'max-video-preview:' . $defaults->get('maxVideoPreview'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function social(int $siteId, DefaultValues $defaults, string $title, string $description, ?Asset $image): array
    {
        $plugin = Plugin::getInstance();
        $identity = $plugin->getIdentities()->get($siteId);
        $picture = $image !== null ? $this->picture($image, $siteId) : null;
        $picture ??= $identity->socialImage !== null ? $this->sitePicture($identity->socialImage, $siteId) : null;
        $language = (string)Craft::$app->getSites()->getSiteById($siteId)?->language;

        return [
            'type' => 'website',
            'title' => $title,
            'description' => $description,
            'siteName' => $plugin->getPlaceholders()->siteName($siteId),
            // Open Graph wants a language and a region; a language alone isn't valid.
            'locale' => preg_match('/^([a-z]{2,3})-(?:[A-Z][a-z]{3}-)?([A-Z]{2})$/', $language, $match) ? "$match[1]_$match[2]" : '',
            'image' => $picture,
            // A large card without a large picture looks broken.
            'card' => $picture !== null && ($picture['width'] ?? 0) >= 600 ? $defaults->text('xCard') : 'summary',
            'xSite' => $identity->xHandle,
            'fediverseCreator' => $identity->fediverseHandle,
        ];
    }

    /**
     * The site's own image, for pages without one.
     *
     * @return array{url: string, width: ?int, height: ?int, alt: string, id: int}|null
     */
    private function sitePicture(int $assetId, int $siteId): ?array
    {
        return Plugin::getInstance()->getCaches()->remember("site-image:$siteId:$assetId", function() use ($assetId, $siteId): ?array {
            $asset = $this->asset($assetId, $siteId);

            return $asset !== null ? $this->picture($asset, $siteId) : null;
        });
    }

    private function socialImage(ElementInterface $element, SeoValue $value, DefaultValues $defaults): ?Asset
    {
        if ($value->socialImage !== null) {
            $image = $this->asset($value->socialImage, (int)$element->siteId);
            if ($image !== null) {
                return $image;
            }
        }

        return $this->defaultImage($element, $defaults);
    }

    /**
     * The image that stands for an element's page when nobody chose one.
     */
    public function defaultImage(ElementInterface $element, DefaultValues $defaults): ?Asset
    {
        $content = Plugin::getInstance()->getContent();
        $source = $defaults->text('socialImage');

        return match (true) {
            $source === 'none' => null,
            str_starts_with($source, 'field:') => $content->fieldImage($element, substr($source, 6)) ?? $content->firstImage($element),
            default => $content->firstImage($element),
        };
    }

    /**
     * An asset for a site. New volumes since Craft 5.12 keep an asset only on the sites it was given to, so
     * without one for this site any other will do.
     */
    public function asset(int $id, int $siteId): ?Asset
    {
        $asset = Asset::find()->id($id)->siteId($siteId)->one() ?? Asset::find()->id($id)->siteId('*')->unique()->one();

        return $asset instanceof Asset ? $asset : null;
    }

    /**
     * An image cropped to the shape social networks show, or fitted into another size. Never enlarged.
     *
     * @param array{mode: 'crop'|'fit', width: int, height: int} $shape
     * @return array{url: string, width: ?int, height: ?int, alt: string, id: int}|null
     */
    public function picture(Asset $asset, int $siteId, array $shape = ['mode' => 'crop', 'width' => self::SOCIAL_WIDTH, 'height' => self::SOCIAL_HEIGHT]): ?array
    {
        // A query only notes what kind of assets it looked for; this page depends on this one.
        Craft::$app->getElements()->collectCacheInfoForElement($asset);
        [$width, $height] = [(int)$asset->getWidth(), (int)$asset->getHeight()];
        $url = null;
        if ($width > 0 && $height > 0) {
            if ($shape['mode'] === 'crop') {
                $scale = min(1, $width / $shape['width'], $height / $shape['height']);
                $size = ['width' => (int)round($shape['width'] * $scale), 'height' => (int)round($shape['height'] * $scale)];
            } else {
                $scale = min(1, $shape['width'] / $width, $shape['height'] / $height);
                $size = ['width' => (int)round($width * $scale), 'height' => (int)round($height * $scale)];
            }
            try {
                $url = Compat::transformUrl($asset, ['mode' => $shape['mode'], 'quality' => 82, 'format' => 'jpg'] + $size);
                [$width, $height] = [$size['width'], $size['height']];
            } catch (Throwable $e) {
                Craft::warning("Could not resize image $asset->id: {$e->getMessage()}", __METHOD__);
            }
        }
        $url ??= $asset->getUrl();
        if ($url === null || $url === '') {
            return null;
        }

        return [
            'url' => Urls::absolute($url, $siteId),
            'width' => $width ?: null,
            'height' => $height ?: null,
            'alt' => Text::plain((string)($asset->alt ?? '')),
            'id' => (int)$asset->id,
        ];
    }

    /**
     * The URL of one page of a list, as Craft's pagination makes it.
     */
    public function pageUrl(string $url, int $page): string
    {
        if ($page < 2 || $url === '') {
            return $url;
        }
        $trigger = Craft::$app->getConfig()->getGeneral()->getPageTrigger();
        if (str_starts_with($trigger, '?')) {
            return UrlHelper::urlWithParams($url, [trim($trigger, '?=') => $page]);
        }

        return rtrim($url, '/') . "/$trigger$page";
    }
}
