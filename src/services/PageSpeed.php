<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\models\Site;
use DateTime;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\PublicHosts;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\helpers\Text;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;

/**
 * How fast the pages are for people on a phone, measured by Google's PageSpeed Insights with the site's own key.
 *
 * Pages of one section share a template, so one of each is enough. Google gets their addresses and opens them.
 */
class PageSpeed extends Component
{
    /** Why there's no result. */
    public const KEY = 'key';
    public const DISABLED = 'disabled';
    public const QUOTA = 'quota';
    public const PRIVATE = 'private';
    public const PAGE = 'page';
    public const BUSY = 'busy';

    private const API = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
    private const PAGES = 6;
    private const TIMEOUT = 100;
    private const TIPS = 4;

    /** Days after which an audit has the pages measured again. */
    private const AGAIN = 6;

    /** Seconds without a step after which a run counts as over. */
    private const STALE = 1800;

    /** Up to where people find each of these good, and from where they find it poor. */
    private const LIMITS = ['lcp' => [2500, 4000], 'inp' => [200, 500], 'cls' => [0.1, 0.25]];

    public function isSetUp(): bool
    {
        return $this->key() !== '';
    }

    /**
     * Measures a site's pages in the background.
     */
    public function start(Site $site): bool
    {
        if (!$this->isSetUp() || $this->isRunning((int)$site->id)) {
            return false;
        }
        $pages = $this->choose($site);
        $old = array_column($this->of((int)$site->id)['pages'] ?? [], null, 'url');
        State::set(self::name((int)$site->id), [
            'step' => time(),
            'date' => time(),
            'pages' => array_map(static fn(array $page): array => $page + ['last' => $old[$page['url']]['now'] ?? null, 'now' => null], $pages),
        ]);
        if ($pages !== []) {
            $this->queueStep((int)$site->id, 0);
        }

        return $pages !== [];
    }

    /**
     * After an audit: measures again when it's been a while.
     */
    public function startWhenDue(Site $site): bool
    {
        $last = $this->of((int)$site->id)['date'] ?? 0;

        return $last < time() - self::AGAIN * 86400 && $this->start($site);
    }

    /**
     * Measures one page, and queues the next.
     */
    public function step(int $siteId, int $from, int $try = 1, bool $queuesMore = true): void
    {
        $state = $this->of($siteId);
        $page = $state['pages'][$from] ?? null;
        if ($state === null || $page === null) {
            return;
        }
        $result = $this->measure((string)$page['url'], (string)(Craft::$app->getSites()->getSiteById($siteId)->language ?? 'en'));
        if (($result['problem'] ?? null) === self::BUSY && $try < 3 && $queuesMore) {
            State::set(self::name($siteId), ['step' => time()] + $state);
            $this->queueStep($siteId, $from, $try + 1, 120);

            return;
        }
        // Somebody may have started another run in the meantime.
        $state = $this->of($siteId);
        if (($state['pages'][$from]['url'] ?? null) !== $page['url']) {
            return;
        }
        $state['pages'][$from]['now'] = $result;
        $hasMore = isset($state['pages'][$from + 1]) && !in_array($result['problem'] ?? null, [self::KEY, self::DISABLED, self::QUOTA], true);
        $state['step'] = $hasMore ? time() : null;
        State::set(self::name($siteId), $state);
        if ($hasMore && $queuesMore) {
            $this->queueStep($siteId, $from + 1);
        }
    }

    public function isRunning(int $siteId): bool
    {
        $step = $this->of($siteId)['step'] ?? null;

        return is_int($step) && $step > time() - self::STALE;
    }

    /**
     * The last results of a site's pages.
     *
     * @return array{step: ?int, date: int, pages: array<int, array{url: string, elementId: int, elementType: string, source: string, last: ?array<string, mixed>, now: ?array<string, mixed>}>}|null
     */
    public function of(int $siteId): ?array
    {
        $state = State::get(self::name($siteId));

        return is_array($state) && isset($state['pages']) ? $state : null;
    }

    /**
     * How good a value is that people had.
     */
    public static function rate(string $metric, float $value): string
    {
        [$good, $poor] = self::LIMITS[$metric];

        return $value <= $good ? 'good' : ($value <= $poor ? 'warn' : 'bad');
    }

    /**
     * How good a score is, as Google draws the lines.
     */
    public static function rateScore(int $score): string
    {
        return $score >= 90 ? 'good' : ($score >= 50 ? 'warn' : 'bad');
    }

    public static function explain(string $problem): string
    {
        return match ($problem) {
            self::KEY => Craft::t('quick-seo', 'Google doesn’t accept the API key. Check the environment variable, and whether the key is limited to other servers.'),
            self::DISABLED => Craft::t('quick-seo', 'The key’s Google Cloud project doesn’t have the PageSpeed Insights API switched on.'),
            self::QUOTA => Craft::t('quick-seo', 'Google’s limit for this key is used up for today. Try again tomorrow.'),
            self::PRIVATE => Craft::t('quick-seo', 'Google can’t open this copy of the site: it isn’t on the public internet.'),
            self::PAGE => Craft::t('quick-seo', 'Google couldn’t load this page. Check that visitors can open it without signing in.'),
            default => Craft::t('quick-seo', 'Google gave no answer. Try again later.'),
        };
    }

    /**
     * @return array<string, mixed> The score, or a `problem`
     */
    private function measure(string $url, string $language): array
    {
        $date = ['date' => time()];
        if ((PublicHosts::resolve($url) ?? []) === []) {
            return $date + ['problem' => self::PRIVATE];
        }
        try {
            $response = Compat::httpClient()->request('GET', self::API, [
                RequestOptions::QUERY => ['url' => Urls::encode($url), 'strategy' => 'mobile', 'category' => 'performance', 'locale' => $language],
                // In the address, the key could end up in a log.
                RequestOptions::HEADERS => ['X-Goog-Api-Key' => $this->key(), 'Accept' => 'application/json'],
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::TIMEOUT => self::TIMEOUT,
                RequestOptions::CONNECT_TIMEOUT => 10,
            ]);
        } catch (GuzzleException) {
            return $date + ['problem' => self::BUSY];
        }
        $answer = Json::decodeIfJson((string)$response->getBody());
        $answer = is_array($answer) ? $answer : [];
        if ($response->getStatusCode() !== 200) {
            return $date + ['problem' => self::problemOf($response->getStatusCode(), $answer)];
        }

        return $date + self::read($answer);
    }

    /**
     * @param array<string, mixed> $answer
     */
    private static function problemOf(int $status, array $answer): string
    {
        $reasons = array_column((array)($answer['error']['details'] ?? []), 'reason');
        $message = (string)($answer['error']['message'] ?? '');

        return match (true) {
            in_array('SERVICE_DISABLED', $reasons, true) => self::DISABLED,
            array_filter($reasons, static fn(mixed $reason): bool => str_starts_with((string)$reason, 'API_KEY_')) !== [], $status === 401, $status === 403 => self::KEY,
            $status === 429 => self::QUOTA,
            // What Lighthouse says about the page comes as an error of Google's server.
            str_contains($message, 'Lighthouse') || $status === 400 => self::PAGE,
            default => self::BUSY,
        };
    }

    /**
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private static function read(array $answer): array
    {
        $result = (array)($answer['lighthouseResult'] ?? []);
        $score = $result['categories']['performance']['score'] ?? null;
        if (!is_numeric($score) || isset($result['runtimeError']['code']) && $result['runtimeError']['code'] !== 'NO_ERROR') {
            return ['problem' => self::PAGE];
        }
        $audits = (array)($result['audits'] ?? []);
        $number = static fn(string $id): ?float => is_numeric($audits[$id]['numericValue'] ?? null) ? round((float)$audits[$id]['numericValue'], 3) : null;

        return [
            'score' => (int)round((float)$score * 100),
            'lab' => ['lcp' => $number('largest-contentful-paint'), 'tbt' => $number('total-blocking-time'), 'cls' => $number('cumulative-layout-shift')],
            'field' => self::field($answer),
            'tips' => self::tips($audits),
        ];
    }

    /**
     * What people with Chrome had in the last 28 days: on this page, or on the whole site when too few came here. Google
     * plans to leave this out some day.
     *
     * @param array<string, mixed> $answer
     * @return array{isSite: bool, lcp: ?int, inp: ?int, cls: ?float}|null
     */
    private static function field(array $answer): ?array
    {
        $page = (array)($answer['loadingExperience'] ?? []);
        $isSite = (bool)($page['origin_fallback'] ?? false);
        if (($page['metrics'] ?? []) === []) {
            $page = (array)($answer['originLoadingExperience'] ?? []);
            $isSite = true;
        }
        $value = static fn(string $name): ?int => is_numeric($page['metrics'][$name]['percentile'] ?? null) ? (int)$page['metrics'][$name]['percentile'] : null;
        $shift = $value('CUMULATIVE_LAYOUT_SHIFT_SCORE');
        $field = [
            'isSite' => $isSite,
            'lcp' => $value('LARGEST_CONTENTFUL_PAINT_MS'),
            'inp' => $value('INTERACTION_TO_NEXT_PAINT'),
            // It comes in hundredths.
            'cls' => $shift !== null ? $shift / 100 : null,
        ];

        return array_filter([$field['lcp'], $field['inp'], $field['cls']], static fn(mixed $number): bool => $number !== null) !== [] ? $field : null;
    }

    /**
     * What would make the page faster, the most first.
     *
     * @param array<string, mixed> $audits
     * @return array<int, array{title: string, value: string}>
     */
    private static function tips(array $audits): array
    {
        $savings = [];
        foreach ($audits as $id => $audit) {
            $score = $audit['score'] ?? null;
            $most = max([0, ...array_map(floatval(...), array_filter(array_diff_key((array)($audit['metricSavings'] ?? []), ['CLS' => true]), is_numeric(...)))]);
            if (is_numeric($score) && $score < 0.9 && $most > 0) {
                $savings[$id] = $most;
            }
        }
        arsort($savings);

        return array_map(static fn(string $id): array => [
            'title' => Text::clean((string)preg_replace('/`([^`]*)`/', '$1', (string)($audits[$id]['title'] ?? $id)), 200),
            'value' => Text::clean((string)($audits[$id]['displayValue'] ?? ''), 100),
        ], array_slice(array_map(strval(...), array_keys($savings)), 0, self::TIPS));
    }

    /**
     * The home page and the newest page of the largest sections.
     *
     * @return array<int, array{url: string, elementId: int, elementType: string, source: string}>
     */
    private function choose(Site $site): array
    {
        $now = Db::prepareDateForDb(new DateTime());
        $pages = (new Query())
            ->from(Table::PAGES)
            ->where(['siteId' => $site->id, 'noindex' => false, 'isCopy' => false])
            ->andWhere(['or', ['liveFrom' => null], ['<=', 'liveFrom', $now]])
            ->andWhere(['or', ['liveUntil' => null], ['>', 'liveUntil', $now]]);
        $columns = ['elementId', 'elementType', 'source', 'uri'];
        $rows = (clone $pages)->select($columns)->andWhere(['uri' => Element::HOMEPAGE_URI])->limit(1)->all();
        $sources = (clone $pages)->select(['source'])->andWhere(['not', ['source' => array_column($rows, 'source')]])->groupBy(['source'])->orderBy(['COUNT(*)' => SORT_DESC, 'source' => SORT_ASC])->limit(self::PAGES - count($rows))->column();
        foreach ($sources as $source) {
            array_push($rows, ...(clone $pages)->select($columns)->andWhere(['source' => $source])->orderBy(['lastmod' => SORT_DESC, 'elementId' => SORT_DESC])->limit(1)->all());
        }

        return array_map(static fn(array $row): array => [
            'url' => Urls::page((string)$row['uri'], (int)$site->id),
            'elementId' => (int)$row['elementId'],
            'elementType' => (string)$row['elementType'],
            'source' => (string)$row['source'],
        ], $rows);
    }

    private function key(): string
    {
        $setting = Plugin::getInstance()->getSettings()->pageSpeedKey;
        $value = trim((string)App::parseEnv($setting));

        // A variable that isn't set comes back as its name.
        return $value === $setting ? '' : $value;
    }

    private function queueStep(int $siteId, int $from, int $try = 1, int $delay = 0): void
    {
        Compat::queue('pageSpeed', ['siteId' => $siteId, 'from' => $from, 'try' => $try], Craft::t('quick-seo', 'Measuring how fast pages are'), $delay);
    }

    private static function name(int $siteId): string
    {
        return "pagespeed:$siteId";
    }
}
