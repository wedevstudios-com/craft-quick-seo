<?php

namespace wedevstudios\quickseo\import;

use Craft;
use wedevstudios\quickseo\helpers\Names;

/**
 * Something to import from. Its work is cut into parts, and each part into steps that are short enough for a queue job.
 */
abstract class Importer
{
    /**
     * @param bool $isDryRun Whether it only says what would happen
     * @param bool $isReplacing Whether what's there already is replaced
     * @param array<mixed> $data What the import is about, when that isn't in the database
     * @param int|null $userId Who asked for it
     */
    public function __construct(
        protected readonly Report $report = new Report(),
        protected readonly bool $isDryRun = true,
        protected readonly bool $isReplacing = false,
        protected readonly array $data = [],
        protected readonly ?int $userId = null,
    ) {
    }

    abstract public static function label(): string;

    /**
     * Whether there's something to import here.
     */
    abstract public static function isThere(): bool;

    /**
     * What it imports, in the order in which it has to happen.
     *
     * @return array<string, string> Labels by part
     */
    abstract public static function parts(): array;

    /**
     * Does some of a part's work.
     *
     * @param int $cursor What the last step returned; 0 for the first
     * @return int|null Where to go on; null when the part is done
     */
    abstract public function step(string $part, int $cursor): ?int;

    /**
     * What each value becomes, given what's there.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $current
     * @return array<string, string> Outcomes by the name of the value
     */
    protected function compare(array $values, array $current): array
    {
        $outcomes = [];
        foreach ($values as $name => $value) {
            $outcomes[$name] = match (true) {
                !isset($current[$name]) => Report::NEW,
                $current[$name] === $value => Report::SAME,
                $this->isReplacing => Report::REPLACED,
                default => Report::KEPT,
            };
        }

        return $outcomes;
    }

    /**
     * Says which when only some of something's values are taken over, since it counts as one.
     *
     * @param array<string, string> $outcomes
     * @param bool $isCounted Whether the numbers say so when nothing is taken over
     */
    protected function noteKept(string $part, array $outcomes, string $subject, bool $isCounted = true): void
    {
        if (in_array(Report::KEPT, $outcomes, true) && (!$isCounted || array_diff($outcomes, [Report::KEPT, Report::SAME]) !== [])) {
            $this->report->note($part, Craft::t('quick-seo', 'Something else is set here for these values, and stays.'), $subject . ': ' . implode(', ', array_unique(array_map(static fn(string $name): string => Names::of(explode('.', $name)[0]), array_keys($outcomes, Report::KEPT, true)))));
        }
    }

    /**
     * The values to write, given what each becomes.
     *
     * @param array<string, mixed> $values
     * @param array<string, string> $outcomes
     * @return array<string, mixed>
     */
    protected static function changes(array $values, array $outcomes): array
    {
        return array_filter($values, static fn(string $name): bool => in_array($outcomes[$name], [Report::NEW, Report::REPLACED], true), ARRAY_FILTER_USE_KEY);
    }

    protected static function hasTable(string $name): bool
    {
        return Craft::$app->getDb()->getTableSchema("{{%$name}}", true) !== null;
    }
}
