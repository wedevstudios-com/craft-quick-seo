<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use DateTime;
use Throwable;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Actor;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\import\Importer;
use wedevstudios\quickseo\import\Pages;
use wedevstudios\quickseo\import\Report;
use wedevstudios\quickseo\import\Retour;
use wedevstudios\quickseo\import\Seomatic;
use wedevstudios\quickseo\Plugin;

/**
 * Runs imports in the background, one short step after the other, and remembers what came of them. Each can be tried
 * first: a dry run goes through the same code and changes nothing.
 *
 * @phpstan-type Run array{id: int, kind: string, state: string, isDryRun: bool, isReplacing: bool, part: ?string, cursor: int, report: Report, userId: ?int, dateFinished: ?DateTime, dateCreated: DateTime}
 */
class Imports extends Component
{
    public const SEOMATIC = 'seomatic';
    public const RETOUR = 'retour';
    public const PAGES = 'pages';

    public const RUNNING = 'running';
    public const DONE = 'done';
    public const FAILED = 'failed';
    public const STOPPED = 'stopped';

    /** @var array<string, class-string<Importer>> */
    private const IMPORTERS = [self::SEOMATIC => Seomatic::class, self::RETOUR => Retour::class, self::PAGES => Pages::class];

    /** Other plugins, as opposed to files. */
    private const PLUGINS = [self::SEOMATIC, self::RETOUR];

    private const LOCK = 'quick-seo:import:';
    private const STEP_SECONDS = 40;

    /** A run that nothing has happened to for this long isn't going to go on. */
    private const STALE = 3600;

    /** How many runs of each kind are remembered. */
    private const KEPT = 6;

    /**
     * The plugins that have left something to import on this site.
     *
     * @return array<string, class-string<Importer>>
     */
    public function plugins(): array
    {
        return array_filter(array_intersect_key(self::IMPORTERS, array_flip(self::PLUGINS)), static fn(string $class): bool => $class::isThere());
    }

    /**
     * @return class-string<Importer>|null
     */
    public function importer(string $kind): ?string
    {
        return self::IMPORTERS[$kind] ?? null;
    }

    /**
     * Starts an import in the background.
     *
     * @param array<mixed> $data What it's about, when that isn't in the database
     * @return int|null Its ID; null when one of the kind is running
     */
    public function start(string $kind, bool $isDryRun, bool $isReplacing = false, array $data = [], ?int $userId = null): ?int
    {
        $id = $this->add($kind, $isDryRun, $isReplacing, $data, $userId);
        if ($id !== null) {
            $this->queueStep($id, $kind, $isDryRun);
        }

        return $id;
    }

    /**
     * Does what a dry run has tried, with the same choices.
     */
    public function repeat(int $dryRunId, ?int $userId): ?int
    {
        $row = (new Query())->from(Table::IMPORTS)->where(['id' => $dryRunId, 'isDryRun' => true, 'state' => self::DONE])->one();

        return $row ? $this->start((string)$row['kind'], false, (bool)$row['isReplacing'], (array)Json::decodeIfJson($row['data'] ?? '[]'), $userId) : null;
    }

    /**
     * Runs an import from start to end, for the console.
     *
     * @param array<mixed> $data
     * @param (callable(Run): void)|null $progress
     * @return Run|null Null when one of the kind is running
     */
    public function run(string $kind, bool $isDryRun, bool $isReplacing = false, array $data = [], ?callable $progress = null): ?array
    {
        $id = $this->add($kind, $isDryRun, $isReplacing, $data !== [] ? ['isConsole' => true] + $data : [], null);
        if ($id === null) {
            return null;
        }
        while ($this->step($id, false)) {
            $run = $this->get($id);
            if ($progress !== null && $run !== null) {
                $progress($run);
            }
        }

        return $this->get($id);
    }

    /**
     * Goes on with an import for a while.
     *
     * @return bool Whether there's more to do
     */
    public function step(int $id, bool $queuesMore = true): bool
    {
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire(self::LOCK . $id)) {
            return false;
        }
        try {
            $row = (new Query())->from(Table::IMPORTS)->where(['id' => $id])->one();
            $class = $row ? self::IMPORTERS[$row['kind']] ?? null : null;
            if ($class === null || $row['state'] !== self::RUNNING) {
                return false;
            }
            $report = Report::from((array)Json::decodeIfJson($row['report'] ?? '[]'));
            $isDryRun = (bool)$row['isDryRun'];
            $userId = $row['userId'] !== null ? (int)$row['userId'] : null;
            $importer = new $class($report, $isDryRun, (bool)$row['isReplacing'], (array)Json::decodeIfJson($row['data'] ?? '[]'), $userId);
            $parts = array_keys($class::parts());
            $name = Compat::withLanguage('en', static fn(): string => $class::label());
            $part = in_array($row['part'], $parts, true) ? (string)$row['part'] : $parts[0];
            $cursor = (int)$row['cursor'];
            $end = microtime(true) + self::STEP_SECONDS;
            do {
                try {
                    $next = Actor::as(Actor::IMPORT, static fn(): ?int => $importer->step($part, $cursor), $name, $userId);
                } catch (Throwable $exception) {
                    Craft::error("The import from $row[kind] stopped: $exception", 'quick-seo');
                    $report->note($part, Craft::t('quick-seo', 'The import stopped at an error. Craft’s log says more. What’s done so far stays, and you can start again.'));
                    $this->finish($id, self::FAILED, $report);

                    return false;
                }
                if ($next === null) {
                    $part = $parts[(int)array_search($part, $parts, true) + 1] ?? null;
                }
                $cursor = (int)$next;
                Db::update(Table::IMPORTS, ['part' => $part, 'cursor' => $cursor, 'report' => Json::encode($report->toArray())], ['id' => $id]);
                $isStopped = (new Query())->select(['state'])->from(Table::IMPORTS)->where(['id' => $id])->scalar() !== self::RUNNING;
            } while ($part !== null && !$isStopped && microtime(true) < $end);
            if ($isStopped) {
                return false;
            }
            if ($part === null) {
                $this->finish($id, self::DONE, $report);
                if (!$isDryRun && $report->hasChanges()) {
                    Actor::as(Actor::IMPORT, static fn() => Plugin::getInstance()->getActivity()->log(Activity::IMPORTS, Activity::IMPORTED, $name), $name, $userId);
                }

                return false;
            }
        } finally {
            $mutex->release(self::LOCK . $id);
        }
        if ($queuesMore) {
            $this->queueStep($id, (string)$row['kind'], $isDryRun);
        }

        return true;
    }

    /**
     * Stops an import after the part of it that's being done right now.
     */
    public function stop(int $id): void
    {
        Db::update(Table::IMPORTS, ['state' => self::STOPPED, 'dateFinished' => Db::prepareDateForDb(new DateTime())], ['id' => $id, 'state' => self::RUNNING]);
    }

    /**
     * How far a run is, in parts of it, and in words.
     *
     * @param Run $run
     * @return array{done: float, total: int, text: string}
     */
    public function progress(array $run): array
    {
        $parts = $this->importer($run['kind'])::parts();
        $part = $run['part'] ?? (string)array_key_first($parts);
        $number = $run['report']->total($part);

        return [
            'done' => (int)array_search($part, array_keys($parts), true) + $run['report']->share($part),
            'total' => count($parts),
            'text' => ($run['isDryRun'] ? Craft::t('quick-seo', 'Checking: {part}', ['part' => $parts[$part]]) : Craft::t('quick-seo', 'Importing: {name}', ['name' => $parts[$part]]))
                . ($number > 0 ? ' · ' . Craft::t('quick-seo', '{number, number} so far', ['number' => $number]) : ''),
        ];
    }

    /**
     * @return Run|null
     */
    public function get(int $id): ?array
    {
        $row = $this->query()->where(['id' => $id])->one();

        return $row ? $this->typed($row) : null;
    }

    /**
     * The last run of a kind.
     *
     * @return Run|null
     */
    public function latest(string $kind, ?int $userId = null): ?array
    {
        $row = $this->query()->where(['kind' => $kind])->andFilterWhere(['userId' => $userId])->orderBy(['id' => SORT_DESC])->one();

        return $row ? $this->typed($row) : null;
    }

    /**
     * Whether an import of a kind, not only a check, has got to its end.
     */
    public function isDone(string $kind): bool
    {
        return $this->query()->where(['kind' => $kind, 'isDryRun' => false, 'state' => self::DONE])->exists();
    }

    /**
     * @param array<mixed> $data
     */
    private function add(string $kind, bool $isDryRun, bool $isReplacing, array $data, ?int $userId): ?int
    {
        $latest = $this->latest($kind);
        if ($latest !== null && $latest['state'] === self::RUNNING) {
            return null;
        }
        Db::insert(Table::IMPORTS, [
            'kind' => $kind,
            'state' => self::RUNNING,
            'isDryRun' => $isDryRun,
            'isReplacing' => $isReplacing,
            'data' => $data !== [] ? Json::encode($data) : null,
            'userId' => $userId,
        ]);
        $id = (int)(new Query())->from(Table::IMPORTS)->max('[[id]]');
        // The last one that did something stays, however many checks came after it.
        $done = (new Query())->from(Table::IMPORTS)->where(['kind' => $kind, 'isDryRun' => false, 'state' => self::DONE])->max('[[id]]');
        $old = (new Query())->select(['id'])->from(Table::IMPORTS)->where(['kind' => $kind])->andWhere(['not', ['id' => (int)$done]])->orderBy(['id' => SORT_DESC])->offset(self::KEPT)->limit(1000)->column();
        if ($old !== []) {
            Db::delete(Table::IMPORTS, ['id' => $old]);
        }

        return $id;
    }

    private function finish(int $id, string $state, Report $report): void
    {
        $values = ['state' => $state, 'report' => Json::encode($report->toArray()), 'dateFinished' => Db::prepareDateForDb(new DateTime())];
        $row = (new Query())->select(['kind', 'isDryRun'])->from(Table::IMPORTS)->where(['id' => $id])->one();
        Db::update(Table::IMPORTS, $values, ['id' => $id]);
        // A file's rows are only needed until they're imported, and never those of an older file.
        Db::update(Table::IMPORTS, ['data' => null], ['and', ['kind' => $row['kind']], $row['isDryRun'] ? ['<', 'id', $id] : ['<=', 'id', $id]]);
    }

    private function queueStep(int $id, string $kind, bool $isDryRun): void
    {
        $name = $this->importer($kind)::label();
        Compat::queue('import', ['id' => $id], $isDryRun ? Craft::t('quick-seo', 'Checking: {part}', ['part' => $name]) : Craft::t('quick-seo', 'Importing: {name}', ['name' => $name]));
    }

    /**
     * @return Query<array-key, array<string, mixed>>
     */
    private function query(): Query
    {
        return (new Query())
            ->select(['id', 'kind', 'state', 'isDryRun', 'isReplacing', 'part', 'cursor', 'report', 'userId', 'dateFinished', 'dateCreated', 'dateUpdated'])
            ->from(Table::IMPORTS);
    }

    /**
     * @param array<string, mixed> $row
     * @return Run
     */
    private function typed(array $row): array
    {
        $isStale = $row['state'] === self::RUNNING && strtotime("$row[dateUpdated] UTC") < time() - self::STALE;

        return [
            'id' => (int)$row['id'],
            'kind' => (string)$row['kind'],
            'state' => $isStale ? self::FAILED : (string)$row['state'],
            'isDryRun' => (bool)$row['isDryRun'],
            'isReplacing' => (bool)$row['isReplacing'],
            'part' => $row['part'] !== null ? (string)$row['part'] : null,
            'cursor' => (int)$row['cursor'],
            'report' => Report::from((array)Json::decodeIfJson($row['report'] ?? '[]')),
            'userId' => $row['userId'] !== null ? (int)$row['userId'] : null,
            'dateFinished' => $row['dateFinished'] !== null ? new DateTime("$row[dateFinished] UTC") : null,
            'dateCreated' => new DateTime("$row[dateCreated] UTC"),
        ];
    }
}
