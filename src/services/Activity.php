<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\Json;
use DateTime;
use WeakMap;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Actor;
use wedevstudios\quickseo\helpers\Names;
use wedevstudios\quickseo\models\SeoValue;
use yii\db\Expression;

/**
 * Who changed what about SEO: values of pages, defaults, redirects and settings. An entry says whether somebody did it
 * themselves in the control panel, or an AI assistant, an import or a program did it for them.
 */
class Activity extends Component
{
    public const PAGE = 'page';
    public const REDIRECT = 'redirect';
    public const DEFAULTS = 'defaults';
    public const FILES = 'files';
    public const IDENTITY = 'identity';
    public const SETTINGS = 'settings';
    public const CONNECTION = 'connection';
    public const ASSISTANTS = 'assistants';
    public const IMPORTS = 'imports';

    public const CREATED = 'created';
    public const CHANGED = 'changed';
    public const DELETED = 'deleted';
    public const ENABLED = 'enabled';
    public const DISABLED = 'disabled';
    public const IMPORTED = 'imported';

    /** Days after which an entry goes. */
    public const DAYS = 180;

    /** Entries there can be at most, whatever their age. */
    private const MAX_ROWS = 100000;

    /** Characters of a value that are kept: enough to see what it was. */
    private const LENGTH = 300;
    private const MAX_CHANGES = 40;

    /** What isn't written down, only that it changed: it's about people, or tells where secrets are. */
    private const PRIVATE = ['alertEmails', 'email', 'telephone', 'street', 'aiKey', 'pageSpeedKey', 'googleClientId', 'googleClientSecret', 'alertWebhook'];

    /** @var WeakMap<ElementInterface, SeoValue>|null What pages had before they're saved */
    private ?WeakMap $before = null;

    /**
     * Writes something down. What the plugin itself has a name for, such as its settings, goes in under the English
     * name, so that everybody reads it in their own language.
     *
     * @param array<string, array{0: mixed, 1: mixed}|null> $changes What it was and what it is, by name; null where only
     * the fact counts
     */
    public function log(string $kind, string $action, string $subject, array $changes = [], ?int $siteId = null, ?int $elementId = null): void
    {
        $kept = [];
        foreach (array_slice($changes, 0, self::MAX_CHANGES, true) as $key => $change) {
            $kept[$key] = $change === null || in_array($key, self::PRIVATE, true) ? null : [self::short($change[0]), self::short($change[1])];
        }
        Db::insert(Table::ACTIVITY, [
            'siteId' => $siteId,
            'elementId' => $elementId,
            'userId' => Actor::userId(),
            'source' => Actor::source(),
            'agent' => Actor::agent(),
            'kind' => $kind,
            'action' => $action,
            'subject' => mb_substr($subject, 0, 255),
            'data' => $kept !== [] ? Json::encode($kept) : null,
        ]);
    }

    /**
     * Writes down what's different between two sets of values, if anything is.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function logDifference(string $kind, string $subject, array $before, array $after, ?int $siteId = null, ?int $elementId = null, string $action = self::CHANGED): void
    {
        $changes = self::difference($before, $after);
        if ($changes !== []) {
            $this->log($kind, $action, $subject, $changes, $siteId, $elementId);
        }
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function difference(array $before, array $after): array
    {
        $changes = [];
        foreach (array_keys($before + $after) as $key) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            // What forms send as text is a number or a yes elsewhere.
            if ($old !== $new && !(is_scalar($old) && is_scalar($new) && (string)$old === (string)$new) && !(empty($old) && empty($new) && !is_bool($old) && !is_bool($new))) {
                $changes[$key] = [$old, $new];
            }
        }

        return $changes;
    }

    /**
     * Remembers what a page has now, before it's saved.
     */
    public function noteBefore(ElementInterface $element, SeoField $field): void
    {
        if ($element->propagating || $element->resaving || ElementHelper::isDraftOrRevision($element)) {
            return;
        }
        $this->before ??= new WeakMap();
        $this->before[$element] = self::stored($element, $field, $element->id) ?? new SeoValue();
    }

    /**
     * Writes down what changed about a page's SEO, after it was saved.
     */
    public function noteAfter(ElementInterface $element, SeoField $field): void
    {
        $before = $this->before[$element] ?? null;
        if ($before === null) {
            return;
        }
        unset($this->before[$element]);
        $this->logDifference(self::PAGE, $element->getUiLabel(), $before->toArray(), SeoField::valueOf($element)->toArray(), (int)$element->siteId, (int)$element->id);
    }

    /**
     * What the database has for an element's SEO field; null when it doesn't have the element.
     */
    public static function stored(ElementInterface $element, SeoField $field, ?int $id): ?SeoValue
    {
        $uid = $field->layoutElement?->uid;
        if ($id === null || $uid === null) {
            return null;
        }
        $content = (new Query())->select(['content'])->from(CraftTable::ELEMENTS_SITES)->where(['elementId' => $id, 'siteId' => $element->siteId])->one();
        if (!$content) {
            return null;
        }
        $values = is_string($content['content']) ? Json::decodeIfJson($content['content']) : $content['content'];

        return SeoValue::from(is_array($values) ? $values[$uid] ?? null : null);
    }

    /**
     * Entries, newest first.
     *
     * @param array{siteIds?: int[]|null, siteId?: ?int, kind?: ?string, source?: ?string, userId?: ?int, elementId?: ?int, sources?: string[]|null} $criteria
     * `sources` are the places whose pages may be shown; null for all of them
     * @return array{total: int, rows: array<int, array{id: int, siteId: ?int, elementId: ?int, elementType: ?string, userId: ?int, source: string, agent: ?string, kind: string, action: string, subject: string, changes: array<string, array{0: mixed, 1: mixed}|null>, date: DateTime}>}
     */
    public function list(array $criteria, int $limit = 50, int $offset = 0): array
    {
        $query = (new Query())->from(['a' => Table::ACTIVITY]);
        if (($criteria['siteIds'] ?? null) !== null) {
            $query->andWhere(['or', ['a.siteId' => $criteria['siteIds']], ['a.siteId' => null]]);
        }
        $query->andFilterWhere(['a.siteId' => $criteria['siteId'] ?? null, 'a.kind' => $criteria['kind'] ?? null, 'a.source' => $criteria['source'] ?? null, 'a.userId' => $criteria['userId'] ?? null, 'a.elementId' => $criteria['elementId'] ?? null]);
        if (($criteria['sources'] ?? null) !== null) {
            $query->andWhere(['or', ['not', ['a.kind' => self::PAGE]], ['exists', (new Query())
                ->select(new Expression('1'))
                ->from(['p' => Table::PAGES])
                ->where('[[p.elementId]] = [[a.elementId]] AND [[p.siteId]] = [[a.siteId]]')
                ->andWhere(['p.source' => $criteria['sources']]), ]]);
        }
        $total = (int)$query->count();
        $rows = $query
            ->select(['a.id', 'a.siteId', 'a.elementId', 'elementType' => 'e.type', 'a.userId', 'a.source', 'a.agent', 'a.kind', 'a.action', 'a.subject', 'a.data', 'a.dateCreated'])
            ->leftJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[a.elementId]]')
            ->orderBy(['a.id' => SORT_DESC])
            ->limit($limit)
            ->offset($offset)
            ->all();

        return ['total' => $total, 'rows' => array_map(static function(array $row): array {
            $changes = $row['data'] !== null ? Json::decodeIfJson($row['data']) : [];

            return [
                'id' => (int)$row['id'],
                'siteId' => $row['siteId'] !== null ? (int)$row['siteId'] : null,
                'elementId' => $row['elementId'] !== null ? (int)$row['elementId'] : null,
                'elementType' => $row['elementType'],
                'userId' => $row['userId'] !== null ? (int)$row['userId'] : null,
                'source' => (string)$row['source'],
                'agent' => $row['agent'] !== null && $row['source'] === Actor::IMPORT ? Craft::t('quick-seo', (string)$row['agent']) : $row['agent'],
                'kind' => (string)$row['kind'],
                'action' => (string)$row['action'],
                'subject' => in_array($row['kind'], [self::SETTINGS, self::ASSISTANTS, self::IMPORTS], true) ? Craft::t('quick-seo', (string)$row['subject']) : (string)$row['subject'],
                'changes' => is_array($changes) ? $changes : [],
                'date' => new DateTime("$row[dateCreated] UTC"),
            ];
        }, $rows)];
    }

    /**
     * Deletes entries that are too old or too many.
     */
    public function purge(): int
    {
        $deleted = (int)Db::delete(Table::ACTIVITY, ['<', 'dateCreated', Db::prepareDateForDb(new DateTime('-' . self::DAYS . ' days'))]);
        $last = (new Query())->select(['id'])->from(Table::ACTIVITY)->orderBy(['id' => SORT_DESC])->offset(self::MAX_ROWS)->limit(1)->scalar();
        if ($last) {
            $deleted += (int)Db::delete(Table::ACTIVITY, ['<=', 'id', (int)$last]);
        }

        return $deleted;
    }

    /**
     * @return array<string, string>
     */
    public static function kinds(): array
    {
        return [
            self::PAGE => Craft::t('quick-seo', 'Pages'),
            self::REDIRECT => Craft::t('quick-seo', 'Redirects'),
            self::DEFAULTS => Craft::t('quick-seo', 'Defaults'),
            self::FILES => Craft::t('quick-seo', 'robots.txt and other files'),
            self::IDENTITY => Craft::t('quick-seo', 'Site identity'),
            self::SETTINGS => Craft::t('quick-seo', 'Settings'),
            self::CONNECTION => Craft::t('quick-seo', 'Connections'),
            self::ASSISTANTS => Craft::t('quick-seo', 'AI assistants'),
            self::IMPORTS => Craft::t('quick-seo', 'Imports'),
        ];
    }

    /**
     * What happened, as a sentence without its subject.
     */
    public static function actionLabel(string $action): string
    {
        return match ($action) {
            self::CREATED => Craft::t('quick-seo', 'Created'),
            self::DELETED => Craft::t('quick-seo', 'Deleted'),
            self::ENABLED => Craft::t('quick-seo', 'Switched on'),
            self::DISABLED => Craft::t('quick-seo', 'Switched off'),
            self::IMPORTED => Craft::t('quick-seo', 'Imported'),
            default => Craft::t('quick-seo', 'Changed'),
        };
    }

    /**
     * One side of a change in words, for lists.
     */
    public static function text(string $key, mixed $value): string
    {
        return match (true) {
            $value === true => Craft::t('quick-seo', 'Yes'),
            $value === false => Craft::t('quick-seo', 'No'),
            $value === null && $key === 'siteId' => Craft::t('quick-seo', 'All sites'),
            $value === null || $value === '' => Craft::t('quick-seo', 'nothing'),
            $key === 'siteId' => Craft::t('site', (string)Craft::$app->getSites()->getSiteById((int)$value)?->getName()),
            is_scalar($value) => (string)$value,
            default => Names::of($key),
        };
    }

    /**
     * A value short enough to keep. Lists of texts become one, and anything else that has parts is left out.
     */
    private static function short(mixed $value): string|int|float|bool|null
    {
        if (is_array($value)) {
            $value = array_is_list($value) && array_filter($value, is_scalar(...)) === $value ? implode(', ', $value) : '…';
        }
        if (is_string($value)) {
            return mb_strlen($value) > self::LENGTH ? mb_substr($value, 0, self::LENGTH) . '…' : $value;
        }

        return is_scalar($value) ? $value : null;
    }
}
