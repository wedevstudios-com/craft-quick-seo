<?php

namespace wedevstudios\quickseo\tests\Support;

use wedevstudios\quickseo\ai\Answer;
use wedevstudios\quickseo\ai\Generator;
use wedevstudios\quickseo\errors\AiException;

/**
 * Stands in for an AI service.
 */
final class FakeGenerator implements Generator
{
    /** @var array<int, array{instructions: string, page: string, properties: string[]}> What it was asked for */
    public array $requests = [];

    /** @var array<string, mixed>|null What it answers instead of the usual */
    public ?array $texts = null;

    /** Why it answers nothing, one of AiException's reasons, and why it isn't set up. */
    public ?string $fails = null;
    public ?string $problem = null;

    public function name(): string
    {
        return 'Fake AI';
    }

    public function problem(): ?string
    {
        return $this->problem;
    }

    public function generate(string $instructions, string $page, array $properties): Answer
    {
        $this->requests[] = ['instructions' => $instructions, 'page' => $page, 'properties' => $properties];
        if ($this->fails !== null) {
            throw new AiException($this->fails);
        }
        $texts = [];
        foreach ($properties as $property) {
            $texts[$property] = ["First $property", "Second $property", "Third $property"];
        }

        return new Answer($this->texts ?? $texts, 100, 20);
    }
}
