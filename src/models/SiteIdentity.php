<?php

namespace wedevstudios\quickseo\models;

use wedevstudios\quickseo\helpers\Text;

/**
 * Who a site belongs to and how it presents itself: its name, organization or person, address, profiles and
 * the images it falls back on. It is content, so it is in the database and can be edited in production.
 */
final class SiteIdentity
{
    public const TYPES = ['organization', 'localBusiness', 'person'];
    public const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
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

        return new self(...$values);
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
