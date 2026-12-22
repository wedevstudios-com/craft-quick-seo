<?php

namespace wedevstudios\quickseo\compat\craft5;

use craft\queue\BaseJob;
use wedevstudios\quickseo\jobs\Tasks;

/**
 * Craft 5 only: runs a plugin task from Craft's queue.
 */
final class QueueJob extends BaseJob
{
    public string $task = '';

    /** @var array<string, scalar|null> */
    public array $args = [];

    public function execute($queue): void
    {
        Tasks::run($this->task, $this->args);
    }

    protected function defaultDescription(): string
    {
        return $this->task;
    }
}
