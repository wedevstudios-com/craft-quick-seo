<?php

namespace wedevstudios\quickseo\import;

use Craft;
use wedevstudios\quickseo\schema\Catalogue;

/**
 * What SEOmatic stores for a page or a kind of pages, in this plugin's terms. SEOmatic keeps the values themselves in
 * `metaGlobalVars` and what was chosen for them in `metaBundleSettings`, for example that a text comes from a field.
 */
final class SeomaticTexts
{
    /** What leaves no trace: SEOmatic's own defaults, and types that say no more than that it's a page. */
    private const PLAIN_TYPES = ['', 'WebPage', 'WebSite', 'CreativeWork', 'Thing'];

    /** Types this plugin doesn't have, and the closest one it does. */
    private const CLOSEST = [
        'ItemPage' => 'Product',
        'IndividualProduct' => 'Product',
        'SocialMediaPosting' => 'Article',
        'LiveBlogPosting' => 'BlogPosting',
        'ReportageNewsArticle' => 'NewsArticle',
        'AnalysisNewsArticle' => 'NewsArticle',
        'OpinionNewsArticle' => 'NewsArticle',
        'TechArticle' => 'Article',
        'ScholarlyArticle' => 'Article',
        'WebApplication' => 'SoftwareApplication',
        'MobileApplication' => 'SoftwareApplication',
        'BusinessEvent' => 'Event',
        'EducationEvent' => 'Event',
        'ExhibitionEvent' => 'Event',
        'Festival' => 'Event',
        'MusicEvent' => 'Event',
        'SocialEvent' => 'Event',
        'SportsEvent' => 'Event',
        'TheaterEvent' => 'Event',
        'ItemList' => 'CollectionPage',
    ];

    /** @var string[] What can't be brought over, for people */
    public array $problems = [];

    /**
     * @param array<string, mixed> $vars
     * @param array<string, mixed> $settings
     * @param callable(string): bool $isField
     */
    public function __construct(
        private readonly array $vars,
        private readonly array $settings,
        private $isField,
    ) {
    }

    /**
     * A text with placeholders; null when there's none, or when it's the same as another one.
     */
    public function text(string $name): ?string
    {
        $source = (string)($this->settings["{$name}Source"] ?? '');
        if (str_starts_with($source, 'sameAs')) {
            return null;
        }
        $field = (string)($this->settings["{$name}Field"] ?? '');
        if (in_array($source, ['fromField', 'summaryFromField'], true) && $field !== '') {
            if ($field === 'title') {
                return '{title}';
            }
            if (($this->isField)($field)) {
                return "{field:$field}";
            }
        }
        $text = is_scalar($this->vars[$name] ?? null) ? trim((string)$this->vars[$name]) : '';
        // Such as `{{ seomatic.meta.seoTitle }}`: the same as another value.
        if ($text === '' || preg_match('/^\{+\s*seomatic\.meta\.\w+\s*\}+$/', $text)) {
            return null;
        }
        $converted = TwigTexts::convert($text, $this->isField);
        if ($converted === null) {
            $this->problems[] = match ($name) {
                'seoTitle' => Craft::t('quick-seo', 'The title is made by Twig code. Write it again with placeholders.'),
                'seoDescription' => Craft::t('quick-seo', 'The description is made by Twig code. Write it again with placeholders.'),
                default => Craft::t('quick-seo', 'The title or description for social media is made by Twig code. Write it again with placeholders.'),
            };
        }

        return $converted !== '' ? $converted : null;
    }

    /**
     * Puts the site's name before or after a title, as SEOmatic does when it prints one.
     */
    public static function withSiteName(string $title, string $position): string
    {
        // A title that has the name already, and one that's nothing else.
        if ($title === '{site.name}') {
            return $title;
        }

        return match ($position) {
            'before' => "{site.name} {separator} $title",
            'after' => "$title {separator} {site.name}",
            default => $title,
        };
    }

    /**
     * The title and description for social media. SEOmatic has them twice, for Open Graph and for X.
     *
     * @return array{socialTitle?: string, socialDescription?: string}
     */
    public function social(string $position): array
    {
        $values = [];
        foreach (['socialTitle' => 'Title', 'socialDescription' => 'Description'] as $key => $name) {
            $text = $this->text("og$name") ?? $this->text("twitter$name");
            if ($text !== null && $text !== $this->text("seo$name")) {
                $values[$key] = $name === 'Title' ? self::withSiteName($text, $position) : $text;
            }
        }

        return $values;
    }

    /**
     * Where the social image comes from: an asset's ID, `field:` with a handle, or null.
     */
    public function image(): int|string|null
    {
        foreach (['ogImage', 'seoImage', 'twitterImage'] as $name) {
            $source = (string)($this->settings["{$name}Source"] ?? '');
            $field = (string)($this->settings["{$name}Field"] ?? '');
            $id = ((array)($this->settings["{$name}Ids"] ?? []))[0] ?? null;
            if ($source === 'fromField' && preg_match('/^[a-zA-Z]\w*$/', $field) && ($this->isField)($field)) {
                return "field:$field";
            }
            if (is_numeric($id) && (int)$id > 0 && !str_starts_with($source, 'sameAs') && $source !== 'fromField' && $source !== 'fromUrl') {
                return (int)$id;
            }
            if ($source === 'fromUrl') {
                $this->problems[] = Craft::t('quick-seo', 'The social image is a URL. Quick SEO takes images from Craft’s assets.');

                return null;
            }
        }

        return null;
    }

    /**
     * What the robots tag says, without what's allowed anyway.
     *
     * @return array<string, true>
     */
    public function robots(): array
    {
        $rules = preg_split('/[\s,]+/', strtolower(is_scalar($this->vars['robots'] ?? null) ? (string)$this->vars['robots'] : ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_filter([
            'noindex' => array_intersect(['noindex', 'none'], $rules) !== [],
            'nofollow' => array_intersect(['nofollow', 'none'], $rules) !== [],
            'noimageindex' => in_array('noimageindex', $rules, true),
            'nosnippet' => array_intersect(['nosnippet', 'max-snippet:0'], $rules) !== [],
        ]);
    }

    /**
     * The structured data type; null when it says nothing in particular.
     */
    public function schemaType(): ?string
    {
        $names = [$this->vars['mainEntityOfPage'] ?? null, $this->settings['siteSpecificType'] ?? null, $this->settings['siteSubType'] ?? null, $this->settings['siteType'] ?? null];
        $names = array_values(array_filter($names, static fn(mixed $name): bool => is_string($name) && $name !== '' && $name !== 'none'));
        if ($names === [] || in_array($names[0], self::PLAIN_TYPES, true)) {
            return null;
        }
        foreach ($names as $name) {
            $type = self::CLOSEST[$name] ?? $name;
            if (Catalogue::type($type) !== null) {
                return $type;
            }
        }
        $this->problems[] = Craft::t('quick-seo', 'Quick SEO has no structured data of the type “{type}”.', ['type' => $names[0]]);

        return null;
    }
}
