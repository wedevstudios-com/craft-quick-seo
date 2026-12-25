<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use wedevstudios\quickseo\analysis\SearchChecks;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;

/**
 * What the control panel needs to show how a page will look in search results and on social media while
 * someone is still typing: everything the page inherits, for the browser to fill in.
 */
class Previews extends Component
{
    /** How much room search results have, in pixels: one line for the title, two for the description. */
    public const TITLE_WIDTH = SearchChecks::TITLE_WIDTH;
    public const DESCRIPTION_WIDTH = SearchChecks::DESCRIPTION_WIDTH;

    /**
     * @return array{
     *     values: array<string, string>,
     *     templates: array{title: string, description: string, socialTitle: string, socialDescription: string},
     *     contentDescription: string,
     *     contentSource: 'summary'|'content'|'none',
     *     url: string,
     *     place: string,
     *     host: string,
     *     language: array{lang: string, dir: string},
     *     image: ?string,
     *     noindex: bool,
     *     isLiveSite: bool,
     *     limits: array{title: int, description: int},
     *     strings: array<string, string>
     * }
     */
    public function forElement(ElementInterface $element): array
    {
        $plugin = Plugin::getInstance();
        $siteId = (int)$element->siteId;
        $defaults = $plugin->getDefaults()->forElement($element);
        $image = $plugin->getPages()->defaultImage($element, $defaults)
            ?? $this->siteImage($siteId);
        $description = $plugin->getPages()->contentDescription($element);
        $url = $element->uri !== null && !str_contains($element->uri, '__temp_') ? Urls::absolute((string)$element->getUrl(), $siteId) : '';

        return [
            'values' => $plugin->getPlaceholders()->values(['element' => $element, 'siteId' => $siteId, 'separator' => $defaults->text('separator')]),
            'templates' => [
                'title' => $plugin->getPages()->titleTemplate($element, $defaults),
                'description' => $defaults->text('description'),
                'socialTitle' => $defaults->text('socialTitle'),
                'socialDescription' => $defaults->text('socialDescription'),
            ],
            'contentDescription' => $description,
            'contentSource' => $plugin->getPages()->contentSource($element, $description),
            'url' => $url,
            'place' => self::place($url !== '' ? $url : Urls::page('', $siteId)),
            'host' => (string)parse_url($url !== '' ? $url : Urls::page('', $siteId), PHP_URL_HOST),
            'language' => self::language($siteId),
            'image' => $image !== null ? $plugin->getPages()->picture($image, $siteId)['url'] ?? null : null,
            'noindex' => $defaults->flag('noindex'),
            'isLiveSite' => Indexing::isAllowed(),
            'limits' => ['title' => self::TITLE_WIDTH, 'description' => self::DESCRIPTION_WIDTH],
            'strings' => self::strings(),
        ];
    }

    /**
     * The part of a preview that's text, for lists of pages.
     *
     * @return array{values: array<string, string>, templates: array{title: string, description: string}, summary: string}
     */
    public function texts(ElementInterface $element): array
    {
        $plugin = Plugin::getInstance();
        $defaults = $plugin->getDefaults()->forElement($element);

        return [
            'values' => $plugin->getPlaceholders()->values(['element' => $element, 'siteId' => (int)$element->siteId, 'separator' => $defaults->text('separator')]),
            'templates' => [
                'title' => $plugin->getPages()->titleTemplate($element, $defaults),
                'description' => $defaults->text('description'),
            ],
            'summary' => $plugin->getContent()->summary($element) !== '' ? $plugin->getPages()->contentDescription($element) : '',
        ];
    }

    /**
     * The attributes of an element whose text is in a site's language, whatever the language of the control panel.
     *
     * @return array{lang: string, dir: string}
     */
    public static function language(int $siteId): array
    {
        $site = Craft::$app->getSites()->getSiteById($siteId, true);

        return ['lang' => (string)$site?->language, 'dir' => $site?->getLocale()->getOrientation() ?? 'ltr'];
    }

    /**
     * An address as search results show it: “https://example.com › guides › paint”.
     */
    public static function place(string $url): string
    {
        $parts = parse_url($url) ?: [];
        $host = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ":{$parts['port']}" : '');

        return implode(' › ', array_filter([$host, ...explode('/', rawurldecode($parts['path'] ?? ''))], static fn(string $part): bool => $part !== ''));
    }

    /**
     * What the scripts say, in the user's language.
     *
     * @return array<string, string>
     */
    public static function strings(): array
    {
        return [
            'width' => Craft::t('quick-seo', '{width} of {limit} px.'),
            'fits' => Craft::t('quick-seo', 'Fits.'),
            'long' => Craft::t('quick-seo', 'The end may be cut off.'),
            'empty' => Craft::t('quick-seo', 'Nothing to show yet.'),
            'removeKeyword' => Craft::t('quick-seo', 'Remove “{keyword}”'),
        ];
    }

    private function siteImage(int $siteId): ?\wedevstudios\quickseo\elements\Asset
    {
        $id = Plugin::getInstance()->getIdentities()->get($siteId)->socialImage;

        return $id !== null ? Plugin::getInstance()->getPages()->asset($id, $siteId) : null;
    }
}
