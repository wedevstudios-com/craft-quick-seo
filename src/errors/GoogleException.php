<?php

namespace wedevstudios\quickseo\errors;

use Craft;
use RuntimeException;
use Throwable;

/**
 * Something Google didn't do, with a reason that code can act on.
 */
class GoogleException extends RuntimeException
{
    /** The access was taken back or ran out, so somebody has to connect again. */
    public const ENDED = 'ended';

    /** The client ID or secret is wrong. */
    public const CLIENT = 'client';

    /** Whoever connected didn't tick the box for Search Console. */
    public const SCOPE = 'scope';

    /** Too much was asked in a short time, or today. */
    public const QUOTA = 'quota';

    /** The Google account can't see the property any more. */
    public const FORBIDDEN = 'forbidden';

    /** The Search Console API isn't switched on in the Google Cloud project. */
    public const DISABLED = 'disabled';

    /** Google can't be reached, or has a problem of its own. */
    public const BUSY = 'busy';
    public const OTHER = 'other';

    public const REASONS = [self::ENDED, self::CLIENT, self::SCOPE, self::QUOTA, self::FORBIDDEN, self::DISABLED, self::BUSY, self::OTHER];

    public function __construct(public readonly string $reason, string $message = '', ?Throwable $previous = null)
    {
        parent::__construct($message !== '' ? $message : "Google refused: $reason", 0, $previous);
    }

    /**
     * What happened and what to do about it, in a sentence or two.
     */
    public static function explain(string $reason): string
    {
        return match ($reason) {
            self::ENDED => Craft::t('quick-seo', 'Google no longer accepts the connection. Connect again. If this happens every week, the app in Google Cloud is still set to “Testing”: publish it there.'),
            self::CLIENT => Craft::t('quick-seo', 'Google doesn’t know this client ID and secret. Compare them with the ones in Google Cloud.'),
            self::SCOPE => Craft::t('quick-seo', 'Google didn’t give access to Search Console. Connect again and tick the box for Search Console.'),
            self::QUOTA => Craft::t('quick-seo', 'Google’s limit for now is reached. Quick SEO goes on by itself later.'),
            self::FORBIDDEN => Craft::t('quick-seo', 'The connected Google account has no access to this property.'),
            self::DISABLED => Craft::t('quick-seo', 'The Search Console API is off in your Google Cloud project. Switch it on there, and wait a few minutes.'),
            self::BUSY => Craft::t('quick-seo', 'Google couldn’t be reached. Quick SEO tries again by itself.'),
            default => Craft::t('quick-seo', 'Google gave an answer that Quick SEO doesn’t know. The details are in Craft’s log.'),
        };
    }
}
