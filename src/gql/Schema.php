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
use craft\helpers\Gql as GqlHelper;
use craft\services\Gql;
use GraphQL\Type\Definition\Type;
use wedevstudios\quickseo\helpers\ClassEvents;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\Plugin;

/**
 * GraphQL for headless front ends: a `quickSeo` field on every element that has pages, and a `quickSeo` query
 * by URI. Both need “Query for SEO” in the schema, and a page is only shown when the schema may read its
 * element too.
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
            }
        });
        ClassEvents::on(TypeManager::class, TypeManager::EVENT_DEFINE_GQL_TYPE_FIELDS, static function(DefineGqlTypeFieldsEvent $event): void {
            if (in_array($event->typeName, self::TYPES, true) && GqlHelper::canSchema(self::COMPONENT)) {
                $event->fields['quickSeo'] = [
                    'name' => 'quickSeo',
                    'type' => Types::page(),
                    'description' => 'The search and social tags of the element’s page. Null when it has none.',
                    'resolve' => static fn(ElementInterface $element): ?array => $element->uri !== null ? self::data($element) : null,
                    'complexity' => static fn(int $children): int => $children + 10,
                ];
            }
        });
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
                'site' => ['type' => Type::string(), 'description' => 'The site’s handle. Defaults to the site of the request.'],
                'page' => ['type' => Type::int(), 'description' => 'The page of a paginated list.'],
            ],
            'resolve' => static function(mixed $root, array $arguments): ?array {
                $sites = Craft::$app->getSites();
                $site = isset($arguments['site']) ? $sites->getSiteByHandle((string)$arguments['site']) : $sites->getCurrentSite();
                if ($site === null || !GqlHelper::canSchema("sites.$site->uid")) {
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
                'site' => ['type' => Type::string(), 'description' => 'The site’s handle. Defaults to the site of the request.'],
            ],
            'resolve' => static function(mixed $root, array $arguments): ?array {
                $sites = Craft::$app->getSites();
                $site = isset($arguments['site']) ? $sites->getSiteByHandle((string)$arguments['site']) : $sites->getCurrentSite();
                if ($site === null || !GqlHelper::canSchema("sites.$site->uid")) {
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
