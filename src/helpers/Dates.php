<?php

namespace wedevstudios\quickseo\helpers;

use Craft;
use DateTime;
use DateTimeZone;
use IntlDateFormatter;
use IntlDatePatternGenerator;

/**
 * Dates for lists.
 */
final class Dates
{
    /**
     * A day as people say it: today, yesterday, or a short date in the user's language.
     */
    public static function day(?DateTime $date): string
    {
        if ($date === null) {
            return Craft::t('quick-seo', 'Never');
        }
        $zone = new DateTimeZone(Craft::$app->getTimeZone());
        $date = (clone $date)->setTimezone($zone);
        $day = $date->format('Y-m-d');
        if ($day === (new DateTime('now', $zone))->format('Y-m-d')) {
            return Craft::t('quick-seo', 'Today');
        }
        if ($day === (new DateTime('yesterday', $zone))->format('Y-m-d')) {
            return Craft::t('quick-seo', 'Yesterday');
        }

        return self::short($date);
    }

    /**
     * A day and a month in the user's language, with the year when it isn't this one.
     */
    public static function short(DateTime $date): string
    {
        $zone = $date->getTimezone();
        $locale = Craft::$app->getFormattingLocale()->id;
        $pattern = (new IntlDatePatternGenerator($locale))->getBestPattern($date->format('Y') === (new DateTime('now', $zone))->format('Y') ? 'dMMM' : 'dMMMy');

        return (string)(new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $zone, null, (string)$pattern))->format($date);
    }
}
