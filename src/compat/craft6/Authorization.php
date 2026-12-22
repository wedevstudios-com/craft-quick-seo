<?php

namespace wedevstudios\quickseo\compat\craft6;

use Illuminate\Support\Facades\Gate;

/**
 * Craft 6 only: element authorization through Laravel's gate, which calls the element's own
 * canView()/canSave() after any policies other plugins add.
 */
final class Authorization
{
    public static function check(string $ability, object $element, object $user): bool
    {
        return Gate::forUser($user)->check($ability, $element);
    }
}
