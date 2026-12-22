<?php

namespace wedevstudios\quickseo\errors;

use Craft;
use RuntimeException;
use Throwable;
use wedevstudios\quickseo\services\Assistants;

/**
 * No text came from the AI service, with a reason that code can act on.
 */
class AiException extends RuntimeException
{
    /** Nobody has switched it on, or somebody has paused it. */
    public const OFF = 'off';
    public const PAUSED = 'paused';

    /** The provider, its key or the model isn't set. */
    public const SETUP = 'setup';

    /** The service doesn't accept the key. */
    public const KEY = 'key';

    /** The service doesn't know the model, or the model can't do this. */
    public const MODEL = 'model';

    /** The account has no money left, or the service gets too many requests. */
    public const QUOTA = 'quota';
    public const BUSY = 'busy';

    /** The user or the site had as many texts written as the settings allow. */
    public const USER_LIMIT = 'user-limit';
    public const SITE_LIMIT = 'site-limit';

    /** The page isn't meant for everybody, or there's nothing on it. */
    public const PROTECTED = 'protected';
    public const EMPTY = 'empty';

    /** The service won't write about this. */
    public const REFUSED = 'refused';
    public const OTHER = 'other';

    /** Nothing was written, so it doesn't count. */
    public const FREE = [self::SETUP, self::KEY, self::MODEL, self::QUOTA, self::BUSY];

    public function __construct(public readonly string $reason, string $message = '', ?Throwable $previous = null)
    {
        parent::__construct($message !== '' ? $message : "No text from AI: $reason", 0, $previous);
    }

    /**
     * What happened and what to do about it.
     */
    public static function explain(string $reason): string
    {
        return match ($reason) {
            self::OFF => Craft::t('quick-seo', 'Writing with AI is off in the SEO settings.'),
            self::PAUSED => Assistants::pausedMessage(),
            self::SETUP => Craft::t('quick-seo', 'No AI provider is set up yet.'),
            self::KEY => Craft::t('quick-seo', 'The AI provider doesn’t accept the key.'),
            self::MODEL => Craft::t('quick-seo', 'The AI provider can’t do this with the chosen model.'),
            self::QUOTA => Craft::t('quick-seo', 'The account with the AI provider has nothing left to spend.'),
            self::BUSY => Craft::t('quick-seo', 'The AI provider can’t be reached or has too much to do. Try again in a moment.'),
            self::USER_LIMIT => Craft::t('quick-seo', 'You’ve reached today’s limit for writing with AI.'),
            self::SITE_LIMIT => Craft::t('quick-seo', 'This site has reached this month’s limit for writing with AI.'),
            self::PROTECTED => Craft::t('quick-seo', 'This page is hidden from search or closed to visitors, so its text isn’t sent to an AI provider.'),
            self::EMPTY => Craft::t('quick-seo', 'There’s no text on this page yet to write about.'),
            self::REFUSED => Craft::t('quick-seo', 'The AI provider didn’t want to write about this page.'),
            default => Craft::t('quick-seo', 'The AI provider gave no usable answer. The details are in Craft’s log.'),
        };
    }
}
