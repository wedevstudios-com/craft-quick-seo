<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use Throwable;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\Plugin;

/**
 * All of the plugin's scheduled work, in one call.
 *
 * Run it from cron (`php craft quick-seo/scheduler/run`) every few minutes; on Craft 6 it's also registered with
 * Laravel's scheduler. Without either, it runs about once an hour while somebody uses the control panel. Every
 * step is safe to repeat, and a lock keeps two runs from overlapping.
 */
class Scheduler extends Component
{
    public const LOCK = 'quick-seo:scheduler';
    public const STATE = 'scheduler';

    /** Seconds without a run after which the control panel starts one. */
    private const LATE = 3600;

    /**
     * What's done, by the name of each step. Each gives how many things it dealt with.
     *
     * @return array<string, callable(): int>
     */
    public function steps(): array
    {
        $plugin = Plugin::getInstance();

        return [
            'indexNow' => static fn(): int => $plugin->getIndexNow()->announceDue(),
            'notFound' => static fn(): int => $plugin->getNotFound()->purge(),
            'searchConsole' => static fn(): int => $plugin->getSearchConsole()->syncDue(),
            'searchConsoleDays' => static fn(): int => $plugin->getSearchConsole()->purge(),
            'searchConsoleEndings' => static fn(): int => $plugin->getGoogle()->endLeft(),
            'indexMonitor' => static fn(): int => $plugin->getIndexMonitor()->queueDue(),
            'audits' => static fn(): int => $plugin->getAudits()->queueDue(),
            'alerts' => static fn(): int => $plugin->getAlerts()->check(),
            'aiTraffic' => static fn(): int => $plugin->getAiTraffic()->purge(),
            'activity' => static fn(): int => $plugin->getActivity()->purge(),
            'suggestions' => static fn(): int => $plugin->getWriter()->purge(),
        ];
    }

    /**
     * @param string[]|null $only Names of steps, to do no others
     * @return array<string, int|string>|null What each step did, or its error; null when another run holds the lock
     */
    public function run(?array $only = null): ?array
    {
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire(self::LOCK)) {
            return null;
        }
        $result = [];
        try {
            // The control panel catches up when all of it wasn't done for a while.
            if ($only === null) {
                State::set(self::STATE, time());
                Craft::$app->getCache()->set(self::LOCK, true, self::LATE);
            }
            $steps = $only !== null ? array_intersect_key($this->steps(), array_flip($only)) : $this->steps();
            foreach ($steps as $name => $step) {
                try {
                    $result[$name] = $step();
                } catch (Throwable $e) {
                    // One step failing doesn't stop the others.
                    Craft::error("Scheduled step “{$name}” failed: {$e->getMessage()}", __METHOD__);
                    $result[$name] = $e->getMessage();
                }
            }
        } finally {
            $mutex->release(self::LOCK);
        }

        return $result;
    }

    /**
     * When it last ran, as a timestamp.
     */
    public function lastRun(): ?int
    {
        $time = State::get(self::STATE);

        return is_int($time) ? $time : null;
    }

    /**
     * Queues a run when there was none for a while: a site without a cron job still gets its work done.
     */
    public function catchUp(): void
    {
        if (Craft::$app->getCache()->add(self::LOCK, true, self::LATE)) {
            Compat::queue('scheduler', [], Craft::t('quick-seo', 'Doing scheduled SEO work'));
        }
    }
}
