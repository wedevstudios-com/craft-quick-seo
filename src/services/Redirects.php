<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\models\Site;
use DateTime;
use Throwable;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\events\DefineRedirectEvent;
use wedevstudios\quickseo\events\RedirectsEvent;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\helpers\Requests;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\Plugin;
use yii\db\Expression;

/**
 * Redirects: finding the rule for an address, and keeping the rules.
 *
 * Rules are only looked up after Craft found no page, so pages that exist cost nothing. The exception are rules that
 * count even when there's a page; the list of those is cached, and usually empty.
 */
class Redirects extends Component
{
    /** Before a visitor is sent on, or told that a page is gone or was never there. */
    public const EVENT_DEFINE_REDIRECT = 'defineRedirect';

    /** After rules were added, changed or deleted, for whatever keeps a copy of them. */
    public const EVENT_AFTER_CHANGE = 'afterChange';

    public const TAG = 'quick-seo:redirects';

    public const SORTS = ['newest', 'hits', 'visited', 'source'];

    /** How many prefixes and patterns there can be: each one is tried on every address without a page. */
    public const MAX_PATTERNS = 500;

    /** How many rules can count for addresses that have a page. */
    public const MAX_EARLY = 200;

    private const MAX_HOPS = 10;
    private const COLUMNS = ['id', 'siteId', 'matchType', 'source', 'sourceHash', 'target', 'statusCode', 'keepQuery', 'early', 'priority', 'origin', 'enabled', 'hits', 'lastHit'];

    /**
     * What a visitor gets instead of “not found”. Notes the visit, or the missing page when there's no rule for it.
     *
     * @return array{status: int, url: ?string}|null
     */
    public function answerMissing(): ?array
    {
        if (!Requests::isVisit()) {
            return null;
        }
        try {
            $site = Craft::$app->getSites()->getCurrentSite();
            ['path' => $path, 'query' => $query] = Requests::address();
            $answer = $this->resolve($site, $path, $query);
            if ($answer !== null) {
                if ($answer['id'] !== null) {
                    $this->count($answer['id']);
                }

                return $answer;
            }
            $request = Requests::web();
            Plugin::getInstance()->getNotFound()->note($site, $path, $request?->getReferrer(), $request?->getUserAgent());
        } catch (Throwable $e) {
            // A page that isn't there must not become an error.
            Craft::error("Couldn’t look for a redirect: {$e->getMessage()}", __METHOD__);
        }

        return null;
    }

    /**
     * Whether a rule counts for the address that's being asked for even though there may be a page. Craft then takes
     * the page for missing, and gets the answer as for any other.
     */
    public function isReplaced(): bool
    {
        if (!Requests::isVisit()) {
            return false;
        }
        try {
            $rules = $this->earlyRules();
            if ($rules === []) {
                return false;
            }
            $site = Craft::$app->getSites()->getCurrentSite();
            ['path' => $path, 'query' => $query] = Requests::address();
            $hashes = [Addresses::hash($path, $query), Addresses::hash($path)];
            foreach ($rules as $rule) {
                if (($rule['siteId'] === null || $rule['siteId'] === $site->id) && ($rule['matchType'] === Redirect::EXACT
                    ? in_array($rule['sourceHash'], $hashes, true)
                    : Redirect::parts($rule['matchType'], (string)$rule['source'], $path, $query) !== null)) {
                    // Rules that go round in circles leave the page as it is.
                    return $this->resolve($site, $path, $query) !== null;
                }
            }
        } catch (Throwable $e) {
            Craft::error("Couldn’t look for a redirect: {$e->getMessage()}", __METHOD__);
        }

        return false;
    }

    /**
     * Where an address leads in the end, in one step however many rules there are on the way; null when there's no
     * rule or the rules go round in circles.
     *
     * @return array{status: int, url: ?string, id: ?int, steps: array<int, array<string, mixed>>}|null
     */
    public function resolve(Site $site, string $path, string $query = ''): ?array
    {
        $answer = $this->follow($site, $path, $query);
        if (!$this->hasEventHandlers(self::EVENT_DEFINE_REDIRECT)) {
            return $answer;
        }
        $event = new DefineRedirectEvent(['site' => $site, 'path' => Addresses::path($path), 'query' => $query, 'statusCode' => $answer['status'] ?? null, 'url' => $answer['url'] ?? null]);
        $this->trigger(self::EVENT_DEFINE_REDIRECT, $event);
        if ([$event->statusCode, $event->url] === [$answer['status'] ?? null, $answer['url'] ?? null]) {
            return $answer;
        }
        $isGone = in_array($event->statusCode, Redirect::GONE, true);
        if ($event->statusCode === null || (!$isGone && ($event->url === null || !in_array($event->statusCode, Redirect::STATUSES, true)))) {
            return null;
        }

        return ['status' => $event->statusCode, 'url' => $isGone ? null : Urls::absolute((string)$event->url, (int)$site->id), 'id' => $answer['id'] ?? null, 'steps' => $answer['steps'] ?? []];
    }

    /**
     * @return array{status: int, url: ?string, id: int, steps: array<int, array<string, mixed>>}|null
     */
    private function follow(Site $site, string $path, string $query): ?array
    {
        $path = Addresses::path($path);
        $rule = $this->find($site, $path, $query);
        $seen = [self::key($site, $path, $query) => true];
        $steps = [];
        $status = 0;
        while ($rule !== null) {
            $steps[$rule['id']] = $rule;
            $isGone = in_array($rule['statusCode'], Redirect::GONE, true);
            // For good only when every step is.
            if ($steps === [$rule['id'] => $rule] || $isGone || in_array($status, Redirect::PERMANENT, true) && !in_array($rule['statusCode'], Redirect::PERMANENT, true)) {
                $status = $rule['statusCode'];
            }
            $url = $isGone ? null : $this->targetUrl($rule, $site, $path, $query);
            $answer = ['status' => $status, 'url' => $url, 'id' => (int)array_key_first($steps), 'steps' => array_values($steps)];
            $place = $url !== null ? Addresses::within($url) : null;
            if ($place === null) {
                return $answer;
            }
            ['site' => $site, 'path' => $path, 'query' => $query] = $place;
            $here = self::key($site, $path, $query);
            if (isset($seen[$here]) || count($steps) >= self::MAX_HOPS) {
                return null;
            }
            $seen[$here] = true;
            $rule = $this->find($site, $path, $query);
            if ($rule === null || (!$rule['early'] && PublicPages::find(ltrim($path, '/'), $site) !== null)) {
                return $answer;
            }
            // A rule for a folder can lead to a page in that folder: that's where it ends.
            $again = $rule['target'] !== null ? Addresses::within($this->targetUrl($rule, $site, $path, $query)) : null;
            if ($again !== null && self::key($again['site'], $again['path'], $again['query']) === $here) {
                return $answer;
            }
            if (isset($steps[$rule['id']])) {
                // It makes a new address of its own target each time.
                return null;
            }
        }

        return null;
    }

    /**
     * The rule for an address. One for exactly this address comes before prefixes and patterns, and one for this site
     * before one for all sites.
     *
     * @return array<string, mixed>|null
     */
    public function find(Site $site, string $path, string $query = ''): ?array
    {
        $withQuery = Addresses::hash($path, $query);
        $hashes = array_values(array_unique([$withQuery, Addresses::hash($path)]));
        $rules = array_map(self::typed(...), (new Query())
            ->select(self::COLUMNS)
            ->from(Table::REDIRECTS)
            ->where(['sourceHash' => $hashes, 'matchType' => Redirect::EXACT, 'enabled' => true])
            ->andWhere(['or', ['siteId' => $site->id], ['siteId' => null]])
            ->all());
        usort($rules, static fn(array $a, array $b): int => [$b['sourceHash'] === $withQuery, $b['siteId'] !== null, in_array($b['origin'], Redirect::BY_HAND, true), $b['id']]
            <=> [$a['sourceHash'] === $withQuery, $a['siteId'] !== null, in_array($a['origin'], Redirect::BY_HAND, true), $a['id']]);
        if ($rules !== []) {
            return $rules[0];
        }
        foreach ($this->patterns() as $rule) {
            if (($rule['siteId'] === null || $rule['siteId'] === $site->id) && Redirect::parts($rule['matchType'], (string)$rule['source'], $path, $query) !== null) {
                return $rule;
            }
        }

        return null;
    }

    public function get(int $id): ?Redirect
    {
        $row = (new Query())->select(self::COLUMNS)->from(Table::REDIRECTS)->where(['id' => $id])->one();

        return $row ? self::model($row) : null;
    }

    /**
     * Saves a rule.
     *
     * @param int[]|null $siteIds The sites it may be for; null for any, and for all of them at once
     */
    public function save(Redirect $redirect, bool $runValidation = true, ?array $siteIds = null): bool
    {
        if ($runValidation) {
            $redirect->tidy();
            // A full address says its own site.
            if ($siteIds !== null && !in_array($redirect->siteId, $siteIds, true)) {
                $redirect->addError('siteId', Craft::t('quick-seo', 'You can’t make redirects for this site.'));
            }
            if ($redirect->hasErrors() || !$redirect->validate(null, false)) {
                return false;
            }
        }
        $before = $redirect->id !== null ? $this->get($redirect->id) : null;
        if ($runValidation && !$this->fits($redirect, $before)) {
            return false;
        }
        $columns = self::columns($redirect);
        if ($redirect->id !== null) {
            Db::update(Table::REDIRECTS, $columns, ['id' => $redirect->id]);
        } else {
            Db::insert(Table::REDIRECTS, $columns);
            $redirect->id = (int)Craft::$app->getDb()->getLastInsertID(Table::REDIRECTS);
        }
        $this->afterChange(array_filter([$before, $redirect]));
        // Those the plugin makes when a page moves are in the list with their origin, and the page's change is noted.
        if ($runValidation) {
            $columns['siteId'] = self::siteName($columns['siteId']);
            $old = $before !== null ? ['siteId' => self::siteName($before->siteId)] + self::columns($before) : [];
            $names = array_flip(['source', 'target', 'statusCode', 'matchType', 'siteId', 'keepQuery', 'early', 'priority']);
            Plugin::getInstance()->getActivity()->logDifference(Activity::REDIRECT, $redirect->source, array_intersect_key($old, $names), array_intersect_key($columns, $before === null ? array_flip(['target', 'statusCode']) : $names), $redirect->siteId, action: $before === null ? Activity::CREATED : Activity::CHANGED);
        }
        if ($redirect->enabled) {
            Plugin::getInstance()->getNotFound()->forgetCovered([$redirect]);
        }

        return true;
    }

    /**
     * @param int[] $ids
     */
    public function setEnabled(array $ids, bool $enabled): void
    {
        $redirects = $this->several($ids);
        $this->afterChange($redirects, static fn() => Db::update(Table::REDIRECTS, ['enabled' => $enabled], ['id' => $ids]));
        $this->note($enabled ? Activity::ENABLED : Activity::DISABLED, $redirects);
    }

    /**
     * @param int[] $ids
     * @param bool $isAutomatic Whether the plugin does it because a page is back
     */
    public function delete(array $ids, bool $isAutomatic = false): void
    {
        $redirects = $this->several($ids);
        $this->afterChange($redirects, static fn() => Db::delete(Table::REDIRECTS, ['id' => $ids]));
        if (!$isAutomatic) {
            $this->note(Activity::DELETED, $redirects);
        }
    }

    /**
     * @param Redirect[] $redirects
     */
    private function note(string $action, array $redirects): void
    {
        foreach ($redirects as $redirect) {
            Plugin::getInstance()->getActivity()->log(Activity::REDIRECT, $action, $redirect->source, siteId: $redirect->siteId);
        }
    }

    private static function siteName(?int $siteId): string
    {
        return $siteId !== null ? Craft::t('site', (string)Craft::$app->getSites()->getSiteById($siteId, true)?->getName()) : Craft::t('quick-seo', 'All sites');
    }

    /**
     * Rules by ID.
     *
     * @param int[] $ids
     * @return Redirect[]
     */
    public function several(array $ids): array
    {
        return array_map(self::model(...), (new Query())->select(self::COLUMNS)->from(Table::REDIRECTS)->where(['id' => $ids])->all());
    }

    /**
     * Rules for lists.
     *
     * @param array{search?: string, siteIds?: int[]|null, siteId?: ?int, status?: ?int, origin?: ?string, sort?: string} $criteria
     * @return array{total: int, rows: Redirect[]}
     */
    public function list(array $criteria, ?int $limit = 50, int $offset = 0): array
    {
        $query = (new Query())->from(Table::REDIRECTS);
        if (($criteria['siteIds'] ?? null) !== null) {
            $query->andWhere(['or', ['siteId' => $criteria['siteIds']], ['siteId' => null]]);
        }
        if (($criteria['siteId'] ?? null) !== null) {
            $query->andWhere(['or', ['siteId' => $criteria['siteId']], ['siteId' => null]]);
        }
        $query->andFilterWhere(['statusCode' => $criteria['status'] ?? null, 'origin' => $criteria['origin'] ?? null]);
        foreach (preg_split('/\s+/', trim($criteria['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $like = Compat::isPgsql() ? 'ilike' : 'like';
            $query->andWhere(['or', [$like, 'source', $word], [$like, 'target', $word]]);
        }
        $total = (int)$query->count();
        $rows = $query
            ->select(self::COLUMNS)
            ->orderBy(match ($criteria['sort'] ?? 'newest') {
                'hits' => ['hits' => SORT_DESC, 'id' => SORT_DESC],
                'visited' => [$this->unvisitedLast(), 'lastHit' => SORT_DESC, 'id' => SORT_DESC],
                'source' => ['source' => SORT_ASC, 'id' => SORT_ASC],
                default => ['id' => SORT_DESC],
            })
            ->limit($limit)
            ->offset($offset)
            ->all();

        return ['total' => $total, 'rows' => array_map(self::model(...), $rows)];
    }

    /**
     * Forgets cached rules, and pages that a static cache still has where a rule now says something else.
     *
     * @param Redirect[] $redirects The rules as they were and as they are
     * @param (callable(): mixed)|null $change Makes the change, when it wasn't made yet
     */
    public function afterChange(array $redirects, ?callable $change = null): void
    {
        if ($change !== null) {
            $change();
        }
        Compat::invalidateTags([self::TAG]);
        Craft::$app->getGql()->invalidateCaches();
        foreach ($redirects as $redirect) {
            if ($redirect->early) {
                $this->purge($redirect);
            }
        }
        if ($this->hasEventHandlers(self::EVENT_AFTER_CHANGE)) {
            $this->trigger(self::EVENT_AFTER_CHANGE, new RedirectsEvent(['redirects' => array_values($redirects)]));
        }
    }

    /**
     * The absolute URL a rule leads to from an address.
     *
     * @param array<string, mixed> $rule
     */
    private function targetUrl(array $rule, Site $site, string $path, string $query): string
    {
        $target = (string)$rule['target'];
        // Parts of the visitor's address, encoded so that they stay parts of a path or a value.
        $encode = static fn(string $part): string => implode('/', array_map(rawurlencode(...), explode('/', $part)));
        $parts = Redirect::parts($rule['matchType'], (string)$rule['source'], $path, $query) ?? [];
        if ($rule['matchType'] === Redirect::PREFIX) {
            $target = str_replace('*', $encode($parts[0] ?? ''), $target);
        } elseif ($rule['matchType'] === Redirect::REGEX) {
            $target = (string)preg_replace_callback('/\$([0-9])/', static fn(array $match): string => $encode($parts[(int)$match[1]] ?? ''), $target);
        }
        [$target, $fragment] = explode('#', $target, 2) + [1 => ''];
        [$target, $own] = explode('?', $target, 2) + [1 => ''];
        // A path always gets the site's host, whatever it starts with.
        $url = str_starts_with($target, '/') ? Urls::page((string)preg_replace('#/{2,}#', '/', ltrim($target, '/')), $site->id) : $target;
        // A query string that the source asks for itself is answered by the target.
        $hasQuery = str_contains((string)$rule['source'], $rule['matchType'] === Redirect::REGEX ? '\?' : '?');
        $passed = $rule['keepQuery'] && !$hasQuery ? $query : '';
        $search = implode('&', array_filter([$own, $passed], static fn(string $part): bool => $part !== ''));

        return Urls::encode($url . ($search !== '' ? (str_contains($url, '?') ? '&' : '?') . $search : '') . ($fragment !== '' ? "#$fragment" : ''));
    }

    private static function key(Site $site, string $path, string $query): string
    {
        return "$site->id " . Addresses::hash($path, $query);
    }

    /**
     * All prefixes and patterns in use, in the order they're tried.
     *
     * @return array<int, array<string, mixed>>
     */
    private function patterns(): array
    {
        return $this->cached('patterns', ['matchType' => [Redirect::PREFIX, Redirect::REGEX], 'enabled' => true], self::MAX_PATTERNS);
    }

    /**
     * Rules that also count where there's a page.
     *
     * @return array<int, array<string, mixed>>
     */
    private function earlyRules(): array
    {
        return $this->cached('early', ['early' => true, 'enabled' => true], self::MAX_EARLY);
    }

    /**
     * @param array<string, mixed> $where
     * @return array<int, array<string, mixed>>
     */
    private function cached(string $name, array $where, int $max): array
    {
        return Plugin::getInstance()->getCaches()->keep("redirects:$name", static function() use ($where, $max): array {
            $rules = array_map(self::typed(...), (new Query())->select(self::COLUMNS)->from(Table::REDIRECTS)->where($where)->orderBy(['id' => SORT_ASC])->limit($max)->all());
            // The most specific first: by priority, this site's before those for all, longer prefixes before shorter ones.
            usort($rules, static fn(array $a, array $b): int => [$b['priority'], $b['siteId'] !== null, $b['matchType'] === Redirect::PREFIX ? strlen($b['source']) : 0, -$b['id']]
                <=> [$a['priority'], $a['siteId'] !== null, $a['matchType'] === Redirect::PREFIX ? strlen($a['source']) : 0, -$a['id']]);

            return [$rules, 86400];
        }, [self::TAG]);
    }

    /**
     * Whether a rule goes together with the others.
     */
    private function fits(Redirect $redirect, ?Redirect $before): bool
    {
        $same = (new Query())
            ->select(['id'])
            ->from(Table::REDIRECTS)
            ->where(['sourceHash' => $redirect->sourceHash(), 'matchType' => $redirect->matchType, 'siteId' => $redirect->siteId])
            ->andFilterWhere(['not', ['id' => $redirect->id]])
            ->exists();
        if ($same) {
            $redirect->addError('source', Craft::t('quick-seo', 'There’s a redirect for this address already.'));

            return false;
        }
        if ($redirect->matchType !== Redirect::EXACT && ($before === null || $before->matchType === Redirect::EXACT)
            && (int)(new Query())->from(Table::REDIRECTS)->where(['matchType' => [Redirect::PREFIX, Redirect::REGEX]])->count() >= self::MAX_PATTERNS) {
            $redirect->addError('matchType', Craft::t('quick-seo', 'There can be up to {number} redirects for several addresses. Delete one first.', ['number' => self::MAX_PATTERNS]));

            return false;
        }
        if ($redirect->early && !($before->early ?? false) && (int)(new Query())->from(Table::REDIRECTS)->where(['early' => true])->count() >= self::MAX_EARLY) {
            $redirect->addError('early', Craft::t('quick-seo', 'Up to {number} redirects can replace a page.', ['number' => self::MAX_EARLY]));

            return false;
        }
        $circle = $this->circle($redirect);
        if ($circle !== null) {
            $redirect->addError('target', Craft::t('quick-seo', 'This goes round in circles: {addresses}.', ['addresses' => implode(' → ', $circle)]));

            return false;
        }

        return true;
    }

    /**
     * The addresses a rule would send visitors around, when others lead back to its source.
     *
     * @return string[]|null
     */
    private function circle(Redirect $redirect): ?array
    {
        $source = $redirect->sourceHash();
        $next = $redirect->targetHash();
        $addresses = [$redirect->source, (string)$redirect->target];
        $siteIds = $redirect->siteId !== null ? [$redirect->siteId] : [];
        for ($i = 0; $i < self::MAX_HOPS && $next !== null; $i++) {
            $rows = (new Query())
                ->select(['target', 'targetHash'])
                ->from(Table::REDIRECTS)
                ->where(['sourceHash' => $next, 'matchType' => Redirect::EXACT, 'enabled' => true])
                ->andWhere($siteIds !== [] ? ['or', ['siteId' => $siteIds], ['siteId' => null]] : [])
                ->andFilterWhere(['not', ['id' => $redirect->id]])
                ->orderBy([$this->unvisitedLast('siteId'), 'id' => SORT_DESC])
                ->one();
            if (!$rows || $rows['target'] === null) {
                return null;
            }
            $addresses[] = (string)$rows['target'];
            if ($rows['targetHash'] === $source) {
                return $addresses;
            }
            $next = $rows['targetHash'];
        }

        return null;
    }

    /**
     * Sorts rows without a value to the end on every database.
     */
    private function unvisitedLast(string $column = 'lastHit'): Expression
    {
        return new Expression("CASE WHEN [[$column]] IS NULL THEN 1 ELSE 0 END");
    }

    /**
     * Counts a visit.
     */
    private function count(int $id): void
    {
        Craft::$app->getDb()->createCommand()->update(Table::REDIRECTS, [
            'hits' => new Expression('[[hits]] + 1'),
            'lastHit' => Db::prepareDateForDb(new DateTime()),
        ], ['id' => $id])->execute();
    }

    /**
     * Drops what caches in front of Craft have for an address that has a page. Which page that is isn't always known,
     * and then all of them go.
     */
    private function purge(Redirect $redirect): void
    {
        $sites = $redirect->siteId !== null ? [Craft::$app->getSites()->getSiteById($redirect->siteId)] : Craft::$app->getSites()->getAllSites();
        $elements = $redirect->matchType === Redirect::EXACT && !str_contains($redirect->source, '?')
            ? array_map(static fn(?Site $site) => $site !== null ? PublicPages::find(ltrim($redirect->source, '/'), $site) : null, $sites)
            : [];
        if ($elements !== [] && !in_array(null, $elements, true)) {
            foreach ($elements as $element) {
                Craft::$app->getElements()->invalidateCachesForElement($element);
            }
        } else {
            Plugin::getInstance()->getCaches()->invalidateAll();
        }
    }

    /**
     * A rule's own columns.
     *
     * @return array<string, mixed>
     */
    public static function columns(Redirect $redirect): array
    {
        return [
            'siteId' => $redirect->siteId,
            'matchType' => $redirect->matchType,
            'source' => $redirect->source,
            'sourceHash' => $redirect->sourceHash(),
            'target' => $redirect->isGone() ? null : $redirect->target,
            'targetHash' => $redirect->isGone() ? null : $redirect->targetHash(),
            'statusCode' => $redirect->statusCode,
            'keepQuery' => $redirect->keepQuery,
            'early' => $redirect->early,
            'priority' => $redirect->matchType === Redirect::EXACT ? 0 : $redirect->priority,
            'origin' => $redirect->origin,
            'enabled' => $redirect->enabled,
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function model(array $row): Redirect
    {
        $row = self::typed($row);
        unset($row['sourceHash']);
        $row['lastHit'] = $row['lastHit'] !== null ? new DateTime("$row[lastHit] UTC") : null;

        return new Redirect($row);
    }

    /**
     * A row with the types it should have, whatever the database driver returns.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function typed(array $row): array
    {
        foreach (['id', 'statusCode', 'priority', 'hits'] as $key) {
            $row[$key] = (int)$row[$key];
        }
        foreach (['keepQuery', 'early', 'enabled'] as $key) {
            $row[$key] = (bool)$row[$key];
        }
        $row['siteId'] = $row['siteId'] !== null ? (int)$row['siteId'] : null;

        return $row;
    }
}
