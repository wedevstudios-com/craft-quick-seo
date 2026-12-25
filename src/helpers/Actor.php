<?php

namespace wedevstudios\quickseo\helpers;

use Craft;

/**
 * Whose doing a change is: somebody in the control panel, an AI assistant that acts for them, a program that uses the
 * API, and so on. The user is a separate question.
 */
final class Actor
{
    public const EDITOR = 'cp';
    public const ASSISTANT = 'assistant';
    public const AI = 'ai';
    public const IMPORT = 'import';
    public const API = 'api';
    public const CONSOLE = 'console';
    public const SYSTEM = 'system';

    /** @var array{source: string, agent: ?string, userId: ?int}|null What the code that runs now says */
    private static ?array $current = null;

    /**
     * Runs something as another actor than the request suggests.
     *
     * @template T
     * @param callable(): T $do
     * @param string|null $agent The name of the assistant or the AI provider
     * @param int|null $userId Who asked for it, when it runs without them
     * @return T
     */
    public static function as(string $source, callable $do, ?string $agent = null, ?int $userId = null): mixed
    {
        $before = self::$current;
        self::$current = ['source' => $source, 'agent' => $agent, 'userId' => $userId];
        try {
            return $do();
        } finally {
            self::$current = $before;
        }
    }

    public static function source(): string
    {
        return match (true) {
            self::$current !== null => self::$current['source'],
            Compat::assistant() !== null => self::ASSISTANT,
            Requests::web() === null => self::CONSOLE,
            Requests::web()->getIsCpRequest() => self::EDITOR,
            default => self::API,
        };
    }

    /**
     * The name of the assistant or the AI provider, if it's one and it has said it.
     */
    public static function agent(): ?string
    {
        if (self::$current !== null) {
            return self::$current['agent'] ?? (self::$current['source'] === self::ASSISTANT ? self::client() : null);
        }

        return Compat::assistant() !== null ? self::client() : null;
    }

    public static function userId(): ?int
    {
        return self::$current['userId'] ?? Craft::$app->getUser()->getId();
    }

    public static function isAssistant(): bool
    {
        return self::source() === self::ASSISTANT;
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::EDITOR => Craft::t('quick-seo', 'Control panel'),
            self::ASSISTANT => Craft::t('quick-seo', 'AI assistant'),
            self::AI => Craft::t('quick-seo', 'Written by AI'),
            self::IMPORT => Craft::t('quick-seo', 'Import'),
            self::API => Craft::t('quick-seo', 'Website or API'),
            self::CONSOLE => Craft::t('quick-seo', 'Command line'),
            self::SYSTEM => Craft::t('quick-seo', 'Background work'),
        ];
    }

    /**
     * What the assistant's program calls itself. Nobody checks that, so it's only good for a list.
     */
    private static function client(): ?string
    {
        $name = Requests::web()?->getUserAgent();
        $name = is_string($name) ? Text::clean((string)preg_replace('#[/\s(;].*$#s', '', trim($name)), 60) : '';
        // Craft's own assistant runs in the browser, whose name says nothing.
        if ($name === '' || strcasecmp($name, 'Mozilla') === 0) {
            $origin = Compat::assistant();

            return $origin !== null && $origin !== 'MCP' ? 'Craft' : null;
        }

        return $name;
    }
}
