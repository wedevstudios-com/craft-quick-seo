<?php

namespace wedevstudios\quickseo\models;

use wedevstudios\quickseo\helpers\Text;
use wedevstudios\quickseo\schema\Catalogue;

/**
 * The values an element's pages get when its editor set nothing, with the level each one comes from. See
 * {@see \wedevstudios\quickseo\services\Defaults}.
 */
final class DefaultValues
{
    public const XCARDS = ['summary', 'summary_large_image'];
    public const IMAGE_PREVIEWS = ['none', 'standard', 'large'];

    /**
     * What applies when nothing is set anywhere. The robots values are the ones Google recommends for full
     * previews.
     */
    public const BUILT_IN = [
        'title' => '{title} {separator} {site.name}',
        'description' => '',
        'socialTitle' => '',
        'socialDescription' => '',
        'socialImage' => 'auto',
        'xCard' => 'summary_large_image',
        'separator' => '–',
        'noindex' => false,
        'nofollow' => false,
        'noimageindex' => false,
        'nosnippet' => false,
        'maxSnippet' => -1,
        'maxImagePreview' => 'large',
        'maxVideoPreview' => -1,
        'sitemap' => true,
        'news' => false,
        'redirects' => true,
        'schemaType' => 'auto',
    ];

    /**
     * Where a property of structured data can come from: worked out by the plugin, nowhere, a field (or a field
     * of what's in it), one of the element's own dates, all entries of a section, or a text with placeholders.
     */
    public const SOURCE = '/^(auto|none|field:[a-zA-Z]\w*(\.[a-zA-Z]\w*){0,3}|attribute:(title|postDate|expiryDate|dateUpdated|dateCreated)|section:[a-zA-Z]\w*|text:.+)$/su';

    /** Values that only make sense for a whole site. */
    public const SITE_ONLY = ['separator', 'hreflang', ...self::OTHER_SCREENS];

    /** Values for a whole host, which are set on screens of their own. */
    public const OTHER_SCREENS = [...self::FILES, ...self::AI];

    /** The text of files at the root of a host. */
    public const FILES = ['robotsTxt', 'adsTxt', 'securityTxt'];

    /**
     * What AI crawlers are kept out of, for each kind of them in {@see \wedevstudios\quickseo\helpers\AiCrawlers}:
     * `block`, or nothing to let them in like everyone else.
     */
    public const AI = ['training' => 'aiTraining', 'search' => 'aiSearch', 'user' => 'aiUser'];
    public const BLOCK = 'block';

    /** Search engines read this much of a robots.txt, and more is a mistake in the others too. */
    public const FILE_LENGTH = 100000;

    /**
     * @param array<int, array{level: string, values: array<string, mixed>}> $levels From the most specific to the
     * most general
     */
    public function __construct(private readonly array $levels)
    {
    }

    public function get(string $key): mixed
    {
        foreach ($this->levels as $level) {
            if (isset($level['values'][$key])) {
                return $level['values'][$key];
            }
        }

        return self::BUILT_IN[$key] ?? null;
    }

    public function text(string $key): string
    {
        return (string)$this->get($key);
    }

    public function flag(string $key): bool
    {
        return (bool)$this->get($key);
    }

    /**
     * Where each property of a structured data type comes from, the most specific level first.
     *
     * @return array<string, string>
     */
    public function schemaMap(string $type): array
    {
        $map = [];
        foreach ($this->levels as $level) {
            $map += $level['values']['schemaMap'][$type] ?? [];
        }

        return $map;
    }

    /**
     * The level a value comes from (`entryType`, `section`, `site`…, with `:site` for one that is only for the
     * element's site), or `builtIn`.
     */
    public function source(string $key): string
    {
        foreach ($this->levels as $level) {
            if (isset($level['values'][$key])) {
                return $level['level'];
            }
        }

        return 'builtIn';
    }

    /**
     * Keeps the values that are set and valid, ready to store.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function sanitize(array $values, bool $forSite = false): array
    {
        $clean = [];
        foreach (['title' => 300, 'description' => 1000, 'socialTitle' => 300, 'socialDescription' => 1000, 'separator' => 5, 'hreflang' => 20] as $key => $length) {
            $text = is_scalar($values[$key] ?? null) ? Text::clean((string)$values[$key], $length) : '';
            if ($text !== '' && ($forSite || !in_array($key, self::SITE_ONLY, true))) {
                $clean[$key] = $text;
            }
        }
        foreach ($forSite ? self::FILES : [] as $key) {
            $text = is_scalar($values[$key] ?? null) ? Text::clean((string)$values[$key], self::FILE_LENGTH, true) : '';
            if ($text !== '') {
                $clean[$key] = $text;
            }
        }
        foreach ($forSite ? self::AI : [] as $key) {
            if (($values[$key] ?? null) === self::BLOCK) {
                $clean[$key] = self::BLOCK;
            }
        }
        foreach (['noindex', 'nofollow', 'noimageindex', 'nosnippet', 'sitemap', 'news', 'redirects'] as $key) {
            $flag = SeoValue::flag($values[$key] ?? null);
            if ($flag !== null) {
                $clean[$key] = $flag;
            }
        }
        foreach (['maxSnippet', 'maxVideoPreview'] as $key) {
            if (is_numeric($values[$key] ?? null)) {
                $clean[$key] = max(-1, (int)$values[$key]);
            }
        }
        if (in_array($values['maxImagePreview'] ?? null, self::IMAGE_PREVIEWS, true)) {
            $clean['maxImagePreview'] = $values['maxImagePreview'];
        }
        if (in_array($values['xCard'] ?? null, self::XCARDS, true)) {
            $clean['xCard'] = $values['xCard'];
        }
        // `auto`, `none` or the handle of an asset field.
        if (preg_match('/^(auto|none|field:[a-zA-Z][a-zA-Z0-9_]*)$/', (string)(is_scalar($values['socialImage'] ?? null) ? $values['socialImage'] : ''))) {
            $clean['socialImage'] = $values['socialImage'];
        }
        // `auto`, `none` or a type from the catalogue, and for each type where its properties come from.
        $type = $values['schemaType'] ?? null;
        if (is_string($type) && (in_array($type, ['auto', 'none'], true) || Catalogue::type($type) !== null)) {
            $clean['schemaType'] = $type;
        }
        foreach (is_array($values['schemaMap'] ?? null) ? $values['schemaMap'] : [] as $type => $map) {
            foreach (is_array($map) ? array_intersect_key($map, Catalogue::properties((string)$type)) : [] as $property => $source) {
                $source = is_scalar($source) ? Text::clean((string)$source, 500) : '';
                if (preg_match(self::SOURCE, $source)) {
                    $clean['schemaMap'][$type][$property] = $source;
                }
            }
        }

        return $clean;
    }
}
