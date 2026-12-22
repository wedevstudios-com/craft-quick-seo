<?php

namespace wedevstudios\quickseo\analysis;

/**
 * What the analysis of a page found.
 */
final class Report
{
    /**
     * @param Check[] $checks
     * @param array<int, array{keyword: string, missing: string[]}> $others Where the other focus keywords are missing
     * @param int|null $ease How easy the text is to read, from 0 to 100
     * @param string[] $links What the text links to, as it's written there
     */
    public function __construct(
        public readonly array $checks,
        public readonly array $others = [],
        public readonly ?int $ease = null,
        public readonly int $words = 0,
        public readonly array $links = [],
    ) {
    }

    public function score(): ?int
    {
        return Check::score($this->checks);
    }

    /**
     * The checks that didn't pass, as `check.finding`.
     *
     * @return string[]
     */
    public function problems(): array
    {
        return array_values(array_map(
            static fn(Check $check): string => "$check->id.$check->finding",
            array_filter($this->checks, static fn(Check $check): bool => in_array($check->state, [Check::WARN, Check::BAD], true)),
        ));
    }
}
