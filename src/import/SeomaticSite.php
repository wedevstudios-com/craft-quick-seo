<?php

namespace wedevstudios\quickseo\import;

use CommerceGuys\Addressing\Country\CountryRepository;
use Craft;
use craft\helpers\App;
use wedevstudios\quickseo\models\SiteIdentity;
use wedevstudios\quickseo\schema\Catalogue;

/**
 * What SEOmatic knows about a whole site, in this plugin's terms: who it belongs to, and the files at its root.
 */
final class SeomaticSite
{
    /** The rules of the robots.txt that SEOmatic comes with. They only name folders that aren't public anyway. */
    private const STOCK_ROBOTS = ['user-agent: *', 'disallow: /cpresources/', 'disallow: /vendor/', 'disallow: /.env', 'disallow: /cache/'];

    /** @var string[] What can't be brought over, for people */
    public array $problems = [];

    /**
     * @param array<string, mixed> $vars Its `metaSiteVars`
     * @param array<string, mixed> $texts Its `metaGlobalVars`
     * @param array<string, mixed> $settings Its `metaBundleSettings`
     * @param array<string, mixed> $files Its `frontendTemplatesContainer`
     */
    public function __construct(
        private readonly array $vars,
        private readonly array $texts,
        private readonly array $settings,
        private readonly array $files,
    ) {
    }

    /**
     * @return array<string, mixed> What {@see SiteIdentity::toArray()} returns
     */
    public function identity(): array
    {
        $own = (array)($this->vars['identity'] ?? []);
        $get = fn(string $name): string => $this->plain($own[$name] ?? null);
        $types = array_values(array_filter([$get('siteSpecificType'), $get('siteSubType'), $get('siteType'), $get('computedType')]));
        $businesses = array_values(array_intersect($types, array_keys(Catalogue::businesses())));
        $type = match (true) {
            in_array('Person', $types, true) => 'person',
            $businesses !== [] => 'localBusiness',
            default => 'organization',
        };
        $legalName = $get('genericName');
        $name = $this->plain($this->vars['siteName'] ?? null) ?: $legalName;
        $image = static fn(mixed $ids): ?int => is_array($ids) && is_numeric($ids[0] ?? null) ? (int)$ids[0] : null;

        $profiles = [];
        foreach ((array)($this->vars['sameAsLinks'] ?? []) as $link) {
            $profiles[] = $this->plain(is_array($link) ? $link['url'] ?? null : $link);
        }
        $verification = [];
        foreach (['google', 'bing', 'pinterest', 'facebook'] as $service) {
            // There can be several, with commas in between.
            $verification[$service] = trim(explode(',', $this->plain($this->vars["{$service}SiteVerification"] ?? null))[0]);
        }

        return SiteIdentity::from([
            'type' => $type,
            'businessType' => $businesses[0] ?? '',
            'name' => $name,
            'alternateName' => $this->plain($this->vars['siteAlternateName'] ?? null) ?: $get('genericAlternateName'),
            'legalName' => $type !== 'person' && $legalName !== $name ? $legalName : '',
            'description' => $this->plain($this->texts['seoDescription'] ?? null) ?: $get('genericDescription'),
            'logo' => $image($own['genericImageIds'] ?? null),
            'socialImage' => $image($this->settings['seoImageIds'] ?? null),
            'email' => $get('genericEmail'),
            'telephone' => $get('genericTelephone'),
            'street' => $get('genericStreetAddress'),
            'locality' => $get('genericAddressLocality'),
            'region' => $get('genericAddressRegion'),
            'postalCode' => $get('genericPostalCode'),
            'country' => $this->country($get('genericAddressCountry')),
            'latitude' => $get('genericGeoLatitude'),
            'longitude' => $get('genericGeoLongitude'),
            'foundingDate' => $get('organizationFoundingDate'),
            'priceRange' => $type === 'localBusiness' ? $get('localBusinessPriceRange') : '',
            'openingHours' => $type === 'localBusiness' ? self::hours((array)($own['localBusinessOpeningHours'] ?? [])) : [],
            'xHandle' => $this->plain($this->vars['twitterHandle'] ?? null),
            'profiles' => $profiles,
            'verification' => $verification,
        ])->toArray();
    }

    /**
     * The files at the root that somebody has changed.
     *
     * @return array<string, string|null> By the names of the defaults; null for one that has to be looked at by hand
     */
    public function files(): array
    {
        $found = [];
        foreach (['robots' => 'robotsTxt', 'ads' => 'adsTxt', 'security' => 'securityTxt'] as $handle => $name) {
            $file = $this->files['data'][$handle] ?? null;
            if (!is_array($file) || !($file['include'] ?? false) || !is_string($file['templateString'] ?? null)) {
                continue;
            }
            $text = $handle === 'robots' ? $this->robots($file['templateString']) : self::file($file['templateString']);
            // SEOmatic's own robots.txt says the same as the one here.
            if ($text !== '' || $handle === 'robots') {
                $found[$name] = $text;
            }
        }

        return $found;
    }

    /**
     * Further addresses for the sitemap.
     *
     * @return string[]
     */
    public function addresses(): array
    {
        $rows = array_filter((array)($this->vars['additionalSitemapUrls'] ?? []), is_array(...));

        return array_values(array_filter(array_map(fn(array $row): string => $this->plain($row['loc'] ?? null), $rows)));
    }

    /**
     * SEOmatic's robots.txt has one version for each environment. The one for the live site is the one that counts.
     */
    private function robots(string $text): ?string
    {
        if (preg_match('/\{%-?\s*switch\s+seomatic\.config\.environment\s*-?%\}(.*?)\{%-?\s*endswitch\s*-?%\}/s', $text, $switch)) {
            $cases = preg_split('/\{%-?\s*(case\s+["\'][^"\']*["\']|default)\s*-?%\}/', $switch[1], -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
            $versions = [];
            for ($i = 1; $i < count($cases); $i += 2) {
                $versions[trim((string)preg_replace('/^case\s+|["\']/', '', $cases[$i]))] = $cases[$i + 1] ?? '';
            }
            $text = str_replace($switch[0], $versions['live'] ?? $versions['production'] ?? $versions['default'] ?? '', $text);
        }
        // The plugin adds the sitemap by itself.
        $text = (string)preg_replace('/^.*(seomatic\.helper\.sitemapIndex\w*\(.*\)|^sitemap:.*sitemaps-\d+-sitemap\.xml).*$/mi', '', $text);
        $text = self::file($text);
        $rules = preg_grep('/^(#|\s*$)/', preg_split('/\R/', (string)$text) ?: [], PREG_GREP_INVERT) ?: [];

        return $text !== null && array_diff(array_map(static fn(string $line): string => strtolower(trim($line)), $rules), self::STOCK_ROBOTS) === [] ? '' : $text;
    }

    /**
     * A file without comments that are code, and without the examples that SEOmatic comes with; null when there's
     * code left.
     */
    private static function file(string $text): ?string
    {
        if (preg_match('/^\s*Contact:\s*mailto:user@example\.com/mi', $text)) {
            return '';
        }
        $lines = array_filter(preg_split('/\R/', $text) ?: [], static fn(string $line): bool => !preg_match('/^\s*#.*\{[{%]|^\{\{.*\}\},123,DIRECT\s*$/', $line));
        $text = trim((string)preg_replace('/\n{3,}/', "\n\n", implode("\n", $lines)));
        if (preg_match('/\{[{%]/', $text)) {
            return null;
        }

        return preg_match('/^\s*[^#\s]/m', $text) ? $text : '';
    }

    /**
     * A text as it's shown. It can be the name of an environment variable, but code is never run.
     */
    private function plain(mixed $text): string
    {
        $text = is_scalar($text) ? trim((string)$text) : '';
        if (str_contains($text, '{{') || str_contains($text, '{%')) {
            $this->problems[] = Craft::t('quick-seo', 'Some of the site’s identity is made by Twig code. Look through it after the import.');

            return '';
        }
        if (preg_match('/^\$\w+$/', $text)) {
            $value = App::parseEnv($text);

            return is_string($value) && $value !== $text ? $value : '';
        }

        return $text;
    }

    private function country(string $country): string
    {
        if ($country === '' || preg_match('/^[a-z]{2}$/i', $country)) {
            return $country;
        }
        // SEOmatic takes any text, so many wrote the name.
        $code = array_search(mb_strtolower($country), array_map(mb_strtolower(...), (new CountryRepository())->getList('en')), true);
        if (!is_string($code)) {
            $this->problems[] = Craft::t('quick-seo', 'There’s no country “{country}”. Choose it in the site’s identity.', ['country' => $country]);
        }

        return is_string($code) ? $code : '';
    }

    /**
     * SEOmatic has one row for each day, Sunday first. Days with the same hours become one.
     *
     * @param array<mixed> $rows
     * @return array<int, array{days: string[], opens: string, closes: string}>
     */
    private static function hours(array $rows): array
    {
        $time = static function(mixed $time): string {
            $text = is_array($time) ? $time['date'] ?? $time['time'] ?? '' : $time;

            return is_string($text) && preg_match('/(?:^|[T\s])(\d{1,2}):(\d{2})/', $text, $match) ? sprintf('%02d:%02d', $match[1], $match[2]) : '';
        };
        $hours = [];
        foreach (array_values($rows) as $i => $row) {
            $day = [...array_slice(SiteIdentity::DAYS, -1), ...array_slice(SiteIdentity::DAYS, 0, -1)][$i] ?? null;
            $opens = $time($row['open'] ?? null);
            $closes = $time($row['close'] ?? null);
            if ($day !== null && $opens !== '' && $closes !== '') {
                $hours["$opens-$closes"] ??= ['days' => [], 'opens' => $opens, 'closes' => $closes];
                $hours["$opens-$closes"]['days'][] = $day;
            }
        }

        return array_values($hours);
    }
}
