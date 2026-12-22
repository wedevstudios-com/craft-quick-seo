<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\helpers\App;
use craft\helpers\Json;
use DateTime;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use wedevstudios\quickseo\errors\GoogleException;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\Plugin;

/**
 * The connection with Google, through the site's own app in Google Cloud. Nothing goes through anybody else's
 * server. The key Google gives for asking again later is stored encrypted, and is given back on disconnecting.
 */
class Google extends Component
{
    public const AUTH = 'https://accounts.google.com/o/oauth2/v2/auth';
    public const TOKEN = 'https://oauth2.googleapis.com/token';
    public const REVOKE = 'https://oauth2.googleapis.com/revoke';

    /** What Quick SEO asks for: reading, or also submitting sitemaps. */
    public const READ = 'https://www.googleapis.com/auth/webmasters.readonly';
    public const WRITE = 'https://www.googleapis.com/auth/webmasters';

    private const STATE = 'google';
    private const CACHE = 'quick-seo:google:';

    public function isConfigured(): bool
    {
        return $this->clientId() !== '' && $this->clientSecret() !== '';
    }

    /**
     * Which of the two are set.
     *
     * @return array{id: bool, secret: bool}
     */
    public function whatIsSet(): array
    {
        return ['id' => $this->clientId() !== '', 'secret' => $this->clientSecret() !== ''];
    }

    public function isConnected(): bool
    {
        return $this->isConfigured() && $this->refreshToken() !== null;
    }

    /**
     * Whether the connection allows submitting sitemaps.
     */
    public function canWrite(): bool
    {
        return $this->isConnected() && in_array(self::WRITE, (array)($this->connection()['scopes'] ?? []), true);
    }

    /**
     * Who connected and when, and why the connection ended if it did.
     *
     * @return array{token: ?string, scopes: string[], userId: ?int, date: string, ended: ?string}|null
     */
    public function connection(): ?array
    {
        $state = State::get(self::STATE);

        return is_array($state) && isset($state['date']) ? $state : null;
    }

    /**
     * Where to send somebody to let Quick SEO in.
     *
     * @param string $state Comes back with the answer, to prove that the request was ours
     */
    public function authUrl(string $callback, string $state, bool $canWrite): string
    {
        return self::AUTH . '?' . http_build_query([
            'client_id' => $this->clientId(),
            'redirect_uri' => $callback,
            'response_type' => 'code',
            'scope' => $canWrite ? self::WRITE : self::READ,
            'access_type' => 'offline',
            // Without this, Google gives the key for later only the first time.
            'prompt' => 'consent',
            'state' => $state,
        ]);
    }

    /**
     * Trades the code Google sent somebody back with for a key.
     *
     * @throws GoogleException
     */
    public function connect(string $code, string $callback, ?int $userId): void
    {
        $answer = $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $callback]);
        $scopes = array_values(array_filter(explode(' ', (string)($answer['scope'] ?? ''))));
        $token = (string)($answer['refresh_token'] ?? '');
        if (array_intersect($scopes, [self::READ, self::WRITE]) === [] || $token === '') {
            $this->revoke($token !== '' ? $token : (string)($answer['access_token'] ?? ''));
            throw new GoogleException($token === '' ? GoogleException::OTHER : GoogleException::SCOPE);
        }
        $old = $this->refreshToken();
        State::set(self::STATE, [
            'token' => Compat::encrypt($token),
            'scopes' => $scopes,
            'userId' => $userId,
            'date' => (new DateTime())->format(DATE_ATOM),
            'ended' => null,
        ]);
        if ($old !== null) {
            Craft::$app->getCache()->delete(self::cacheKey($old));
        }
        $this->keepAccess($token, $answer);
        Plugin::getInstance()->getActivity()->log(Activity::CONNECTION, Activity::ENABLED, 'Google Search Console');
    }

    /**
     * Gives the key back to Google and forgets it.
     *
     * @return bool Whether Google confirmed it. The key is gone from here either way.
     */
    public function disconnect(): bool
    {
        $token = $this->refreshToken();
        State::set(self::STATE, null);
        if ($token === null) {
            return true;
        }
        Craft::$app->getCache()->delete(self::cacheKey($token));
        Plugin::getInstance()->getActivity()->log(Activity::CONNECTION, Activity::DISABLED, 'Google Search Console');

        return $this->revoke($token);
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
        [$status, $answer] = $this->send($method, $url, $this->accessToken(), $json);
        if ($status === 401) {
            // The access can end before its time.
            [$status, $answer] = $this->send($method, $url, $this->accessToken(true), $json);
        }
        if ($status >= 200 && $status < 300) {
            return $answer;
        }
        $problem = self::problem($status, $answer);
        if ($problem->reason === GoogleException::ENDED) {
            $this->end();
        }
        throw $problem;
    }

    /**
     * @param array<string, mixed>|null $json
     * @return array{int, array<string, mixed>}
     */
    private function send(string $method, string $url, string $access, ?array $json): array
    {
        try {
            $response = Compat::httpClient()->request($method, $url, [
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::TIMEOUT => 60,
                RequestOptions::CONNECT_TIMEOUT => 5,
                RequestOptions::HEADERS => ['Authorization' => "Bearer $access", 'Accept' => 'application/json'],
            ] + ($json !== null ? [RequestOptions::JSON => $json] : []));
        } catch (GuzzleException $e) {
            throw new GoogleException(GoogleException::BUSY, $e->getMessage(), $e);
        }

        return [$response->getStatusCode(), self::decode((string)$response->getBody())];
    }

    /**
     * Something that opens the APIs for an hour, kept encrypted until it ends.
     */
    private function accessToken(bool $isNew = false): string
    {
        $token = $this->refreshToken() ?? throw new GoogleException(GoogleException::ENDED);
        $cached = $isNew ? false : Craft::$app->getCache()->get(self::cacheKey($token));
        $access = is_string($cached) ? Compat::decrypt($cached) : null;

        return $access ?? $this->keepAccess($token, $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $token]));
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function keepAccess(string $token, array $answer): string
    {
        $access = (string)($answer['access_token'] ?? '');
        if ($access === '') {
            throw new GoogleException(GoogleException::OTHER);
        }
        $seconds = (int)($answer['expires_in'] ?? 0) - 120;
        if ($seconds > 0) {
            Craft::$app->getCache()->set(self::cacheKey($token), Compat::encrypt($access), $seconds);
        }

        return $access;
    }

    /**
     * @param array<string, string> $values
     * @return array<string, mixed>
     */
    private function token(array $values): array
    {
        try {
            $response = Compat::httpClient()->request('POST', self::TOKEN, [
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::TIMEOUT => 20,
                RequestOptions::CONNECT_TIMEOUT => 5,
                RequestOptions::FORM_PARAMS => $values + ['client_id' => $this->clientId(), 'client_secret' => $this->clientSecret()],
            ]);
        } catch (GuzzleException $e) {
            throw new GoogleException(GoogleException::BUSY, $e->getMessage(), $e);
        }
        $status = $response->getStatusCode();
        $answer = self::decode((string)$response->getBody());
        if ($status === 200) {
            return $answer;
        }
        $error = is_string($answer['error'] ?? null) ? $answer['error'] : '';
        Craft::warning("Google gave no access: status $status, $error", __METHOD__);
        $reason = match (true) {
            $error === 'invalid_grant' => GoogleException::ENDED,
            in_array($error, ['invalid_client', 'unauthorized_client'], true) => GoogleException::CLIENT,
            $status === 429 => GoogleException::QUOTA,
            $status >= 500 => GoogleException::BUSY,
            default => GoogleException::OTHER,
        };
        if ($reason === GoogleException::ENDED && $values['grant_type'] === 'refresh_token') {
            $this->end();
        }
        throw new GoogleException($reason);
    }

    /**
     * Forgets a key that doesn't work any more, and remembers that there was one.
     */
    private function end(): void
    {
        $connection = $this->connection();
        if ($connection !== null) {
            State::set(self::STATE, ['token' => null, 'ended' => (new DateTime())->format(DATE_ATOM)] + $connection);
        }
    }

    private function revoke(string $token): bool
    {
        try {
            return $token === '' || Compat::httpClient()->request('POST', self::REVOKE, [
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::TIMEOUT => 20,
                RequestOptions::CONNECT_TIMEOUT => 5,
                RequestOptions::FORM_PARAMS => ['token' => $token],
            ])->getStatusCode() === 200;
        } catch (GuzzleException) {
            return false;
        }
    }

    private function refreshToken(): ?string
    {
        $token = $this->connection()['token'] ?? null;

        return is_string($token) ? Compat::decrypt($token) : null;
    }

    private function clientId(): string
    {
        return self::fromEnvironment(Plugin::getInstance()->getSettings()->googleClientId);
    }

    private function clientSecret(): string
    {
        return self::fromEnvironment(Plugin::getInstance()->getSettings()->googleClientSecret);
    }

    /**
     * A setting that can be the name of an environment variable. Craft leaves the name of one that isn't set as it is.
     */
    private static function fromEnvironment(string $setting): string
    {
        $value = trim((string)App::parseEnv($setting));

        return str_starts_with($setting, '$') && $value === $setting ? '' : $value;
    }

    private static function cacheKey(string $token): string
    {
        return self::CACHE . sha1($token);
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $body): array
    {
        $answer = $body !== '' ? Json::decodeIfJson($body) : [];

        return is_array($answer) ? $answer : [];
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
            $has('accessNotConfigured', 'SERVICE_DISABLED') => GoogleException::DISABLED,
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
