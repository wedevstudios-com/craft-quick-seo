<?php

namespace wedevstudios\quickseo\jobs;

use InvalidArgumentException;
use wedevstudios\quickseo\Plugin;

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
        $plugin = Plugin::getInstance();
        match ($task) {
            'indexPages' => $plugin->getPageIndex()->update((string)$args['type'], array_map(intval(...), explode(',', (string)$args['ids']))),
            'rebuildIndex' => $plugin->getPageIndex()->rebuildStep($args['source'] !== null ? (string)$args['source'] : null, (int)$args['after'], (string)$args['run']),
            default => throw new InvalidArgumentException("Unknown task: $task"),
        };
    }
}
