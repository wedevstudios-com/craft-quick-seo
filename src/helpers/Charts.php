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
        $formatter = Craft::$app->getFormatter();
        $zone = new DateTimeZone(Craft::$app->getTimeZone());
        $rows = [];
        foreach ($days as $day => $values) {
            $rows[] = ['label' => (string)$formatter->asDate(new DateTime($day, $zone), 'medium'), 'values' => $values];
        }

        return $rows;
    }
}
