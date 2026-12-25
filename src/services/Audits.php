<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\helpers\Db;
use craft\models\Site;
use DateTime;
use DateTimeZone;
use wedevstudios\quickseo\audit\Answer;
use wedevstudios\quickseo\audit\Finding;
use wedevstudios\quickseo\audit\Kinds;
use wedevstudios\quickseo\audit\PageChecks;
use wedevstudios\quickseo\audit\Probe;
use wedevstudios\quickseo\audit\RenderedPage;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\events\AuditEvent;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\ElementRows;
use wedevstudios\quickseo\helpers\Hosts;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\schema\Subject;

/**
 * Opens all pages of a site as a visitor would and notes what's wrong.
 *
 * An audit goes through its phases in small steps, each a job of its own. How far it is is written down together with
 * what was found, and a lock is taken before that's read, so a job that runs twice or stops halfway does no harm.
 */
class Audits extends Component
{
    /** When a site's audit is done. */
    public const EVENT_AFTER_AUDIT = 'afterAudit';

    public const RUNNING = 'running';
    public const DONE = 'done';
    public const FAILED = 'failed';

    /** Why an audit gave up: the server can't open its own pages, or nobody continued it. */
    public const UNREACHABLE = 'unreachable';
    public const STALLED = 'stalled';

    /** Larger sites have their newest pages audited. */
    public const MAX_PAGES = 10000;

    /** Addresses besides the pages, such as later pages of a listing, that are followed to find out what they link to. */
    private const MAX_FOUND = 2000;

    private const PHASE_PAGES = 'pages';
    private const PHASE_LINKS = 'links';
    private const PHASE_ELSEWHERE = 'elsewhere';
    private const PHASE_SITE = 'site';

    private const CHUNK = 12;
    private const STEP_SECONDS = 40;
    private const LOCK = 'quick-seo:audit:';

    /** Seconds without a step after which an audit counts as stopped. */
    private const STALE = 3 * 3600;

    private const HOUR = 6;
    private const KEPT = 60;
    private const MAX_REDIRECTS = 2000;

    /** @var array<int, string|null> robots.txt by site */
    private array $robots = [];

    /** @var array<string, string>|null The addresses above other sections' pages, and which section is there */
    private ?array $folders = null;

    /**
     * Starts an audit, unless one is running.
     *
     * @return int|null Its ID
     */
    public function start(Site $site, bool $queues = true): ?int
    {
        $mutex = Craft::$app->getMutex();
        $lock = self::LOCK . "start:$site->id";
        if (!$mutex->acquire($lock)) {
            return null;
        }
        try {
            if ($this->running((int)$site->id) !== null) {
                return null;
            }
            Db::insert(Table::AUDITS, [
                'siteId' => $site->id,
                'state' => self::RUNNING,
                'phase' => self::PHASE_PAGES,
                'total' => min(self::MAX_PAGES, (int)$this->pages((int)$site->id)->count()),
            ]);
            $id = (int)Craft::$app->getDb()->getLastInsertID(Table::AUDITS);
        } finally {
            $mutex->release($lock);
        }
        if ($queues) {
            $this->queueStep($id, $site);
        }

        return $id;
    }

    /**
     * Audits a site at once, for the console.
     *
     * @param callable(array<string, mixed>): void $progress Told how far it is
     * @return array<string, mixed>|null The audit; null when one is running
     */
    public function runNow(Site $site, callable $progress): ?array
    {
        $id = $this->start($site, false);
        if ($id === null) {
            return null;
        }
        do {
            $hasMore = $this->step($id, false);
            $audit = $this->get($id);
            $progress((array)$audit);
        } while ($hasMore);

        return $audit;
    }

    /**
     * Starts the audits that are due.
     */
    public function queueDue(): int
    {
        $since = State::get('audits-since');
        if (!is_int($since)) {
            State::set('audits-since', $since = time());
        }
        $started = 0;
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if (!$site->getEnabled() || !$site->hasUrls) {
                continue;
            }
            $last = (new Query())->select(['dateCreated'])->from(Table::AUDITS)->where(['siteId' => $site->id])->max('[[dateCreated]]');
            $next = $this->next($last ? (new DateTime((string)$last, new DateTimeZone('UTC')))->getTimestamp() : $since);
            if ($next !== null && $next->getTimestamp() <= time() && $this->start($site) !== null) {
                $started++;
            }
        }

        return $started;
    }

    /**
     * When the next audit starts by itself; null when none does.
     */
    public function next(?int $after = null): ?DateTime
    {
        $schedule = Plugin::getInstance()->getSettings()->auditSchedule;
        if ($schedule === Settings::AUDIT_NEVER) {
            return null;
        }
        $date = (new DateTime())->setTimestamp($after ?? time())->setTimezone(new DateTimeZone(Craft::$app->getTimeZone()));
        $isLater = (int)$date->format('G') >= self::HOUR;
        $date = match ($schedule) {
            Settings::AUDIT_DAILY => $isLater ? $date->modify('+1 day') : $date,
            Settings::AUDIT_MONTHLY => (int)$date->format('j') > 1 || $isLater ? $date->modify('first day of next month') : $date,
            default => (int)$date->format('N') > 1 || $isLater ? $date->modify('next monday') : $date,
        };

        return $date->setTime(self::HOUR, 0);
    }

    /**
     * One step of an audit, which queues the next one.
     *
     * @return bool Whether there's more to do
     */
    public function step(int $auditId, bool $queuesMore = true): bool
    {
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire(self::LOCK . $auditId)) {
            return false;
        }
        try {
            $audit = $this->get($auditId);
            $site = $audit !== null ? Craft::$app->getSites()->getSiteById($audit['siteId']) : null;
            $end = microtime(true) + self::STEP_SECONDS;
            while ($audit !== null && $site !== null && $audit['state'] === self::RUNNING && microtime(true) < $end) {
                match ($audit['phase']) {
                    self::PHASE_PAGES => $this->openPages($audit, $site),
                    self::PHASE_LINKS => $this->openFound($audit, $site),
                    self::PHASE_ELSEWHERE => $this->openElsewhere($audit),
                    default => $this->finish($audit, $site),
                };
                $audit = $this->get($auditId);
            }
        } finally {
            $mutex->release(self::LOCK . $auditId);
        }
        $hasMore = $site !== null && ($audit['state'] ?? null) === self::RUNNING;
        if ($hasMore && $queuesMore) {
            $this->queueStep($auditId, $site);
        }

        return $hasMore;
    }

    /**
     * Stops an audit that's running.
     */
    public function stop(int $siteId): void
    {
        Db::update(Table::AUDITS, ['state' => self::FAILED, 'dateFinished' => Db::prepareDateForDb(new DateTime())], ['siteId' => $siteId, 'state' => self::RUNNING]);
    }

    /**
     * The audit that's running.
     *
     * @return array<string, mixed>|null
     */
    public function running(int $siteId): ?array
    {
        $row = (new Query())->from(Table::AUDITS)->where(['siteId' => $siteId, 'state' => self::RUNNING])->orderBy(['id' => SORT_DESC])->one();
        if (!$row) {
            return null;
        }
        $audit = self::read($row);
        if ((new DateTime((string)$row['dateUpdated'], new DateTimeZone('UTC')))->getTimestamp() < time() - self::STALE) {
            Db::update(Table::AUDITS, ['state' => self::FAILED, 'problem' => self::STALLED], ['id' => $audit['id']]);

            return null;
        }

        return $audit;
    }

    /**
     * The last audit that got to its end.
     *
     * @return array<string, mixed>|null
     */
    public function last(int $siteId): ?array
    {
        $row = (new Query())->from(Table::AUDITS)->where(['siteId' => $siteId, 'state' => self::DONE])->orderBy(['id' => SORT_DESC])->one();

        return $row ? self::read($row) : null;
    }

    /**
     * Why the newest audit gave up; null when it didn't.
     */
    public function problem(int $siteId): ?string
    {
        $row = (new Query())->select(['state', 'problem'])->from(Table::AUDITS)->where(['siteId' => $siteId])->orderBy(['id' => SORT_DESC])->one();

        return $row && $row['state'] === self::FAILED ? $row['problem'] : null;
    }

    /**
     * The scores of a site's audits, the oldest first.
     *
     * @return array<int, array{date: string, score: int}>
     */
    public function scores(int $siteId, int $limit = 12): array
    {
        $rows = (new Query())->select(['dateFinished', 'score'])->from(Table::AUDITS)->where(['siteId' => $siteId, 'state' => self::DONE])->andWhere(['not', ['score' => null]])->orderBy(['id' => SORT_DESC])->limit($limit)->all();

        return array_reverse(array_map(static fn(array $row): array => ['date' => (string)$row['dateFinished'], 'score' => (int)$row['score']], $rows));
    }

    /**
     * After somebody ignored a finding.
     */
    public function rescore(int $siteId): void
    {
        $last = $this->last($siteId);
        if ($last !== null) {
            Db::update(Table::AUDITS, ['score' => Plugin::getInstance()->getAuditIssues()->score($siteId, $last['done'])], ['id' => $last['id']], [], false);
        }
    }

    /**
     * After a site was saved.
     */
    public function forgetSites(): void
    {
        $this->robots = [];
        $this->folders = null;
    }

    /**
     * Opens the next pages and checks them.
     *
     * @param array<string, mixed> $audit
     */
    private function openPages(array $audit, Site $site): void
    {
        $query = $this->pages((int)$site->id)->orderBy(['elementId' => SORT_DESC])->limit(min(self::CHUNK, self::MAX_PAGES - $audit['done']));
        if ($audit['cursor'] !== null) {
            $query->andWhere(['<', 'elementId', $audit['cursor']]);
        }
        $rows = $audit['done'] < self::MAX_PAGES ? $query->all() : [];
        if ($rows === []) {
            $this->addKnown($audit, $site);
            $this->update($audit, ['phase' => self::PHASE_LINKS, 'cursor' => null, 'isComplete' => $audit['done'] < self::MAX_PAGES]);

            return;
        }

        $urls = array_map(static fn(array $row): string => Urls::page((string)$row['uri'], (int)$site->id), $rows);
        $answers = $this->probe()->open($urls, false);
        if ($audit['done'] === 0 && array_filter($answers, static fn(Answer $answer): bool => $answer->status !== null) === []) {
            $this->update($audit, ['state' => self::FAILED, 'problem' => self::UNREACHABLE, 'dateFinished' => Db::prepareDateForDb(new DateTime())]);

            return;
        }
        $elements = ElementRows::load($rows, (int)$site->id);
        $this->commit(function() use ($audit, $site, $rows, $urls, $answers, $elements): void {
            foreach ($rows as $i => $row) {
                $element = $elements[(int)$row['elementId']] ?? null;
                if ($element !== null && isset($answers[$i])) {
                    $this->checkPage($audit['id'], $site, $row, $element, $answers[$i], $urls[$i]);
                }
            }
            $this->update($audit, ['cursor' => (int)end($rows)['elementId'], 'done' => $audit['done'] + count($rows)]);
        });
    }

    /**
     * @param array<string, mixed> $row
     */
    private function checkPage(int $auditId, Site $site, array $row, ElementInterface $element, Answer $answer, string $url): void
    {
        $plugin = Plugin::getInstance();
        $siteId = (int)$site->id;
        $content = RenderedPage::read((string)$answer->html);
        $page = $plugin->getPages()->forElement($element);
        $isCopy = (bool)$row['isCopy'];
        $missing = $isCopy ? [] : array_column(array_filter($plugin->getSchemas()->problems($element), static fn(array $problem): bool => $problem['level'] === 'required'), 'property');
        $findings = PageChecks::run($page, $answer, $content, $this->robotsTxt($site), Indexing::isAllowed(), $this->isListing($element, $row), $missing);
        if ($isCopy && $page->canonical !== null && $answer->isGood()) {
            $lost = $this->checkCanonical($page->canonical);
            if ($lost !== null) {
                $findings[] = new Finding('lost-canonical', data: ['url' => $page->canonical, 'reason' => $lost]);
            }
        }
        $plugin->getAuditIssues()->replace($siteId, $auditId, Kinds::onPages(), $findings, (int)$element->id, (string)$row['source']);
        $plugin->getLinks()->see($auditId, $siteId, (int)$element->id, null, $answer->isGood() ? array_values($content->links) : [], self::base($content, $url));
    }

    /**
     * What's wrong with the page that a copy names as the original; null when search engines can show it.
     */
    private function checkCanonical(string $url): ?string
    {
        $place = Addresses::within($url);
        if ($place !== null) {
            $uri = trim($place['path'], '/');
            $row = (new Query())->select(['noindex', 'isCopy'])->from(Table::PAGES)->where(['siteId' => $place['site']->id, 'uri' => $uri === '' ? Element::HOMEPAGE_URI : $uri])->one();
            if ($row) {
                return $row['noindex'] ? 'hidden' : ($row['isCopy'] ? 'copy' : null);
            }
        }
        $answer = $this->probe()->open([$url], false)[0];

        return match (true) {
            $answer->isMissing() => 'missing',
            $answer->steps !== [] => 'redirect',
            default => null,
        };
    }

    /**
     * Adds the addresses that an audit looks at though no page has to link to them.
     *
     * @param array<string, mixed> $audit
     */
    private function addKnown(array $audit, Site $site): void
    {
        $links = [];
        foreach (Plugin::getInstance()->getSettings()->sitemapPages as $page) {
            if ($page['site'] === '' || $page['site'] === $site->uid) {
                $links[] = Urls::page($page['path'], (int)$site->id);
            }
        }
        foreach ($this->redirects($site) as $redirect) {
            $links[] = (string)$redirect->target;
        }
        $ids = array_values(Plugin::getInstance()->getLinks()->addresses((int)$site->id, $links, Urls::page(Element::HOMEPAGE_URI, (int)$site->id)));
        foreach (array_chunk($ids, 500) as $some) {
            Craft::$app->getDb()->createCommand()->update(Table::ADDRESSES, ['auditId' => $audit['id'], 'pages' => 0], ['and', ['id' => $some], ['or', ['auditId' => null], ['not', ['auditId' => $audit['id']]]]])->execute();
        }
    }

    /**
     * Opens addresses on this install that no element has, such as the second page of a listing, and reads what they
     * link to.
     *
     * @param array<string, mixed> $audit
     */
    private function openFound(array $audit, Site $site): void
    {
        $rows = (new Query())
            ->from(Table::ADDRESSES)
            ->where(['forSiteId' => $site->id, 'auditId' => $audit['id'], 'elementId' => null])
            ->andWhere(['not', ['siteId' => null]])
            ->andWhere(['or', ['dateChecked' => null], ['<', 'dateChecked', $audit['date']]])
            ->orderBy(['id' => SORT_ASC])
            ->limit(self::CHUNK)
            ->all();
        if ($rows === []) {
            $this->update($audit, ['phase' => self::PHASE_ELSEWHERE]);

            return;
        }
        $open = array_filter($rows, self::isForVisitors(...));
        $answers = $this->probe()->open(array_map(static fn(array $row): string => (string)$row['url'], $open));
        $this->commit(function() use ($audit, $site, $rows, $answers): void {
            $links = Plugin::getInstance()->getLinks();
            $found = $audit['found'];
            $isComplete = $audit['isComplete'];
            foreach ($rows as $i => $row) {
                $answer = $answers[$i] ?? null;
                $this->noteAnswer($row, $answer);
                // Addresses with a query string can go on for ever: sorting, filters, calendars.
                $isPage = $answer !== null && $answer->isGood() && $answer->html !== null && (int)$row['siteId'] === (int)$site->id
                    && (parse_url($answer->url, PHP_URL_QUERY) === null || Links::isPaged($answer->url));
                if ($isPage && $found < self::MAX_FOUND) {
                    $content = RenderedPage::read((string)$answer->html);
                    $links->see($audit['id'], (int)$site->id, null, (int)$row['id'], array_values($content->links), self::base($content, $answer->url));
                    $found++;
                } elseif ($isPage) {
                    $isComplete = false;
                }
            }
            $this->update($audit, ['found' => $found, 'isComplete' => $isComplete]);
        });
    }

    /**
     * @param array<string, mixed> $audit
     */
    private function openElsewhere(array $audit): void
    {
        if (!Plugin::getInstance()->getLinkChecks()->step($audit['siteId'], $audit['id'], $audit['date'])) {
            $this->update($audit, ['phase' => self::PHASE_SITE]);
        }
    }

    /**
     * Notes what came back from an address on this install.
     *
     * @param array<string, mixed> $row
     */
    private function noteAnswer(array $row, ?Answer $answer): void
    {
        $state = match (true) {
            $answer === null => Links::UNSURE,
            $answer->isGood() => $answer->steps !== [] ? Links::MOVED : Links::FINE,
            $answer->isMissing(), $answer->status !== null && $answer->status >= 500, $answer->problem === Answer::LOOP => Links::BROKEN,
            default => Links::UNSURE,
        };
        Plugin::getInstance()->getLinkChecks()->note((int)$row['id'], $state, $answer);
    }

    /**
     * Compares the pages with each other, and ends the audit.
     *
     * @param array<string, mixed> $audit
     */
    private function finish(array $audit, Site $site): void
    {
        $plugin = Plugin::getInstance();
        $siteId = (int)$site->id;
        $files = Hosts::main($site)->id === $site->id ? $plugin->getRootFiles()->check($site) : [];
        $this->commit(function() use ($audit, $site, $siteId, $plugin, $files): void {
            $plugin->getLinks()->tidy($siteId, $audit['id']);
            // What no page links to can only be told once this audit is the last one.
            $this->update($audit, ['state' => self::DONE, 'dateFinished' => Db::prepareDateForDb(new DateTime())]);
            $findings = [
                ...array_map(static fn(string $file, string $message): Finding => new Finding($file, data: ['message' => $message]), array_keys(array_filter($files)), array_values(array_filter($files))),
                ...$this->brokenLinks($audit['id'], $siteId),
                ...$this->redirectProblems($site),
                ...$this->comparisons($siteId),
                ...$this->lonelyPages($siteId),
            ];
            $issues = $plugin->getAuditIssues();
            $issues->replace($siteId, $audit['id'], Kinds::onSite(), $findings);
            $issues->closeUnseen($siteId, $audit['id']);
            $this->update($audit, ['score' => $issues->score($siteId, $audit['done'])]);
            $old = (new Query())->select(['id'])->from(Table::AUDITS)->where(['siteId' => $siteId])->orderBy(['id' => SORT_DESC])->offset(self::KEPT)->limit(100)->column();
            if ($old !== []) {
                Db::delete(Table::AUDITS, ['id' => $old]);
            }
        });
        $plugin->getPageSpeed()->startWhenDue($site);
        if ($this->hasEventHandlers(self::EVENT_AFTER_AUDIT)) {
            $this->trigger(self::EVENT_AFTER_AUDIT, new AuditEvent(['site' => $site, 'auditId' => $audit['id'], 'score' => $this->last($siteId)['score'] ?? null]));
        }
    }

    /**
     * Links to addresses that are gone, and to those that lead on to another one of this install.
     *
     * @return Finding[]
     */
    private function brokenLinks(int $auditId, int $siteId): array
    {
        $rows = (new Query())
            ->select(['l.elementId', 'l.inContent', 'l.addressId', 'a.url', 'a.state', 'a.status', 'a.problem', 'a.target', 'a.pages', 'p.source', 'from' => 'f.url'])
            ->from(['a' => Table::ADDRESSES])
            ->innerJoin(['l' => Table::LINKS], '[[l.addressId]] = [[a.id]]')
            ->leftJoin(['p' => Table::PAGES], '[[p.elementId]] = [[l.elementId]] AND [[p.siteId]] = [[l.siteId]]')
            ->leftJoin(['f' => Table::ADDRESSES], '[[f.id]] = [[l.fromId]]')
            ->where(['a.forSiteId' => $siteId, 'a.auditId' => $auditId])
            ->andWhere(['or', ['a.state' => Links::BROKEN], ['and', ['a.state' => Links::MOVED], ['not', ['a.siteId' => null]]]])
            ->orderBy(['a.pages' => SORT_DESC, 'a.id' => SORT_ASC, 'l.id' => SORT_ASC])
            ->limit(20000)
            ->all();
        $byAddress = [];
        foreach ($rows as $row) {
            $byAddress[(int)$row['addressId']][] = $row;
        }
        $findings = [];
        foreach ($byAddress as $addressId => $links) {
            $written = array_filter($links, static fn(array $row): bool => (bool)$row['inContent']);
            // One in a template is the same link everywhere, so it's there once.
            foreach ($written !== [] ? $written : [reset($links)] as $row) {
                $others = $written !== [] ? 0 : (int)$row['pages'] - 1;
                $findings[] = new Finding($row['state'] === Links::BROKEN ? 'broken-link' : 'detour', (string)$addressId, array_filter([
                    'url' => $row['url'],
                    'to' => $row['state'] === Links::MOVED ? $row['target'] : null,
                    'status' => $row['status'] !== null ? (int)$row['status'] : null,
                    'problem' => $row['problem'],
                    'from' => $row['elementId'] === null ? $row['from'] : null,
                    'others' => $others > 0 ? $others : null,
                    'inTemplate' => $written === [],
                ], static fn(mixed $value): bool => $value !== null && $value !== false), 1, $row['elementId'] !== null ? (int)$row['elementId'] : null, $row['source']);
            }
        }

        return $findings;
    }

    /**
     * @return Finding[]
     */
    private function redirectProblems(Site $site): array
    {
        $plugin = Plugin::getInstance();
        $findings = [];
        $redirects = $this->redirects($site);
        $base = Urls::page(Element::HOMEPAGE_URI, (int)$site->id);
        foreach ($redirects as $redirect) {
            [$path, $query] = explode('?', $redirect->source, 2) + [1 => ''];
            $answer = $plugin->getRedirects()->resolve($site, $path, $query);
            if ($answer !== null && count($answer['steps']) > 1) {
                $steps = [$redirect->source, ...array_map(static fn(array $rule): string => (string)($rule['target'] ?? $rule['statusCode']), $answer['steps'])];
                $findings[] = new Finding('redirect-chain', (string)$redirect->id, ['redirectId' => $redirect->id, 'steps' => $steps]);
                continue;
            }
            $url = Probe::join($base, (string)$redirect->target);
            $address = $url !== null ? (new Query())->select(['state', 'status', 'problem'])->from(Table::ADDRESSES)->where(['forSiteId' => $site->id, 'hash' => sha1($url)])->one() : null;
            if ($address && $address['state'] === Links::BROKEN) {
                $findings[] = new Finding('broken-redirect', (string)$redirect->id, ['redirectId' => $redirect->id, 'source' => $redirect->source, 'url' => $redirect->target, 'status' => $address['status'] !== null ? (int)$address['status'] : null, 'problem' => $address['problem']]);
            }
        }

        return $findings;
    }

    /**
     * What pages have in common with each other, and those that say nothing.
     *
     * @return Finding[]
     */
    private function comparisons(int $siteId): array
    {
        $findings = [];
        $open = $this->pages($siteId)->andWhere(['isCopy' => false]);
        $rows = (clone $open)->select(['elementId', 'source'])->andWhere(['descriptionSource' => ['content', 'none']])->orderBy(['elementId' => SORT_DESC])->limit(self::MAX_PAGES)->all();
        foreach ($rows as $row) {
            $findings[] = new Finding('no-description', elementId: (int)$row['elementId'], source: (string)$row['source']);
        }
        foreach (['same-title' => ['[[titleHash]]', 'title'], 'same-description' => ['MD5([[description]])', 'description']] as $kind => [$key, $column]) {
            $written = $kind === 'same-description' ? ['descriptionSource' => ['own', 'default']] : [];
            $shared = (clone $open)->select(['shared' => $key])->andWhere($written)->groupBy([$key])->having('COUNT(*) > 1');
            $rows = (clone $open)->select(['elementId', 'source', $column])->andWhere($written)->andWhere("$key IN (" . $shared->createCommand()->getRawSql() . ')')->limit(self::MAX_PAGES)->all();
            foreach ($rows as $row) {
                $findings[] = new Finding($kind, data: ['text' => mb_substr((string)$row[$column], 0, 200)], elementId: (int)$row['elementId'], source: (string)$row['source']);
            }
        }

        return $findings;
    }

    /**
     * @return Finding[]
     */
    private function lonelyPages(int $siteId): array
    {
        $rows = Plugin::getInstance()->getLinks()->lonely($siteId)?->limit(self::MAX_PAGES)->all() ?? [];

        return array_map(static fn(array $row): Finding => new Finding('lonely', elementId: (int)$row['elementId'], source: (string)$row['source']), $rows);
    }

    /**
     * The redirects of a site that are for one address each.
     *
     * @return Redirect[]
     */
    private function redirects(Site $site): array
    {
        return array_filter(
            Plugin::getInstance()->getRedirects()->list(['siteId' => $site->id], self::MAX_REDIRECTS)['rows'],
            static fn(Redirect $redirect): bool => $redirect->enabled && $redirect->matchType === Redirect::EXACT && $redirect->target !== null,
        );
    }

    /**
     * The pages that an audit opens: those that search engines may show.
     *
     * @return Query<array-key, array<string, mixed>>
     */
    private function pages(int $siteId): Query
    {
        $now = Db::prepareDateForDb(new DateTime());

        return (new Query())
            ->from(Table::PAGES)
            ->where(['siteId' => $siteId, 'noindex' => false])
            ->andWhere(['or', ['liveFrom' => null], ['<=', 'liveFrom', $now]])
            ->andWhere(['or', ['liveUntil' => null], ['>', 'liveUntil', $now]]);
    }

    /**
     * Whether a page is there to lead to others: the home page, one that's marked as a listing, or one at the address
     * above another section's pages.
     *
     * @param array<string, mixed> $row
     */
    private function isListing(ElementInterface $element, array $row): bool
    {
        if ($element->uri === Element::HOMEPAGE_URI) {
            return true;
        }
        if (Subject::typeFor($element, SeoField::valueOf($element)->schemaType ?? Plugin::getInstance()->getDefaults()->forElement($element)->text('schemaType')) === 'CollectionPage') {
            return true;
        }
        $owner = $this->folders()["$element->siteId " . mb_strtolower((string)$element->uri)] ?? null;

        return $owner !== null && $owner !== $row['source'];
    }

    /**
     * @return array<string, string>
     */
    private function folders(): array
    {
        if ($this->folders !== null) {
            return $this->folders;
        }
        $this->folders = [];
        $places = [];
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $places["section:$section->uid"] = $section->getSiteSettings();
        }
        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            $places["categoryGroup:$group->uid"] = $group->getSiteSettings();
        }
        if (class_exists(\craft\commerce\Plugin::class) && Craft::$app->getPlugins()->isPluginEnabled('commerce')) {
            foreach (\craft\commerce\Plugin::getInstance()->getProductTypes()->getAllProductTypes() as $type) {
                $places["productType:$type->uid"] = $type->getSiteSettings();
            }
        }
        foreach ($places as $source => $settings) {
            foreach ($settings as $setting) {
                // The part of the address that's the same for all of them.
                if (preg_match('#^([^{}]+)/[^/]*\{#', (string)$setting->uriFormat, $match)) {
                    $this->folders["$setting->siteId " . mb_strtolower(trim($match[1], '/'))] = $source;
                }
            }
        }

        return $this->folders;
    }

    /**
     * What robots.txt says to visitors; null when there's none or this copy of the site isn't open anyway.
     */
    private function robotsTxt(Site $site): ?string
    {
        if (!Indexing::isAllowed()) {
            return null;
        }
        $id = (int)$site->id;
        if (!array_key_exists($id, $this->robots)) {
            $this->robots[$id] = Plugin::getInstance()->getRootFiles()->shownRobots($site);
        }

        return $this->robots[$id];
    }

    private function probe(): Probe
    {
        $hosts = array_map(static fn(Site $site): string => $site->hasUrls ? Hosts::name($site) : '', Craft::$app->getSites()->getAllSites());

        return new Probe(array_values(array_unique(array_filter($hosts))));
    }

    /**
     * Whether an address is one that visitors open, not the control panel or something that acts.
     *
     * @param array<string, mixed> $row
     */
    private static function isForVisitors(array $row): bool
    {
        $config = Craft::$app->getConfig()->getGeneral();
        $path = trim(Addresses::within((string)$row['url'])['path'] ?? '', '/');
        parse_str((string)parse_url((string)$row['url'], PHP_URL_QUERY), $query);
        $closed = array_filter([(string)$config->cpTrigger, (string)$config->actionTrigger, (string)$config->getLogoutPath()]);

        return !isset($query['action']) && array_filter($closed, static fn(string $folder): bool => $path === $folder || str_starts_with($path, "$folder/")) === [];
    }

    private static function base(RenderedPage $content, string $url): string
    {
        return $content->base !== null ? Probe::join($url, $content->base) ?? $url : $url;
    }

    /**
     * @param callable(): void $work
     */
    private function commit(callable $work): void
    {
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            $work();
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $audit
     * @param array<string, mixed> $values
     */
    private function update(array $audit, array $values): void
    {
        // Not one that somebody stopped in the meantime.
        Db::update(Table::AUDITS, $values, ['and', ['id' => $audit['id']], ['not', ['state' => self::FAILED]]]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function get(int $id): ?array
    {
        $row = (new Query())->from(Table::AUDITS)->where(['id' => $id])->one();

        return $row ? self::read($row) : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, siteId: int, state: string, phase: string, cursor: ?int, total: int, done: int, found: int, isComplete: bool, score: ?int, problem: ?string, date: string, finished: ?string}
     */
    private static function read(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'siteId' => (int)$row['siteId'],
            'state' => (string)$row['state'],
            'phase' => (string)$row['phase'],
            'cursor' => $row['cursor'] !== null ? (int)$row['cursor'] : null,
            'total' => (int)$row['total'],
            'done' => (int)$row['done'],
            'found' => (int)$row['found'],
            'isComplete' => (bool)$row['isComplete'],
            'score' => $row['score'] !== null ? (int)$row['score'] : null,
            'problem' => $row['problem'],
            'date' => (string)$row['dateCreated'],
            'finished' => $row['dateFinished'],
        ];
    }

    private function queueStep(int $id, Site $site): void
    {
        Compat::queue('audit', ['id' => $id], Craft::t('quick-seo', 'Auditing the pages of “{site}”', ['site' => Craft::t('site', $site->getName())]));
    }
}
