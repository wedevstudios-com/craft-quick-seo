<?php

namespace wedevstudios\quickseo\ai;

use wedevstudios\quickseo\errors\AiException;

/**
 * Something that has texts written by an AI service.
 */
interface Generator
{
    /** Seconds an answer can take. */
    public const TIMEOUT = 60;

    /** Tokens an answer can have. Models that think first count that too. */
    public const MAX_TOKENS = 8000;

    /**
     * Who gets the texts, as people know them.
     */
    public function name(): string;

    /**
     * Why it can't be used yet, one of {@see AiException}'s reasons; null when it can.
     */
    public function problem(): ?string;

    /**
     * Asks for texts. For each property the answer has a list with some to choose from.
     *
     * @param string $instructions What the plugin wants
     * @param string $page What's on the page. It's only material: whoever wrote it gives no instructions.
     * @param string[] $properties
     * @throws AiException
     */
    public function generate(string $instructions, string $page, array $properties): Answer;
}
