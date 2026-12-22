<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\models\Site;
use DateTime;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Hosts;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;

/**
 * Tells the search engines that take part in IndexNow, such as Bing, Yandex, Naver and Seznam, which pages are
 * new, changed or gone. Google isn't one of them. Nothing is sent unless an admin switched it on, and only from
 * the live site.
 */
class IndexNow extends Component
{
    /** Shares what it gets with every engine that takes part. */
    public const ENDPOINT = 'https://api.indexnow.org/indexnow';

    private const PER_REQUEST = 1000;
    private const ATTEMPTS = 3;

    /** A page isn't announced again within this many minutes. */
    private const PAUSE = 10;
    private const KEEP_DAYS = 30;
    private const KEEP_ROWS = 1000;

    /** Until when pages that waited for their day have been announced. */
    private const STATE = 'indexnow-due';

    public function isOn(): bool
    {
        return Plugin::getInstance()->getSettings()->indexNow && Indexing::isAllowed();
    }

    /**
     * What proves that a submission comes from the site. Anyone may read it: it's served at the root of the host.
     */
    public function key(): string
    {
        return substr(hash_hmac('sha256', 'quick-seo:indexnow', Compat::siteSecret()), 0, 32);
    }

    /**
     * Queues pages for announcing.
     *
     * @param string[] $urls
     */
    public function announce(array $urls): void
    {
        if ($urls === [] || !$this->isOn()) {
            return;
        }
        $byHost = [];
        foreach ($urls as $url) {
            $url = Urls::encode($url);
            $host = parse_url($url, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $byHost[strtolower($host)][$url] = true;
            }
        }
        foreach ($byHost as $host => $new) {
            foreach (array_chunk(array_keys(array_diff_key($new, $this->recent((string)$host))), self::PER_REQUEST) as $chunk) {
                Db::insert(Table::INDEX_NOW, ['host' => $host, 'urls' => Json::encode($chunk), 'number' => count($chunk)]);
                Compat::queue('indexNow', ['id' => (int)Craft::$app->getDb()->getLastInsertID(Table::INDEX_NOW)], Craft::t('quick-seo', 'Telling search engines about changed pages'));
            }
        }
        $this->tidy();
    }

    /**
     * Sends what was queued. When the service is busy or can't be reached, it's tried again later.
     */
    public function send(int $id): void
    {
        $row = (new Query())->from(Table::INDEX_NOW)->where(['id' => $id])->one();
        if (!$row || !$this->isOn() || in_array((int)$row['status'], [200, 202], true)) {
            return;
        }
        $site = $this->siteOf((string)$row['host']);
        $status = null;
        $error = null;
        try {
            $status = Compat::httpClient()->request('POST', self::ENDPOINT, [
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::TIMEOUT => 20,
                RequestOptions::CONNECT_TIMEOUT => 5,
                RequestOptions::JSON => [
                    'host' => $row['host'],
                    'key' => $this->key(),
                    'keyLocation' => ($site !== null ? Hosts::root($site) : "https://$row[host]/") . $this->key() . '.txt',
                    'urlList' => Json::decode((string)$row['urls']),
                ],
            ])->getStatusCode();
        } catch (GuzzleException $e) {
            $error = mb_substr($e->getMessage(), 0, 250);
            Craft::warning("IndexNow couldn’t be reached: {$e->getMessage()}", __METHOD__);
        }
        $attempts = (int)$row['attempts'];
        $isBusy = $status === null || $status === 429 || $status >= 500;
        $again = $isBusy && $attempts < self::ATTEMPTS;
        Db::update(Table::INDEX_NOW, ['status' => $status, 'error' => $error, 'attempts' => $again ? $attempts + 1 : $attempts], ['id' => $id]);
        if ($again) {
            Compat::queue('indexNow', ['id' => $id], Craft::t('quick-seo', 'Telling search engines about changed pages'), 300 * $attempts ** 2);
        }
    }

    /**
     * Announces the pages that went live, or expired, by their date since this was last done. Nothing was saved
     * then, so no event tells about them.
     */
    public function announceDue(): int
    {
        if (!$this->isOn()) {
            return 0;
        }
        $now = (string)Db::prepareDateForDb(new DateTime());
        $since = State::get(self::STATE);
        State::set(self::STATE, $now);
        if (!is_string($since)) {
            return 0;
        }
        $rows = (new Query())
            ->select(['siteId', 'uri'])
            ->from(Table::PAGES)
            ->where(['noindex' => false, 'isCopy' => false])
            ->andWhere(['or',
                ['and', ['>', 'liveFrom', $since], ['<=', 'liveFrom', $now]],
                ['and', ['>', 'liveUntil', $since], ['<=', 'liveUntil', $now]],
            ])
            ->limit(self::PER_REQUEST)
            ->all();
        $this->announce(array_map(static fn(array $row): string => Urls::page((string)$row['uri'], (int)$row['siteId']), $rows));

        return count($rows);
    }

    /**
     * What was sent last.
     *
     * @return array<int, array{date: string, host: string, urls: string[], state: string, answer: string}>
     */
    public function log(int $limit = 20): array
    {
        $rows = (new Query())->from(Table::INDEX_NOW)->orderBy(['id' => SORT_DESC])->limit($limit)->all();

        return array_map(function(array $row): array {
            $status = $row['status'] !== null ? (int)$row['status'] : null;

            return [
                'date' => (string)$row['dateCreated'],
                'host' => (string)$row['host'],
                'urls' => (array)Json::decode((string)$row['urls']),
                'state' => match (true) {
                    in_array($status, [200, 202], true) => 'good',
                    $status === null && $row['error'] === null, $this->isWaiting($status, (int)$row['attempts']) => 'info',
                    default => 'bad',
                },
                'answer' => match (true) {
                    $status === 200 => Craft::t('quick-seo', 'Received'),
                    $status === 202 => Craft::t('quick-seo', 'Received; the key is being checked'),
                    $status === null && $row['error'] === null => Craft::t('quick-seo', 'Waiting'),
                    $this->isWaiting($status, (int)$row['attempts']) => Craft::t('quick-seo', 'No answer yet; it’s tried again'),
                    $status === null => Craft::t('quick-seo', 'The service couldn’t be reached'),
                    $status === 403 => Craft::t('quick-seo', 'The key file couldn’t be read'),
                    $status === 422 => Craft::t('quick-seo', 'The addresses don’t belong to the host'),
                    $status === 429 => Craft::t('quick-seo', 'Too many at once'),
                    default => Craft::t('quick-seo', 'Refused, with status {status}', ['status' => $status]),
                },
            ];
        }, $rows);
    }

    private function isWaiting(?int $status, int $attempts): bool
    {
        return $attempts < self::ATTEMPTS && ($status === null || $status === 429 || $status >= 500);
    }

    /**
     * What was announced on a host in the last minutes.
     *
     * @return array<string, true>
     */
    private function recent(string $host): array
    {
        $lists = (new Query())
            ->select(['urls'])
            ->from(Table::INDEX_NOW)
            ->where(['host' => $host])
            ->andWhere(['>', 'dateCreated', Db::prepareDateForDb(new DateTime('-' . self::PAUSE . ' minutes'))])
            ->orderBy(['id' => SORT_DESC])
            ->limit(100)
            ->column();

        return array_fill_keys(array_merge([], ...array_map(static fn(string $urls): array => (array)Json::decode($urls), $lists)), true);
    }

    private function siteOf(string $host): ?Site
    {
        foreach (Hosts::all() as $site) {
            if (strtok(Hosts::name($site), ':') === $host) {
                return $site;
            }
        }

        return null;
    }

    private function tidy(): void
    {
        $newest = (int)(new Query())->from(Table::INDEX_NOW)->max('[[id]]');
        Db::delete(Table::INDEX_NOW, ['or',
            ['<', 'dateCreated', Db::prepareDateForDb(new DateTime('-' . self::KEEP_DAYS . ' days'))],
            ['<=', 'id', $newest - self::KEEP_ROWS],
        ]);
    }
}
