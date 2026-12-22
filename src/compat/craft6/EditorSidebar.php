<?php

namespace wedevstudios\quickseo\compat\craft6;

use Closure;
use craft\base\Element;
use CraftCms\Cms\Element\Events\ElementSidebarHtmlResolving;
use Illuminate\Support\Facades\Event;

/**
 * Craft 6 only: adds HTML to the end of an element type's editor sidebar.
 */
final class EditorSidebar
{
    /**
     * @var array<class-string<Element>, Closure(Element): string>
     */
    private static array $html = [];

    /**
     * The dispatcher the listener was added to.
     */
    private static ?object $dispatcher = null;

    /**
     * Laravel can't remove one listener, so there is one listener per dispatcher, and a plugin instance made
     * by a reinstall in the same process replaces the HTML callbacks instead of adding another listener.
     *
     * @param class-string<Element> $elementType
     * @param Closure(Element): string $html
     */
    public static function append(string $elementType, Closure $html): void
    {
        self::$html[$elementType] = $html;
        $dispatcher = Event::getFacadeRoot();
        if (self::$dispatcher === $dispatcher) {
            return;
        }
        self::$dispatcher = $dispatcher;
        Event::listen(ElementSidebarHtmlResolving::class, static function(ElementSidebarHtmlResolving $event): void {
            foreach (self::$html as $elementType => $html) {
                if ($event->element instanceof $elementType && $event->element instanceof Element) {
                    $event->html .= $html($event->element);
                }
            }
        });
    }
}
