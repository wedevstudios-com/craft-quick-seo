<?php

namespace wedevstudios\quickseo\import;

use Craft;
use craft\db\Query;
use craft\helpers\App;
use craft\models\Site;
use DateTime;
use DateTimeZone;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\Plugin;

/**
 * Brings over Retour's redirects, with how often each was used, and the missing addresses it has counted. It reads
 * Retour's tables, so Retour doesn't have to be on, and changes nothing in them.
 */
final class Retour extends Importer
{
    public const REDIRECTS = 'redirects';
    public const MISSING = 'missing';

    private const CHUNK = 500;

    /** What Retour gives a redirect when nobody says anything. */
    private const PRIORITY = 5;

    /** @var array{exact: array<string, true>, patterns: Redirect[]}|null The rules an import would add, by site and address */
    private ?array $planned = null;

    /** @var array<int, true> Patterns that may lead somewhere else than with Retour */
    private array $unsure = [];

    public static function label(): string
    {
        return 'Retour';
    }

    public static function isThere(): bool
    {
        return self::hasTable('retour_static_redirects') && self::hasTable('retour_stats')
            && ((new Query())->from('{{%retour_static_redirects}}')->exists() || (new Query())->from('{{%retour_stats}}')->exists());
    }

    public static function parts(): array
    {
        return [
            self::REDIRECTS => Craft::t('quick-seo', 'Redirects'),
            self::MISSING => Craft::t('quick-seo', 'Missing addresses'),
        ];
    }

    public function step(string $part, int $cursor): ?int
    {
        if ($cursor === 0) {
            $this->report->expect($part, (int)(new Query())->from($part === self::REDIRECTS ? '{{%retour_static_redirects}}' : '{{%retour_stats}}')->count());
        }

        return $part === self::REDIRECTS ? $this->redirects($cursor) : $this->missing($cursor);
    }

    private function redirects(int $after): ?int
    {
        $rows = self::rules()->where(['>', 'id', $after])->limit(self::CHUNK)->all();
        $redirects = [];
        foreach ($rows as $row) {
            $redirect = $this->redirect($row);
            if (is_string($redirect)) {
                $this->report->count(self::REDIRECTS, Report::LEFT);
                $this->report->note(self::REDIRECTS, $redirect, (string)$row['redirectSrcUrl']);
            } else {
                $redirects[(int)$row['id']] = $redirect;
                if (isset($this->unsure[(int)$row['id']])) {
                    $this->report->note(self::REDIRECTS, Craft::t('quick-seo', 'This pattern may lead somewhere else than with Retour. Try it under “Test an address”.'), (string)$row['redirectSrcUrl']);
                }
            }
        }
        $result = Plugin::getInstance()->getRedirectFiles()->take($redirects, $this->isReplacing, null, $this->isDryRun);
        foreach ($result['outcomes'] as $outcome) {
            $this->report->count(self::REDIRECTS, $outcome);
        }
        $lines = array_column($rows, 'redirectSrcUrl', 'id');
        foreach ($result['problems'] as $problem) {
            $this->report->count(self::REDIRECTS, Report::LEFT);
            // Rules have no lines here, so another one for the same address is told by what it's for.
            $message = str_replace(array_map(static fn(int|string $id): string => Craft::t('quick-seo', 'Line {line} is for the same address.', ['line' => $id]), array_keys($lines)), Craft::t('quick-seo', 'There’s another redirect for the same address.'), $problem['message']);
            $this->report->note(self::REDIRECTS, $message, (string)$lines[$problem['line']]);
        }

        return count($rows) === self::CHUNK ? (int)end($rows)['id'] : null;
    }

    /**
     * @return Query<array-key, array<string, mixed>>
     */
    private static function rules(): Query
    {
        return (new Query())
            ->select(['id', 'siteId', 'enabled', 'redirectSrcUrl', 'redirectSrcMatch', 'redirectMatchType', 'redirectDestUrl', 'redirectHttpCode', 'priority', 'hitCount', 'hitLastTime', 'associatedElementId'])
            ->from('{{%retour_static_redirects}}')
            ->orderBy(['id' => SORT_ASC]);
    }

    /**
     * @param array<string, mixed> $row
     * @return Redirect|string The rule, or why there can't be one
     */
    private function redirect(array $row): Redirect|string
    {
        $isPattern = $row['redirectMatchType'] === 'regexmatch';
        $source = (string)$row['redirectSrcUrl'];
        if ($row['siteId'] !== null && Craft::$app->getSites()->getSiteById((int)$row['siteId'], true) === null) {
            return Craft::t('quick-seo', 'It’s for a site that doesn’t exist any more.');
        }
        if ($isPattern && $row['redirectSrcMatch'] === 'fullurl') {
            return Craft::t('quick-seo', 'It’s a pattern for whole URLs. Quick SEO’s patterns are for what comes after the domain.');
        }
        $siteId = $row['siteId'] !== null ? (int)$row['siteId'] : null;
        $target = $this->target((string)$row['redirectDestUrl'], $isPattern, $siteId);
        ['siteId' => $siteId, 'source' => $source, 'target' => $target] = self::inSite($siteId, $source, $target);
        $status = (int)$row['redirectHttpCode'];
        // One that leads to an element always leads to that one.
        if ($isPattern && (int)$row['associatedElementId'] === 0 && !in_array($status, Redirect::GONE, true)) {
            ['source' => $source, 'target' => $target, 'isSure' => $isSure] = RetourPattern::convert($source, $target);
            if (!$isSure) {
                $this->unsure[(int)$row['id']] = true;
            }
        }

        return new Redirect([
            'siteId' => $siteId,
            'matchType' => $isPattern ? Redirect::REGEX : Redirect::EXACT,
            'source' => $source,
            'target' => in_array($status, Redirect::GONE, true) ? null : $target,
            'statusCode' => $status === 303 ? 302 : $status,
            'enabled' => (bool)$row['enabled'],
            // With Retour the lowest number comes first, here the highest. The usual one becomes the usual one.
            'priority' => $isPattern ? self::PRIORITY - (int)$row['priority'] : 0,
            'origin' => Redirect::IMPORTED,
            'hits' => max(0, (int)$row['hitCount']),
            'lastHit' => self::date($row['hitLastTime']),
        ]);
    }

    /**
     * Retour also takes an environment variable or a link to an element, such as “{entry:12:url}”.
     */
    private function target(string $target, bool $isPattern, ?int $siteId): string
    {
        if (preg_match('/^\$\w+/', $target)) {
            $value = (string)App::parseEnv($target);

            // Any other variable may be a secret, and where a redirect leads is public.
            return preg_match('~^(https?:/)?/~i', $value) ? $value : '';
        }

        return !$isPattern && preg_match('/^\{[\w\\\\]+:[^{}]+:url\b[^{}]*\}/', $target) ? Craft::$app->getElements()->parseRefs($target, $siteId) : $target;
    }

    /**
     * Retour's addresses start at the domain, ours at the site: “/de/shop” is “/shop” of the site at “/de”.
     *
     * @return array{siteId: ?int, source: string, target: string}
     */
    private static function inSite(?int $siteId, string $source, string $target): array
    {
        $sites = Craft::$app->getSites()->getAllSites(true);
        $found = [];
        foreach ($siteId !== null ? array_filter($sites, static fn(Site $site): bool => (int)$site->id === $siteId) : $sites as $site) {
            $rest = self::after(self::folder($site), $source);
            if ($rest !== null) {
                $found[strlen(self::folder($site))][(int)$site->id] = $rest;
            }
        }
        if ($found !== []) {
            // The longest folder is the closest. Sites on several domains can have the same one.
            $closest = $found[max(array_keys($found))];
            $source = reset($closest);
            $siteId ??= count($closest) === 1 ? array_key_first($closest) : null;
        }
        $site = $siteId !== null ? Craft::$app->getSites()->getSiteById($siteId, true) : null;

        return ['siteId' => $siteId, 'source' => $source, 'target' => $site !== null ? self::after(self::folder($site), $target) ?? $target : $target];
    }

    /**
     * The folder a site is in, such as “/de”. Empty for one at the start of its domain.
     */
    private static function folder(Site $site): string
    {
        return $site->hasUrls ? rtrim((string)parse_url(Urls::absolute((string)$site->getBaseUrl(), $site->id), PHP_URL_PATH), '/') : '';
    }

    /**
     * What an address or a pattern has after a folder; null when it isn't in there.
     */
    private static function after(string $folder, string $address): ?string
    {
        if ($folder === '' || !preg_match('~^(\^?)' . str_replace('/', '\\\\?/', preg_quote($folder, '~')) . '(?=\\\\?/|[?#$]|$)(.*)$~s', $address, $parts)) {
            return null;
        }

        return $parts[1] . (preg_match('~^\\\\?/~', $parts[2]) ? '' : '/') . $parts[2];
    }

    /**
     * The addresses that were asked for most come first, since there isn't room for any number of them.
     */
    private function missing(int $offset): ?int
    {
        $rows = (new Query())
            ->select(['id', 'siteId', 'redirectSrcUrl', 'referrerUrl', 'hitCount', 'hitLastTime', 'handledByRetour'])
            ->from('{{%retour_stats}}')
            ->orderBy(['hitCount' => SORT_DESC, 'id' => SORT_ASC])
            ->offset($offset)
            ->limit(self::CHUNK)
            ->all();
        $log = Plugin::getInstance()->getNotFound();
        $room = $log->room() - ($this->isDryRun ? $this->report->counts(self::MISSING)[Report::NEW] : 0);
        $seen = [];
        foreach ($rows as $row) {
            $address = (string)$row['redirectSrcUrl'];
            $site = Craft::$app->getSites()->getSiteById((int)$row['siteId'], true) ?? Craft::$app->getSites()->getPrimarySite();
            // Retour has counted whole addresses, with the folder of their site.
            $typed = Addresses::typed(self::after(self::folder($site), $address) ?? $address, $site);
            $site = $typed['site'] ?? $site;
            $path = $typed['path'] ?? null;
            $isNew = null;
            $reason = null;
            if ($row['handledByRetour'] || ($path !== null && (Plugin::getInstance()->getRedirects()->resolve($site, $path) !== null || $this->isPlanned($site, $path)))) {
                $reason = Craft::t('quick-seo', 'A redirect takes care of it.');
            } elseif ($path !== null && PublicPages::find($path, $site) !== null) {
                $reason = Craft::t('quick-seo', 'There’s a page now.');
            } elseif ($path !== null && isset($seen["$site->id " . Addresses::hash($path)])) {
                $reason = Craft::t('quick-seo', 'It’s on the list twice.');
            } elseif ($room <= 0) {
                $reason = Craft::t('quick-seo', 'The list is full. The addresses that are asked for most are on it.');
            } else {
                $isNew = $path !== null ? $log->add($site, $path, (int)$row['hitCount'], self::date($row['hitLastTime']), (string)$row['referrerUrl'], $this->isDryRun) : null;
                $reason = $isNew === null ? Craft::t('quick-seo', 'Only scanners and bots ask for it.') : null;
            }
            $this->report->count(self::MISSING, match ($isNew) {
                true => Report::NEW,
                false => Report::SAME,
                null => Report::LEFT,
            });
            if ($reason !== null) {
                $this->report->note(self::MISSING, $reason, $address);
            } else {
                $seen["$site->id " . Addresses::hash((string)$path)] = true;
            }
            $room -= (int)($isNew === true);
        }

        return count($rows) === self::CHUNK ? $offset + self::CHUNK : null;
    }

    /**
     * Whether an import would add a rule for an address. By the time an import gets to the addresses it has, but a
     * check adds nothing.
     */
    private function isPlanned(Site $site, string $path): bool
    {
        if (!$this->isDryRun) {
            return false;
        }
        if ($this->planned === null) {
            $this->planned = ['exact' => [], 'patterns' => []];
            foreach (self::rules()->where(['enabled' => true])->each() as $row) {
                $redirect = $this->redirect($row);
                if (is_string($redirect)) {
                    continue;
                }
                $redirect->tidy();
                if ($redirect->hasErrors() || !$redirect->validate(null, false)) {
                    continue;
                }
                if ($redirect->matchType === Redirect::EXACT) {
                    $this->planned['exact']["$redirect->siteId " . $redirect->sourceHash()] = true;
                } else {
                    $this->planned['patterns'][] = $redirect;
                }
            }
        }
        $hash = Addresses::hash($path);

        return isset($this->planned['exact']["$site->id $hash"]) || isset($this->planned['exact'][" $hash"])
            || array_filter($this->planned['patterns'], static fn(Redirect $redirect): bool => ($redirect->siteId === null || $redirect->siteId === (int)$site->id) && $redirect->covers($path)) !== [];
    }

    private static function date(mixed $date): ?DateTime
    {
        return is_string($date) && $date !== '' ? new DateTime($date, new DateTimeZone('UTC')) : null;
    }
}
