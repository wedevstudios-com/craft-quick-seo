<?php

namespace wedevstudios\quickseo\compat\craft6;

use CraftCms\Cms\Gql\Settings;
use Illuminate\Support\Facades\Route;

/**
 * Where Craft 6 has its GraphQL API.
 */
final class Graphql
{
    /**
     * Null when it's turned off, or something else is at its address.
     */
    public static function url(): ?string
    {
        $settings = app(Settings::class);

        return $settings->enabled && Route::has('craft.graphql.api') ? $settings->url() : null;
    }
}
