<?php

namespace wedevstudios\quickseo\compat\craft6;

use CraftCms\Cms\Activity\ActivityEventRecorder;
use CraftCms\Cms\Mcp\Settings;
use Illuminate\Support\Facades\Context;

/**
 * AI assistants that work with Craft 6.
 */
final class Assistant
{
    /**
     * The address of Craft's MCP server, if it's on.
     */
    public static function serverUrl(): ?string
    {
        $settings = app(Settings::class);

        return $settings->enabled ? $settings->url($settings->route) : null;
    }

    /**
     * Whether an assistant is doing this: Craft says so for its own activity log.
     *
     * @return string|null `MCP`, or `AI assistant` for the one in the control panel
     */
    public static function origin(): ?string
    {
        $origin = Context::getHidden(ActivityEventRecorder::ContextOrigin);

        return is_string($origin) && $origin !== '' ? $origin : null;
    }
}
