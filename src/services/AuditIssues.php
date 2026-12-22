<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use DateTime;
use wedevstudios\quickseo\audit\Answer;
use wedevstudios\quickseo\audit\Finding;
use wedevstudios\quickseo\audit\Kinds;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\ElementRows;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;

/**
 * What audits found: kept until it's gone, so that something ignored stays ignored and something new is seen as new.
 */
class AuditIssues extends Component
{
    /** Of one kind on one site. More wouldn't help anybody. */
    private const MAX = 5000;

    /**
     * Replaces the findings of some kinds: of one page, or of the whole site.
     *
     * @param string[] $kinds The kinds that were looked for
     * @param Finding[] $findings
     * @param int|null $elementId The page; null for all of the site
     */
    public function replace(int $siteId, int $auditId, array $kinds, array $findings, ?int $elementId = null, ?string $source = null): void
    {
        $where = ['siteId' => $siteId, 'kind' => $kinds] + ($elementId !== null ? ['elementId' => $elementId] : []);
        $known = array_column((new Query())->select(['id', 'hash', 'data', 'number', 'isOpen', 'isIgnored'])->from(Table::ISSUES)->where($where)->all(), null, 'hash');
        $now = Db::prepareDateForDb(new DateTime());
        $rows = $same = $seen = [];
        $made = array_fill_keys($kinds, 0);
        foreach ($findings as $finding) {
            $page = $finding->elementId ?? $elementId;
            $hash = sha1("$finding->kind|$page|$finding->key");
            if (isset($seen[$hash]) || ++$made[$finding->kind] > self::MAX) {
                continue;
            }
            $seen[$hash] = true;
            $data = Json::encode($finding->data);
            $old = $known[$hash] ?? null;
            if ($old === null) {
                $rows[] = [$siteId, $finding->kind, $hash, $page, $finding->source ?? $source, $data, $finding->number, true, false, $auditId, $now, $now, StringHelper::UUID()];
            } elseif ($old['data'] === $data && (int)$old['number'] === $finding->number && $old['isOpen']) {
                $same[] = (int)$old['id'];
            } else {
                Db::update(Table::ISSUES, ['data' => $data, 'number' => $finding->number, 'isOpen' => true, 'auditId' => $auditId], ['id' => $old['id']]);
            }
        }
        foreach (array_chunk($same, 500) as $ids) {
            Craft::$app->getDb()->createCommand()->update(Table::ISSUES, ['auditId' => $auditId], ['id' => $ids])->execute();
        }
        foreach (array_chunk($rows, 200) as $some) {
            Craft::$app->getDb()->createCommand()->batchInsert(Table::ISSUES, ['siteId', 'kind', 'hash', 'elementId', 'source', 'data', 'number', 'isOpen', 'isIgnored', 'auditId', 'dateCreated', 'dateUpdated', 'uid'], $some)->execute();
        }
        $this->close(array_diff_key($known, $seen));
    }

    /**
     * Takes away what's about pages that the last audit didn't see.
     */
    public function closeUnseen(int $siteId, int $auditId): void
    {
        $this->close((new Query())->select(['id', 'isIgnored'])->from(Table::ISSUES)->where(['siteId' => $siteId])->andWhere(['not', ['auditId' => $auditId]])->all());
    }

    /**
     * How many findings of each kind there are.
     *
     * @param string[]|null $sources Only on pages of these; null for all
     * @return array<string, array{number: int, pages: int, rows: int}> The most important first
     */
    public function counts(int $siteId, ?array $sources = null, ?string $source = null, bool $isIgnored = false): array
    {
        $found = $this->query($siteId, $sources, $source, $isIgnored)
            ->select(['kind', 'number' => 'SUM([[number]])', 'pages' => 'COUNT(DISTINCT [[elementId]])', 'rows' => 'COUNT(*)'])
            ->groupBy(['kind'])
            ->all();
        $found = array_column($found, null, 'kind');
        $counts = [];
        foreach (Kinds::all() as $kind) {
            if (isset($found[$kind])) {
                $counts[$kind] = ['number' => (int)$found[$kind]['number'], 'pages' => (int)$found[$kind]['pages'], 'rows' => (int)$found[$kind]['rows']];
            }
        }

        return $counts;
    }

    /**
     * Findings of one kind, the newest first.
     *
     * @param string[]|null $sources
     * @return array<int, array{id: int, kind: string, elementId: ?int, title: string, editUrl: ?string, url: ?string, data: array<string, mixed>, number: int, isNew: bool}>
     */
    public function rows(int $siteId, string $kind, ?array $sources = null, ?string $source = null, bool $isIgnored = false, int $limit = 10, int $offset = 0): array
    {
        $rows = $this->query($siteId, $sources, $source, $isIgnored)
            ->select(['i.id', 'i.kind', 'i.elementId', 'i.data', 'i.number', 'i.dateCreated', 'p.elementType', 'p.title', 'p.uri'])
            ->leftJoin(['p' => Table::PAGES], '[[p.elementId]] = [[i.elementId]] AND [[p.siteId]] = [[i.siteId]]')
            ->andWhere(['i.kind' => $kind])
            // Pages that share something belong together.
            ->orderBy($kind === 'same-title' ? ['p.titleHash' => SORT_ASC, 'i.id' => SORT_ASC] : ['i.dateCreated' => SORT_DESC, 'i.number' => SORT_DESC, 'i.id' => SORT_ASC])
            ->limit($limit)
            ->offset($offset)
            ->all();
        $pages = array_filter($rows, static fn(array $row): bool => $row['elementType'] !== null);
        $names = ElementRows::describe($pages, $siteId);
        $elements = $kind === 'schema' ? ElementRows::load($pages, $siteId) : [];
        // What two audits ago wasn't there yet.
        $since = Plugin::getInstance()->getAudits()->last($siteId)['date'] ?? null;

        return array_map(static function(array $row) use ($names, $elements, $siteId, $since): array {
            $data = (array)Json::decodeIfJson((string)$row['data']);
            if (isset($data['property'], $elements[(int)$row['elementId']])) {
                // In the reader's language, so it isn't stored.
                foreach (Plugin::getInstance()->getSchemas()->problems($elements[(int)$row['elementId']]) as $problem) {
                    $data['message'] ??= $problem['property'] === $data['property'] ? $problem['message'] : null;
                }
            }
            $name = $names[(int)$row['elementId']] ?? null;

            return [
                'id' => (int)$row['id'],
                'kind' => (string)$row['kind'],
                'elementId' => $row['elementId'] !== null ? (int)$row['elementId'] : null,
                'title' => $name['title'] ?? (string)$row['title'],
                'editUrl' => $name['editUrl'] ?? null,
                'url' => $row['uri'] !== null ? Urls::page((string)$row['uri'], $siteId) : null,
                'data' => $data,
                'number' => (int)$row['number'],
                'isNew' => $since !== null && (string)$row['dateCreated'] >= $since,
            ];
        }, $rows);
    }

    /**
     * What a finding says besides the page's name.
     *
     * @param array{kind: string, data: array<string, mixed>, number: int} $row
     */
    public static function detail(array $row): string
    {
        $data = $row['data'];
        $text = static fn(string $name): string => is_scalar($data[$name] ?? null) ? (string)$data[$name] : '';

        return match ($row['kind']) {
            'robots', 'sitemap' => $text('message'),
            'silent' => self::answer(null, $text('problem')),
            'error' => self::answer((int)$text('status')),
            'elsewhere' => Craft::t('quick-seo', 'To {url}', ['url' => $text('to')]),
            'broken-link', 'broken-redirect' => self::answer((int)$text('status') ?: null, $text('problem')),
            'hidden' => $text('by') === 'header' ? Craft::t('quick-seo', 'In the X-Robots-Tag header, which the web server or a plugin sends') : Craft::t('quick-seo', 'In a robots tag in the page'),
            'double-tags' => implode(', ', array_map(static fn(mixed $tag): string => match ($tag) {
                'title' => Craft::t('quick-seo', 'Title'),
                'description' => Craft::t('quick-seo', 'Description'),
                default => Craft::t('quick-seo', 'Canonical URL'),
            }, (array)($data['tags'] ?? []))),
            'other-canonical' => $text('shown'),
            'lost-canonical' => $text('url'),
            'schema' => $text('problem') === 'json' ? Craft::t('quick-seo', 'A template adds structured data that isn’t valid JSON.') : ($text('message') ?: $text('property')),
            'languages' => implode(', ', array_map(static fn(mixed $url, string $language): string => "$language: $url", (array)($data['wrong'] ?? []), array_map(strval(...), array_keys((array)($data['wrong'] ?? []))))),
            'same-title', 'same-description' => $text('text'),
            'no-alt' => implode(', ', array_map(static fn(mixed $name): string => $name === 'data:' ? Craft::t('quick-seo', 'an image within the page') : (string)$name, array_slice((array)($data['images'] ?? []), 0, 5))) . ($row['number'] > 5 ? ' …' : ''),
            'detour' => Craft::t('quick-seo', 'Now at {url}', ['url' => $text('to')]),
            'redirect-chain' => implode(' → ', array_map(strval(...), (array)($data['steps'] ?? []))),
            'thin' => Craft::t('quick-seo', '{number, plural, one{# word} other{# words}}', ['number' => (int)$text('words')]),
            'heading-order' => Craft::t('quick-seo', '“{text}” is h{to} after h{from}', ['text' => $text('text'), 'to' => $text('to'), 'from' => $text('from')]),
            default => '',
        };
    }

    /**
     * What came back from an address, in words.
     */
    public static function answer(?int $status, ?string $problem = null): string
    {
        return match (true) {
            $status === 404 => Craft::t('quick-seo', '404, not found'),
            $status === 410 => Craft::t('quick-seo', '410, gone for good'),
            $status === 401, $status === 403 => Craft::t('quick-seo', '{status}, no access', ['status' => $status]),
            $status === 429 => Craft::t('quick-seo', '429, too many requests'),
            $status !== null && $status >= 500 && $status < 600 => Craft::t('quick-seo', '{status}, server error', ['status' => $status]),
            $status !== null => Craft::t('quick-seo', 'Status {status}', ['status' => $status]),
            $problem === Answer::UNKNOWN_HOST => Craft::t('quick-seo', 'There’s no such website'),
            $problem === Answer::PRIVATE => Craft::t('quick-seo', 'Not on the public internet'),
            $problem === Answer::SECURITY => Craft::t('quick-seo', 'No secure connection'),
            $problem === Answer::LOOP => Craft::t('quick-seo', 'Redirects in a circle'),
            default => Craft::t('quick-seo', 'No answer'),
        };
    }

    /**
     * Leaves findings out of the lists and the score, or takes them back in.
     *
     * @param int[] $ids
     */
    public function ignore(int $siteId, array $ids, bool $isIgnored): void
    {
        Db::update(Table::ISSUES, ['isIgnored' => $isIgnored], ['siteId' => $siteId, 'id' => $ids]);
        Plugin::getInstance()->getAudits()->rescore($siteId);
    }

    /**
     * The open findings on one page.
     *
     * @return array<int, array{id: int, kind: string, data: array<string, mixed>, number: int}>
     */
    public function ofPage(int $siteId, int $elementId): array
    {
        $rows = (new Query())
            ->select(['id', 'kind', 'data', 'number'])
            ->from(Table::ISSUES)
            ->where(['siteId' => $siteId, 'elementId' => $elementId, 'isOpen' => true, 'isIgnored' => false])
            ->orderBy(['id' => SORT_ASC])
            ->limit(100)
            ->all();

        return array_map(static fn(array $row): array => ['id' => (int)$row['id'], 'kind' => (string)$row['kind'], 'data' => (array)Json::decodeIfJson((string)$row['data']), 'number' => (int)$row['number']], $rows);
    }

    /**
     * What a finding is on, to tell who may change it.
     *
     * @return array{id: int, siteId: int, source: ?string}|null
     */
    public function get(int $id): ?array
    {
        $row = (new Query())->select(['id', 'siteId', 'source'])->from(Table::ISSUES)->where(['id' => $id])->one();

        return $row ? ['id' => (int)$row['id'], 'siteId' => (int)$row['siteId'], 'source' => $row['source']] : null;
    }

    /**
     * A score from 0 to 100: pages with nothing to fix count fully, those with something worth fixing half, and those
     * with something important not at all. What's about the whole site takes some more off.
     */
    public function score(int $siteId, int $pages): ?int
    {
        if ($pages < 1) {
            return null;
        }
        $bad = Kinds::all(Kinds::BAD);
        $quoted = implode(', ', array_map(static fn(string $kind): string => Craft::$app->getDb()->quoteValue($kind), $bad));
        $levels = (new Query())
            ->select(['level' => "MAX(CASE WHEN [[kind]] IN ($quoted) THEN 2 ELSE 1 END)"])
            ->from(Table::ISSUES)
            ->where(['siteId' => $siteId, 'isOpen' => true, 'isIgnored' => false])
            ->andWhere(['not', ['elementId' => null]])
            ->groupBy(['elementId']);
        $by = array_map(intval(...), (new Query())->select(['level', 'COUNT(*)'])->from(['l' => $levels])->groupBy(['level'])->pairs());
        $score = 100 * max(0, $pages - ($by[2] ?? 0) - ($by[1] ?? 0) / 2) / $pages;
        $onSite = (new Query())->select(['kind'])->distinct()->from(Table::ISSUES)->where(['siteId' => $siteId, 'isOpen' => true, 'isIgnored' => false, 'elementId' => null])->column();
        foreach ($onSite as $kind) {
            $score -= Kinds::isKnown((string)$kind) && Kinds::level((string)$kind) === Kinds::BAD ? 10 : 3;
        }

        // Only a site without findings is perfect.
        return max(0, min($by === [] && $onSite === [] ? 100 : 99, (int)round($score)));
    }

    /**
     * @param array<array-key, array<string, mixed>> $rows
     */
    private function close(array $rows): void
    {
        $ignored = array_column(array_filter($rows, static fn(array $row): bool => (bool)$row['isIgnored']), 'id');
        $gone = array_diff(array_column($rows, 'id'), $ignored);
        foreach (array_chunk($gone, 500) as $ids) {
            Db::delete(Table::ISSUES, ['id' => $ids]);
        }
        // If it comes back, it's still ignored.
        foreach (array_chunk($ignored, 500) as $ids) {
            Db::update(Table::ISSUES, ['isOpen' => false], ['id' => $ids]);
        }
    }

    /**
     * @param string[]|null $sources
     * @return Query<array-key, array<string, mixed>>
     */
    private function query(int $siteId, ?array $sources, ?string $source, bool $isIgnored): Query
    {
        $query = (new Query())->from(['i' => Table::ISSUES])->where(['i.siteId' => $siteId, 'i.isOpen' => true, 'i.isIgnored' => $isIgnored]);
        if ($sources !== null) {
            $query->andWhere(['or', ['i.source' => $sources], ['i.source' => null]]);
        }
        if ($source !== null) {
            $query->andWhere(['i.source' => $source]);
        }

        return $query;
    }
}
