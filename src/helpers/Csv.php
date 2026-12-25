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
     * The rows of a file, by their line. Spreadsheets save CSV files with commas, semicolons or tabs, and older ones
     * in an old encoding.
     *
     * @return array<int, array<int, string>>
     */
    public static function decode(string $text, int $maxRows): array
    {
        $text = (string)preg_replace('/^\xEF\xBB\xBF/', '', $text);
        if (str_contains($text, "\0")) {
            // A spreadsheet or another kind of file.
            return [];
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $first = strtok($text, "\r\n") ?: '';
        $counts = array_map(static fn(string $character): int => substr_count($first, $character), [',' => ',', ';' => ';', "\t" => "\t"]);
        arsort($counts);
        $file = fopen('php://temp', 'r+');
        fwrite($file, (string)preg_replace('/\r\n?/', "\n", $text));
        rewind($file);
        $rows = [];
        for ($line = 1; count($rows) < $maxRows && ($row = fgetcsv($file, null, (string)array_key_first($counts), '"', '')) !== false; $line++) {
            $row = array_map(strval(...), $row);
            if (array_filter($row, static fn(string $cell): bool => trim($cell) !== '') !== []) {
                // What `encode()` put there to keep a spreadsheet from running the cell.
                $rows[$line] = array_map(static fn(string $cell): string => (string)preg_replace('/^\'(?=\'*[=+\-@\t\r])/', '', $cell), $row);
            }
        }

        return $rows;
    }

    /**
     * Spreadsheets run a cell that starts like a formula, whoever wrote it. One that starts with the mark against that
     * gets another, so that `decode()` gives back what was there.
     */
    private static function cell(mixed $value): string
    {
        $text = (string)$value;

        return !is_numeric($value) && preg_match('/^\'*[=+\-@\t\r]/', $text) ? "'$text" : $text;
    }
}
