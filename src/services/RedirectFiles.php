<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\models\Site;
use Symfony\Component\Yaml\Yaml;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Csv;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\import\RetourPattern;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\Plugin;

/**
 * Redirects as files: CSV in and out, and rules for Craft Cloud's own gateway.
 */
class RedirectFiles extends Component
{
    public const MAX_ROWS = 10000;
    public const MAX_BYTES = 5 * 1024 * 1024;

    private const CHUNK = 500;

    /** What Retour calls a pattern in its own files. */
    private const RETOUR_PATTERN = 'regexmatch';

    /** What the columns of an import can be called, in lowercase and without anything but letters. */
    private const HEADINGS = [
        'source' => ['from', 'source', 'sourceurl', 'old', 'oldurl', 'oldurlpattern', 'legacyurl', 'legacyurlpattern', 'redirectsrcurl', 'url', 'path', 'pattern'],
        'target' => ['to', 'target', 'targeturl', 'destination', 'destinationurl', 'new', 'newurl', 'redirectto', 'redirectdesturl'],
        'statusCode' => ['status', 'statuscode', 'code', 'type', 'httpstatus', 'redirecthttpcode', 'httpcode'],
        'matchType' => ['match', 'matches', 'matchtype', 'redirectmatchtype', 'patterntype'],
        'site' => ['site', 'sitehandle', 'siteid', 'siteuid', 'sitename'],
        'enabled' => ['enabled', 'inuse', 'active'],
        'keepQuery' => ['keepquerystring', 'keepquery'],
        'early' => ['evenifpageexists', 'early'],
        'priority' => ['priority'],
    ];

    /**
     * Rules as a CSV file, which can be imported again.
     *
     * @param Redirect[] $redirects
     */
    public function csv(array $redirects): string
    {
        $rows = [['From', 'To', 'Status', 'Match', 'Site', 'Enabled', 'Keep query string', 'Even if page exists', 'Priority', 'Origin', 'Visits', 'Last visit']];
        foreach ($redirects as $redirect) {
            $rows[] = [
                $redirect->source,
                $redirect->target,
                $redirect->statusCode,
                $redirect->matchType,
                $redirect->siteId !== null ? Craft::$app->getSites()->getSiteById($redirect->siteId)?->handle : '',
                $redirect->enabled ? 'yes' : 'no',
                $redirect->keepQuery ? 'yes' : 'no',
                $redirect->early ? 'yes' : 'no',
                $redirect->priority,
                $redirect->origin,
                $redirect->hits,
                $redirect->lastHit?->format('Y-m-d H:i'),
            ];
        }

        return Csv::encode($rows);
    }

    /**
     * Adds the rules of a CSV file. Rows that can't be used are left out and explained; the others are added.
     *
     * @param Site|null $site The site of rows that don't say one; null for all sites
     * @param bool $replace Whether a row replaces the rule there is for its address already
     * @param int[]|null $siteIds The sites rules may be for; null for any, and for all sites at once
     * @return array{added: int, replaced: int, skipped: int, problems: array<int, array{line: int, source: string, message: string}>}
     */
    public function import(string $csv, ?Site $site = null, bool $replace = false, ?array $siteIds = null): array
    {
        $result = ['added' => 0, 'replaced' => 0, 'skipped' => 0, 'problems' => []];
        $problem = static function(int $line, string $source, string $message) use (&$result): void {
            $result['problems'][] = ['line' => $line, 'source' => mb_substr($source, 0, 200), 'message' => $message];
        };
        $rows = Csv::decode($csv, self::MAX_ROWS + 2);
        if ($rows === []) {
            $problem(1, '', Craft::t('quick-seo', 'The file is empty, or it isn’t a CSV file.'));

            return $result;
        }
        $columns = self::columns(reset($rows));
        if ($columns !== null) {
            unset($rows[array_key_first($rows)]);
        } else {
            $columns = ['source' => 0, 'target' => 1, 'statusCode' => 2];
        }
        if (count($rows) > self::MAX_ROWS) {
            $problem(self::MAX_ROWS + 1, '', Craft::t('quick-seo', 'Only the first {number, number} rows are read. Split the file to import the rest.', ['number' => self::MAX_ROWS]));
            $rows = array_slice($rows, 0, self::MAX_ROWS, true);
        }

        $redirects = [];
        foreach ($rows as $line => $row) {
            $cell = static fn(string $name): string => isset($columns[$name]) ? trim((string)($row[$columns[$name]] ?? '')) : '';
            if ($cell('source') === '' && $cell('target') === '') {
                continue;
            }
            [$isKnown, $rowSite] = $cell('site') !== '' ? self::site($cell('site')) : [true, $site];
            if (!$isKnown) {
                $problem($line, $cell('source'), Craft::t('quick-seo', 'There’s no site “{site}”.', ['site' => $cell('site')]));
                continue;
            }
            $redirects[$line] = $this->redirect($cell, $rowSite);
        }
        $taken = $this->take($redirects, $replace, $siteIds);
        foreach ($taken['outcomes'] as $outcome) {
            $result[['new' => 'added', 'replaced' => 'replaced'][$outcome] ?? 'skipped']++;
        }
        $result['problems'] = [...$result['problems'], ...$taken['problems']];
        usort($result['problems'], static fn(array $a, array $b): int => $a['line'] <=> $b['line']);

        return $result;
    }

    /**
     * Adds rules from elsewhere, and says what became of each: it's `new`, it `replaced` the rule there was, the rule
     * there was is the `same`, or it's another one and was `kept`. Those that can't be used are explained.
     *
     * @param array<int, Redirect> $redirects As they were found, by their line
     * @param int[]|null $siteIds The sites rules may be for; null for any, and for all sites at once
     * @param bool $isDryRun Whether nothing changes
     * @return array{outcomes: array<int, string>, problems: array<int, array{line: int, source: string, message: string}>}
     */
    public function take(array $redirects, bool $replace = false, ?array $siteIds = null, bool $isDryRun = false): array
    {
        $result = ['outcomes' => [], 'problems' => []];
        $problem = static function(int $line, string $source, string $message) use (&$result): void {
            $result['problems'][] = ['line' => $line, 'source' => mb_substr($source, 0, 200), 'message' => $message];
        };
        /** @var array<string, array{line: int, redirect: Redirect}> $found By what makes a rule unique */
        $found = [];
        foreach ($redirects as $line => $redirect) {
            $source = $redirect->source;
            $redirect->tidy();
            if ($redirect->hasErrors() || !$redirect->validate(null, false)) {
                $problem($line, $source, implode(' ', array_merge(...array_values(Compat::errors($redirect)))));
                continue;
            }
            if ($siteIds !== null && !in_array($redirect->siteId, $siteIds, true)) {
                $problem($line, $source, Craft::t('quick-seo', 'You can’t make redirects for this site.'));
                continue;
            }
            $key = self::key($redirect->siteId, $redirect->matchType, $redirect->sourceHash());
            if (isset($found[$key])) {
                $problem($line, $source, Craft::t('quick-seo', 'Line {line} is for the same address.', ['line' => $found[$key]['line']]));
                continue;
            }
            $found[$key] = ['line' => $line, 'redirect' => $redirect];
        }

        $existing = $this->existing(array_map(static fn(array $item): string => $item['redirect']->sourceHash(), array_values($found)));
        foreach ($found as $key => ['line' => $line, 'redirect' => $redirect]) {
            if (!isset($existing[$key])) {
                continue;
            }
            $isSame = $existing[$key]['leads'] === self::leads(Redirects::columns($redirect));
            if ($isSame || !$replace) {
                $result['outcomes'][$line] = $isSame ? 'same' : 'kept';
                unset($found[$key]);
            }
        }
        foreach ($this->circles($found) as $key => $addresses) {
            $problem($found[$key]['line'], $found[$key]['redirect']->source, Craft::t('quick-seo', 'This goes round in circles: {addresses}.', ['addresses' => implode(' → ', $addresses)]));
            unset($found[$key]);
        }
        $this->limit($found, $existing, $problem);
        foreach ($found as $key => ['line' => $line]) {
            $result['outcomes'][$line] = isset($existing[$key]) ? 'replaced' : 'new';
        }
        if (!$isDryRun) {
            $this->store($found, $existing);
        }

        return $result;
    }

    /**
     * The rules in use as `redirects` for a `craft-cloud.yaml` file, which Craft Cloud's gateway follows before it asks
     * Craft. Rules it can't do are left out, and those for addresses that have a page, which it wouldn't notice.
     *
     * @param Redirect[] $redirects
     * @return array{yaml: string, count: int, left: int}
     */
    public function cloud(array $redirects): array
    {
        $rules = [];
        $left = 0;
        // Exact addresses first: the first rule that matches is the one that counts.
        usort($redirects, static fn(Redirect $a, Redirect $b): int => [$a->matchType !== Redirect::EXACT, $a->siteId === null, -$a->priority, -strlen($a->source)]
            <=> [$b->matchType !== Redirect::EXACT, $b->siteId === null, -$b->priority, -strlen($b->source)]);
        foreach ($redirects as $redirect) {
            if (!$redirect->enabled) {
                continue;
            }
            $sites = $redirect->siteId !== null ? [Craft::$app->getSites()->getSiteById($redirect->siteId)] : Craft::$app->getSites()->getAllSites();
            $made = 0;
            foreach (array_filter($sites, static fn(?Site $site): bool => $site !== null && $site->hasUrls) as $site) {
                $new = $this->cloudRules($redirect, $site);
                array_push($rules, ...$new);
                $made += count($new);
            }
            $left += $made === 0 ? 1 : 0;
        }

        return [
            'yaml' => ($left > 0 ? "# $left rules aren’t here: patterns, “gone” pages, and addresses that still have a page. The plugin answers those.\n" : '')
                . Yaml::dump(['redirects' => $rules], 4, 2),
            'count' => count($rules),
            'left' => $left,
        ];
    }

    /**
     * What one rule is on one site. One for a folder becomes two: for the folder itself, and for what's in it.
     *
     * @return array<int, array<string, mixed>>
     */
    private function cloudRules(Redirect $redirect, Site $site): array
    {
        if ($redirect->isGone() || $redirect->matchType === Redirect::REGEX) {
            return [];
        }
        [$path, $query] = explode('?', $redirect->source, 2) + [1 => ''];
        $isPrefix = $redirect->matchType === Redirect::PREFIX;
        $isFolder = $isPrefix && str_ends_with($path, '/*');
        if (!$isPrefix && !$redirect->early && PublicPages::find(ltrim($path, '/'), $site) !== null) {
            return [];
        }
        $base = parse_url(Urls::absolute((string)$site->getBaseUrl(), $site->id)) ?: [];
        $folder = rtrim($base['path'] ?? '', '/');
        // Characters that mean something in a URL pattern.
        $literal = static fn(string $text): string => (string)preg_replace('/[:()*+?{}\\\\]/', '\\\\$0', Urls::encode($text));
        $start = $literal(rtrim($folder . rtrim($path, '*'), '/'));
        $target = (string)$redirect->target;
        [$target, $fragment] = explode('#', $target, 2) + [1 => ''];
        if (str_starts_with($target, '/')) {
            $target = $folder . $target;
        }
        // Braces are for variables there.
        $target = strtr(Urls::encode($target), ['{' => '\{', '}' => '\}']);
        $ending = ($redirect->keepQuery && $query === '' && !str_contains($target, '?') ? '{request.url.search}' : '')
            . ($fragment !== '' ? '#' . Urls::encode($fragment) : '');
        $rule = static fn(string $pathname, string $rest = ''): array => [
            'pattern' => array_filter([
                'hostname' => $base['host'] ?? '',
                'pathname' => $pathname,
                'search' => $literal($query),
            ], static fn(string $value): bool => $value !== ''),
            'destination' => ($isPrefix ? str_replace('*', $rest, $target) : $target) . $ending,
            'status' => $redirect->statusCode,
            'ignore-case' => true,
        ];
        $itself = $start === '' ? '/' : "$start{/}?";

        return match (true) {
            $isFolder => [$rule($itself), $rule("$start/*", '{matches.pathname.groups.0}')],
            $isPrefix => [$rule("$start*", '{matches.pathname.groups.0}')],
            default => [$rule($itself)],
        };
    }

    /**
     * Which column is what, when the first row says it.
     *
     * @param array<int, string> $row
     * @return array<string, int>|null
     */
    private static function columns(array $row): ?array
    {
        $columns = [];
        foreach ($row as $i => $heading) {
            $heading = (string)preg_replace('/[^a-z]+/', '', mb_strtolower($heading));
            foreach (self::HEADINGS as $name => $known) {
                if (in_array($heading, $known, true)) {
                    $columns[$name] ??= $i;
                }
            }
        }

        return isset($columns['source']) ? $columns : null;
    }

    /**
     * @param callable(string): string $cell
     */
    private function redirect(callable $cell, ?Site $site): Redirect
    {
        $isYes = static fn(string $text, bool $default): bool => $text === '' ? $default : in_array(mb_strtolower($text), ['1', 'yes', 'y', 'true', 'on', 'x'], true);
        $match = (string)preg_replace('/[^a-z]+/', '', mb_strtolower($cell('matchType')));
        ['source' => $source, 'target' => $target] = $match === self::RETOUR_PATTERN
            ? RetourPattern::convert($cell('source'), $cell('target'))
            : ['source' => $cell('source'), 'target' => $cell('target')];

        return new Redirect([
            'siteId' => $site?->id,
            'source' => $source,
            'target' => $target !== '' ? $target : null,
            'statusCode' => preg_match('/\d{3}/', $cell('statusCode'), $number) ? (int)$number[0] : 301,
            'matchType' => match (true) {
                str_starts_with($match, 'reg') => Redirect::REGEX,
                in_array($match, ['prefix', 'startswith', 'starts', 'wildcard'], true) => Redirect::PREFIX,
                default => Redirect::EXACT,
            },
            'enabled' => $isYes($cell('enabled'), true),
            'keepQuery' => $isYes($cell('keepQuery'), true),
            'early' => $isYes($cell('early'), false),
            'priority' => max(-999, min(999, (int)$cell('priority'))),
            'origin' => Redirect::IMPORTED,
        ]);
    }

    /**
     * The site a cell names, by its handle, ID, UID or name.
     *
     * @return array{bool, ?Site} Whether the cell makes sense, and the site; null for all of them
     */
    private static function site(string $text): array
    {
        if (in_array(mb_strtolower($text), ['*', '0', 'all', 'all sites'], true)) {
            return [true, null];
        }
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if (in_array(mb_strtolower($text), [mb_strtolower((string)$site->handle), (string)$site->id, $site->uid, mb_strtolower($site->getName())], true)) {
                return [true, $site];
            }
        }

        return [false, null];
    }

    private static function key(?int $siteId, string $matchType, string $hash): string
    {
        return "$siteId $matchType $hash";
    }

    /**
     * The rules there are for some addresses.
     *
     * @param string[] $hashes
     * @return array<string, array{id: int, leads: string}>
     */
    private function existing(array $hashes): array
    {
        $rules = [];
        foreach (array_chunk($hashes, self::CHUNK) as $chunk) {
            foreach ((new Query())->from(Table::REDIRECTS)->where(['sourceHash' => $chunk])->all() as $row) {
                $rules[self::key($row['siteId'] !== null ? (int)$row['siteId'] : null, (string)$row['matchType'], (string)$row['sourceHash'])] = ['id' => (int)$row['id'], 'leads' => self::leads($row)];
            }
        }

        return $rules;
    }

    /**
     * What a rule does, for telling whether two do the same.
     *
     * @param array<string, mixed> $row
     */
    private static function leads(array $row): string
    {
        return implode(' ', [(int)$row['statusCode'], (int)$row['priority'], (int)$row['enabled'], (int)$row['keepQuery'], (int)$row['early'], $row['target']]);
    }

    /**
     * Rules that lead back to their own address, through each other or through rules there are already.
     *
     * @param array<string, array{line: int, redirect: Redirect}> $found
     * @return array<string, string[]> The addresses on the way
     */
    private function circles(array $found): array
    {
        // Where each address leads: for one site, or for all.
        $next = [];
        $open = [];
        foreach ($found as ['redirect' => $redirect]) {
            if ($redirect->matchType === Redirect::EXACT && $redirect->enabled) {
                $next[$redirect->sourceHash()][$redirect->siteId ?? 0] = [$redirect->targetHash(), (string)$redirect->target];
                $open[] = $redirect->targetHash();
            }
        }
        for ($i = 0; $i < 10 && ($open = array_values(array_unique(array_filter($open, static fn(?string $hash): bool => $hash !== null && !isset($next[$hash]))))) !== []; $i++) {
            $further = [];
            foreach (array_chunk($open, self::CHUNK) as $chunk) {
                foreach ((new Query())->select(['siteId', 'sourceHash', 'target', 'targetHash'])->from(Table::REDIRECTS)->where(['sourceHash' => $chunk, 'matchType' => Redirect::EXACT, 'enabled' => true])->all() as $row) {
                    $next[$row['sourceHash']][(int)$row['siteId']] = [$row['targetHash'], (string)$row['target']];
                    $further[] = $row['targetHash'];
                }
            }
            $open = $further;
        }
        $circles = [];
        foreach ($found as $key => ['redirect' => $redirect]) {
            if ($redirect->matchType !== Redirect::EXACT || !$redirect->enabled) {
                continue;
            }
            $source = $redirect->sourceHash();
            $hash = $redirect->targetHash();
            $addresses = [$redirect->source, (string)$redirect->target];
            for ($i = 0; $i < 10 && $hash !== null; $i++) {
                $step = $next[$hash][$redirect->siteId ?? 0] ?? $next[$hash][0] ?? null;
                if ($step === null) {
                    break;
                }
                [$hash, $addresses[]] = $step;
                if ($hash === $source) {
                    $circles[$key] = $addresses;
                    // The others of this circle are fine without this one.
                    unset($next[$source][$redirect->siteId ?? 0]);
                    break;
                }
            }
        }

        return $circles;
    }

    /**
     * Keeps to the number of rules that are tried on every missing address, or that count on every page.
     *
     * @param array<string, array{line: int, redirect: Redirect}> $found
     * @param array<string, array{id: int, leads: string}> $existing
     * @param callable(int, string, string): void $problem
     */
    private function limit(array &$found, array $existing, callable $problem): void
    {
        $count = static fn(array $where): int => (int)(new Query())->from(Table::REDIRECTS)->where($where)->count();
        $patterns = Redirects::MAX_PATTERNS - $count(['matchType' => [Redirect::PREFIX, Redirect::REGEX]]);
        $early = Redirects::MAX_EARLY - $count(['early' => true]);
        foreach ($found as $key => ['line' => $line, 'redirect' => $redirect]) {
            $isNew = !isset($existing[$key]);
            if ($redirect->matchType !== Redirect::EXACT && $isNew && $patterns-- <= 0) {
                $problem($line, $redirect->source, Craft::t('quick-seo', 'There can be up to {number} redirects for several addresses.', ['number' => Redirects::MAX_PATTERNS]));
                unset($found[$key]);
            } elseif ($redirect->early && $early-- <= 0) {
                $problem($line, $redirect->source, Craft::t('quick-seo', 'Up to {number} redirects can replace a page.', ['number' => Redirects::MAX_EARLY]));
                unset($found[$key]);
            }
        }
    }

    /**
     * @param array<string, array{line: int, redirect: Redirect}> $found
     * @param array<string, array{id: int, leads: string}> $existing
     */
    private function store(array $found, array $existing): void
    {
        if ($found === []) {
            return;
        }
        $new = $covered = $early = [];
        foreach ($found as $key => ['redirect' => $redirect]) {
            $columns = Redirects::columns($redirect);
            if (isset($existing[$key])) {
                Db::update(Table::REDIRECTS, $columns, ['id' => $existing[$key]['id']]);
            } else {
                // An import can bring along how often a rule was used elsewhere.
                $new[] = $columns + ['hits' => $redirect->hits, 'lastHit' => $redirect->lastHit !== null ? Db::prepareDateForDb($redirect->lastHit) : null];
            }
            if ($redirect->enabled) {
                $covered[] = $redirect;
            }
            if ($redirect->early) {
                $early[] = $redirect;
            }
        }
        foreach (array_chunk($new, self::CHUNK) as $chunk) {
            Db::batchInsert(Table::REDIRECTS, array_keys($chunk[0]), array_map(array_values(...), $chunk));
        }
        Plugin::getInstance()->getRedirects()->afterChange($early);
        Plugin::getInstance()->getNotFound()->forgetCovered($covered);
        Plugin::getInstance()->getActivity()->log(Activity::REDIRECT, Activity::IMPORTED, Craft::t('quick-seo', '{number, plural, one{# redirect} other{# redirects}}', ['number' => count($found)]));
    }
}
