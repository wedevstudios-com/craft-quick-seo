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
