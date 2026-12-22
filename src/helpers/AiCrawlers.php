<?php

namespace wedevstudios\quickseo\helpers;

/**
 * AI companies' crawlers and assistants. Their names are in `data/ai-crawlers.php`.
 */
final class AiCrawlers
{
    public const TRAINING = 'training';
    public const SEARCH = 'search';
    public const USER = 'user';
    public const KINDS = [self::TRAINING, self::SEARCH, self::USER];

    /** @var array{crawlers: array<string, array{kind: string, operator: string, onlyRules?: bool}>, assistants: array<string, string[]>}|null */
    private static ?array $data = null;

    /**
     * @return array<string, array{kind: string, operator: string, onlyRules?: bool}> By the name in robots.txt
     */
    public static function all(): array
    {
        return self::data()['crawlers'];
    }

    /**
     * The names of one kind, for robots.txt.
     *
     * @return string[]
     */
    public static function ofKind(string $kind): array
    {
        return array_keys(array_filter(self::all(), static fn(array $crawler): bool => $crawler['kind'] === $kind));
    }

    /**
     * Which crawler a request says it is from; null when it's none of these.
     */
    public static function crawler(?string $userAgent): ?string
    {
        foreach ((string)$userAgent !== '' ? self::all() : [] as $name => $crawler) {
            if (!isset($crawler['onlyRules']) && stripos((string)$userAgent, $name) !== false) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Which assistant a visitor came from, by the page with the link or what the link says; null for all others.
     */
    public static function assistant(?string $referrer, string $source = ''): ?string
    {
        $hosts = [strtolower((string)parse_url((string)$referrer, PHP_URL_HOST)), strtolower($source)];
        foreach (self::data()['assistants'] as $name => $own) {
            foreach ($own as $host) {
                foreach ($hosts as $found) {
                    if ($found === $host || $found === "www.$host") {
                        return $name;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @return array{crawlers: array<string, array{kind: string, operator: string, onlyRules?: bool}>, assistants: array<string, string[]>}
     */
    private static function data(): array
    {
        return self::$data ??= require dirname(__DIR__) . '/data/ai-crawlers.php';
    }
}
