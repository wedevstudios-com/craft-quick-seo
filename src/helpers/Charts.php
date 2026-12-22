<?php

namespace wedevstudios\quickseo\helpers;

use Craft;
use DateTime;
use DateTimeZone;

/**
 * Numbers for the charts in the control panel.
 */
final class Charts
{
    /**
     * @param array<string, array<int, int|float>> $days The numbers of each day, by its date (`2026-12-22`)
     * @return array<int, array{label: string, values: array<int, int|float>}>
     */
    public static function days(array $days): array
    {
        $zone = new DateTimeZone(Craft::$app->getTimeZone());
        $rows = [];
        foreach ($days as $day => $values) {
            $rows[] = ['label' => Dates::short(new DateTime($day, $zone)), 'values' => $values];
        }

        return $rows;
    }

    /**
     * Clicks of each day, next to those of the same day in the time before if there are any.
     *
     * @param array<string, array{clicks: int, before: ?int}> $days
     * @return array<int, array{label: string, values: array<int, int|float>}>
     */
    public static function compared(array $days): array
    {
        return self::days(array_map(static fn(array $day): array => $day['before'] !== null ? [$day['clicks'], $day['before']] : [$day['clicks']], $days));
    }
}
