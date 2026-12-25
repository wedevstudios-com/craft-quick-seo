<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\helpers\App;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use DateTime;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use wedevstudios\quickseo\errors\GoogleException;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\Plugin;

/**
 * The connection with Google. WeDevStudios has one app at Google for all sites, and a small service that does what
 * takes the app's secret: it lets people in, and gives a site access for an hour at a time. The figures go straight
 * from Google to the site.
 *
 * What Google gives for asking again later is sealed by the service before it comes here, and the service keeps no
 * copy. It takes both, and the site's own secret, to use it.
 */
class Google extends Component
{
    public const STATE = 'google';

    /** Connections that are gone from here, but that the service didn't confirm to have ended. */
    public const ENDINGS = 'googleEndings';

    /** Pages of a property that may be checked in a day, until the service says something else. */
    public const INSPECTIONS = 1800;

    /** Where somebody sees everything that has access to their Google account. */
    public const ACCOUNT = 'https://myaccount.google.com/connections';

    private const SERVICE = 'https://connect.wedevstudios.com';
    private const CACHE = 'quick-seo:google:';

    /** Seconds over which sites spread what they do by themselves. */
    private const SPREAD = 3000;

    /** Seconds between two tries to end a connection, and until it's given up. */
    private const TRY_AGAIN = 3600;
    private const GIVE_UP = 14 * 86400;

    public function isConnected(): bool
    {
        return $this->keys() !== null;
    }

    /**
     * Who connected and when, and why the connection ended if it did.
     *
     * @return array{key: ?string, secret: ?string, host: string, environment: string, userId: ?int, date: string, ended: ?string, inspections: int}|null
     */
    public function connection(): ?array
    {
        $state = State::get(self::STATE);

        return is_array($state) && isset($state['date'])
            ? $state + ['key' => null, 'secret' => null, 'host' => '', 'environment' => '', 'userId' => null, 'ended' => null, 'inspections' => self::INSPECTIONS]
            : null;
    }

    /**
     * Why there's no connection any more, or null when there is one or never was.
     */
    public function whyEnded(): ?string
    {
        $connection = $this->connection();

        // It can't be read when the site's security key has changed.
        return $connection === null || $this->isConnected() ? null : ($connection['ended'] ?? GoogleException::ENDED);
    }

    /**
     * Whether this is a copy of the site that was connected, such as a staging site with the live one's database. What
     * it does then mustn't end the connection of the other one.
     */
    public function isCopy(): bool
    {
        $connection = $this->connection();
        if ($connection === null || !$this->isConnected() || $connection['host'] === self::host(UrlHelper::cpUrl())) {
            return false;
        }
        $hosts = array_map(static fn($site): string => self::host((string)$site->getBaseUrl()), Craft::$app->getSites()->getAllSites());

        // A control panel can be open under the address of each site.
        return $connection['environment'] !== Compat::environment() || !in_array($connection['host'], $hosts, true);
    }

    /**
     * Whether the service brings people back to an address: only over https, or on their own computer.
     */
    public static function takesBack(string $callback): bool
    {
        $host = (string)parse_url($callback, PHP_URL_HOST);

        return match (parse_url($callback, PHP_URL_SCHEME)) {
            'https' => true,
            'http' => in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || str_ends_with($host, '.localhost'),
            default => false,
        };
    }

    /**
     * Where to send somebody to let Quick SEO in.
     *
     * @param string $state Comes back with the answer, to prove that the request was ours
     * @param string $proof What {@see connect()} needs later. Only its fingerprint goes through the browser.
     */
    public function connectUrl(string $callback, string $state, string $proof): string
    {
        return self::service() . '/connect?' . http_build_query([
            'back' => $callback,
            'state' => $state,
            'proof' => hash('sha256', $proof),
            'version' => self::version(),
            'language' => Craft::$app->language,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Trades the code somebody came back with for a sealed key.
     *
     * @throws GoogleException
     */
    public function connect(string $code, string $proof, ?int $userId): void
    {
        $secret = bin2hex(random_bytes(32));
        $key = $this->ask('redeem', ['code' => $code, 'proof' => $proof, 'secret' => $secret])['key'] ?? null;
        if (!is_string($key) || $key === '') {
            throw new GoogleException(GoogleException::SERVICE);
        }
        State::set(self::STATE, [
            'key' => Compat::encrypt($key),
            'secret' => Compat::encrypt($secret),
            'host' => self::host(UrlHelper::cpUrl()),
            'environment' => Compat::environment(),
            'userId' => $userId,
            'date' => (new DateTime())->format(DATE_ATOM),
            'ended' => null,
            'inspections' => self::INSPECTIONS,
        ]);
        Plugin::getInstance()->getActivity()->log(Activity::CONNECTION, Activity::ENABLED, 'Google Search Console');
    }

    /**
     * Ends the connection of this site and forgets it. When the service can't be reached, {@see endLeft()} goes on
     * trying: a copy of the key that somebody has would work until then.
     *
     * @param bool $isEverywhere Whether Google also ends the access of all other sites that use the same Google account
     * @return bool Whether that was confirmed. The site isn't connected any more either way.
     */
    public function disconnect(bool $isEverywhere = false): bool
    {
        $connection = $this->connection();
        if ($connection === null) {
            return true;
        }
        $keys = $this->keys();
        $isDone = true;
        if ($keys !== null && ($isEverywhere || !$this->isCopy())) {
            $revoked = $this->end($keys, $isEverywhere);
            $isDone = $isEverywhere ? $revoked === true : $revoked !== null;
            if ($revoked === null) {
                State::set(self::ENDINGS, [...self::endings(), [
                    'key' => $connection['key'],
                    'secret' => $connection['secret'],
                    'next' => 0,
                    'until' => time() + self::GIVE_UP,
                ]]);
            }
        }
        if ($keys !== null) {
            Craft::$app->getCache()->delete(self::cacheKey($keys[1]));
        }
        State::set(self::STATE, null);
        Plugin::getInstance()->getActivity()->log(Activity::CONNECTION, Activity::DISABLED, 'Google Search Console');

        return $isDone;
    }

    /**
     * Ends connections that were given up here while the service couldn't be reached. Only those: ending the access of
     * all sites that use the same Google account later could end new connections too.
     *
     * @return int How many ended
     */
    public function endLeft(): int
    {
        $ended = 0;
        foreach (self::endings() as $ending) {
            if ($ending['next'] > time()) {
                continue;
            }
            $keys = self::read($ending);
            $isEnded = $keys !== null && $this->end($keys) !== null;
            $ended += (int)$isEnded;
            $isOver = $isEnded || $keys === null || $ending['until'] < time();
            // Somebody can have disconnected in the meantime, so this only changes its own.
            $others = array_values(array_filter(self::endings(), static fn(array $other): bool => $other['key'] !== $ending['key']));
            State::set(self::ENDINGS, $isOver ? ($others ?: null) : [...$others, ['next' => time() + self::TRY_AGAIN] + $ending]);
        }

        return $ended;
    }

    /**
     * @param array{string, string} $keys
     * @return bool|null Whether Google confirmed that it ended for all sites. Null when it isn't even ended for this one.
     */
    private function end(array $keys, bool $isEverywhere = false): ?bool
    {
        try {
            $answer = $this->ask('disconnect', ['key' => $keys[0], 'everywhere' => $isEverywhere], $keys[1]);

            return array_key_exists('revoked', $answer) ? $answer['revoked'] === true : null;
        } catch (GoogleException $e) {
            // Somebody ended it before.
            return $e->reason === GoogleException::BLOCKED ? false : null;
        }
    }

    /**
     * @return list<array{key: string, secret: string, next: int, until: int}>
     */
    private static function endings(): array
    {
        $endings = State::get(self::ENDINGS);

        return is_array($endings) ? array_values($endings) : [];
    }

    /**
     * How many pages of a property may be checked today. The service can lower it when all sites together ask too much.
     */
    public function inspections(): int
    {
        return max(0, $this->connection()['inspections'] ?? self::INSPECTIONS);
    }

    /**
     * Seconds this site waits before it does something by itself. Without it, thousands of sites would ask on the hour.
     */
    public function delay(): int
    {
        $secret = $this->keys()[1] ?? null;

        return $secret !== null ? crc32($secret) % self::SPREAD : 0;
    }

    /**
     * Asks one of Google's APIs something.
     *
     * @param array<string, mixed>|null $json
     * @return array<string, mixed>
     * @throws GoogleException
     */
    public function request(string $method, string $url, ?array $json = null): array
    {
        [$status, $answer] = $this->askGoogle($method, $url, $this->accessToken(), $json);
        if ($status === 401) {
            // The access can end before its time.
            [$status, $answer] = $this->askGoogle($method, $url, $this->accessToken(true), $json);
        }
        if ($status >= 200 && $status < 300) {
            return $answer;
        }
        $problem = self::problem($status, $answer);
        if ($problem->reason === GoogleException::ENDED) {
            $this->update($this->keys()[0] ?? null, ['key' => null, 'ended' => GoogleException::ENDED]);
        }
        throw $problem;
    }

    /**
     * Has Google's PageSpeed Insights measure a page, as on a phone. That takes a key of the app, so it goes through
     * the service. It only measures pages that the connected Google account sees in Search Console.
     *
     * @return array<string, mixed> What Google says
     * @throws GoogleException
     */
    public function speed(string $url, string $language): array
    {
        $answer = $this->askSigned('speed', ['url' => $url, 'language' => $language], 120);

        return isset($answer['lighthouseResult']) ? $answer : throw new GoogleException(GoogleException::SERVICE);
    }

    /**
     * @param array<string, mixed>|null $json
     * @return array{int, array<string, mixed>}
     */
    private function askGoogle(string $method, string $url, string $access, ?array $json): array
    {
        try {
            return self::send($method, $url, 60, ['Authorization' => "Bearer $access"], $json !== null ? Json::encode($json) : null);
        } catch (GuzzleException $e) {
            throw new GoogleException(GoogleException::BUSY, $e->getMessage(), $e);
        }
    }

    /**
     * Something that opens the APIs for an hour, kept encrypted until it ends.
     */
    private function accessToken(bool $isNew = false): string
    {
        [$key, $secret] = $this->keys() ?? throw new GoogleException($this->whyEnded() ?? GoogleException::ENDED);
        $cached = $isNew ? false : Craft::$app->getCache()->get(self::cacheKey($secret));
        $access = is_string($cached) ? Compat::decrypt($cached) : null;
        if ($access !== null) {
            return $access;
        }
        $answer = $this->askSigned('access');
        $access = $answer['access'] ?? null;
        if (!is_string($access) || $access === '') {
            throw new GoogleException(GoogleException::SERVICE);
        }
        $seconds = (int)($answer['seconds'] ?? 0) - 120;
        if ($seconds > 0) {
            Craft::$app->getCache()->set(self::cacheKey($secret), Compat::encrypt($access), $seconds);
        }
        $news = [];
        if (is_string($answer['key'] ?? null) && $answer['key'] !== '') {
            // The service has a new seal, or Google a new key.
            $news['key'] = Compat::encrypt($answer['key']);
        }
        if (is_int($answer['inspections'] ?? null) && $answer['inspections'] !== $this->inspections()) {
            $news['inspections'] = $answer['inspections'];
        }
        if ($news !== []) {
            $this->update($key, $news);
        }

        return $access;
    }

    /**
     * Asks the service something in the name of the connection.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     * @throws GoogleException
     */
    private function askSigned(string $what, array $values = [], int $timeout = 20): array
    {
        [$key, $secret] = $this->keys() ?? throw new GoogleException($this->whyEnded() ?? GoogleException::ENDED);
        try {
            return $this->ask($what, ['key' => $key] + $values, $secret, $timeout);
        } catch (GoogleException $e) {
            if (in_array($e->reason, [GoogleException::ENDED, GoogleException::BLOCKED], true)) {
                $this->update($key, ['key' => null, 'ended' => $e->reason]);
            }
            throw $e;
        }
    }

    /**
     * Asks the service something.
     *
     * @param array<string, mixed> $values
     * @param string|null $secret What to sign it with. Only the first question has no signature, since it brings the secret.
     * @return array<string, mixed>
     * @throws GoogleException
     */
    private function ask(string $what, array $values, ?string $secret = null, int $timeout = 20): array
    {
        $path = "/v1/$what";
        $body = Json::encode($values);
        $send = static fn(int $time): array => self::send('POST', self::service() . $path, $timeout, [
            'X-Quick-SEO-Version' => self::version(),
        ] + ($secret !== null ? [
            'X-Quick-SEO-Time' => (string)$time,
            'X-Quick-SEO-Signature' => hash_hmac('sha256', implode("\n", ['POST', $path, $time, hash('sha256', $body)]), (string)hex2bin($secret)),
        ] : []), $body);
        try {
            [$status, $answer] = $send(time());
            if (($answer['error'] ?? null) === 'clock' && is_int($answer['time'] ?? null)) {
                // This server's clock is wrong, and the answer has the right time.
                [$status, $answer] = $send($answer['time']);
            }
        } catch (GuzzleException $e) {
            throw new GoogleException(GoogleException::SERVICE, $e->getMessage(), $e);
        }
        if ($status === 200) {
            return $answer;
        }
        $error = is_string($answer['error'] ?? null) ? mb_substr($answer['error'], 0, 40) : '';
        $reason = match ($error) {
            'ended' => GoogleException::ENDED,
            'blocked' => GoogleException::BLOCKED,
            'code' => GoogleException::LATE,
            'foreign' => GoogleException::FORBIDDEN,
            'page' => GoogleException::PAGE,
            'quota' => GoogleException::QUOTA,
            'version' => GoogleException::VERSION,
            'busy', 'limit' => GoogleException::BUSY,
            // Even when it's about the key: a mistake at the service mustn't make every site forget its connection.
            default => GoogleException::SERVICE,
        };
        if ($reason === GoogleException::SERVICE) {
            Craft::warning("The connection service refused “{$what}” with status $status: $error", __METHOD__);
        }
        throw new GoogleException($reason);
    }

    /**
     * @param array<string, string> $headers
     * @return array{int, array<string, mixed>}
     * @throws GuzzleException
     */
    private static function send(string $method, string $url, int $timeout, array $headers, ?string $body): array
    {
        $response = Compat::httpClient()->request($method, $url, [
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::TIMEOUT => $timeout,
            RequestOptions::CONNECT_TIMEOUT => 5,
            RequestOptions::HEADERS => $headers + ['Accept' => 'application/json'] + ($body !== null ? ['Content-Type' => 'application/json'] : []),
        ] + ($body !== null ? [RequestOptions::BODY => $body] : []));
        $answer = Json::decodeIfJson((string)$response->getBody());

        return [$response->getStatusCode(), is_array($answer) ? $answer : []];
    }

    /**
     * Changes what's stored about the connection, unless somebody ended it or connected anew in the meantime.
     *
     * @param array<string, mixed> $values
     */
    private function update(?string $key, array $values): void
    {
        $connection = $this->connection();
        if ($connection !== null && $key !== null && ($this->keys()[0] ?? null) === $key) {
            State::set(self::STATE, $values + $connection);
        }
    }

    /**
     * The sealed key and the site's secret.
     *
     * @return array{string, string}|null
     */
    private function keys(): ?array
    {
        return self::read($this->connection() ?? []);
    }

    /**
     * @param array<string, mixed> $stored
     * @return array{string, string}|null
     */
    private static function read(array $stored): ?array
    {
        $read = static fn(mixed $value): ?string => is_string($value) ? Compat::decrypt($value) : null;
        [$key, $secret] = [$read($stored['key'] ?? null), $read($stored['secret'] ?? null)];

        return $key !== null && $secret !== null ? [$key, $secret] : null;
    }

    /**
     * Where the service is. Another one is only for trying things out.
     */
    private static function service(): string
    {
        return rtrim((string)(App::env('QUICK_SEO_CONNECT_URL') ?: self::SERVICE), '/');
    }

    /**
     * What the service can refuse when it's too old. A copy from the repository has the name of its branch instead.
     */
    private static function version(): string
    {
        $plugin = Plugin::getInstance();
        $version = $plugin->getVersion();

        return preg_match('/^\d/', $version) ? $version : $plugin->schemaVersion;
    }

    private static function host(string $url): string
    {
        $parts = parse_url($url);

        return isset($parts['host']) ? strtolower($parts['host']) . (isset($parts['port']) ? ":{$parts['port']}" : '') : '';
    }

    private static function cacheKey(string $secret): string
    {
        return self::CACHE . sha1($secret);
    }

    /**
     * @param array<string, mixed> $answer
     */
    private static function problem(int $status, array $answer): GoogleException
    {
        $error = is_array($answer['error'] ?? null) ? $answer['error'] : [];
        $reasons = [(string)($error['status'] ?? '')];
        foreach ([...(array)($error['errors'] ?? []), ...(array)($error['details'] ?? [])] as $detail) {
            $reasons[] = is_array($detail) ? (string)($detail['reason'] ?? '') : '';
        }
        $message = mb_substr((string)($error['message'] ?? ''), 0, 300);
        $has = static fn(string ...$names): bool => array_intersect($names, $reasons) !== [];
        $reason = match (true) {
            $status === 429, $has('quotaExceeded', 'rateLimitExceeded', 'userRateLimitExceeded', 'dailyLimitExceeded', 'RESOURCE_EXHAUSTED') => GoogleException::QUOTA,
            // The app isn't set up as it should be, which only WeDevStudios can change.
            $has('accessNotConfigured', 'SERVICE_DISABLED') => GoogleException::SERVICE,
            $status === 401 => GoogleException::ENDED,
            $has('ACCESS_TOKEN_SCOPE_INSUFFICIENT') => GoogleException::SCOPE,
            $status === 403 => GoogleException::FORBIDDEN,
            $status >= 500 => GoogleException::BUSY,
            default => GoogleException::OTHER,
        };
        if ($reason === GoogleException::OTHER) {
            Craft::warning("Google answered with status $status: $message", __METHOD__);
        }

        return new GoogleException($reason, $message);
    }
}
