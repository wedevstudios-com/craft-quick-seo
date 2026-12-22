<?php

namespace wedevstudios\quickseo\helpers;

use Craft;
use craft\models\Site;

/**
 * Sites that share a host. Search engines look for robots.txt and other files at the root of a host, so those
 * are for all its sites together.
 */
final class Hosts
{
    /**
     * The enabled sites on the same host as a site, those nearest to its root first.
     *
     * @return Site[]
     */
    public static function sites(Site $site): array
    {
        $host = self::name($site);
        $sites = array_filter(
            Craft::$app->getSites()->getAllSites(),
            static fn(Site $other): bool => $other->hasUrls && $other->getEnabled() && self::name($other) === $host,
        );
        usort($sites, static fn(Site $a, Site $b): int => [strlen(self::path($a)), $a->sortOrder] <=> [strlen(self::path($b)), $b->sortOrder]);

        return $sites;
    }

    /**
     * The site that a host's files are set up on: the one at its root, or the nearest to it.
     */
    public static function main(Site $site): Site
    {
        return self::sites($site)[0] ?? $site;
    }

    /**
     * One site for every host, for choosing between them.
     *
     * @return Site[]
     */
    public static function all(): array
    {
        $mains = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if ($site->hasUrls && $site->getEnabled()) {
                $mains[self::name($site)] ??= self::main($site);
            }
        }

        return array_values($mains);
    }

    /**
     * Where the files of a site's host are: the folder all its sites are in, with a slash at the end.
     */
    public static function root(Site $site): string
    {
        $main = self::main($site);
        $base = parse_url(Urls::absolute((string)$main->getBaseUrl(), $main->id)) ?: [];
        $shared = null;
        foreach (self::sites($site) as $other) {
            $folders = explode('/', trim(self::path($other), '/'));
            $shared = $shared === null ? $folders : self::shared($shared, $folders);
        }
        $path = implode('/', array_filter($shared ?? [], static fn(string $folder): bool => $folder !== ''));

        return ($base['scheme'] ?? 'https') . '://' . self::name($main) . '/' . ($path !== '' ? "$path/" : '');
    }

    /**
     * Whether a site's address says which host it is on. An address made from the request, as `@web` is, doesn't
     * in the console.
     */
    public static function isKnown(Site $site): bool
    {
        return self::name($site) !== '';
    }

    /**
     * A site's host, with its port when it isn't the usual one.
     */
    public static function name(Site $site): string
    {
        $parts = parse_url(Urls::absolute((string)$site->getBaseUrl(), $site->id)) ?: [];

        return strtolower($parts['host'] ?? '') . (isset($parts['port']) ? ":{$parts['port']}" : '');
    }

    private static function path(Site $site): string
    {
        return rtrim((string)parse_url(Urls::absolute((string)$site->getBaseUrl(), $site->id), PHP_URL_PATH), '/') . '/';
    }

    /**
     * @param string[] $a
     * @param string[] $b
     * @return string[]
     */
    private static function shared(array $a, array $b): array
    {
        $shared = [];
        foreach ($a as $i => $folder) {
            if (($b[$i] ?? null) !== $folder) {
                break;
            }
            $shared[] = $folder;
        }

        return $shared;
    }
}
