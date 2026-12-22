<?php

namespace wedevstudios\quickseo\services;

use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use DateTime;
use wedevstudios\quickseo\audit\Answer;
use wedevstudios\quickseo\audit\Probe;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\Plugin;

/**
 * Finds out whether the pages on other websites that this one links to are still there.
 *
 * Each address is asked for its headers, a few hosts at a time and never the same one twice in a row. Only an answer
 * that's certain counts as broken: a website that turns programs away, or is slow today, may be fine for people.
 */
class LinkChecks extends Component
{
    /** Addresses opened in one audit, and how many of them on the same host. */
    private const AN_AUDIT = 2000;
    private const A_HOST = 60;

    /** Hosts opened at once, and how long one is left alone in between, in seconds. */
    private const AT_ONCE = 8;
    private const PAUSE = 1.0;

    /** Days after which an address that was fine is opened again. */
    private const AGAIN = 6;

    /** How often in a row a website may give no answer before its links count as broken. */
    private const PATIENCE = 3;

    /** The answer means what it says only for people. */
    private const CLOSED = [401, 403, 405, 406, 408, 418, 421, 425, 429, 451, 999];

    /** @var array<string, float> When each host was last opened */
    private array $opened = [];

    /**
     * Opens the next addresses that a site links to.
     *
     * @param string $since When the audit started, as it's in the database
     * @return bool Whether there are more
     */
    public function step(int $siteId, int $auditId, string $since): bool
    {
        if (!Plugin::getInstance()->getSettings()->checkLinks) {
            return false;
        }
        $rows = $this->next($siteId, $auditId, $since);
        if ($rows === []) {
            return false;
        }
        // Another site of this install may have asked today.
        $known = array_column((new Query())
            ->from(Table::ADDRESSES)
            ->where(['hash' => array_column($rows, 'hash')])
            ->andWhere(['>=', 'dateChecked', Db::prepareDateForDb(new DateTime('-12 hours'))])
            ->all(), null, 'hash');
        $open = array_filter($rows, static fn(array $row): bool => !isset($known[$row['hash']]));
        foreach ($rows as $row) {
            if (isset($known[$row['hash']])) {
                $copy = array_intersect_key($known[$row['hash']], array_flip(['state', 'status', 'problem', 'target', 'hops', 'fails']));
                Db::update(Table::ADDRESSES, $copy + ['dateChecked' => Db::prepareDateForDb(new DateTime())], ['id' => $row['id']]);
            }
        }
        $wait = 0.0;
        foreach ($open as $row) {
            $wait = max($wait, ($this->opened[$row['host']] ?? 0) + self::PAUSE - microtime(true));
        }
        if ($wait > 0) {
            usleep((int)($wait * 1000000));
        }
        foreach ((new Probe([], self::AT_ONCE))->open(array_map(static fn(array $row): string => (string)$row['url'], $open)) as $i => $answer) {
            $row = $open[$i];
            $this->opened[$row['host']] = microtime(true);
            [$state, $fails] = self::judge($answer, (int)$row['fails']);
            $this->note((int)$row['id'], $state, $answer, $fails);
        }

        return true;
    }

    /**
     * Writes down what came back from an address.
     */
    public function note(int $id, string $state, ?Answer $answer, int $fails = 0): void
    {
        Db::update(Table::ADDRESSES, [
            'state' => $state,
            'status' => $answer?->status,
            'problem' => $answer?->problem,
            'target' => $answer !== null && $answer->steps !== [] ? $answer->url : null,
            'hops' => count($answer->steps ?? []),
            'fails' => $fails,
            'dateChecked' => Db::prepareDateForDb(new DateTime()),
        ], ['id' => $id]);
    }

    /**
     * What an answer from another website means.
     *
     * @param int $fails How often in a row it gave none before
     * @return array{string, int} The state, and how often it's been now
     */
    public static function judge(Answer $answer, int $fails): array
    {
        return match (true) {
            $answer->isGood() => [array_intersect(array_column($answer->steps, 'status'), [301, 308]) !== [] ? Links::MOVED : Links::FINE, 0],
            $answer->isMissing() => [Links::BROKEN, 0],
            $answer->problem === Answer::PRIVATE, in_array($answer->status, self::CLOSED, true) => [Links::UNSURE, 0],
            // A name that nobody knows is hardly ever a passing problem, but a DNS server can have one.
            $answer->problem === Answer::UNKNOWN_HOST => [$fails >= 1 ? Links::BROKEN : Links::UNSURE, $fails + 1],
            default => [$fails + 1 >= self::PATIENCE ? Links::BROKEN : Links::UNSURE, $fails + 1],
        };
    }

    /**
     * How the links of a site to other websites are.
     *
     * @return array{total: int, broken: int, unsure: int, moved: int, unchecked: int}
     */
    public function counts(int $siteId): array
    {
        $states = array_map(intval(...), $this->links($siteId)->select(['state', 'COUNT(*)'])->groupBy(['state'])->pairs());

        return [
            'total' => array_sum($states),
            'broken' => $states[Links::BROKEN] ?? 0,
            'unsure' => $states[Links::UNSURE] ?? 0,
            'moved' => $states[Links::MOVED] ?? 0,
            'unchecked' => $states[Links::FRESH] ?? 0,
        ];
    }

    /**
     * The links of a site to other websites, those with a problem first.
     *
     * @return array<int, array{id: int, url: string, host: string, state: string, status: ?int, problem: ?string, target: ?string, pages: int, date: ?DateTime}>
     */
    public function list(int $siteId, ?string $state = null, int $limit = 50, int $offset = 0): array
    {
        $rows = $this->links($siteId)
            ->andFilterWhere(['state' => $state])
            ->select(['id', 'url', 'host', 'state', 'status', 'problem', 'target', 'pages', 'dateChecked'])
            ->orderBy(["CASE [[state]] WHEN 'broken' THEN 0 WHEN 'unsure' THEN 1 WHEN 'moved' THEN 2 ELSE 3 END" => SORT_ASC, 'host' => SORT_ASC, 'id' => SORT_ASC])
            ->limit($limit)
            ->offset($offset)
            ->all();

        return array_map(static fn(array $row): array => [
            'id' => (int)$row['id'],
            'status' => $row['status'] !== null ? (int)$row['status'] : null,
            'pages' => (int)$row['pages'],
            'date' => $row['dateChecked'] !== null ? new DateTime((string)$row['dateChecked'], new \DateTimeZone('UTC')) : null,
        ] + $row, $rows);
    }

    /**
     * The addresses elsewhere that an audit found on a page.
     *
     * @return Query<array-key, array<string, mixed>>
     */
    private function links(int $siteId): Query
    {
        return (new Query())->from(Table::ADDRESSES)->where(['forSiteId' => $siteId, 'siteId' => null])->andWhere(['not', ['auditId' => null]]);
    }

    /**
     * The addresses to open next, each on another host.
     *
     * @return array<int, array<string, mixed>>
     */
    private function next(int $siteId, int $auditId, string $since): array
    {
        $done = array_map(intval(...), $this->links($siteId)->select(['host', 'COUNT(*)'])->andWhere(['>=', 'dateChecked', $since])->groupBy(['host'])->pairs());
        if (array_sum($done) >= self::AN_AUDIT) {
            return [];
        }
        $full = array_keys(array_filter($done, static fn(int $count): bool => $count >= self::A_HOST));
        $due = $this->links($siteId)
            ->andWhere(['auditId' => $auditId])
            ->andWhere(['not', ['host' => array_map(strval(...), $full)]])
            ->andWhere(['or', ['dateChecked' => null], ['and',
                ['<', 'dateChecked', $since],
                ['or', ['state' => [Links::BROKEN, Links::UNSURE, Links::FRESH]], ['<', 'dateChecked', Db::prepareDateForDb(new DateTime('-' . self::AGAIN . ' days'))]],
            ]]);
        $ids = (clone $due)->select(['id' => 'MIN([[id]])'])->groupBy(['host'])->orderBy(['id' => SORT_ASC])->limit(self::AT_ONCE)->column();

        return $ids !== [] ? (new Query())->from(Table::ADDRESSES)->where(['id' => $ids])->all() : [];
    }
}
