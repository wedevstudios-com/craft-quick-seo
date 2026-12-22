<?php

namespace wedevstudios\quickseo\models;

use wedevstudios\quickseo\helpers\Text;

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
    ];

    /** Values that only make sense for a whole site. */
    public const SITE_ONLY = ['separator', 'hreflang'];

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
     * @return array<string, scalar|array<string, string>>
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
        foreach (['noindex', 'nofollow', 'noimageindex', 'nosnippet', 'sitemap'] as $key) {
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

        return $clean;
    }
}
