<?php

namespace wedevstudios\quickseo\compat\craft6;

use CraftCms\Cms\Support\Facades\ResponseHeaders;

/**
 * Headers of the response Craft 6 is about to send.
 */
final class Headers
{
    public static function set(string $name, string $value): void
    {
        ResponseHeaders::set($name, $value);
    }
}
