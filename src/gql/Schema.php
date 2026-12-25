<?php

namespace wedevstudios\quickseo\gql;

use Craft;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\elements\Category;
use craft\elements\Entry;
use craft\events\DefineGqlTypeFieldsEvent;
use craft\events\RegisterGqlQueriesEvent;
use craft\events\RegisterGqlSchemaComponentsEvent;
use craft\gql\TypeManager;
use craft\helpers\ElementHelper;
use craft\helpers\Gql as GqlHelper;
use craft\models\Site;
use craft\services\Gql;
use DateTime;
use GraphQL\Type\Definition\Type;
use wedevstudios\quickseo\helpers\ClassEvents;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\Caches;

/**
 * GraphQL for headless front ends: a `quickSeo` field on every element that has pages, a `quickSeo` query by URI, and
 * queries for redirects, for files such as the sitemaps, and for a site's identity. All need “Query for SEO” in the
 * schema, and a page is only shown when the schema may read its element too.
 */
final class Schema
{
    public const COMPONENT = 'quickSeo';

    /** The GraphQL types of elements that can have pages. */
    private const TYPES = ['EntryInterface', 'CategoryInterface', 'ProductInterface'];

    public static function register(): void
    {
        ClassEvents::on(Gql::class, Gql::EVENT_REGISTER_GQL_SCHEMA_COMPONENTS, static function(RegisterGqlSchemaComponentsEvent $event): void {
            $event->queries[Craft::t('quick-seo', 'Quick SEO')] = [
                self::COMPONENT . ':read' => [
                    'label' => Craft::t('quick-seo', 'Query for SEO'),
                    'info' => Craft::t('quick-seo', 'The tags of pages this schema can read anyway.'),
                ],
            ];
        });
        ClassEvents::on(Gql::class, Gql::EVENT_REGISTER_GQL_QUERIES, static function(RegisterGqlQueriesEvent $event): void {
            if (GqlHelper::canSchema(self::COMPONENT)) {
                $event->queries['quickSeo'] = self::query();
                $event->queries['quickSeoRedirect'] = self::redirectQuery();
                $event->queries['quickSeoFile'] = self::fileQuery();
                $event->queries['quickSeoIdentity'] = self::identityQuery();
            }
        });
        ClassEvents::on(TypeManager::class, TypeManager::EVENT_DEFINE_GQL_TYPE_FIELDS, static function(DefineGqlTypeFieldsEvent $event): void {
            if (in_array($event->typeName, self::TYPES, true) && GqlHelper::canSchema(self::COMPONENT)) {
                $event->fields['quickSeo'] = [
                    'name' => 'quickSeo',
                    'type' => Types::page(),
                    'description' => 'The search and social tags of the element’s page. Null when it has none.',
                    'resolve' => static fn(ElementInterface $element): ?array => $element->uri !== null && self::canShow($element) ? self::data($element) : null,
                    'complexity' => static fn(int $children): int => $children + 10,
                ];
            }
        });
    }

    /**
     * Whether the schema may see an element that Craft hands out. Craft lets every schema have entries in the fields
     * of drafts and of pages that are switched off, even one that may see neither.
     */
    private static function canShow(ElementInterface $element): bool
    {
        if (PublicPages::isLive($element)) {
            return true;
        }
        foreach (PublicPages::chain($element) as $part) {
            if ($part?->previewing) {
                return true;
            }
        }

        return ElementHelper::isDraftOrRevision($element)
            ? GqlHelper::canQueryDrafts() || GqlHelper::canQueryRevisions()
            : GqlHelper::canQueryInactiveElements();
    }

    /**
     * @return array<string, mixed>
     */
    private static function query(): array
    {
        return [
            'type' => Types::page(),
            'args' => [
                'uri' => ['type' => Type::nonNull(Type::string()), 'description' => 'The page’s URI, without the site’s base path. An empty text is the home page.'],
                'site' => self::siteArgument(),
                'page' => ['type' => Type::int(), 'description' => 'The page of a paginated list.'],
            ],
            'resolve' => static function(mixed $root, array $arguments): ?array {
                $site = self::site($arguments);
                if ($site === null) {
                    return null;
                }
                $element = PublicPages::find((string)$arguments['uri'], $site);

                return $element !== null && self::canRead($element) ? self::data($element, (int)($arguments['page'] ?? 1)) : null;
            },
            'description' => 'The search and social tags of a public page. Null when there’s no such page.',
        ];
    }

    /**
     * Front ends ask this for addresses they have no page for.
     *
     * @return array<string, mixed>
     */
    private static function redirectQuery(): array
    {
        return [
            'type' => Types::redirect(),
            'args' => [
                'uri' => ['type' => Type::nonNull(Type::string()), 'description' => 'The address that was asked for, without the site’s base path. It can have a query string.'],
                'site' => self::siteArgument(),
            ],
            'resolve' => static function(mixed $root, array $arguments): ?array {
                $site = self::site($arguments);
                if ($site === null) {
                    return null;
                }
                [$path, $query] = explode('?', (string)$arguments['uri'], 2) + [1 => ''];
                $answer = Plugin::getInstance()->getRedirects()->resolve($site, rawurldecode($path), $query);

                return $answer !== null ? ['statusCode' => $answer['status'], 'url' => $answer['url']] : null;
            },
            'description' => 'Where visitors of an address without a page should go. Null when there’s no redirect.',
        ];
    }

    /**
     * For front ends on a host of their own, which have to answer for these files themselves.
     *
     * @return array<string, mixed>
     */
    private static function fileQuery(): array
    {
        return [
            'type' => Types::file(),
            'args' => [
                'name' => ['type' => Type::nonNull(Type::string()), 'description' => 'The file’s name: `robots.txt`, `llms.txt`, `ads.txt`, `security.txt`, `sitemap.xml`, or one that the sitemap lists.'],
                'site' => self::siteArgument(),
            ],
            'resolve' => static function(mixed $root, array $arguments): ?array {
                $site = self::site($arguments);
                $file = $site !== null ? Plugin::getInstance()->getRootFiles()->get($site, (string)$arguments['name']) : null;
                if ($file === null) {
                    // It may be there later.
                    Compat::dependOn([Caches::TAG], new DateTime('+5 minutes'));

                    return null;
                }
                Plugin::getInstance()->getSitemaps()->dependOn($site);

                return ['contentType' => "$file[type]; charset=utf-8", 'content' => $file['text']];
            },
            'description' => 'A file for the root of the site’s host. Null when there’s none by that name.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function identityQuery(): array
    {
        return [
            'type' => Types::identity(),
            'args' => ['site' => self::siteArgument()],
            'resolve' => static function(mixed $root, array $arguments): ?array {
                $site = self::site($arguments);
                if ($site === null) {
                    return null;
                }
                Compat::dependOn([Caches::TAG]);
                $identity = Plugin::getInstance()->getIdentities()->shown((int)$site->id);
                $pages = Plugin::getInstance()->getPages();
                $logo = $identity->logo !== null ? $pages->asset($identity->logo, (int)$site->id) : null;

                return ['logo' => $logo !== null ? $pages->picture($logo, (int)$site->id, ['mode' => 'fit', 'width' => 1200, 'height' => 1200]) : null] + get_object_vars($identity);
            },
            'description' => 'Who a site belongs to, as set in the control panel.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function siteArgument(): array
    {
        return ['type' => Type::string(), 'description' => 'The site’s handle. Defaults to the site of the request.'];
    }

    /**
     * The site a query is about, when the schema may read it.
     *
     * @param array<string, mixed> $arguments
     */
    private static function site(array $arguments): ?Site
    {
        $sites = Craft::$app->getSites();
        $site = isset($arguments['site']) ? $sites->getSiteByHandle((string)$arguments['site']) : $sites->getCurrentSite();

        return $site !== null && GqlHelper::canSchema("sites.$site->uid") ? $site : null;
    }

    /**
     * Whether the current schema may read an element.
     */
    private static function canRead(ElementInterface $element): bool
    {
        $component = match (true) {
            $element instanceof Entry && $element->getSection() !== null => "sections.{$element->getSection()->uid}",
            $element instanceof NestedElementInterface && $element->getField() !== null => "nestedentryfields.{$element->getField()->uid}",
            $element instanceof Category => "categorygroups.{$element->getGroup()->uid}",
            is_a($element, 'craft\commerce\elements\Product') => "productTypes.{$element->getType()->uid}",
            default => null,
        };

        return $component !== null && GqlHelper::canSchema($component);
    }

    /**
     * @return array<string, mixed>
     */
    private static function data(ElementInterface $element, int $page = 1): array
    {
        $plugin = Plugin::getInstance();

        return $plugin->getHead()->data($plugin->getPages()->forElement($element, max(1, $page)));
    }
}
