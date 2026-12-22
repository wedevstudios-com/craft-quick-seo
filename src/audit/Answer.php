<?php

namespace wedevstudios\quickseo\audit;

/**
 * What came back when an address was opened.
 */
final class Answer
{
    /** The host has no address. */
    public const UNKNOWN_HOST = 'host';

    /** It isn't on the public internet, so it wasn't opened. */
    public const PRIVATE = 'private';

    public const NO_ANSWER = 'silent';
    public const SECURITY = 'security';

    /** Redirects without an end. */
    public const LOOP = 'loop';

    /**
     * @param string $url Where it ended, after all redirects
     * @param int|null $status Null when there was no answer
     * @param string|null $problem Why there was none
     * @param array<int, array{status: int, url: string}> $steps The redirects on the way, and where each led
     * @param array<string, string> $headers Those that matter for search
     * @param string|null $html The page, when it's one of the install's own
     */
    public function __construct(
        public readonly string $url,
        public readonly ?int $status = null,
        public readonly ?string $problem = null,
        public readonly array $steps = [],
        public readonly array $headers = [],
        public readonly ?string $html = null,
    ) {
    }

    public function isGood(): bool
    {
        return $this->status !== null && $this->status >= 200 && $this->status < 300;
    }

    public function isMissing(): bool
    {
        return $this->status === 404 || $this->status === 410;
    }
}
