<?php

namespace wedevstudios\quickseo\compat\craft5;

use craft\events\RegisterTemplateRootsEvent;
use craft\web\View;
use wedevstudios\quickseo\helpers\ClassEvents;

/**
 * Craft 5 only: makes a folder of templates available under a name in both template modes.
 */
final class TemplateRoots
{
    public static function register(string $name, string $path): void
    {
        foreach ([View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS, View::EVENT_REGISTER_CP_TEMPLATE_ROOTS] as $event) {
            ClassEvents::on(View::class, $event, static function(RegisterTemplateRootsEvent $event) use ($name, $path): void {
                $event->roots[$name] = $path;
            });
        }
    }
}
