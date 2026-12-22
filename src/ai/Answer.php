<?php

namespace wedevstudios\quickseo\ai;

/**
 * What an AI service wrote, and how much it read and wrote for it.
 */
final class Answer
{
    /**
     * @param array<string, mixed> $texts By property; nobody has checked them yet
     */
    public function __construct(
        public readonly array $texts,
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
    ) {
    }
}
