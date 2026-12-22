<?php

namespace wedevstudios\quickseo\jobs;

use InvalidArgumentException;

/**
 * Background work, run by the queue of either Craft version. Each task takes IDs and plain values only and
 * can run more than once without harm.
 */
final class Tasks
{
    /**
     * @param array<string, scalar|null> $args
     */
    public static function run(string $task, array $args): void
    {
        throw new InvalidArgumentException("Unknown task: $task");
    }
}
