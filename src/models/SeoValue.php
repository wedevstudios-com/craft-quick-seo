<?php

namespace wedevstudios\quickseo\models;

use JsonSerializable;
use wedevstudios\quickseo\helpers\Text;

/**
 * What an editor set for one element on one site: the value of the SEO field. Everything is optional; what's
 * left out comes from the defaults. Values never hold anything that is run: text is text, and only the
 * plugin's fixed placeholders are filled in.
 */
final class SeoValue implements JsonSerializable
{
    public const MAX_KEYWORDS = 5;

    /** Values only users with the “advanced” permission may change. */
    public const ADVANCED = ['noindex', 'nofollow', 'noimageindex', 'nosnippet', 'canonical', 'sitemap', 'schemaType'];

    /** Values only users with the “custom structured data” permission may change. */
    public const CUSTOM_SCHEMA = ['customSchema'];

    private const LENGTHS = [
        'title' => 300,
        'description' => 1000,
        'socialTitle' => 300,
        'socialDescription' => 1000,
        'canonical' => 2000,
        'schemaType' => 50,
        'customSchema' => 50000,
        'breadcrumbTitle' => 200,
    ];
    private const FLAGS = ['noindex', 'nofollow', 'noimageindex', 'nosnippet', 'sitemap'];

    /**
     * @param string[] $keywords Focus keywords
     * @param int|null $socialImage An asset’s ID
     * @param bool|null $noindex Null takes the default, as for the other yes-or-no values
     * @param bool|null $sitemap Whether the page is listed in the sitemap
     * @param string|null $customSchema JSON-LD as the editor typed it
     */
    public function __construct(
        public readonly ?string $title = null,
        public readonly ?string $description = null,
        public readonly array $keywords = [],
        public readonly ?string $socialTitle = null,
        public readonly ?string $socialDescription = null,
        public readonly ?int $socialImage = null,
        public readonly ?bool $noindex = null,
        public readonly ?bool $nofollow = null,
        public readonly ?bool $noimageindex = null,
        public readonly ?bool $nosnippet = null,
        public readonly ?string $canonical = null,
        public readonly ?bool $sitemap = null,
        public readonly ?string $schemaType = null,
        public readonly ?string $customSchema = null,
        public readonly ?string $breadcrumbTitle = null,
    ) {
    }

    /**
     * Makes a value from stored, posted or imported data. Unknown keys and values of the wrong kind are left out.
     */
    public static function from(mixed $data): self
    {
        if ($data instanceof self) {
            return $data;
        }
        if (is_string($data) && $data !== '') {
            $data = json_decode($data, true);
        }
        if (!is_array($data)) {
            return new self();
        }

        $values = [];
        foreach (self::LENGTHS as $key => $length) {
            $multiline = in_array($key, ['customSchema', 'description', 'socialDescription'], true);
            $text = is_scalar($data[$key] ?? null) ? Text::clean((string)$data[$key], $length, $multiline) : '';
            $values[$key] = $text === '' ? null : $text;
        }
        foreach (self::FLAGS as $key) {
            $values[$key] = self::flag($data[$key] ?? null);
        }
        $image = $data['socialImage'] ?? null;
        $image = is_array($image) ? reset($image) : $image;
        $values['socialImage'] = is_numeric($image) && (int)$image > 0 ? (int)$image : null;
        $values['keywords'] = self::keywords($data['keywords'] ?? []);

        return new self(...$values);
    }

    /**
     * A copy with some values changed.
     *
     * @param array<string, mixed> $changes
     */
    public function with(array $changes): self
    {
        return self::from(array_merge($this->all(), $changes));
    }

    /**
     * Every value, set or not.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return get_object_vars($this);
    }

    /**
     * The values that are set, as they are stored.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter($this->all(), static fn(mixed $value): bool => $value !== null && $value !== []);
    }

    public function isEmpty(): bool
    {
        return $this->toArray() === [];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Reads “yes”, “no” or “not set”.
     */
    public static function flag(mixed $value): ?bool
    {
        if (is_bool($value) || $value === null) {
            return $value;
        }

        return match (is_scalar($value) ? strtolower((string)$value) : '') {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => null,
        };
    }

    /**
     * @return string[]
     */
    private static function keywords(mixed $value): array
    {
        // A comma ends a keyword, however they come.
        $value = preg_split('/[,\n]/', is_array($value) ? implode("\n", array_filter($value, is_scalar(...))) : (is_string($value) ? $value : '')) ?: [];
        $keywords = [];
        foreach ($value as $keyword) {
            $keyword = Text::clean($keyword, 100);
            if ($keyword !== '') {
                $keywords[mb_strtolower($keyword)] ??= $keyword;
            }
        }

        return array_slice(array_values($keywords), 0, self::MAX_KEYWORDS);
    }
}
