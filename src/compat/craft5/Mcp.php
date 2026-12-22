<?php

namespace wedevstudios\quickseo\compat\craft5;

use Craft;
use craft\console\controllers\McpController as ConsoleMcpController;
use craft\controllers\McpController;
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

    /**
     * The address of Craft's MCP server, if it's on.
     */
    public static function url(): ?string
    {
        $mcp = Craft::$app->get('mcp', false);
        if (!$mcp instanceof McpService) {
            return null;
        }
        $settings = $mcp->getSettings();

        return $settings->enabled ? $settings->url($settings->route) : null;
    }

    /**
     * Whether an AI assistant is doing this through Craft's MCP server.
     */
    public static function isActing(): bool
    {
        return Craft::$app->controller instanceof McpController || Craft::$app->controller instanceof ConsoleMcpController;
    }
}
