<?php

namespace wedevstudios\quickseo\audit;

/**
 * Something an audit found.
 */
final class Finding
{
    /**
     * @param string $kind One of {@see Kinds}
     * @param string $key Tells findings of the same kind on the same page apart
     * @param array<string, mixed> $data What the lists say about it
     * @param int $number How many things it stands for, such as images
     * @param int|null $elementId The page it's on, for findings that aren't made page by page
     * @param string|null $source What the page belongs to
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $key = '',
        public readonly array $data = [],
        public readonly int $number = 1,
        public readonly ?int $elementId = null,
        public readonly ?string $source = null,
    ) {
    }
}
