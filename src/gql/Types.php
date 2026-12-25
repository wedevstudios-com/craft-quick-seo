<?php

namespace wedevstudios\quickseo\gql;

use craft\gql\GqlEntityRegistry;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;

/**
 * The plugin's GraphQL types.
 */
final class Types
{
    /**
     * What an editor set in the SEO field.
     */
    public static function seoValue(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate('QuickSeoValue', static fn(): ObjectType => new ObjectType([
            'name' => 'QuickSeoValue',
            'description' => 'What an editor set in the SEO field. For what the page outputs, use `quickSeo`.',
            'fields' => self::valueFields(),
        ]));
    }

    public static function seoValueInput(): InputObjectType
    {
        return GqlEntityRegistry::getOrCreate('QuickSeoValueInput', static fn(): InputObjectType => new InputObjectType([
            'name' => 'QuickSeoValueInput',
            'description' => 'The SEO field’s value. It replaces the whole value: what is left out takes the defaults.',
            'fields' => self::valueFields(),
        ]));
    }

    /**
     * What visitors of an address without a page get.
     */
    public static function redirect(): ObjectType
    {
        return self::object('QuickSeoRedirect', 'Where visitors of an address should go.', [
            'statusCode' => Type::int(),
            'url' => Type::string(),
        ]);
    }

    /**
     * A file for the root of a host.
     */
    public static function file(): ObjectType
    {
        return self::object('QuickSeoFile', 'A file for the root of a host, such as robots.txt.', [
            'contentType' => Type::string(),
            'content' => Type::string(),
        ]);
    }

    /**
     * Who a site belongs to.
     */
    public static function identity(): ObjectType
    {
        return self::object('QuickSeoIdentity', 'Who a site belongs to.', [
            'type' => Type::string(),
            ...array_fill_keys(['name', 'alternateName', 'legalName', 'description', 'businessType', 'jobTitle', 'foundingDate', 'email', 'telephone', 'street', 'locality', 'region', 'postalCode', 'country', 'priceRange'], Type::string()),
            'latitude' => Type::float(),
            'longitude' => Type::float(),
            'logo' => self::image(),
            'openingHours' => Type::listOf(self::object('QuickSeoOpeningHours', 'When a business is open.', [
                'days' => Type::listOf(Type::string()),
                'opens' => Type::string(),
                'closes' => Type::string(),
            ])),
            'profiles' => Type::listOf(Type::string()),
        ]);
    }

    private static function image(): ObjectType
    {
        return self::object('QuickSeoImage', 'An image.', [
            'url' => Type::string(),
            'width' => Type::int(),
            'height' => Type::int(),
            'alt' => Type::string(),
        ]);
    }

    /**
     * What a page outputs.
     */
    public static function page(): ObjectType
    {
        return GqlEntityRegistry::getOrCreate('QuickSeoPage', static fn(): ObjectType => new ObjectType([
            'name' => 'QuickSeoPage',
            'description' => 'The search and social tags of a page.',
            'fields' => [
                'title' => ['type' => Type::string(), 'description' => 'The title.'],
                'description' => ['type' => Type::string(), 'description' => 'The description.'],
                'url' => ['type' => Type::string(), 'description' => 'The page’s URL.'],
                'canonical' => ['type' => Type::string(), 'description' => 'The URL search engines should use.'],
                'robots' => ['type' => Type::string(), 'description' => 'The content of the robots tag.'],
                'noindex' => ['type' => Type::boolean(), 'description' => 'Whether the page stays out of search results.'],
                'language' => ['type' => Type::string(), 'description' => 'The page’s language.'],
                'alternates' => ['type' => Type::listOf(self::object('QuickSeoAlternate', 'The page in another language.', [
                    'hreflang' => Type::string(),
                    'url' => Type::string(),
                ])), 'description' => 'The page in every language, this one included.'],
                'social' => ['type' => self::object('QuickSeoSocial', 'What social networks show.', [
                    'title' => Type::string(),
                    'description' => Type::string(),
                    'siteName' => Type::string(),
                    'image' => self::image(),
                ]), 'description' => 'What social networks show.'],
                'breadcrumbs' => ['type' => Type::listOf(self::object('QuickSeoBreadcrumb', 'A page on the way to this one.', [
                    'title' => Type::string(),
                    'url' => Type::string(),
                ])), 'description' => 'The way from the home page to this one, both included.'],
                'jsonLd' => ['type' => Type::string(), 'description' => 'The structured data, as JSON-LD for a script tag. It’s one of the `tags` too.'],
                'tags' => ['type' => Type::listOf(self::object('QuickSeoTag', 'A tag for the page’s head.', [
                    'tag' => Type::string(),
                    'attributes' => Type::listOf(self::object('QuickSeoTagAttribute', 'An attribute of a tag.', [
                        'name' => Type::string(),
                        'value' => Type::string(),
                    ])),
                    'content' => Type::string(),
                ])), 'description' => 'Every tag for the page’s head, in order.'],
                'html' => ['type' => Type::string(), 'description' => 'The same tags as HTML.'],
            ],
        ]));
    }

    /**
     * @param array<string, Type> $fields
     */
    private static function object(string $name, string $description, array $fields): ObjectType
    {
        return GqlEntityRegistry::getOrCreate($name, static fn(): ObjectType => new ObjectType([
            'name' => $name,
            'description' => $description,
            'fields' => $fields,
        ]));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function valueFields(): array
    {
        return [
            'title' => ['type' => Type::string(), 'description' => 'The whole title for search results.'],
            'description' => ['type' => Type::string(), 'description' => 'The description for search results.'],
            'keywords' => ['type' => Type::listOf(Type::string()), 'description' => 'Focus keywords.'],
            'socialTitle' => ['type' => Type::string(), 'description' => 'The title on social media.'],
            'socialDescription' => ['type' => Type::string(), 'description' => 'The description on social media.'],
            'socialImage' => ['type' => Type::int(), 'description' => 'The ID of the image asset for social media.'],
            'breadcrumbTitle' => ['type' => Type::string(), 'description' => 'The title in breadcrumbs.'],
            'schemaType' => ['type' => Type::string(), 'description' => 'The structured data type.'],
            'canonical' => ['type' => Type::string(), 'description' => 'The URL of the original when the page is a copy.'],
            'noindex' => ['type' => Type::boolean(), 'description' => 'Whether the page stays out of search results; null takes the default.'],
            'nofollow' => ['type' => Type::boolean(), 'description' => 'Whether search engines shouldn’t follow its links; null takes the default.'],
            'noimageindex' => ['type' => Type::boolean(), 'description' => 'Whether its images stay out of image search; null takes the default.'],
            'nosnippet' => ['type' => Type::boolean(), 'description' => 'Whether no text is shown in search results; null takes the default.'],
            'sitemap' => ['type' => Type::boolean(), 'description' => 'Whether the page is in the sitemap; null takes the default.'],
            'customSchema' => ['type' => Type::string(), 'description' => 'Extra JSON-LD.'],
        ];
    }
}
