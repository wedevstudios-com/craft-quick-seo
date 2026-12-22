<?php

namespace wedevstudios\quickseo\compat\craft6;

use Craft;
use CraftCms\Cms\Ai\AiTasks;
use CraftCms\Cms\Ai\Exceptions\AiUnavailableException;
use CraftCms\Cms\Support\Facades\Ai;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Throwable;
use wedevstudios\quickseo\ai\Answer;
use wedevstudios\quickseo\ai\Generator;
use wedevstudios\quickseo\errors\AiException;

/**
 * Asks the AI provider that Craft 6 is set up with.
 */
final class TaskGenerator implements Generator
{
    public static function register(): void
    {
        app(AiTasks::class)->register(WriteTexts::class);
    }

    public function name(): string
    {
        try {
            return ucfirst(Ai::resolve(WriteTexts::HANDLE)->provider);
        } catch (AiUnavailableException) {
            return '';
        }
    }

    public function problem(): ?string
    {
        try {
            $resolved = Ai::resolve(WriteTexts::HANDLE);
        } catch (AiUnavailableException $e) {
            return $e->capability !== null ? AiException::MODEL : AiException::SETUP;
        }

        return Ai::missingKey($resolved->provider) ? AiException::SETUP : null;
    }

    public function generate(string $instructions, string $page, array $properties): Answer
    {
        try {
            $response = Ai::task(WriteTexts::HANDLE)->prompt(TextAgent::for($instructions, $properties), $page, timeout: self::TIMEOUT);
        } catch (AiUnavailableException $e) {
            throw new AiException($e->capability !== null ? AiException::MODEL : AiException::SETUP, previous: $e);
        } catch (Throwable $e) {
            // The message can have parts of the key or the page in it, so only its kind is logged.
            Craft::warning('The AI provider gave no answer: ' . $e::class, 'quick-seo');
            throw new AiException(match (true) {
                $e instanceof InvalidApiKeyException => AiException::KEY,
                $e instanceof InsufficientCreditsException => AiException::QUOTA,
                $e instanceof RateLimitedException, $e instanceof ProviderOverloadedException, $e instanceof ProviderConnectionException => AiException::BUSY,
                $e instanceof RequestException && in_array($e->response->status(), [400, 404, 422], true) => AiException::MODEL,
                $e instanceof RequestException && $e->response->status() >= 500 => AiException::BUSY,
                default => AiException::OTHER,
            }, previous: $e);
        }

        return new Answer(
            $response instanceof StructuredAgentResponse ? $response->structured : [],
            $response->usage->inputTokens,
            $response->usage->outputTokens,
        );
    }
}
