<?php

namespace wedevstudios\quickseo\compat\craft6;

/**
 * Craft 6 only: the language Craft translates and formats in is Laravel's application locale.
 */
final class Locale
{
    public static function get(): string
    {
        return app()->getLocale();
    }

    public static function set(string $language): void
    {
        app()->setLocale($language);
    }
}
