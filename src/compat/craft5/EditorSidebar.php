<?php

namespace wedevstudios\quickseo\compat\craft5;

use Closure;
use craft\base\Element;
use craft\events\DefineHtmlEvent;
use wedevstudios\quickseo\helpers\ClassEvents;

/**
 * Craft 5 only: adds HTML to the end of an element type's editor sidebar.
 */
final class EditorSidebar
{
    /**
     * @param class-string<Element> $elementType
     * @param Closure(Element): string $html
     */
    public static function append(string $elementType, Closure $html): void
    {
        ClassEvents::on($elementType, Element::EVENT_DEFINE_SIDEBAR_HTML, static function(DefineHtmlEvent $event) use ($html): void {
            if ($event->sender instanceof Element) {
                $event->html .= $html($event->sender);
            }
        });
    }
}
