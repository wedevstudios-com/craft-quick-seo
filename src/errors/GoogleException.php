<?php

namespace wedevstudios\quickseo\errors;

use Craft;
use RuntimeException;
use Throwable;

/**
 * Something Google or the connection service didn't do, with a reason that code can act on.
 */
class GoogleException extends RuntimeException
{
    /** The access was taken back or ran out, so somebody has to connect again. */
    public const ENDED = 'ended';

    /** This connection was ended for good, here or by WeDevStudios. */
    public const BLOCKED = 'blocked';

    /** Coming back from Google took too long, or somebody used the address twice. */
    public const LATE = 'late';

    /** Whoever connected didn't tick the box for Search Console. */
    public const SCOPE = 'scope';

    /** Too much was asked in a short time, or today. */
    public const QUOTA = 'quota';

    /** The Google account can't see the property any more. */
    public const FORBIDDEN = 'forbidden';

    /** PageSpeed couldn't load the page. */
    public const PAGE = 'page';

    /** The service no longer works with this version of Quick SEO. */
    public const VERSION = 'version';

    /** Google can't be reached, or has a problem of its own. */
    public const BUSY = 'busy';

    /** The same with the connection service. */
    public const SERVICE = 'service';
    public const OTHER = 'other';

    public const REASONS = [self::ENDED, self::BLOCKED, self::LATE, self::SCOPE, self::QUOTA, self::FORBIDDEN, self::PAGE, self::VERSION, self::BUSY, self::SERVICE, self::OTHER];

    public function __construct(public readonly string $reason, string $message = '', ?Throwable $previous = null)
    {
        parent::__construct($message !== '' ? $message : "Google refused: $reason", 0, $previous);
    }

    /**
     * Whether trying again in some minutes can help.
     */
    public function isShort(): bool
    {
        return in_array($this->reason, [self::BUSY, self::SERVICE], true);
    }

    /**
     * What happened and what to do about it, in a sentence or two.
     */
    public static function explain(string $reason): string
    {
        return match ($reason) {
            self::ENDED => Craft::t('quick-seo', 'Google no longer accepts the connection. Connect again. It ends when somebody takes back the access in the Google account, or when more than 100 sites use the same account.'),
            self::BLOCKED => Craft::t('quick-seo', 'This connection was ended. Connect again.'),
            self::LATE => Craft::t('quick-seo', 'Coming back from Google took too long. Connect again.'),
            self::SCOPE => Craft::t('quick-seo', 'Google didn’t give access to Search Console. Connect again and tick the box for Search Console.'),
            self::QUOTA => Craft::t('quick-seo', 'Google’s limit for now is reached. Quick SEO goes on by itself later.'),
            self::FORBIDDEN => Craft::t('quick-seo', 'The connected Google account has no access to this property.'),
            self::PAGE => Craft::t('quick-seo', 'Google couldn’t load this page. Check that visitors can open it without signing in.'),
            self::VERSION => Craft::t('quick-seo', 'This version of Quick SEO is too old for the connection. Update the plugin.'),
            self::BUSY => Craft::t('quick-seo', 'Google couldn’t be reached. Quick SEO tries again by itself.'),
            self::SERVICE => Craft::t('quick-seo', 'The connection service of WeDevStudios couldn’t be reached, or has a problem. Quick SEO tries again by itself. If it goes on for days, disconnect and connect again.'),
            default => Craft::t('quick-seo', 'Google gave an answer that Quick SEO doesn’t know. The details are in Craft’s log.'),
        };
    }
}
