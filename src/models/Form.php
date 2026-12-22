<?php

namespace wedevstudios\quickseo\models;

use craft\base\Model;

/**
 * What somebody typed on one of the plugin's screens, as they typed it. When something is wrong, the screen shows
 * it again with a message at each value, instead of dropping it.
 */
class Form extends Model
{
    /** @var array<string, mixed> */
    public array $values = [];

    /**
     * @param array<string, mixed> $values
     * @param array<string, string> $problems Messages by the value they're about
     */
    public static function of(array $values, array $problems = []): self
    {
        $form = new self();
        $form->values = $values;
        foreach ($problems as $name => $message) {
            $form->addError($name, $message);
        }

        return $form;
    }
}
