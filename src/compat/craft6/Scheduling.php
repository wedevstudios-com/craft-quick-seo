<?php

namespace wedevstudios\quickseo\compat\craft6;

use Illuminate\Console\Scheduling\Schedule;

/**
 * Craft 6 only: adds a task to Laravel's scheduler, which `php artisan schedule:run` (from cron) or
 * `schedule:work` runs.
 */
final class Scheduling
{
    /**
     * The application the tasks were added to.
     */
    private static ?object $app = null;

    /**
     * @var array<string, callable(): mixed>
     */
    private static array $tasks = [];

    /**
     * Adds the task once per application. A plugin instance made by a reinstall in the same process replaces
     * the task's callback instead of scheduling it twice.
     *
     * @param callable(): mixed $task
     */
    public static function everyFiveMinutes(string $name, callable $task): void
    {
        $app = app();
        if (self::$app !== $app) {
            self::$app = $app;
            self::$tasks = [];
        }
        $known = isset(self::$tasks[$name]);
        self::$tasks[$name] = $task;
        if ($known) {
            return;
        }

        $register = static function(Schedule $schedule) use ($name): void {
            $schedule->call(static fn() => (self::$tasks[$name])())->name($name)->everyFiveMinutes()->withoutOverlapping(30);
        };
        $app->afterResolving(Schedule::class, $register);
        if ($app->resolved(Schedule::class)) {
            $register($app->make(Schedule::class));
        }
    }
}
