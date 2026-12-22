<?php

namespace wedevstudios\quickseo\compat\craft6;

use CraftCms\Cms\Mcp\CapabilityRegistry;

/**
 * Craft 6 only: adds capability classes to Craft's MCP server.
 */
final class Mcp
{
    /**
     * @param class-string $class
     */
    public static function register(string $class): void
    {
        app(CapabilityRegistry::class)->register($class);
    }
}
