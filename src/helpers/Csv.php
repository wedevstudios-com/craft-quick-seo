<?php

namespace wedevstudios\quickseo\helpers;

/**
 * CSV files, for spreadsheets.
 */
final class Csv
{
    /**
     * @param array<int, array<int, scalar|null>> $rows
     */
    public static function encode(array $rows): string
    {
        $file = fopen('php://temp', 'r+');
        // Excel takes a file without this mark for an old encoding.
        fwrite($file, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($file, array_map(self::cell(...), $row), ',', '"', '');
        }
        rewind($file);

        return (string)stream_get_contents($file);
    }

    /**
     * Spreadsheets run a cell that starts like a formula, whoever wrote it.
     */
    private static function cell(mixed $value): string
    {
        $text = (string)$value;

        return !is_numeric($value) && preg_match('/^[=+\-@\t\r]/', $text) ? "'$text" : $text;
    }
}
