<?php

namespace wedevstudios\quickseo\compat\craft6;

/**
 * Craft 6 only: environment facts that come from Laravel's configuration.
 */
final class Environment
{
    public static function isDebug(): bool
    {
        return (bool)config('app.debug');
    }

    public static function name(): string
    {
        return (string)app()->environment();
    }
}
