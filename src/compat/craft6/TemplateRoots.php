<?php

namespace wedevstudios\quickseo\compat\craft6;

use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateRoots as CraftTemplateRoots;

/**
 * Craft 6 only: makes a folder of templates available under a name in both template modes.
 */
final class TemplateRoots
{
    public static function register(string $name, string $path): void
    {
        $roots = app(CraftTemplateRoots::class);
        $roots->register(TemplateMode::Site, $name, $path);
        $roots->register(TemplateMode::Cp, $name, $path);
    }
}
