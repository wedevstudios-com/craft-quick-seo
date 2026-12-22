<?php

namespace wedevstudios\quickseo\helpers;

use Craft;
use DateTime;
use DateTimeZone;

/**
 * Search Console's four figures in words.
 *
 * @phpstan-type Sum array{clicks: int, impressions: int, rate: float, position: float}
 */
final class Figures
{
    /**
     * @param Sum $now
     * @param Sum|null $before Null when there's nothing to compare with
     * @return array<string, array{label: string, value: string, state: string, change: ?string}>
     */
    public static function tiles(array $now, ?array $before): array
    {
        $format = Craft::$app->getFormatter();
        $rate = ($now['rate'] - ($before['rate'] ?? 0)) * 100;
        // The first place is 1, so a smaller number is better.
        $place = ($before['position'] ?? 0) - $now['position'];
        $hasBoth = $before !== null && $now['impressions'] > 0 && $before['impressions'] > 0;

        return [
            'clicks' => ['label' => Craft::t('quick-seo', 'Clicks'), 'value' => (string)$format->asInteger($now['clicks'])] + self::change($now['clicks'], $before['clicks'] ?? null),
            'impressions' => ['label' => Craft::t('quick-seo', 'Times shown'), 'value' => (string)$format->asInteger($now['impressions'])] + self::change($now['impressions'], $before['impressions'] ?? null),
            'rate' => [
                'label' => Craft::t('quick-seo', 'Click rate'),
                'value' => self::percent($now['rate'], $now['impressions']),
                'state' => $hasBoth ? self::state($rate, 0.05) : 'none',
                'change' => $hasBoth ? self::by($rate, 0.05, Craft::t('quick-seo', '{number} points more', ['number' => $format->asDecimal(abs($rate), 1)]), Craft::t('quick-seo', '{number} points less', ['number' => $format->asDecimal(abs($rate), 1)])) : null,
            ],
            'position' => [
                'label' => Craft::t('quick-seo', 'Average position'),
                'value' => self::position($now['position'], $now['impressions']),
                'state' => $hasBoth ? self::state($place, 0.05) : 'none',
                'change' => $hasBoth ? self::by($place, 0.05, Craft::t('quick-seo', '{number} better', ['number' => $format->asDecimal(abs($place), 1)]), Craft::t('quick-seo', '{number} worse', ['number' => $format->asDecimal(abs($place), 1)])) : null,
            ],
        ];
    }

    /**
     * A row of a report with its click rate and position as text.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function inWords(array $row): array
    {
        return $row + ['percent' => self::percent($row['rate'], $row['impressions']), 'place' => self::position($row['position'], $row['impressions'])];
    }

    public static function percent(float $rate, int $impressions = 1): string
    {
        return $impressions > 0 ? (string)Craft::$app->getFormatter()->asPercent($rate, 1) : '–';
    }

    public static function position(float $position, int $impressions = 1): string
    {
        return $impressions > 0 ? (string)Craft::$app->getFormatter()->asDecimal($position, 1) : '–';
    }

    /**
     * A period, such as “22 Nov to 19 Dec”.
     */
    public static function period(string $from, string $to): string
    {
        return Craft::t('quick-seo', '{from} to {to}', ['from' => self::day($from), 'to' => self::day($to)]);
    }

    /**
     * What a trend is compared with, and why it doesn't end today.
     *
     * @param array{period: array{beforeFrom: string, beforeTo: string}, before: array<string, mixed>|null} $trend
     */
    public static function about(array $trend): string
    {
        return Craft::t('quick-seo', 'Google reports with a delay of two to three days.') . ' ' . ($trend['before'] !== null
            ? Craft::t('quick-seo', '“Before” is {period}.', ['period' => self::period($trend['period']['beforeFrom'], $trend['period']['beforeTo'])])
            : Craft::t('quick-seo', 'There’s nothing to compare with yet.'));
    }

    public static function day(string $day): string
    {
        return Dates::short(new DateTime($day, new DateTimeZone(Craft::$app->getTimeZone())));
    }

    /**
     * @return array{state: string, change: ?string}
     */
    private static function change(int $now, ?int $before): array
    {
        if ($before === null || ($before === 0 && $now === 0)) {
            return ['state' => 'none', 'change' => null];
        }
        if ($before === 0) {
            return ['state' => 'good', 'change' => Craft::t('quick-seo', 'None before')];
        }
        $part = ($now - $before) / $before;
        $percent = (string)Craft::$app->getFormatter()->asPercent(abs($part), 0);

        return [
            'state' => self::state($part, 0.005),
            'change' => self::by($part, 0.005, Craft::t('quick-seo', '{percent} more', ['percent' => $percent]), Craft::t('quick-seo', '{percent} fewer', ['percent' => $percent])),
        ];
    }

    private static function state(float $difference, float $least): string
    {
        return abs($difference) < $least ? 'none' : ($difference > 0 ? 'good' : 'bad');
    }

    private static function by(float $difference, float $least, string $up, string $down): string
    {
        return abs($difference) < $least ? Craft::t('quick-seo', 'The same as before') : ($difference > 0 ? $up : $down);
    }
}
