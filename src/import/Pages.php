<?php

namespace wedevstudios\quickseo\import;

use Craft;
use craft\elements\User;
use RuntimeException;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\models\SeoValue;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\PageFiles;

/**
 * Brings the values of pages back from a CSV file, see {@see PageFiles}. The file has the last word: what's in it
 * replaces what's there, and an empty cell removes a value. It's saved as if its owner had typed it, so it changes
 * nothing they couldn't change themselves. Only the console has nobody whose permissions count.
 */
final class Pages extends Importer
{
    public const PAGES = 'pages';

    private const CHUNK = 20;

    public static function label(): string
    {
        return Craft::t('quick-seo', 'A CSV file');
    }

    public static function isThere(): bool
    {
        return true;
    }

    public static function parts(): array
    {
        return [self::PAGES => Craft::t('quick-seo', 'Pages')];
    }

    public function step(string $part, int $cursor): ?int
    {
        $rows = array_slice($this->data['rows'] ?? [], $cursor, self::CHUNK);
        $user = $this->userId !== null ? Craft::$app->getUsers()->getUserById($this->userId) : null;
        if ($user === null && !($this->data['isConsole'] ?? false)) {
            // Nobody's permissions would be checked any more.
            throw new RuntimeException('The user who started this import doesn’t exist any more.');
        }
        if ($cursor === 0) {
            $this->report->expect(self::PAGES, count($this->data['rows'] ?? []) + count($this->data['problems'] ?? []));
            foreach ($this->data['problems'] ?? [] as $problem) {
                $this->report->count(self::PAGES, Report::LEFT);
                $this->report->note(self::PAGES, $problem['message'], self::line($problem['line']));
            }
        }
        foreach ($rows as $row) {
            $this->report->count(self::PAGES, $this->page($row, $user));
        }

        return count($rows) === self::CHUNK ? $cursor + self::CHUNK : null;
    }

    /**
     * @param array{line: int, id: int, site: int, values: array<string, string>} $row
     */
    private function page(array $row, ?User $user): string
    {
        $element = Craft::$app->getElements()->getElementById($row['id'], null, $row['site']);
        if ($element === null || $element->getIsDraft() || $element->getIsRevision() || ($user !== null && !Compat::canView($element, $user))) {
            return $this->leave($row, Craft::t('quick-seo', 'There’s no page with this ID on this site.'));
        }
        if (!SeoField::of($element)) {
            return $this->leave($row, Craft::t('quick-seo', 'This page has no SEO field.'));
        }
        $values = array_map(static fn(string $cell): ?string => trim($cell) !== '' ? $cell : null, $row['values']);
        $wrong = $this->wrong($values);
        if ($wrong !== null) {
            return $this->leave($row, $wrong);
        }
        $current = SeoField::valueOf($element);
        $asked = $current->with($values);
        $after = $user !== null ? SeoField::of($element)->applyInput($values, $current, $user) : $asked;
        $refused = array_filter(array_keys($values), static fn(string $name): bool => $asked->$name !== $after->$name);
        foreach ($refused as $name) {
            $this->report->note(self::PAGES, Craft::t('quick-seo', 'You can’t change these columns, so their values stay as they are.'), $name);
        }
        if ($after->toArray() === $current->toArray()) {
            return $refused !== [] ? Report::KEPT : Report::SAME;
        }
        $problem = Plugin::getInstance()->getPageEditor()->save($element, $values, $user, $this->isDryRun);

        return $problem !== null ? $this->leave($row, $problem) : ($current->isEmpty() ? Report::NEW : Report::REPLACED);
    }

    /**
     * A value that would vanish without a word, such as “maybe” where it's yes or no.
     *
     * @param array<string, ?string> $values
     */
    private function wrong(array $values): ?string
    {
        $clean = SeoValue::from($values);
        foreach ($values as $name => $value) {
            if ($value !== null && ($clean->$name === null || $clean->$name === [])) {
                return Craft::t('quick-seo', '“{value}” isn’t possible in the column “{column}”.', ['value' => mb_strimwidth($value, 0, 40, '…'), 'column' => $name]);
            }
        }
        if ($clean->socialImage !== null && Craft::$app->getAssets()->getAssetById($clean->socialImage) === null) {
            return Craft::t('quick-seo', 'There’s no image with the ID {id}.', ['id' => $clean->socialImage]);
        }

        return null;
    }

    /**
     * @param array{line: int, id: int, site: int, values: array<string, string>} $row
     */
    private function leave(array $row, string $why): string
    {
        $this->report->note(self::PAGES, $why, self::line($row['line']));

        return Report::LEFT;
    }

    private static function line(int $line): string
    {
        return Craft::t('quick-seo', 'Line {line}', ['line' => $line]);
    }
}
