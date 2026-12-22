<?php

namespace wedevstudios\quickseo\compat\craft6;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Queue\Contracts\DescribableJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use wedevstudios\quickseo\jobs\Tasks;

/**
 * Craft 6 only: runs a plugin task from Laravel's queue.
 */
final class QueueJob implements DescribableJob, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /**
     * @param array<string, scalar|null> $args
     */
    public function __construct(
        public string $task,
        public array $args,
        public string $description = '',
    ) {
        // The queue that Craft's own jobs are in, and so the one that's worked on.
        $this->queue = Cms::config()->queue->name;
    }

    public function handle(): void
    {
        Tasks::run($this->task, $this->args);
    }

    public function displayName(): string
    {
        return $this->getDescription();
    }

    /**
     * What the control panel says it's doing.
     */
    public function getDescription(): string
    {
        return $this->description !== '' ? $this->description : $this->task;
    }

    /**
     * @param array<string, scalar|null> $args
     */
    public static function push(string $task, array $args, string $description, int $delay = 0): void
    {
        $job = new self($task, $args, $description);
        dispatch($delay > 0 ? $job->delay($delay) : $job);
    }
}
