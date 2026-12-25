<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\models\Site;
use DateTime;
use DateTimeZone;
use GuzzleHttp\RequestOptions;
use Throwable;
use wedevstudios\quickseo\audit\Probe;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\errors\AlertException;
use wedevstudios\quickseo\events\AlertEvent;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\HeadHtml;
use wedevstudios\quickseo\helpers\Hosts;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\PublicHosts;
use wedevstudios\quickseo\helpers\RobotsTxt;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;

/**
 * Tells people by e-mail or through a webhook when something needs them. Each time something goes wrong there's one
 * message, and one more when it's over.
 */
class Alerts extends Component
{
    /** When something goes wrong or is over. With a listener, sites are watched without an address for messages too. */
    public const EVENT_AFTER_ALERT = 'afterAlert';

    /** The home page can't be found in search. */
    public const HOME = 'home';
    public const SITEMAP = 'sitemap';

    /** Many more visitors than usual ask for pages that don't exist. */
    public const MISSING = 'missing';

    /** Many fewer people than usual come from Google. */
    public const TRAFFIC = 'traffic';

    /** An audit found links that are newly broken. */
    public const LINKS = 'links';

    public const KINDS = [self::HOME, self::SITEMAP, self::MISSING, self::TRAFFIC, self::LINKS];

    public const EMAIL = 'email';
    public const WEBHOOK = 'webhook';

    /** Seconds between two looks at the pages themselves. */
    private const EVERY = 3300;

    /** Fewer missing pages a day than this are nothing, whatever's usual. */
    private const MANY_MISSING = 50;
    private const TIMES_USUAL = 5;
    private const DAYS_KNOWN = 3;

    /** Clicks a week below which a drop is chance. */
    private const FEW_CLICKS = 50;
    private const DROP = 0.6;
    private const RECOVERED = 0.75;

    /** How long alerts that are over are kept. */
    private const DAYS = 365;

    /**
     * Looks at everything somebody wants to know about, and tells them what's new.
     *
     * @return int How many messages there are to send
     */
    public function check(): int
    {
        Db::delete(Table::ALERTS, ['<', 'dateResolved', Db::prepareDateForDb(new DateTime('-' . self::DAYS . ' days'))]);
        if ($this->channels() === [] && !$this->hasEventHandlers(self::EVENT_AFTER_ALERT)) {
            return 0;
        }
        $messages = 0;
        $muted = Plugin::getInstance()->getSettings()->mutedAlerts;
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if (!$site->getEnabled() || !$site->hasUrls) {
                continue;
            }
            $strikes = (array)(State::get("alerts:$site->id") ?? []);
            $isDue = ($strikes['date'] ?? 0) <= time() - self::EVERY || ($strikes[self::HOME] ?? 0) === 1 || ($strikes[self::SITEMAP] ?? 0) === 1;
            foreach (self::KINDS as $kind) {
                $looksAtPages = in_array($kind, [self::HOME, self::SITEMAP], true);
                if (in_array($kind, $muted, true) || ($looksAtPages && !$isDue)) {
                    continue;
                }
                $open = $this->open((int)$site->id, $kind);
                if ($kind === self::LINKS) {
                    $messages += $this->checkLinks($site, $open);
                    continue;
                }
                $found = match ($kind) {
                    self::HOME => $this->home($site),
                    self::SITEMAP => $this->sitemap($site),
                    self::MISSING => $this->missing($site, $open[0]['data'] ?? null),
                    self::TRAFFIC => $this->traffic($site, $open[0]['data'] ?? null),
                };
                if ($found === null) {
                    continue;
                }
                if ($looksAtPages) {
                    // A server that's being restarted isn't news, so it takes two looks.
                    $strikes[$kind] = $found === [] ? 0 : ($strikes[$kind] ?? 0) + 1;
                    if ($strikes[$kind] === 1) {
                        continue;
                    }
                }
                if ($found !== [] && $open === []) {
                    $this->begin($site, $kind, $found);
                    $messages++;
                } elseif ($found === [] && $open !== []) {
                    $this->end($open[0]['id']);
                    $messages++;
                }
            }
            if ($isDue) {
                State::set("alerts:$site->id", ['date' => time()] + $strikes);
            }
        }

        return $messages;
    }

    /**
     * What's wrong now.
     *
     * @return array<int, array{id: int, siteId: int, kind: string, data: array<string, mixed>, date: string}>
     */
    public function open(int $siteId, ?string $kind = null): array
    {
        $rows = (new Query())->from(Table::ALERTS)->where(['siteId' => $siteId, 'dateResolved' => null])->andFilterWhere(['kind' => $kind])->orderBy(['id' => SORT_DESC])->all();

        return array_map(self::read(...), $rows);
    }

    /**
     * How messages go out, by what's in the settings.
     *
     * @return string[]
     */
    public function channels(): array
    {
        return array_keys(array_filter([self::EMAIL => $this->emails() !== [], self::WEBHOOK => $this->webhook() !== '']));
    }

    /**
     * Sends what one message says, by one channel.
     *
     * @throws Throwable When it didn't work, so that the queue tries again
     */
    public function send(int $id, bool $isOver, string $channel): void
    {
        $row = (new Query())->from(Table::ALERTS)->where(['id' => $id])->one();
        $site = $row ? Craft::$app->getSites()->getSiteById((int)$row['siteId']) : null;
        if (!$row || $site === null) {
            return;
        }
        $alert = self::read($row);
        $this->deliver($channel, $site, $alert['kind'], $isOver, self::describe($alert['kind'], $alert['data'], $isOver, self::language()), new DateTime());
    }

    /**
     * Sends a message that only shows that it works.
     *
     * @throws Throwable When it doesn't
     */
    public function test(string $channel): void
    {
        $language = self::language();
        $this->deliver($channel, Craft::$app->getSites()->getPrimarySite(), 'test', false, [
            'title' => Craft::t('quick-seo', 'Alerts work', [], $language),
            'text' => Craft::t('quick-seo', 'Somebody sent this from the settings of Quick SEO to see if it arrives. There’s nothing to do.', [], $language),
            'path' => 'quick-seo/settings/alerts',
        ], new DateTime());
    }

    /**
     * What each kind is about, for the settings.
     *
     * @return array<string, array{label: string, text: string}>
     */
    public static function kinds(): array
    {
        return [
            self::HOME => ['label' => Craft::t('quick-seo', 'The home page can’t be found in search'), 'text' => Craft::t('quick-seo', 'It says “noindex”, robots.txt closes it off or it shows an error.')],
            self::SITEMAP => ['label' => Craft::t('quick-seo', 'The sitemap doesn’t open'), 'text' => Craft::t('quick-seo', 'Something else answers at its address.')],
            self::MISSING => ['label' => Craft::t('quick-seo', 'Many people don’t find a page'), 'text' => Craft::t('quick-seo', 'At least {times} times as many as usual on a day, and {number} or more.', ['times' => self::TIMES_USUAL, 'number' => self::MANY_MISSING])],
            self::TRAFFIC => ['label' => Craft::t('quick-seo', 'Fewer people come from Google'), 'text' => Craft::t('quick-seo', 'Clicks in a week are {share, number, percent} or more below the four weeks before. Needs Search Console.', ['share' => 1 - self::DROP])],
            self::LINKS => ['label' => Craft::t('quick-seo', 'Links stop working'), 'text' => Craft::t('quick-seo', 'An audit finds broken links that weren’t there before.')],
        ];
    }

    /**
     * An alert in words.
     *
     * @param array<string, mixed> $data
     * @return array{title: string, text: string, path: string} With the screen to look at
     */
    public static function describe(string $kind, array $data, bool $isOver, ?string $language = null): array
    {
        $by = (string)($data['by'] ?? '');
        $examples = implode("\n", array_map(static fn(mixed $url): string => "– $url", array_slice((array)($data['examples'] ?? []), 0, 5)));

        return match ($kind) {
            self::HOME => $isOver ? [
                'title' => Craft::t('quick-seo', 'The home page is open to search again', [], $language),
                'text' => Craft::t('quick-seo', 'Search engines can read it and show it.', [], $language),
                'path' => 'quick-seo',
            ] : [
                'title' => Craft::t('quick-seo', 'The home page can’t be found in search', [], $language),
                'text' => match ($by) {
                    'robots' => Craft::t('quick-seo', 'robots.txt doesn’t let Google open it.', [], $language),
                    'error' => Craft::t('quick-seo', 'It answers with status {status} instead of the page.', ['status' => (int)($data['status'] ?? 0)], $language),
                    default => Craft::t('quick-seo', 'It says “noindex”, so Google takes it out of its results the next time it comes by.', [], $language),
                },
                'path' => 'quick-seo',
            ],
            self::SITEMAP => $isOver ? [
                'title' => Craft::t('quick-seo', 'The sitemap opens again', [], $language),
                'text' => Craft::t('quick-seo', 'Search engines can read it.', [], $language),
                'path' => 'quick-seo',
            ] : [
                'title' => Craft::t('quick-seo', 'The sitemap doesn’t open', [], $language),
                'text' => Craft::t('quick-seo', 'Search engines find new pages later without it. Look for a file, a route or a web server rule at {url}.', ['url' => (string)($data['url'] ?? '')], $language),
                'path' => 'quick-seo/settings/sitemaps',
            ],
            self::MISSING => $isOver ? [
                'title' => Craft::t('quick-seo', 'Visitors find their pages again', [], $language),
                'text' => Craft::t('quick-seo', 'There are no more missing pages than usual.', [], $language),
                'path' => 'quick-seo/redirects/not-found',
            ] : [
                'title' => Craft::t('quick-seo', 'Many people don’t find a page', [], $language),
                'text' => trim(Craft::t('quick-seo', 'Visitors asked for missing pages {number, number} times today. On most days it’s about {usual, number}. The most wanted:', ['number' => (int)($data['number'] ?? 0), 'usual' => (int)($data['usual'] ?? 0)], $language) . "\n" . $examples),
                'path' => 'quick-seo/redirects/not-found',
            ],
            self::TRAFFIC => $isOver ? [
                'title' => Craft::t('quick-seo', 'People come from Google again', [], $language),
                'text' => Craft::t('quick-seo', 'Clicks are close to what they were.', [], $language),
                'path' => 'quick-seo/search-console',
            ] : [
                'title' => Craft::t('quick-seo', 'Fewer people come from Google', [], $language),
                'text' => Craft::t('quick-seo', '{now, number} clicks in the week up to {day}. In the four weeks before, there were about {usual, number} a week.', ['now' => (int)($data['now'] ?? 0), 'usual' => (int)($data['usual'] ?? 0), 'day' => Craft::$app->getFormatter()->asDate((string)($data['day'] ?? 'now'), 'long')], $language),
                'path' => 'quick-seo/search-console',
            ],
            self::LINKS => $isOver ? [
                'title' => Craft::t('quick-seo', 'The broken links are fixed', [], $language),
                'text' => Craft::t('quick-seo', 'None of those we wrote about is left.', [], $language),
                'path' => 'quick-seo/audit',
            ] : [
                'title' => Craft::t('quick-seo', '{number, plural, one{A link stopped working} other{# links stopped working}}', ['number' => (int)($data['number'] ?? 1)], $language),
                'text' => trim(Craft::t('quick-seo', 'They lead to pages that don’t exist:', [], $language) . "\n" . $examples),
                'path' => 'quick-seo/audit',
            ],
            default => ['title' => $kind, 'text' => '', 'path' => 'quick-seo'],
        };
    }

    /**
     * What keeps the home page out of search.
     *
     * @return array<string, mixed>|null Empty when nothing does; null when nobody can tell
     */
    private function home(Site $site): ?array
    {
        if (!Indexing::isAllowed() || !Hosts::isKnown($site)) {
            return null;
        }
        $url = Urls::page(Element::HOMEPAGE_URI, (int)$site->id);
        $answer = (new Probe([Hosts::name($site)]))->open([$url])[0];
        if ($answer->status === null) {
            return null;
        }
        if (!$answer->isGood()) {
            return ['by' => 'error', 'status' => $answer->status];
        }
        $says = strtolower($answer->headers['X-Robots-Tag'] ?? '');
        foreach (HeadHtml::in((string)$answer->html)?->tags() ?? [] as $tag) {
            if ($tag['tag'] === 'meta' && in_array(strtolower($tag['attributes']['name'] ?? ''), ['robots', 'googlebot'], true)) {
                $says .= ',' . strtolower($tag['attributes']['content'] ?? '');
            }
        }
        if (preg_match('/\b(noindex|none)\b/', $says)) {
            return ['by' => 'noindex'];
        }
        $robots = Plugin::getInstance()->getRootFiles()->shownRobots($site);
        $isClosed = static fn(string $url): bool => $robots !== null && !RobotsTxt::allows($robots, 'Googlebot', (string)parse_url($url, PHP_URL_PATH) ?: '/');
        $main = Hosts::main($site);
        // The sites of a host share the file, so it's news once.
        $isNews = $isClosed($answer->url) && ($main->id === $site->id || !$isClosed(Urls::page(Element::HOMEPAGE_URI, (int)$main->id)));

        return $isNews ? ['by' => 'robots'] : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sitemap(Site $site): ?array
    {
        $plugin = Plugin::getInstance();
        if (!$plugin->getSettings()->sitemap || !Indexing::isAllowed() || !Hosts::isKnown($site) || Hosts::main($site)->id !== $site->id) {
            return null;
        }

        return $plugin->getRootFiles()->check($site)['sitemap'] !== null ? ['url' => $plugin->getSitemaps()->indexUrl($site)] : [];
    }

    /**
     * @param array<string, mixed>|null $open What an alert that isn't over says
     * @return array<string, mixed>|null
     */
    private function missing(Site $site, ?array $open): ?array
    {
        $log = Plugin::getInstance()->getNotFound();
        $days = $log->days((int)$site->id);
        $today = gmdate('Y-m-d');
        $yesterday = gmdate('Y-m-d', time() - 86400);
        if ($open !== null) {
            $limit = (int)($open['limit'] ?? self::MANY_MISSING);

            return max($days[$today] ?? 0, $days[$yesterday] ?? 0) < $limit ? [] : $open;
        }
        $before = array_values(array_diff_key($days, [$today => true]));
        if (count($before) < self::DAYS_KNOWN) {
            return null;
        }
        sort($before);
        $usual = $before[intdiv(count($before), 2)];
        $limit = max(self::MANY_MISSING, self::TIMES_USUAL * $usual);
        $number = $days[$today] ?? 0;

        return $number < $limit ? [] : ['number' => $number, 'usual' => $usual, 'limit' => $limit, 'examples' => $log->mostToday((int)$site->id, 5)];
    }

    /**
     * @param array<string, mixed>|null $open
     * @return array<string, mixed>|null
     */
    private function traffic(Site $site, ?array $open): ?array
    {
        $last = Plugin::getInstance()->getSearchConsole()->stateOf((int)$site->id)['lastDay'] ?? null;
        if ($last === null) {
            return null;
        }
        $from = SearchConsole::shift($last, -34);
        $weekFrom = SearchConsole::shift($last, -6);
        $query = (new Query())->from(Table::GSC_DAYS)->where(['siteId' => $site->id, 'kind' => SearchConsole::SITE, 'keyId' => 0]);
        $known = (int)(clone $query)->andWhere(['>=', 'day', $from])->andWhere(['<=', 'day', $last])->count();
        if ($known < 28) {
            return null;
        }
        $now = (int)(clone $query)->andWhere(['>=', 'day', $weekFrom])->andWhere(['<=', 'day', $last])->sum('[[clicks]]');
        $usual = (int)round((int)(clone $query)->andWhere(['>=', 'day', $from])->andWhere(['<', 'day', $weekFrom])->sum('[[clicks]]') / 4);
        if ($open !== null) {
            // After some weeks, fewer clicks are what's usual.
            return $now >= self::RECOVERED * min($usual, (int)($open['usual'] ?? $usual)) ? [] : $open;
        }

        return $usual >= self::FEW_CLICKS && $now <= self::DROP * $usual ? ['now' => $now, 'usual' => $usual, 'day' => $last] : [];
    }

    /**
     * @param array<int, array{id: int, siteId: int, kind: string, data: array<string, mixed>, date: string}> $open
     */
    private function checkLinks(Site $site, array $open): int
    {
        $messages = 0;
        $issues = (new Query())->from(Table::ISSUES)->where(['siteId' => $site->id, 'kind' => 'broken-link', 'isOpen' => true, 'isIgnored' => false]);
        foreach ($open as $alert) {
            if (!(clone $issues)->andWhere(['id' => (array)($alert['data']['issues'] ?? [])])->exists()) {
                $this->end($alert['id']);
                $messages++;
            }
        }
        $audit = Plugin::getInstance()->getAudits()->last((int)$site->id);
        $name = "alerts-audit:$site->id";
        $seen = State::get($name);
        if ($audit === null || ($seen['audit'] ?? null) === $audit['id']) {
            return $messages;
        }
        State::set($name, ['audit' => $audit['id'], 'issue' => (int)(new Query())->from(Table::ISSUES)->max('[[id]]')]);
        // The first audit finds what's been there for long.
        if (!is_array($seen)) {
            return $messages;
        }
        $new = (clone $issues)->select(['id', 'data'])->andWhere(['>', 'id', (int)$seen['issue']])->orderBy(['id' => SORT_ASC])->limit(200)->all();
        if ($new !== []) {
            $urls = array_values(array_unique(array_map(static fn(array $row): string => (string)(((array)Json::decodeIfJson((string)$row['data']))['url'] ?? ''), $new)));
            $this->begin($site, self::LINKS, ['number' => count($urls), 'issues' => array_map(intval(...), array_column($new, 'id')), 'examples' => array_slice($urls, 0, 5)]);
            $messages++;
        }

        return $messages;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function begin(Site $site, string $kind, array $data): void
    {
        Db::insert(Table::ALERTS, ['siteId' => $site->id, 'kind' => $kind, 'data' => Json::encode($data)]);
        $this->queue((int)Craft::$app->getDb()->getLastInsertID(Table::ALERTS), false);
    }

    private function end(int $id): void
    {
        Db::update(Table::ALERTS, ['dateResolved' => Db::prepareDateForDb(new DateTime())], ['id' => $id]);
        $this->queue($id, true);
    }

    /**
     * A job for each channel, so that trouble with one doesn't make the other send twice.
     */
    private function queue(int $id, bool $isOver): void
    {
        if ($this->hasEventHandlers(self::EVENT_AFTER_ALERT)) {
            $alert = self::read((new Query())->from(Table::ALERTS)->where(['id' => $id])->one() ?: []);
            $site = Craft::$app->getSites()->getSiteById($alert['siteId']);
            $message = self::describe($alert['kind'], $alert['data'], $isOver, self::language());
            $this->trigger(self::EVENT_AFTER_ALERT, new AlertEvent([
                'site' => $site,
                'kind' => $alert['kind'],
                'isOver' => $isOver,
                'title' => $message['title'],
                'text' => $message['text'],
                'url' => UrlHelper::cpUrl($message['path'], ['site' => $site?->handle]),
            ]));
        }
        foreach ($this->channels() as $channel) {
            Compat::queue('sendAlert', ['id' => $id, 'isOver' => $isOver, 'channel' => $channel], Craft::t('quick-seo', 'Sending an SEO alert'));
        }
    }

    /**
     * @param array{title: string, text: string, path: string} $message
     */
    private function deliver(string $channel, Site $site, string $kind, bool $isOver, array $message, DateTime $date): void
    {
        $name = Craft::t('site', $site->getName());
        $url = UrlHelper::cpUrl($message['path'], ['site' => $site->handle]);
        if ($channel === self::EMAIL) {
            $this->email($name, $message, $url);
        } else {
            $this->post([
                'event' => $kind === 'test' ? 'test' : ($isOver ? 'resolved' : 'opened'),
                'kind' => $kind,
                'site' => $name,
                'siteUrl' => Urls::page(Element::HOMEPAGE_URI, (int)$site->id),
                'title' => $message['title'],
                'text' => $message['text'],
                'url' => $url,
                'date' => $date->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
            ], ($isOver ? '✅ ' : ''));
        }
    }

    /**
     * @param array{title: string, text: string, path: string} $message
     */
    private function email(string $site, array $message, string $url): void
    {
        $language = self::language();
        $button = Craft::t('quick-seo', 'Open in the control panel', [], $language);
        $why = Craft::t('quick-seo', 'You get this because your address is in the alert settings of Quick SEO.', [], $language);
        $sent = Craft::$app->getMailer()->compose()
            ->setTo($this->emails())
            ->setSubject("$site: $message[title]")
            ->setTextBody("$message[title]\n\n$message[text]\n\n$button:\n$url\n\n$why")
            ->setHtmlBody('<h1 style="font-size:20px">' . Html::encode($message['title']) . '</h1><p>' . nl2br(Html::encode($message['text'])) . '</p><p>' . Html::a(Html::encode($button), $url) . '</p><p style="color:#666;font-size:13px">' . Html::encode($why) . '</p>')
            ->send();
        if (!$sent) {
            throw new AlertException(Craft::t('quick-seo', 'The mail server didn’t accept it. Check Craft’s email settings.'));
        }
    }

    /**
     * @param array<string, string> $message
     */
    private function post(array $message, string $mark): void
    {
        $url = $this->webhook();
        $addresses = str_starts_with(strtolower($url), 'https://') ? PublicHosts::resolve($url) : null;
        if ($addresses === null || $addresses === []) {
            throw new AlertException(Craft::t('quick-seo', 'The webhook’s address has to start with https:// and be on the public internet.'));
        }
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        $lines = "$message[title] ($message[site])\n$message[text]";
        $body = match (true) {
            $host === 'hooks.slack.com' => ['text' => $mark . strtr($lines, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']) . "\n<$message[url]>"],
            // Nobody gets called by a name that's in an address.
            in_array($host, ['discord.com', 'discordapp.com'], true) => ['content' => mb_substr("$mark$lines\n<$message[url]>", 0, 2000), 'allowed_mentions' => ['parse' => []]],
            default => $message,
        };
        $response = Compat::httpClient()->request('POST', $url, [
            RequestOptions::JSON => $body,
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::TIMEOUT => 15,
            RequestOptions::CONNECT_TIMEOUT => 5,
            'curl' => [CURLOPT_RESOLVE => ["$host:443:" . implode(',', array_map(static fn(string $ip): string => str_contains($ip, ':') ? "[$ip]" : $ip, $addresses))]],
        ]);
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            // Its address is a secret, so it isn't in the message.
            throw new AlertException(Craft::t('quick-seo', 'The webhook answered with status {status}.', ['status' => $response->getStatusCode()]));
        }
    }

    /**
     * Who gets alerts by email.
     *
     * @return string[]
     */
    public function emails(): array
    {
        $setting = Plugin::getInstance()->getSettings()->alertEmails;

        return array_values(array_filter(array_map(trim(...), explode(',', (string)App::parseEnv($setting))), static fn(string $address): bool => (bool)filter_var($address, FILTER_VALIDATE_EMAIL)));
    }

    private function webhook(): string
    {
        $setting = Plugin::getInstance()->getSettings()->alertWebhook;
        $value = trim((string)App::parseEnv($setting));

        return $value === $setting ? '' : $value;
    }

    private static function language(): string
    {
        return (string)Craft::$app->getSites()->getPrimarySite()->language;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, siteId: int, kind: string, data: array<string, mixed>, date: string}
     */
    private static function read(array $row): array
    {
        return ['id' => (int)$row['id'], 'siteId' => (int)$row['siteId'], 'kind' => (string)$row['kind'], 'data' => (array)Json::decodeIfJson((string)$row['data']), 'date' => (string)$row['dateCreated']];
    }
}
