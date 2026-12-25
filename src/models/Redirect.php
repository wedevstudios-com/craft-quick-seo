<?php

namespace wedevstudios\quickseo\models;

use Craft;
use craft\base\Model;
use craft\models\Site;
use DateTime;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\helpers\Urls;

/**
 * A rule for an address without a page: where its visitors go, or that it's gone for good.
 */
class Redirect extends Model
{
    /** One address, with its query string when the source has one. */
    public const EXACT = 'exact';

    /** Every address that starts with the source. A star at the end of the target takes over the rest. */
    public const PREFIX = 'prefix';

    /** Every path that a regular expression matches. `$1` to `$9` in the target stand for its groups. */
    public const REGEX = 'regex';

    public const MATCHES = [self::EXACT, self::PREFIX, self::REGEX];
    public const STATUSES = [301, 302, 307, 308, 410, 451];

    /** Statuses that say there's nothing any more, instead of leading somewhere. */
    public const GONE = [410, 451];

    /** Statuses after which search engines forget the old address. */
    public const PERMANENT = [301, 308];

    public const MANUAL = 'manual';
    public const IMPORTED = 'import';
    /** An editor changed the page's slug. */
    public const CHANGED = 'changed';
    /** The page got another place in the structure, or its parent another address. */
    public const MOVED = 'moved';
    public const DELETED = 'deleted';

    /** Rules that people made. The plugin never changes these by itself. */
    public const BY_HAND = [self::MANUAL, self::IMPORTED];
    public const ORIGINS = [self::MANUAL, self::CHANGED, self::MOVED, self::DELETED, self::IMPORTED];

    private const PATTERN_LENGTH = 300;

    public ?int $id = null;

    /** Null for all sites */
    public ?int $siteId = null;
    public string $matchType = self::EXACT;
    public string $source = '';
    public ?string $target = null;
    public int $statusCode = 301;

    /** Whether the visitor's query string goes along to the target. */
    public bool $keepQuery = true;

    /** Whether the rule also counts while there's a page at the address. */
    public bool $early = false;

    /** Of several prefixes or patterns that match, the one with the highest number counts. */
    public int $priority = 0;
    public string $origin = self::MANUAL;
    public bool $enabled = true;
    public int $hits = 0;
    public ?DateTime $lastHit = null;

    /**
     * What each status means, as people say it.
     *
     * @return array<int, string>
     */
    public static function kinds(): array
    {
        return [
            301 => Craft::t('quick-seo', '301, for good'),
            302 => Craft::t('quick-seo', '302, for now'),
            307 => Craft::t('quick-seo', '307, for now, forms too'),
            308 => Craft::t('quick-seo', '308, for good, forms too'),
            410 => Craft::t('quick-seo', '410, gone'),
            451 => Craft::t('quick-seo', '451, not allowed by law'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function matches(): array
    {
        return [
            self::EXACT => Craft::t('quick-seo', 'This address only'),
            self::PREFIX => Craft::t('quick-seo', 'Everything that starts with it'),
            self::REGEX => Craft::t('quick-seo', 'A pattern (regular expression)'),
        ];
    }

    /**
     * Where rules come from.
     *
     * @return array<string, string>
     */
    public static function origins(): array
    {
        return [
            self::MANUAL => Craft::t('quick-seo', 'Added by hand'),
            self::CHANGED => Craft::t('quick-seo', 'Address changed'),
            self::MOVED => Craft::t('quick-seo', 'Page moved'),
            self::DELETED => Craft::t('quick-seo', 'Page deleted'),
            self::IMPORTED => Craft::t('quick-seo', 'Imported'),
        ];
    }

    public function isGone(): bool
    {
        return in_array($this->statusCode, self::GONE, true);
    }

    /**
     * What the source is looked up by.
     */
    public function sourceHash(): string
    {
        if ($this->matchType !== self::EXACT) {
            return sha1("$this->matchType:" . ($this->matchType === self::PREFIX ? mb_strtolower($this->source) : $this->source));
        }
        [$path, $query] = explode('?', $this->source, 2) + [1 => ''];

        return Addresses::hash($path, $query);
    }

    /**
     * What a target within the same site is looked up by; null when it's gone, somewhere else or put together.
     */
    public function targetHash(): ?string
    {
        if ($this->target === null || !str_starts_with($this->target, '/') || $this->matchType !== self::EXACT) {
            return null;
        }
        [$path, $query] = explode('?', explode('#', $this->target, 2)[0], 2) + [1 => ''];

        return Addresses::hash(rawurldecode($path), $query);
    }

    /**
     * What a prefix or a pattern finds in an address: the rest after the prefix, or the pattern's groups. Null when it
     * doesn't match.
     *
     * @return array<int, string>|null
     */
    public static function parts(string $matchType, string $source, string $path, string $query = ''): ?array
    {
        if ($matchType === self::PREFIX) {
            $start = mb_strtolower(substr($source, 0, -1));
            $lower = mb_strtolower($path);
            if ($lower === rtrim($start, '/')) {
                return [''];
            }

            return str_starts_with($lower, $start) ? [mb_substr($path, mb_strlen($start))] : null;
        }
        if ($matchType === self::REGEX) {
            $search = $query !== '' && str_contains($source, '\?') ? "?$query" : '';
            // An address is the same with and without a slash at the end, and a pattern can ask for one.
            foreach ($path === '/' ? [$path] : [$path, "$path/"] as $subject) {
                // False when the limit is reached: then it doesn't match.
                if (@preg_match(self::expression($source), $subject . $search, $match) === 1) {
                    return array_filter($match, is_int(...), ARRAY_FILTER_USE_KEY);
                }
            }

            return null;
        }

        return [];
    }

    /**
     * Whether the rule is for an address, given without a query string.
     */
    public function covers(string $path): bool
    {
        return $this->matchType === self::EXACT
            ? $this->sourceHash() === Addresses::hash($path)
            : self::parts($this->matchType, $this->source, $path) !== null;
    }

    /**
     * A regular expression as PHP takes it. The limit makes one that would take forever find nothing instead.
     */
    public static function expression(string $pattern): string
    {
        return "\x01(*LIMIT_MATCH=50000)$pattern\x01iu";
    }

    /**
     * Tidies up what somebody typed: addresses within a site become paths, a star makes it a prefix.
     */
    public function tidy(): void
    {
        $this->source = trim($this->source);
        $this->target = $this->isGone() ? null : trim((string)$this->target);
        if ($this->matchType === self::EXACT && str_ends_with($this->source, '*')) {
            $this->matchType = self::PREFIX;
        }
        if ($this->matchType !== self::EXACT) {
            // There's no single address that could have a query string of its own.
            $this->source = (string)preg_replace('/[\x00-\x1f\x7f]+/', '', $this->source);
        }
        if ($this->matchType !== self::REGEX && $this->source !== '') {
            $isPrefix = $this->matchType === self::PREFIX;
            $typed = $isPrefix ? rtrim($this->source, '*') : $this->source;
            $address = Addresses::typed($typed, $this->site());
            if ($address === null) {
                $this->addError('source', Craft::t('quick-seo', 'This address is on another website. Enter one of this site.'));
            } else {
                $this->siteId = $address['site']->id ?? $this->siteId;
                $path = $address['path'];
                if ($isPrefix) {
                    // `/old-*` is any address that starts like this, `/old` and `/old/*` everything in a folder.
                    $isFolder = !str_ends_with($this->source, '*') || str_ends_with($typed, '/') || $path === '/';
                    $this->source = ($isFolder ? rtrim($path, '/') . '/' : $path) . '*';
                } else {
                    $query = Addresses::query($address['query']);
                    $this->source = $path . ($query !== '' ? "?$query" : '');
                }
            }
        }
        if ($this->target !== null && $this->target !== '') {
            $this->target = $this->tidyTarget($this->target);
        }
    }

    protected function defineRules(): array
    {
        $t = static fn(string $message, array $params = []): string => Craft::t('quick-seo', $message, $params);

        return [
            [['source'], 'required', 'message' => $t('Enter an address.')],
            [['target'], 'required', 'when' => fn(): bool => !$this->isGone(), 'message' => $t('Enter where visitors should go.')],
            [['matchType'], 'in', 'range' => self::MATCHES],
            [['origin'], 'in', 'range' => self::ORIGINS],
            [['statusCode'], 'in', 'range' => self::STATUSES],
            [['priority'], 'integer', 'min' => -999, 'max' => 999],
            [['source', 'target'], 'string', 'max' => Addresses::LENGTH],
            [['source'], fn() => $this->checkSource()],
            [['target'], fn() => $this->checkTarget()],
            [['siteId'], fn() => $this->siteId !== null && $this->site() === null ? $this->addError('siteId', $t('That site doesn’t exist.')) : null],
        ];
    }

    private function checkSource(): void
    {
        if ($this->matchType === self::REGEX) {
            $problem = self::patternProblem($this->source);
            if ($problem !== null) {
                $this->addError('source', $problem);
            }

            return;
        }
        if (str_contains($this->matchType === self::PREFIX ? substr($this->source, 0, -1) : $this->source, '*')) {
            $this->addError('source', Craft::t('quick-seo', 'A star can only be at the end. For anything else, use a pattern.'));
        }
    }

    /**
     * What's wrong with a regular expression, if anything.
     */
    public static function patternProblem(string $pattern): ?string
    {
        if (mb_strlen($pattern) > self::PATTERN_LENGTH) {
            return Craft::t('quick-seo', 'A pattern can have up to {number} characters.', ['number' => self::PATTERN_LENGTH]);
        }
        // Such settings at the start could lift the limits.
        if (str_starts_with(ltrim($pattern), '(*')) {
            return Craft::t('quick-seo', 'A pattern can’t start with “(*”.');
        }
        error_clear_last();
        if (@preg_match(self::expression($pattern), '/') === false && preg_last_error() !== PREG_BACKTRACK_LIMIT_ERROR) {
            $message = preg_replace('/^preg_match\(\): (Compilation failed: )?/', '', error_get_last()['message'] ?? preg_last_error_msg());

            return Craft::t('quick-seo', 'This isn’t a valid regular expression: {message}.', ['message' => preg_replace('/ at offset \d+$/', '', (string)$message)]);
        }
        // Texts on which careless patterns take very long.
        foreach (['/' . str_repeat('a', 60) . '!', '/' . str_repeat('a/', 40) . '!', '/' . str_repeat('1-', 40) . '!'] as $text) {
            if (@preg_match(self::expression($pattern), $text) === false) {
                return Craft::t('quick-seo', 'This pattern takes too long to try on some addresses. Repeated groups inside repeated groups, such as “(a+)+”, are the usual reason.');
            }
        }

        return null;
    }

    private function checkTarget(): void
    {
        if ($this->target === null || $this->target === '') {
            return;
        }
        $t = static fn(string $message): string => Craft::t('quick-seo', $message);
        if (!str_starts_with($this->target, '/') && !preg_match('#^https?://[^/?\#\s$*]+([/?\#]|$)#i', $this->target)) {
            // The host always has to be in the rule, never in the visitor's address.
            $this->addError('target', $t('Enter a path such as “/shop” or a URL that starts with https://.'));
        } elseif ($this->matchType === self::EXACT && $this->sourceHash() === $this->targetHash()) {
            $this->addError('target', $t('This is the address that visitors come from.'));
        } elseif ($this->matchType === self::PREFIX && str_contains($this->target, '*')
            && str_starts_with(mb_strtolower($this->target), mb_strtolower(substr($this->source, 0, -1)))) {
            // `/blog/*` to `/blog/archive/*` would then match its own target.
            $this->addError('target', $t('This address starts with the one that visitors come from, so they’d be sent on and on.'));
        }
    }

    /**
     * A URL of the rule's own site becomes a path. One of another site stays whole.
     */
    private function tidyTarget(string $target): string
    {
        $target = (string)preg_replace('/[\x00-\x1f\x7f]+/', '', $target);
        if (str_starts_with($target, '//')) {
            $target = "https:$target";
        }
        if (!preg_match('#^[a-z][a-z0-9+.\-]*:#i', $target)) {
            $address = str_starts_with($target, '/') ? null : Addresses::typed($target);
            // Such as `www.example.com/shop`, when that's one of the sites.
            if ($address !== null && $address['site'] !== null) {
                $target = "https://$target";
            } else {
                return '/' . ltrim($target, '/');
            }
        }
        $address = $this->siteId !== null ? Addresses::within($target) : null;
        if ($address === null || $address['site']->id !== $this->siteId) {
            return $target;
        }
        $base = rtrim((string)parse_url(Urls::absolute((string)$address['site']->getBaseUrl(), $address['site']->id), PHP_URL_PATH), '/');

        return '/' . ltrim(substr((string)preg_replace('#^https?://[^/?\#]*#i', '', $target), strlen($base)), '/');
    }

    private function site(): ?Site
    {
        return $this->siteId !== null ? Craft::$app->getSites()->getSiteById($this->siteId) : null;
    }
}
