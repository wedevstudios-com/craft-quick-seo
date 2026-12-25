<?php

namespace wedevstudios\quickseo\jobs;

use InvalidArgumentException;
use wedevstudios\quickseo\helpers\Actor;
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
        Actor::as(Actor::SYSTEM, static fn() => self::do($task, $args));
    }

    /**
     * @param array<string, scalar|null> $args
     */
    private static function do(string $task, array $args): void
    {
        $plugin = Plugin::getInstance();
        match ($task) {
            'indexPages' => $plugin->getIndexNow()->announce($plugin->getPageIndex()->update((string)$args['type'], array_map(intval(...), explode(',', (string)$args['ids'])))),
            'rebuildIndex' => $plugin->getPageIndex()->rebuildStep($args['source'] !== null ? (string)$args['source'] : null, (int)$args['after'], (string)$args['run']),
            'buildSitemaps' => $plugin->getSitemaps()->buildStep((int)$args['siteId'], (int)$args['from']),
            'indexNow' => $plugin->getIndexNow()->send((int)$args['id']),
            'searchConsole' => $plugin->getSearchConsole()->syncStep((int)$args['siteId'], (bool)$args['isStart'], (int)$args['try']),
            'inspectPages' => $plugin->getIndexMonitor()->step((string)$args['property'], (int)$args['try']),
            'audit' => $plugin->getAudits()->step((int)$args['id']),
            'pageSpeed' => $plugin->getPageSpeed()->step((int)$args['siteId'], (int)$args['from'], (int)$args['try']),
            'sendAlert' => $plugin->getAlerts()->send((int)$args['id'], (bool)$args['isOver'], (string)$args['channel']),
            'import' => $plugin->getImports()->step((int)$args['id']),
            'writeTexts' => $plugin->getWriter()->step((int)$args['siteId'], (int)$args['try']),
            'scheduler' => $plugin->getScheduler()->run(),
            default => throw new InvalidArgumentException("Unknown task: $task"),
        };
    }
}
