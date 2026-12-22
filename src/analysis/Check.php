<?php

namespace wedevstudios\quickseo\analysis;

/**
 * What one check found. `id` and `finding` together say which message it gets.
 */
final class Check
{
    public const GOOD = 'good';
    public const WARN = 'warn';
    public const BAD = 'bad';

    /** Something to know that doesn't count. */
    public const INFO = 'info';

    /**
     * How much each check counts in the score. Those that aren't here don't count.
     */
    public const WEIGHTS = [
        'title' => 3,
        'description' => 4,
        'keyword' => 4,
        'keyword-title' => 3,
        'keyword-description' => 1,
        'keyword-intro' => 2,
        'keyword-address' => 1,
        'keyword-text' => 3,
        'keyword-image' => 1,
        'keyword-length' => 1,
        'length' => 3,
        'links' => 2,
        'sources' => 1,
        'images' => 1,
        'alt' => 2,
        'alt-quality' => 1,
        'headings' => 1,
        'answer' => 1,
        'questions' => 1,
        'lists' => 1,
        'author' => 1,
        'ease' => 2,
        'sentences' => 1,
        'paragraphs' => 1,
        'sections' => 1,
        'passive' => 1,
        'transitions' => 1,
        'openings' => 1,
    ];

    /**
     * @param array<string, string|int> $values What the message says
     * @param array<int, array{id: ?int, name: string, place: string}> $images The images it's about
     */
    public function __construct(
        public readonly string $id,
        public readonly string $state,
        public readonly string $finding,
        public readonly array $values = [],
        public readonly array $images = [],
    ) {
    }

    /**
     * A score from 0 to 100; null when nothing counts.
     *
     * @param Check[] $checks
     */
    public static function score(array $checks): ?int
    {
        $sum = $most = 0;
        foreach ($checks as $check) {
            $weight = $check->state === self::INFO ? 0 : (self::WEIGHTS[$check->id] ?? 0);
            $most += $weight * 2;
            $sum += $weight * match ($check->state) {
                self::GOOD => 2,
                self::WARN => 1,
                default => 0,
            };
        }

        return $most > 0 ? intdiv($sum * 200 + $most, $most * 2) : null;
    }
}
