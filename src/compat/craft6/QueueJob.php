<?php

namespace wedevstudios\quickseo\compat\craft6;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use wedevstudios\quickseo\jobs\Tasks;

/**
 * Craft 6 only: runs a plugin task from Laravel's queue.
 */
final class QueueJob implements ShouldQueue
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
    }

    public function handle(): void
    {
        Tasks::run($this->task, $this->args);
    }

    public function displayName(): string
    {
        return $this->description !== '' ? $this->description : $this->task;
    }

    /**
     * @param array<string, scalar|null> $args
     */
    public static function push(string $task, array $args, string $description): void
    {
        dispatch(new self($task, $args, $description));
    }
}
