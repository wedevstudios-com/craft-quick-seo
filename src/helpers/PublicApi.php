<?php

namespace wedevstudios\quickseo\helpers;

use Craft;
use craft\helpers\UrlHelper;
use craft\models\Site;

/**
 * The GraphQL API, when anyone may use it.
 */
final class PublicApi
{
    private const ROUTE = 'graphql/api';

    /**
     * Its address; null when there's none, or it needs a token.
     */
    public static function url(Site $site): ?string
    {
        $url = Compat::isCraft6() ? \wedevstudios\quickseo\compat\craft6\Graphql::url() : self::craft5Url($site);

        return $url !== null && self::isOpen() ? $url : null;
    }

    /**
     * An API catalogue as RFC 9727 has it: a set of links in JSON.
     *
     * @return array<string, mixed>|null
     */
    public static function catalog(Site $site): ?array
    {
        $api = self::url($site);

        return $api !== null ? ['linkset' => [
            ['anchor' => self::catalogUrl($site), 'item' => [['href' => $api, 'title' => 'GraphQL API']]],
        ]] : null;
    }

    public static function catalogUrl(Site $site): string
    {
        return Hosts::root($site) . '.well-known/api-catalog';
    }

    /**
     * Whether the public schema has something in it and is in use.
     */
    private static function isOpen(): bool
    {
        $gql = Craft::$app->getGql();
        // Craft makes a public schema when it's asked for one and there is none, which a visit shouldn't do.
        $public = array_filter($gql->getSchemas(), static fn(object $schema): bool => $schema->isPublic && array_filter((array)$schema->scope) !== []);

        return $public !== [] && ($gql->getPublicToken()?->getIsValid() ?? false);
    }

    /**
     * In Craft 5, developers give the API an address in `config/routes.php`. It also works as an action.
     */
    private static function craft5Url(Site $site): ?string
    {
        $config = Craft::$app->getConfig()->getGeneral();
        if (!$config->enableGql) {
            return null;
        }
        foreach (Craft::$app->getRoutes()->getConfigFileRoutes() as $pattern => $route) {
            $pattern = (string)(is_array($route) ? $route['pattern'] ?? $pattern : $pattern);
            $path = (string)preg_replace('/^([A-Z]+,)*[A-Z]+\s+/', '', $pattern);
            if (trim((string)(is_array($route) ? $route['route'] ?? '' : $route), '/') === self::ROUTE && preg_match('#^[\w./-]+$#', $path)) {
                return Urls::absolute(UrlHelper::siteUrl($path, null, null, $site->id), (int)$site->id);
            }
        }

        return Urls::absolute(UrlHelper::siteUrl("$config->actionTrigger/" . self::ROUTE, null, null, $site->id), (int)$site->id);
    }
}
