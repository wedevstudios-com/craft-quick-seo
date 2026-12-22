<?php

namespace wedevstudios\quickseo\models;

use Craft;
use wedevstudios\quickseo\helpers\Text;

/**
 * Who a site belongs to and how it presents itself: its name, organization or person, address, profiles and
 * the images it falls back on. It is content, so it is in the database and can be edited in production.
 */
final class SiteIdentity
{
    public const TYPES = ['organization', 'localBusiness', 'person'];
    public const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
    public const RETURN_POLICIES = ['finite', 'unlimited', 'none'];
    public const RETURN_FEES = ['free', 'customer', 'fixed'];
    public const RETURN_METHODS = ['mail', 'store', 'kiosk'];
    public const VERIFICATION = ['google', 'bing', 'yandex', 'pinterest', 'facebook'];

    private const TEXTS = [
        'name' => 150, 'alternateName' => 150, 'legalName' => 200, 'businessType' => 50, 'email' => 200, 'telephone' => 50,
        'street' => 200, 'locality' => 100, 'region' => 100, 'postalCode' => 30, 'country' => 2, 'priceRange' => 50,
        'foundingDate' => 10, 'jobTitle' => 100, 'xHandle' => 50, 'fediverseHandle' => 150,
    ];

    /**
     * @param string $name The site's name for search engines; the Craft site's own name when empty
     * @param int|null $logo An asset's ID
     * @param array<int, array{days: string[], opens: string, closes: string}> $openingHours
     * @param string[] $profiles URLs of the same organization or person elsewhere
     * @param array<string, string> $verification Codes by service
     * @param array<int, array{country: string, regions: string[], rate: float, currency: string, freeFrom: ?float, handlingMin: int, handlingMax: int, transitMin: int, transitMax: int}> $shipping
     * What shipping costs and how many days it takes, by country
     * @param array<string, mixed> $returns How products can be returned: `countries`, `policy`, `days`, `fees`,
     * `amount`, `currency`, `method` and `url`
     */
    public function __construct(
        public readonly string $type = 'organization',
        public readonly string $name = '',
        public readonly string $alternateName = '',
        public readonly string $description = '',
        public readonly string $legalName = '',
        public readonly string $businessType = '',
        public readonly ?int $logo = null,
        public readonly ?int $socialImage = null,
        public readonly string $email = '',
        public readonly string $telephone = '',
        public readonly string $street = '',
        public readonly string $locality = '',
        public readonly string $region = '',
        public readonly string $postalCode = '',
        public readonly string $country = '',
        public readonly ?float $latitude = null,
        public readonly ?float $longitude = null,
        public readonly array $openingHours = [],
        public readonly string $priceRange = '',
        public readonly string $foundingDate = '',
        public readonly string $jobTitle = '',
        public readonly array $profiles = [],
        public readonly string $xHandle = '',
        public readonly string $fediverseHandle = '',
        public readonly array $verification = [],
        public readonly array $shipping = [],
        public readonly array $returns = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function from(array $data): self
    {
        $values = ['type' => in_array($data['type'] ?? null, self::TYPES, true) ? $data['type'] : 'organization'];
        foreach (self::TEXTS as $key => $length) {
            $values[$key] = is_scalar($data[$key] ?? null) ? Text::clean((string)$data[$key], $length) : '';
        }
        $values['description'] = is_scalar($data['description'] ?? null) ? Text::clean((string)$data['description'], 1000) : '';
        $values['country'] = strtoupper($values['country']);
        $values['xHandle'] = ltrim((string)preg_replace('#^https?://(www\.)?(x|twitter)\.com/#i', '', $values['xHandle']), '@');
        $values['fediverseHandle'] = ltrim($values['fediverseHandle'], '@');
        $values['foundingDate'] = preg_match('/^\d{4}(-\d{2}(-\d{2})?)?$/', $values['foundingDate']) ? $values['foundingDate'] : '';
        foreach (['logo', 'socialImage'] as $key) {
            $id = is_array($data[$key] ?? null) ? reset($data[$key]) : ($data[$key] ?? null);
            $values[$key] = is_numeric($id) && (int)$id > 0 ? (int)$id : null;
        }
        foreach (['latitude' => 90, 'longitude' => 180] as $key => $max) {
            $values[$key] = is_numeric($data[$key] ?? null) && abs((float)$data[$key]) <= $max ? (float)$data[$key] : null;
        }

        $values['openingHours'] = [];
        foreach (is_array($data['openingHours'] ?? null) ? $data['openingHours'] : [] as $row) {
            $days = array_values(array_intersect(self::DAYS, (array)($row['days'] ?? [])));
            $times = array_map(static fn(string $key): string => is_string($row[$key] ?? null) ? $row[$key] : '', ['opens', 'closes']);
            if ($days !== [] && count(preg_grep('/^([01]\d|2[0-3]):[0-5]\d$/', $times) ?: []) === 2) {
                $values['openingHours'][] = ['days' => $days, 'opens' => $times[0], 'closes' => $times[1]];
            }
        }

        $profiles = $data['profiles'] ?? [];
        $profiles = is_string($profiles) ? (preg_split('/\s+/', $profiles) ?: []) : $profiles;
        $values['profiles'] = [];
        foreach (is_array($profiles) ? $profiles : [] as $url) {
            $url = is_scalar($url) ? Text::clean((string)$url, 500) : '';
            if (preg_match('#^https?://\S+$#i', $url)) {
                $values['profiles'][] = $url;
            }
        }
        $values['profiles'] = array_slice(array_values(array_unique($values['profiles'])), 0, 30);

        $values['verification'] = [];
        foreach (self::VERIFICATION as $service) {
            $code = is_scalar($data['verification'][$service] ?? null) ? (string)$data['verification'][$service] : '';
            // People paste the whole tag; the code is its `content`.
            $code = preg_match('/content=["\']([^"\']+)/i', $code, $match) ? $match[1] : $code;
            if (preg_match('/^[a-zA-Z0-9_=.-]{5,200}$/', trim($code))) {
                $values['verification'][$service] = trim($code);
            }
        }

        $values['shipping'] = self::shipping($data['shipping'] ?? null);
        $values['returns'] = self::returns($data['returns'] ?? null);

        return new self(...$values);
    }

    /**
     * What's wrong with what somebody typed: `from()` leaves such values out, and people should know.
     *
     * @param array<string, mixed> $data
     * @return array<string, string> Messages by the value they're about
     */
    public static function problems(array $data): array
    {
        $identity = self::from($data);
        $text = static fn(mixed $value): string => is_scalar($value) ? trim((string)$value) : '';
        $rows = static fn(string $key): array => array_filter(is_array($data[$key] ?? null) ? $data[$key] : [], static fn(mixed $row): bool => is_array($row) && array_filter($row) !== []);
        $problems = [];

        if ($text($data['email'] ?? null) !== '' && !filter_var($text($data['email']), FILTER_VALIDATE_EMAIL)) {
            $problems['email'] = Craft::t('quick-seo', 'Enter a valid email address.');
        }
        foreach (['latitude' => 90, 'longitude' => 180] as $key => $max) {
            if ($text($data[$key] ?? null) !== '' && $identity->$key === null) {
                $problems[$key] = Craft::t('quick-seo', 'Enter a number between {min} and {max}.', ['min' => -$max, 'max' => $max]);
            }
        }
        if ($identity->foundingDate === '' && $text($data['foundingDate'] ?? null) !== '') {
            $problems['foundingDate'] = Craft::t('quick-seo', 'Enter a year such as “1998”, or a date such as “1998-05-20”.');
        }
        if (count($rows('openingHours')) !== count($identity->openingHours)) {
            $problems['openingHours'] = Craft::t('quick-seo', 'Enter both when it opens and when it closes, such as “09:00” and “17:30”.');
        }
        $profiles = $data['profiles'] ?? [];
        $profiles = is_string($profiles) ? (preg_split('/\s+/', trim($profiles), -1, PREG_SPLIT_NO_EMPTY) ?: []) : $profiles;
        $wrong = array_filter(is_array($profiles) ? $profiles : [], static fn(mixed $url): bool => !preg_match('#^https?://\S+$#i', $text($url)));
        if ($wrong !== []) {
            $problems['profiles'] = Craft::t('quick-seo', 'These aren’t full URLs: {urls}', ['urls' => implode(', ', array_map($text, $wrong))]);
        }
        foreach (self::VERIFICATION as $service) {
            if ($text($data['verification'][$service] ?? null) !== '' && !isset($identity->verification[$service])) {
                $problems["verification.$service"] = Craft::t('quick-seo', 'That doesn’t look like a verification code.');
            }
        }
        if (count($rows('shipping')) !== count($identity->shipping)) {
            $problems['shipping'] = Craft::t('quick-seo', 'Every row needs a country, a price and a currency such as “EUR”.');
        }
        $returns = is_array($data['returns'] ?? null) ? $data['returns'] : [];
        if ($text($returns['policy'] ?? null) !== '' && $identity->returns === []) {
            $problems['returns'] = $returns['policy'] === 'finite'
                ? Craft::t('quick-seo', 'Enter the countries the policy is for, and the number of days.')
                : Craft::t('quick-seo', 'Enter the countries the policy is for.');
        } elseif (($returns['fees'] ?? null) === 'fixed' && $identity->returns !== [] && !isset($identity->returns['amount'])) {
            $problems['returns'] = Craft::t('quick-seo', 'A fixed fee needs an amount and a currency such as “EUR”.');
        }

        return $problems;
    }

    /**
     * @return array<int, array{country: string, regions: string[], rate: float, currency: string, freeFrom: ?float, handlingMin: int, handlingMax: int, transitMin: int, transitMax: int}>
     */
    private static function shipping(mixed $rows): array
    {
        $clean = [];
        foreach (is_array($rows) ? array_slice(array_values($rows), 0, 30) : [] as $row) {
            $country = strtoupper(is_string($row['country'] ?? null) ? trim($row['country']) : '');
            $currency = strtoupper(is_string($row['currency'] ?? null) ? trim($row['currency']) : '');
            if (!preg_match('/^[A-Z]{2}$/', $country) || !preg_match('/^[A-Z]{3}$/', $currency) || !is_numeric($row['rate'] ?? null)) {
                continue;
            }
            $regions = $row['regions'] ?? [];
            $regions = is_string($regions) ? (preg_split('/[\s,]+/', $regions) ?: []) : $regions;
            $days = static fn(string $key): int => is_numeric($row[$key] ?? null) ? max(0, min(365, (int)$row[$key])) : 0;
            $clean[] = [
                'country' => $country,
                'regions' => array_values(preg_grep('/^[A-Z0-9]{1,3}$/', array_map(static fn(mixed $region): string => is_scalar($region) ? strtoupper((string)$region) : '', is_array($regions) ? $regions : [])) ?: []),
                'rate' => max(0.0, (float)$row['rate']),
                'currency' => $currency,
                'freeFrom' => is_numeric($row['freeFrom'] ?? null) && (float)$row['freeFrom'] > 0 ? (float)$row['freeFrom'] : null,
                'handlingMin' => $days('handlingMin'),
                'handlingMax' => max($days('handlingMin'), $days('handlingMax')),
                'transitMin' => $days('transitMin'),
                'transitMax' => max($days('transitMin'), $days('transitMax')),
            ];
        }

        return $clean;
    }

    /**
     * @return array<string, mixed>
     */
    private static function returns(mixed $data): array
    {
        if (!is_array($data) || !in_array($data['policy'] ?? null, self::RETURN_POLICIES, true)) {
            return [];
        }
        $countries = $data['countries'] ?? [];
        $countries = is_string($countries) ? (preg_split('/[\s,]+/', $countries) ?: []) : $countries;
        $countries = array_values(array_unique(preg_grep('/^[A-Z]{2}$/', array_map(static fn(mixed $code): string => is_scalar($code) ? strtoupper((string)$code) : '', is_array($countries) ? $countries : [])) ?: []));
        $days = is_numeric($data['days'] ?? null) ? max(0, (int)$data['days']) : 0;
        if ($countries === [] || ($data['policy'] === 'finite' && $days === 0)) {
            return [];
        }
        $url = is_scalar($data['url'] ?? null) ? Text::clean((string)$data['url'], 500) : '';
        $currency = is_scalar($data['currency'] ?? null) ? strtoupper(trim((string)$data['currency'])) : '';
        $fees = in_array($data['fees'] ?? null, self::RETURN_FEES, true) ? $data['fees'] : null;
        $hasAmount = is_numeric($data['amount'] ?? null) && (float)$data['amount'] > 0 && preg_match('/^[A-Z]{3}$/', $currency);

        return array_filter([
            'countries' => $countries,
            'policy' => $data['policy'],
            'days' => $data['policy'] === 'finite' ? $days : null,
            // A fixed fee needs its amount.
            'fees' => $fees === 'fixed' && !$hasAmount ? null : $fees,
            'amount' => $fees === 'fixed' && $hasAmount ? (float)$data['amount'] : null,
            'currency' => $fees === 'fixed' && $hasAmount ? $currency : null,
            'method' => in_array($data['method'] ?? null, self::RETURN_METHODS, true) ? $data['method'] : null,
            'url' => preg_match('#^(https?://|/)\S+$#i', $url) ? $url : null,
        ], static fn(mixed $value): bool => $value !== null);
    }

    /**
     * The values that are set.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn(mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }
}
