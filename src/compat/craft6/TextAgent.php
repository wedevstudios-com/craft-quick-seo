<?php

namespace wedevstudios\quickseo\compat\craft6;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\StructuredAnonymousAgent;
use wedevstudios\quickseo\ai\Generator;

/**
 * One question for the AI provider, whose answer has a list of texts for each property.
 */
#[MaxTokens(Generator::MAX_TOKENS)]
final class TextAgent extends StructuredAnonymousAgent
{
    /**
     * @param string[] $properties
     */
    public static function for(string $instructions, array $properties): self
    {
        return new self($instructions, [], [], static fn(JsonSchema $schema): array => array_map(
            static fn() => $schema->array()->items($schema->string())->required(),
            array_flip($properties),
        ));
    }
}
