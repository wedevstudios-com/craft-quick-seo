<?php

namespace wedevstudios\quickseo\compat\craft5;

use craft\events\RegisterComponentTypesEvent;
use craft\services\Mcp as McpService;
use wedevstudios\quickseo\helpers\ClassEvents;

/**
 * Craft 5 only: adds capability classes to Craft's MCP server (Craft 5.12 and later).
 */
final class Mcp
{
    /**
     * @param class-string $class
     */
    public static function register(string $class): void
    {
        if (!class_exists(McpService::class)) {
            return;
        }
        ClassEvents::on(McpService::class, McpService::EVENT_REGISTER_CAPABILITY_TYPES, static function(RegisterComponentTypesEvent $event) use ($class): void {
            $event->types[] = $class;
        });
    }
}
